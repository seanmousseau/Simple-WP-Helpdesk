# Contract: Client Portal

The token-authenticated frontend that clients use to view their tickets, reply, close, and reopen. This is the boundary where unauthenticated visitors interact with ticket data — every assumption it makes is a security assumption.

> Touch this contract before changing the portal's auth model, URL shape, rate limiting, or reply/close/reopen behavior.

---

## Surface

Two shortcodes, both wired in `simple-wp-helpdesk/frontend/class-shortcode.php`:

| Shortcode | Render |
|---|---|
| `[submit_ticket]` | Submission form + ticket lookup + portal (when token is in URL) |
| `[helpdesk_portal]` | Ticket lookup + portal (no submission form) |

Both shortcodes share `swh_helpdesk_portal_shortcode()`-style attribute handling. Attributes documented in end-user `docs/shortcodes.md`.

The page where one of these shortcodes lives is registered as the **Helpdesk Page** in **Settings → Assignment & Routing**. All portal URLs in outbound emails point there.

---

## URL shape

```text
https://yoursite.com/<helpdesk-page>/?swh_ticket=<ticket_id>&token=<20-char-token>
```

- `swh_ticket` is the **post ID**, not the UID. Internal to the URL contract.
- `token` is the `_ticket_token` meta value — 20 alphanumeric chars from `wp_generate_password(20, false)`.
- Token generation time is stored in `_ticket_token_created` (Unix timestamp). Expiry = creation + `swh_token_expiration_days` × 86400 (default 90 days; 0 disables expiry). Tickets created before v1.9.0 have no `_ticket_token_created` and are grandfathered.

The shortcode detects these params, validates them, and renders the portal view. Without them, it renders the submission form (logged-out) or My Tickets dashboard (logged-in clients).

---

## Authentication

The portal is **token-only authentication**. There is no WordPress login required.

### Validation order

For every portal request:

1. `swh_ticket` query var present and is a numeric ticket ID.
2. `token` query var present and non-empty.
3. Post exists and is `helpdesk_ticket`.
4. `_ticket_token` meta is set and non-empty (empty-token guard — `hash_equals('', '')` would otherwise pass).
5. `hash_equals( $stored_token, $supplied_token ) === true`.
6. `_ticket_token_created` + (`swh_token_expiration_days` × 86400) is in the future. Absent `_ticket_token_created` is grandfathered (pre-v1.9.0). `swh_token_expiration_days = 0` disables expiry entirely.

Any failure → render the lookup form with the focus moved to the email field. Never leak which step failed — the messages are deliberately generic.

### Document title

`swh_portal_document_title()` (on `document_title_parts`, 4.3.0) sets the title part to `[<UID>] <subject>` when the request passes the checks above, expiry included. The ticket is resolved by the same `swh_portal_requested_ticket_id()` the page render uses. Any other request keeps the page's own title, so the title never says whether a ticket exists. The result is cached per request. A theme without `title-tag` support, or a plugin that answers `pre_get_document_title`, is not affected.

### Token rotation

A new token is generated and stored on every successful lookup-form submission. Bookmarked links to the old token become invalid after the next legitimate email-resend.

---

## Permitted actions

Once authenticated by token, the portal exposes three actions:

| Action | When permitted | Nonce | Rate-limit key |
|---|---|---|---|
| Reply | Status is not the configured closed status | `swh_portal_reply` | `portal_reply_<ticket_id>` |
| Close | Status is not the configured closed status | `swh_portal_reply` (v2); `swh_user_close` (classic) | `portal_close_<ticket_id>` |
| Reopen | Status equals the configured closed status | `swh_portal_reply` (v2); `swh_user_reopen` (classic) | `portal_reopen_<ticket_id>` |

Portal v2 uses the one nonce `swh_portal_reply` (field `swh_portal_reply_nonce`) for reply, close and reopen; the classic forms keep one nonce per action.

**Closed tickets take no reply (decision 9, 4.2.3).** A reply does not reopen a Closed ticket: the reply box is not rendered. `frontend/templates/portal-v2/closed.php` renders a `.swh-portal-v2-closed` form in its place, with the text `This ticket is closed.` and a visible `Reopen ticket` button (action `swh_portal_reopen`). Reopening brings the composer back. The header menu's Reopen action works the same way; `runMenuAction()` reads the form fields from either form. A reply posted to a Closed ticket anyway is refused before any file is stored (v2: HTTP 409 `This ticket is closed. Reopen it to send a reply.`; classic: the same message in an error alert). Nothing is saved, no email is sent and the rate-limit key is released. Only a Resolved ticket is reopened by a reply.

Each successful action locks its key for 30 seconds per client IP. The lock is taken first and held while the request is processed. `swh_release_rate_limit()` releases it last, and only when nothing was saved:

