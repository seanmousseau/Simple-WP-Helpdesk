# Contract: Inbound Email Webhook

The REST endpoint that converts email replies into ticket comments. This is **the** authoritative description of how `POST /wp-json/swh/v1/inbound-email` behaves.

End-user setup, provider configuration (Mailgun / SendGrid / Postmark), and troubleshooting live in **end-user `docs/inbound-webhook.md`**. This contract covers the implementation, security guarantees, and change policy.

---

## Surface

| Property | Value |
|---|---|
| HTTP method | `POST` |
| Path | `/wp-json/swh/v1/inbound-email` |
| Registration | `register_rest_route( 'swh/v1', '/inbound-email', … )` |
| Handler | `swh_handle_inbound_email( WP_REST_Request $request )` in `simple-wp-helpdesk/includes/class-email.php` |
| Permission callback | Returns `true` — **auth is enforced inside the handler** via `hash_equals()` against the bearer header |

---

## Authentication

```text
Authorization: Bearer <swh_inbound_secret>
```

- Secret is stored as the `swh_inbound_secret` option (Integrations tab).
- Compared via `hash_equals()`.
- Blank secret → endpoint returns `503 swh_not_configured`. **Blank secret means disabled.**
- Bearer mismatch / missing header → `401 swh_unauthorized`.

---

## Payload

Field-name compatibility across providers — first match wins:

| Logical field | Accepted form-field names | Required |
|---|---|---|
| Subject | `subject`, `Subject` | ✅ (must contain `[TKT-XXXX]`) |
| Body (plain text) | `body-plain`, `text`, `TextBody` | ✅ unless files are sent |
| Files | `attachments[].filename` / `content_type` / `content` (base64), or Postmark's `Attachments[].Name` / `ContentType` / `Content` | no |
| Sender | `sender`, `from`, `From` | ✅ |

`Subject`, `TextBody` and `From` are Postmark's names (4.3.0); each is read only when ours are absent. Postmark's `FromName` and `FromFull` are not read.

`sender` / `from` accepts either `email@example.com` or `Name <email@example.com>`. The display name (if present) is used as the comment author; the parsed email is used for sender pinning.

HTML payloads are ignored — only the plain-text body is consumed.

### Attachments (4.3.0)

Base64 files inside the JSON body; multipart uploads are not read. `attachments` present → Postmark's `Attachments` is not read. Only the first `swh_max_upload_count` entries are considered (0 = no limit). Accepted types are `swh_allowed_upload_mimes()`; the sent `content_type` is ignored; inline images are files like any other. The reference adapter that produces this format is in `docs/examples/inbound-email/`.

---

## Processing pipeline

1. **Auth check.** `hash_equals( swh_inbound_secret, Bearer )` against the configured secret. Fail → `401`.
   Then `swh_inbound_payload_too_large()`: `CONTENT_LENGTH` above `post_max_size` → `413 {success:false, error:"payload_too_large", message}`, logged once. `post_max_size` is the one size limit for an inbound email (0 = none), and applies even when PHP could still read the body. The check reads `$_SERVER['CONTENT_LENGTH']`, so a chunked request without a length and a nested `rest_do_request()` call are not covered. For attachments, set `memory_limit` to at least 5× `post_max_size` (see `performance-baseline.md`). The `413` needs `display_errors` off: with it on, PHP prints its startup warning about the oversize body and sends status 200 before WordPress loads, so the plugin cannot change the status (found at the 4.3.0 Gate 3 run). A sender then gets a 200 that is not the webhook's JSON; the reference adapter treats that as a temporary failure (exit 75).