| Outcome | Lock |
|---|---|
| Action succeeded | Kept for 30 seconds |
| Empty, spam, all files refused, or out-of-date form | Released |
| Reply or reopen message could not be saved | Released, but `<key>_unsaved` limits the email to staff to one per 30 seconds |
| Request refused because the key was locked | Unchanged; a request can release only its own lock |

A client therefore normally has at most one attempt per action in progress. This is best-effort, not exclusive: two simultaneous requests can both read an expired key before either writes it, and both then run. The staff email for an unsaved message uses the same read-then-write limit, so it too is best-effort: a client cannot flood staff by making saves fail, but two failures at the same moment can each send one.

The presence of distinct per-action rate-limit keys is a hard invariant — see `contract-ticket-lifecycle.md`. Sharing a key breaks the close-then-reopen flow.

### Reply

- Runs `swh_check_antispam( false )`: no CAPTCHA, and the honeypot only when the spam method is honeypot (reCAPTCHA, Turnstile and none skip it). Someone who has the ticket link can post replies within the rate limit; see `contract-anti-spam.md`.
- Body sanitized as plain text with `sanitize_textarea_field`, so `&` and `>` are stored as typed.
- Optional file uploads; see `contract-file-uploads.md`. A reply with files and no text is stored with the body "Attached file(s)".
- Uploads files first, then inserts the reply through `swh_insert_helpdesk_reply()`, which stores all comment meta (including `_attachments`) before the event fires.
- Stores `_is_user_reply = 1` on the comment, even when the ticket has no client email.
- Sets `_swh_unread = '1'` on the ticket.
- Fires `swh_ticket_replied( $ticket_id, $comment_id, false )` (always non-staff).
- A reply to a resolved ticket reopens it, in both portals, only after the reply was saved. A failed reply leaves the ticket resolved. Just before reopening, `swh_portal_status_is()` clears the post-meta cache and reads the status again, so a ticket that was closed meanwhile stays closed. This check is best-effort: two requests in the same instant can still cross. An atomic compare-and-set is tracked with #587 and #590.
- The v2 message page escapes its link label with `esc_html()`. WordPress 6.0 escapes only `link_url` in `wp_die()`.
- Sends the admin notification via `swh_send_email( …, 'swh_em_admin_reply_*', … )`.

#### Portal v2 thread: attachments (4.2.3, #596)

Each message of the v2 thread lists its files as download chips: `<ul class="swh-msg-files"><li><a class="swh-msg-file" href="…" aria-label="Download <name>">name</a></li></ul>`, between the bubble and the meta line. Message id 0 (the ticket's first message) lists the ticket-level files (`_ticket_attachments`, `_ticket_attachment_url`, names in `_swh_attachment_orignames`); a reply lists its own (`_attachments`, `_attachment_url`, names in `_swh_reply_orignames`). The builder is `swh_portal_message_files()`: it keeps only files directly in `swh-helpdesk/` (`swh_plugin_file_name()`), links each through `swh_get_file_proxy_url()` (the ticket token travels in the URL, a raw uploads URL is never emitted), and labels it with the original name, falling back to the stored name. A chip follows the file gate (see `contract-file-uploads.md`): a reply whose `_is_internal_note` is anything but `''` or `'0'` and a reply carrying `_swh_retention_retry_after` show no chips, and a ticket carrying `_swh_retention_retry_after` shows none. A link without the ticket token (the proxy helper returned a raw URL) is dropped. The thread hides a reply whose `_is_internal_note` is anything but `''` or `'0'` (`swh_is_internal_note_flag()`, the file gate's rule), not only `'1'`. Everything is escaped in the template (`esc_url`, `esc_html`, `esc_attr`).

#### Portal v2 response

The script sends `Accept: application/json`. A saved reply returns `{ success: true, data: { ticket_id, comment_id, body, notice, files } }`. `notice` names the files that were refused, or is empty. `files` lists the saved files as `{ name, url }` (empty when there are none), so the script can show them as download chips at once. Every other outcome returns an error status with `data.message`:

| Status | Cause |
|---|---|
| 400 | No text and no files, every file was refused and there is no text, or the text is over 64 KB (`Your reply is too long. The limit is 64 KB.`) |
| 403 | Invalid or expired link, invalid nonce, or rejected by the honeypot check |
| 409 | The ticket is Closed (`This ticket is closed. Reopen it to send a reply.`) |
| 429 | Within 30 seconds of the last reply |
| 500 | The reply could not be saved |

The script treats anything but a JSON success as a failure, including a followed redirect and an HTML page. It adds the message to the thread only after a success. After a failure it shows the server's message in `.swh-portal-v2-composer-error` and keeps the text and the chosen files.