2. **Read fields** with the field-name fallbacks above.
3. **Parse sender** (`swh_inbound_parse_sender()`). With brackets, the address is the last `<…>` and must end the value; what precedes it must be empty, one quoted string, or a phrase without `"()<>,;:@\`; anything else refuses it, as does a value over 1,000 bytes or a failed pattern match. An address `sanitize_email()` would change is refused (`sender_mismatch`), not repaired.
4. **Extract UID from subject.** Regex: `/\[(TKT-\d+)\]/i`. No match → `200 {success:false, error:"no_ticket_id"}`.
5. **Look up ticket** by `_ticket_uid` meta. Not found → `200 {success:false, error:"ticket_not_found"}`.
6. **Sender pinning.** `hash_equals( strtolower($_ticket_email), strtolower($from) )`. Mismatch → `200 {success:false, error:"sender_mismatch"}`.
7. **Strip quoted reply lines** (lines starting with `>`).
8. **Files.** Decoded and stored (`swh_inbound_parse_attachments()`, `swh_inbound_store_attachments()`; see `contract-file-uploads.md`), only after steps 1-6. Each file that is not added is named in a note after the text (`swh_inbound_refusal_note()`: at most 20 lines, then `- and N more`). No text and no files → `200 {success:false, error:"empty_body"}`; every file refused and no text → the reply is the note alone.
9. **Save the reply.** One insert, after the files are stored, through `swh_insert_helpdesk_reply()` (invariant #20), `dispatch_email => false`: author name = display name or address. A body over `SWH_REPLY_MAX_BYTES` (65 535 bytes, measured after kses) is kept, not refused: the text is cut with `swh_utf8_cut()` (no multi-byte character is split) and ends with `[Message shortened: the original was N bytes, and only the first part is shown.]`, followed by any refusal note. The ticket ID is logged (never the body or the sender). Files with no text are saved as `Attached file(s)`. If the reply is not saved (helper returns `false`, or throws first), the stored files are deleted.
    - **A throw after the save** (a `swh_ticket_replied` or `wp_insert_comment` listener) is caught and logged (ticket ID, exception class, and the first 200 bytes of its message on one line). The plugin never logs the body itself, but the message comes from whoever threw it and may hold any text: the request succeeds, so the sender does not retry and add the reply twice. The handler learns the reply's ID from its own `wp_insert_comment` listener at `PHP_INT_MIN`, or from `swh_ticket_has_file()` finding the file on a saved reply, and writes any step 10 data the listener cut off (`swh_inbound_complete_reply()`). If it cannot tell whether a file is on a reply (`swh_inbound_file_on_reply()` returns `null`), the file is kept. After the save, a failure in step 12 or 13 is also caught and logged, and does not stop the other.
10. **Helper side effects.** `_is_user_reply = 1`, `_attachments`, `_swh_reply_orignames` on the comment; `_swh_last_activity_at`, `_swh_unread = 1` on the ticket; clear `swh_unread_count`; bump `TicketVersion`.
11. **Fire** `swh_ticket_replied( $ticket_id, $comment_id, false )` (inside the helper, after the bump and the meta).
12. **Auto-reopen** if the ticket was in the configured Resolved or Closed status (unlike the portal, an inbound email reopens a Closed or Resolved ticket). Reopen via `swh_set_ticket_status()` — same hooks fire as a UI-driven reopen.
13. **Send admin notification.** `swh_send_email( admin, 'swh_em_admin_reply_*', … )` — **no watcher Cc** (admin-only by design).
14. Return `200 {success:true, attachments_saved, attachments_refused}`.

---

## Response codes

| Status | Shape | Meaning |
|---|---|---|
| `200` | `{"success":true,"attachments_saved":N,"attachments_refused":M}` | Reply attached to ticket |
| `200` | `{"success":false,"error":"no_ticket_id"}` | Subject did not contain `[TKT-XXXX]` |
| `200` | `{"success":false,"error":"ticket_not_found"}` | UID parsed but no ticket has that `_ticket_uid` |
| `200` | `{"success":false,"error":"sender_mismatch"}` | `from` doesn't match `_ticket_email` |
| `200` | `{"success":false,"error":"empty_body"}` | Empty after quoted-line stripping, and no files |
| `200` | `{"success":false,"error":"comment_insert_failed"}` | The reply could not be saved |
| `413` | `{"success":false,"error":"payload_too_large","message":…}` | Larger than `post_max_size` |
| `401` | `{"code":"swh_unauthorized"}` | Missing / wrong bearer |
| `503` | `{"code":"swh_not_configured"}` | Secret is blank |

### Why soft failures return 200

Mail providers (Mailgun, SendGrid, Postmark) treat non-2xx as a delivery failure and retry — sometimes for days. Soft failures are inherent to email (typo in subject, CC'd reply from a different address) and would never succeed on retry. Returning `200 {success:false}` stops the retry storm and surfaces the cause in our own response body.

Hard failures (`401`, `413`, `503`) are configuration problems on the provider's side or ours — there a real HTTP error is correct.

`413` is the one exception that concerns the email itself. Providers retry it until they give up; it is an HTTP error so that a sender can act on it. The reference adapter sends once more without the files.

---

## Invariants

1. **Auth is in the handler, not the permission callback.** Centralizes the bearer check and ensures we always emit `401 swh_unauthorized` with the right error code.
2. **Bearer comparison uses `hash_equals()`.** Constant-time.
3. **Sender pinning uses `hash_equals()` after lowercasing.** Constant-time on the address compare.
4. **Empty `_ticket_email` is treated as a mismatch.** No "no stored email → accept anything" bypass.
5. **Only `helpdesk_reply` comments are created.** The webhook cannot create `_is_internal_note = 1` comments, ever.
6. **Body is `wp_kses_post`-filtered** before insert. No raw HTML survives.
7. **Auto-reopen uses `swh_set_ticket_status()`**, not direct meta writes. Hooks fire normally.
8. **Admin notification path does not inject watcher Cc.**

---

## Apache header passthrough

Some Apache configurations strip `Authorization` before PHP sees it. Common fix (operator-side, documented in end-user troubleshooting):

```apache
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
```

In our test harness (Docker), we bypass HTTP entirely and call `swh_handle_inbound_email()` directly via `wp eval` — avoids any Apache-strip surprises in CI.

---

## Hooks fired

- `swh_ticket_replied( $ticket_id, $comment_id, false )` — always `$is_staff_reply=false`.
- `swh_ticket_status_changed`, `swh_ticket_reopened` — fired only when auto-reopen runs.

There are no hooks specific to the inbound webhook.

---

## What integrators may rely on

- Endpoint path `/wp-json/swh/v1/inbound-email` is stable for v4.x.
- Auth method is bearer-token with constant-time compare.
- Sender pinning is by `_ticket_email`.
- Response shapes above are stable.

## What integrators may NOT rely on

- The exact regex for UID extraction (it's a private impl detail; we may relax it to handle wrapped subjects in the future).
- The exact wording of the `error` strings beyond the documented set.
- The HTTP status code for soft failures (we may switch to `202` in a future major version if providers handle it well; not changing inside v4.x).

---

## Routing

| Touching … | Read also |
|---|---|
| Webhook handler logic | This doc + `security-model.md` + end-user `docs/inbound-webhook.md` |
| Auth model | This doc + `security-model.md` |
| Sender pinning | This doc + `security-model.md` |
| Adding fields the webhook should accept | This doc — keep the field-name compatibility table accurate |
| Outbound notification path on inbound reply | `contract-email-templates.md` |