While the request runs, the Remove buttons of the chosen files are disabled. The request has a deadline of 120 seconds (`SEND_DEADLINE_MS`, covering the answer body too). When it passes, the script cancels the request, makes the composer writable again, keeps the text and files, and shows the `data-error-timeout` message: the reply may already be sent, so check the conversation before sending again. The script never sends again by itself. After the deadline the page cannot tell whether the reply was saved. There is no idempotency key and the 30-second `portal_reply_<id>` lock has expired, so a second send can create a duplicate reply. The message tells the client to check the conversation first.

Without JavaScript, a fully saved reply redirects to the portal. Everything else ends on a message page with the same status and a link back to the ticket.

### Close

- Portal v2 checks, in order: token and nonce, link expiry (403), the 30-second `portal_close_<ticket_id>` lock, `swh_check_antispam( false )` (403, `Anti-spam verification failed. Please try again.`), then the status. A close on an already-closed ticket is refused with 403 (`This ticket is already closed.`). Every refusal after the lock releases the lock. The one exception is the double-click shortcut: a second click inside the 30-second window on an already-closed ticket redirects to the portal.
- Status → `swh_closed_status` via `swh_set_ticket_status()`.
- Triggers the `swh_ticket_closed` action.
- Adds a "TICKET CLOSED BY CLIENT" comment marked `_swh_status_marker = 1`. It fires `swh_ticket_replied`, does not mark the ticket unread and does not bump the version again.
- Optionally renders the CSAT prompt (if `swh_csat_enabled`).
- Sends client confirmation + admin notification.

### Reopen

- Portal v2 runs the same checks as Close, with the key `portal_reopen_<ticket_id>`. A reopen on a ticket that is not Closed is refused with 403 (`This ticket is not closed.`); a double click inside the 30-second window on an already-open ticket redirects.
- Status → `swh_reopened_status` (default `Open`) via `swh_set_ticket_status()`.
- Triggers `swh_ticket_reopened`.
- Optional text or files (classic form only) become a normal `helpdesk_reply` comment prefixed "TICKET RE-OPENED:". An empty reopen adds a comment marked `_swh_status_marker = 1` instead.
- Sets `_swh_unread = '1'` on the ticket in both cases.
- Sends admin notification.

---

## My Tickets dashboard

When the visitor is logged in **and** no ticket/token is in the URL, `[submit_ticket]` and `[helpdesk_portal]` render a card list of tickets where `_ticket_email` matches the logged-in user's email.

- Tickets are queried by `meta_query` (`_ticket_email = $user->user_email`).
- Each card links to the secure portal URL (with token).
- No rate-limit applies — this is a logged-in view.

---

## Theme behaviour

`swh_portal_theme` is `auto`, `light` or `dark`. Every `.swh-helpdesk-wrapper` (submit form, lookup, My tickets, error notices and the v2 ticket view) carries `data-swh-theme="light"` or `"dark"` when pinned; `auto` writes no attribute.

- `auto` follows `prefers-color-scheme`; on a dark device the wrapper takes the dark tokens and a dark surface (`background: var(--swh-color-bg)`, padding, radius).
- `dark` gives the same dark surface on any device.
- `light` keeps the light tokens and surface on a dark device (the escape hatch is never overridden by the media query).
- Violet: `.swh-theme-violet .swh-helpdesk-wrapper` maps the violet dark values (`--swh-surface-page` `#0a0a0a`, text, border, link) in the same cases.
- Form-control borders meet 3:1 on the field background in both themes. Section 94 asserts all of this, plus the ticket-lookup form.
- Ticket view (`style.scss` in `portal-v2`): in dark, `:where(.swh-portal-v2[data-swh-theme="dark"])` (and the same under the media query, minus `light`) maps `--swh-surface-card`/`-elev`, `--swh-text-body`/`-strong`/`-muted`, `--swh-border`, `--swh-primary` onto the `--swh-color-*` dark set, with `--swh-primary-fg: #0f172a`. `:where()` keeps violet's own values winning. Staff bubble borders use `--swh-border-strong` (3:1). The priority pill and composer-error banner use token pairs (`--swh-warn-*`, `--swh-notice-*`; light falls back to `--swh-color-warning-bg/-text`). Links inside `.swh-alert` (CSAT) inherit the alert text colour in dark. `test_94` checks bubbles, header, composer, pills, banner and CSAT in Dark and Auto-on-dark, classic and violet.

## Invariants

1. **Token check uses `hash_equals()` after the empty-token guard** (see [Validation order](#validation-order)).
2. **All actions enforce both nonce + rate-limit + capability check.** Any one of those failing → action rejected.
3. **`helpdesk_reply` comments must be filtered from comment listings outside the helpdesk** (e.g. `wp_count_comments`, theme comment templates). The filter lives in `class-ticket.php`.
4. **Internal notes (`_is_internal_note = 1`) must NEVER appear in the portal view.** This is enforced in the portal renderer, not via the comments query.
5. **CSAT submission requires a valid token + valid nonce + a closed-status ticket, and is accepted once per closure.** A second rating gets HTTP 409 (`This ticket has already been rated.`, with the stored `rating`) and `swh_csat_submitted` does not fire. Reopening the ticket clears the rating. The AJAX endpoint refuses if `swh_csat_enabled` is off (no endpoint exposed).

---

## CSAT widget

- Rendered after a successful Close action when `swh_csat_enabled` is true.
- 1–5 star rating, optional skip.
- AJAX submit to `wp-ajax` `swh_submit_csat`.
- Validates nonce + token + status; stores rating in `_ticket_csat` meta.
- Fires `swh_csat_submitted( $ticket_id, $rating )`, once per closure. `swh_record_csat()` takes a per-ticket database lock (`GET_LOCK`) around `add_post_meta( ..., true )`, so two first ratings sent together store one row and fire one hook.
- A closed, rated ticket shows no widget; the closed notice reads `Your rating: N of 5` (stars are decorative, the text carries the value). The widget's JS shows the 409 message and the stored rating instead of the thanks text.

---

## Page-builder compatibility

- The shortcodes are wrapped in `.swh-helpdesk-wrapper` for scoped CSS.
- Must be placed in a **Shortcode** block / element — not a raw HTML widget.
- Elementor, Divi, Beaver Builder all tested (see E2E sections).

---

## Failure modes

| Scenario | Behavior |
|---|---|
| Token missing/wrong/expired | Lookup form rendered; focus jumps to email field |
| Reply during rate-limit window | Error (HTTP 429 in v2); no DB write |
| Empty reply, or every file refused and no text | Error (HTTP 400 in v2); no DB write; can be sent again at once |
| Reply over 64 KB (65,535 bytes) | Error (HTTP 400 in v2); refused before any file is stored; no DB write, no staff email; can be sent again at once |
| Reply rejected by the honeypot check | Error (HTTP 403 in v2); no DB write; can be sent again at once |
| Close or reopen during rate-limit window (v2) | HTTP 429 message page. If the ticket already has the requested status, as after a double click, the client is redirected to the portal |
| Classic form with a missing or expired nonce | Error asking the client to reload; nothing is done |
| Reply on closed ticket | Reply form is replaced with the `.swh-portal-v2-closed` reopen notice; a reply posted anyway is refused (HTTP 409 in v2) before any file is stored, with no DB write, no email, and the key released |
| Close or reopen with the honeypot field filled (v2) | HTTP 403 `Anti-spam verification failed. Please try again.`; nothing changes; the key is released |
| Close or reopen with an expired link (v2) | HTTP 403 `This link has expired. Please request a new link.`; nothing changes |
| Close on an already-closed ticket (v2) | HTTP 403 `This ticket is already closed.`; no second marker, no email; the key is released |
| Reopen on a ticket that is not Closed (v2) | HTTP 403 `This ticket is not closed.`; no marker, no email; the key is released |
| Reply or reopen message cannot be saved | No `swh_ticket_replied` event and no success message. The client sees an error (HTTP 500 for a v2 reply) and can send again at once. Staff are sent the text by email, normally at most once per 30 seconds (best-effort, see above); while that limit is active no email is sent. The email carries the text and no file links. The uploaded files are always deleted, in the classic reply, the classic reopen and the v2 reply, whatever the email's result. A reply whose file links cannot be stored counts as not saved: the comment is deleted too |
| Some files refused (size, count or type) | The reply is saved with the accepted files. The client is told how many files were refused and which limit applied |
| CSAT submit with `swh_csat_enabled = false` | 404 from AJAX endpoint |

---

## Failure modes integrators may rely on

- Failed auth always renders the lookup form. Integrators may not infer "this token is invalid" vs "this ticket doesn't exist".
- Successful actions always send the relevant admin email; integrators should hook the action signals, not poll for the email.

---

## Routing

| You are about to … | Read also |
|---|---|
| Change URL params or token format | This doc + `security-model.md` |
| Change which actions are exposed | This doc + `contract-ticket-lifecycle.md` |
| Touch rate limiting | This doc + `security-model.md` |
| Touch CSAT | This doc + `contract-ticket-lifecycle.md` + `accessibility.md` (focus management) |
| Touch My Tickets dashboard | This doc + `contract-ticket-lifecycle.md` |
| Change portal styling | `design-guide.md` + `component-inventory.md` |
