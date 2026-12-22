# API Contract

**Audience:** integrators writing PHP against the plugin, and contributors changing the plugin's public surface.

## What is public, what is internal

**Public** (covered by the SemVer policy below):

- Action hooks documented in `docs/hooks.md`.
- Filter hooks listed under "Filter hooks" in this doc.
- The REST endpoint `POST /wp-json/swh/v1/inbound-email`.
- The `nopriv` AJAX endpoint `wp_ajax_nopriv_swh_submit_csat`.
- Shortcodes `[submit_ticket]` and `[helpdesk_portal]` with their documented attributes.
- Constants `SWH_VERSION`, `SWH_PLUGIN_DIR`, `SWH_PLUGIN_URL`, `SWH_PLUGIN_FILE`.
- Helper functions documented with `@since` in PHPDoc and called from outside their defining file (e.g. `swh_get_secure_ticket_link`, `swh_send_email`, `swh_set_ticket_status`, `swh_render_empty_state`).

**Internal** (may change in any release):

- Functions and classes not listed above. Even if they have `swh_` prefix.
- Database schema beyond what `data-dictionary.md` documents.
- Admin AJAX endpoints (`wp_ajax_swh_merge_ticket`, `wp_ajax_swh_send_test_email`, `wp_ajax_swh_report_data`) — these are admin-only and gated by `manage_options`.
- CSS class names beyond those in `component-inventory.md`.
- In v4.0+, the `$group` argument to `swh_get_option()` selects the `swh_settings_<group>` storage bucket. (Historically advisory in v3.7; the v4.0 schema migration made it the storage discriminator.)

If you depend on an internal API, pin to a version and read the changelog before upgrading.

## Versioning policy

[SemVer](https://semver.org/). Breaking-change taxonomy:

| Change | Bump |
|---|---|
| Removing a public hook | MAJOR |
| Renaming a public hook | MAJOR |
| Changing a public hook signature (arg count, arg order, arg type) | MAJOR |
| Adding a public hook | MINOR |
| Removing a setting | MAJOR (operator-visible) |
| Changing a setting's default in a way that alters runtime behaviour | MAJOR |
| Adding a setting | MINOR |
| Changing a REST endpoint URL | MAJOR |
| Adding a REST endpoint or new query/body parameter | MINOR |
| Changing a shortcode attribute default | MAJOR |
| Adding a shortcode attribute | MINOR |
| Removing a meta key without an upgrade routine | MAJOR |
| Adding a meta key | MINOR |
| Bug fixes / internal refactor with no external surface change | PATCH |

When MAJOR is unavoidable, the previous behaviour is wrapped in `simple-wp-helpdesk/includes/deprecations.php` so old hooks fire alongside new ones for at least one MAJOR cycle. See `docs/developer/deprecations.md`.

## Action hooks

Listed in `docs/hooks.md`. Enumerated for reference:

| Hook | Signature | Since |
|---|---|---|
| `swh_pre_ticket_create` | `(array $data)` | 2.1.0 |
| `swh_ticket_created` | `(int $ticket_id, array $data)` | 2.1.0 (fires from the form, the admin editor and REST v1 since 4.2.0) |
| `swh_ticket_status_changed` | `(int $ticket_id, string $old_status, string $new_status)` | 3.7.0 |
| `swh_ticket_closed` | `(int $ticket_id, string $previous_status)` | 3.7.0 |
| `swh_ticket_reopened` | `(int $ticket_id, string $previous_status)` | 3.7.0 |
| `swh_ticket_replied` | `(int $ticket_id, int $comment_id, bool $is_staff_reply)` | 3.7.0 |
| `swh_ticket_assigned` | `(int $ticket_id, int $old_user_id, int $new_user_id)` | 3.7.0 |
| `swh_csat_submitted` | `(int $ticket_id, int $rating)` | 3.7.0 |
| `swh_sla_breached` | `(int $ticket_id, int $minutes_over)` | 3.7.0 |
| `swh_webhook_failed` | `(string $delivery_id, string $subscription_id, string $event, string $reason)` | 4.2.0 |

`swh_ticket_status_changed`, `swh_ticket_closed`, `swh_ticket_reopened` and `swh_ticket_assigned` (from `swh_update_ticket_fields()`) are raised through `swh_do_ticket_action( $tag, $ticket_id, ...$args )`. In a versioned write these fire after the whole change is stored, and see every field of it. The helper queues the action while `TicketTransaction::deferring( $ticket_id )` is true; the queue replays in order after COMMIT and the cache clean, while the run's own `TicketVersion::claimed()` is still true (a hook handed to an outer run, below, replays after that run's COMMIT, when its own claim is already released), and is dropped on a rollback or a lost claim. A listener that changes the same ticket from one of these hooks does not raise its version; a client that already holds the new version can overwrite that change. A listener that throws does not stop the replay (4.3.0, #652): the other queued hooks run (callbacks left on the same action are skipped, as in core), the first error is logged by ticket ID, class and file:line, and `run()` throws `SWH\Concurrency\HookFailedAfterCommit` (extends `RuntimeException`; `ticket_id()`, `outcome()` = what `run()` would have returned, `getPrevious()` = the listener's exception). The drawer PATCH, `PATCH swh/v1/tickets/{id}` and `POST /bulk-action` catch it and answer as for a stored change; other callers see it propagate. On the plain path, if the write itself threw, the write's error propagates instead and the listener failure is only logged. A run for another ticket inside an open run hands its hooks to the outer run. Without a versioned write they fire at once, as before.

See `docs/hooks.md` for usage examples and full documentation.

## Filter hooks

Enumerated from `grep -rn "apply_filters(\s*['\"]swh_" simple-wp-helpdesk/`:

| Hook | Signature | Purpose | Since | Deprecated | Location |
|---|---|---|---|---|---|
| `swh_ticket_statuses` | `(string[] $statuses) -> string[]` | Override the available ticket status labels. | pre-3.0 | 4.0 (removal target: 5.0) | `includes/helpers.php` |
| `swh_ticket_priorities` | `(string[] $priorities) -> string[]` | Override the available priority labels. | pre-3.0 | 4.0 (removal target: 5.0) | `includes/helpers.php` |
| `swh_allowed_file_types` | `(string[] $extensions) -> string[]` | Override the upload extension allowlist (default `jpg, jpeg, jpe, png, gif, pdf, doc, docx, txt`). Applied at both submit and reply upload paths. | pre-3.0 | 4.0 (removal target: 5.0) | `frontend/class-shortcode.php` (2 sites) |
| `swh_submission_data` | `(array $data) -> array` | Mutate sanitized submission fields before insert. Fires after sanitization, before `swh_pre_ticket_create`. | pre-3.0 | 4.0 (removal target: 5.0) | `frontend/class-shortcode.php` |
| `swh_autoclose_threshold` | `(int $days) -> int` | Override the auto-close threshold (default `swh_autoclose_days` option). | pre-3.0 | 4.0 (removal target: 5.0) | `includes/class-cron.php` |
| `swh_rate_limit_ttl` | `(int $ttl, string $action) -> int` | Override the rate-limit TTL per action. | pre-3.0 | 4.0 (removal target: 5.0) | `includes/helpers.php` |
| `swh_parse_template` | `(string $rendered, array $data) -> string` | Post-process a parsed email template body or subject. | pre-3.0 | 4.0 (removal target: 5.0) | `includes/class-email.php` |
| `swh_email_headers` | `(string[] $headers, string $to, string $subject) -> string[]` | Add or replace email headers. Canonical place to add Reply-To, BCC, or X-* headers. | pre-3.0 | 4.0 (removal target: 5.0) | `includes/class-email.php` |
| `swh_sla_open_statuses` | `(string[] $statuses) -> string[]` | Statuses considered "open" by the SLA cron. | post-3.0 | — | `includes/class-cron.php` |
| `swh_webhook_allowed_hosts` | `(string[] $hosts) -> string[]` | Hosts that outbound webhooks may reach over HTTP or at a private address. Exact match, default empty. See `security-model.md`. | 4.2.0 | — | `src/Webhooks/UrlGuard.php` |
| `swh_file_search_dirs` | `(string[] $dirs) -> string[]` | Uploads folders searched for ticket files, current one first. Each must hold a `swh-helpdesk/` folder; files are served only from inside it. See `contract-file-uploads.md`. | 4.2.3 | — | `includes/class-ticket.php` |
| `swh_ticket_write_transactions` | `(bool $use, int $ticket_id) -> bool` | Whether a ticket write commits together with its version claim in one database transaction (`TicketTransaction::run()`). Default `true`. `false` gives the 4.2.2 claim-then-write order without a transaction: the claim, then autocommitted writes. A write error is reported as a `500` / `server_error` on both paths; with a transaction its writes are rolled back, without one the writes made before the error are kept. Has no effect on MyISAM tables or inside someone else's transaction, where no transaction is used anyway. See invariant #18 in `design-document.md`. | 4.2.3 | — | `src/Concurrency/TicketTransaction.php` |

**Webhook storage (4.2.1, #586):** no hook changed. `swh_webhook_failed` does not fire for a failure that could not be stored (a `queue_full` refusal that cannot be saved removes the delivery instead). `Deliveries` methods now return `bool` or throw `RuntimeException` codes on database errors; see `contract-cron.md`. Internal signatures (4.2.3, #630): `Subscriptions::resumed_at(): ?int` and `Deliveries::predates_resume(): ?bool` return null when the resume time cannot be read, and both callers treat null as "not now", never "send".

**Note:** 8 of the 10 filters listed above were wrapped in `swh_apply_deprecated_filter()` in v4.0.0 (#360). They continue to fire for existing listeners (back-compat preserved) but emit `_doing_it_wrong` notices in `WP_DEBUG` environments. Earliest removal: v5.0. `swh_sla_open_statuses` and `swh_webhook_allowed_hosts` are supported.

## Public REST API v1

### Machine-readable contract

The full API contract is published in three places:

- **Admin viewer** — **Tools → Helpdesk API Reference** (requires `manage_options`). Vendored Redoc viewer (`simple-wp-helpdesk/assets/vendor/redoc/redoc.standalone.js`, MIT-licensed); no CDN call.
- **Public docs site** — https://seanmousseau.github.io/Simple-WP-Helpdesk/api-reference.html (same Redoc viewer, same JSON spec).
- **JSON endpoint** — `GET /wp-json/swh/v1/openapi.json` (public, rate-limited per-IP via the same bucket as `settings/public`). Point Postman / Insomnia at this URL for a one-click import.

**Source of truth:** `docs/openapi.yaml` (committed, human-edited).

**Build artifacts (both committed, both kept in sync by `bin/openapi-sync.sh`):**
- `docs/openapi.json` — consumed by the GitHub Pages docs site (Redoc viewer embed).
- `simple-wp-helpdesk/openapi.json` — bundled inside the plugin directory; what `GET /swh/v1/openapi.json` actually serves at runtime. Living inside the plugin is what makes single-plugin installs (release zip, `wp plugin install`, the Docker test stack that only mounts `simple-wp-helpdesk/`) serve the real spec instead of the controller's minimal stub fallback.

CI (`.github/workflows/php-tests.yml` → `openapi` job) regenerates both artifacts from the YAML and fails on any drift, plus runs `npx @redocly/cli@2.97.0 lint` against the YAML.

**Controller path resolution** (`SWH\Rest\V1\OpenApiController::SPEC_PATHS`): tries `SWH_PLUGIN_DIR/openapi.json` first (production), falls back to `SWH_PLUGIN_DIR/../docs/openapi.json` (monorepo dev convenience), then to a hard-coded minimal stub (last-resort safety net — logs to `error_log` when `WP_DEBUG` is on so we notice the regression).

Schema definitions live in `simple-wp-helpdesk/src/Rest/V1/Schemas/*.php`. **Editing those files is a public-API change** — the OpenAPI spec must update in the same PR. The `OpenApiSpecTest` drift detector (`tests/Unit/OpenApiSpecTest.php`) enumerates every `Schemas/*.php` and every `Errors` constant, failing if either drifts away from the spec.

The v4.1.0 release introduces the first formally-public REST surface under the `swh/v1` namespace. Until v4.1.0, the only documented REST endpoint was `POST /wp-json/swh/v1/inbound-email`; the other `swh/v1/*` routes (`tickets`, `views`, `inbox`, `bulk-action`, `technicians`, `palette`) were and remain **internal** controllers consumed by the bundled admin-inbox React app — they live alongside the v1 surface but are not part of the public contract documented below.

**Namespace:** `swh/v1`
**Bootstrap:** `SWH\Rest\Bootstrap` (`simple-wp-helpdesk/src/Rest/Bootstrap.php`) — registers the namespace on `rest_api_init`. Public-surface controllers (Phases 3+) register themselves through `Bootstrap::register_controller()`.

### Authentication

Two schemes:

1. **WP Application Password (preferred for user-scoped access).** Standard WP 5.6+ Application Passwords. Auth resolves via `current_user_can( 'edit_posts' )`. Operators create one at *Users → Profile → Application Passwords* and pass it as the Basic Auth password.
2. **API Key (service-to-service).** Bearer token: `Authorization: Bearer swhk_<32 chars>`. Keys are managed under Settings → Integrations (Phase 6 UI). Scopes: `read` / `write`. `write` keys satisfy both `read` and `write` routes. See `security-model.md` → "API key authentication" for the full auth flow.

Public routes (`GET /settings/public`, `GET /openapi.json`) accept anonymous requests. Every other route requires one of the two schemes above. The single `permission_callback` for the entire namespace is `swh_rest_require( $scope )` — controllers MUST NOT inline `current_user_can()` checks.

### Error envelope

Every error response in `swh/v1` is shaped:

```json
{ "code": "swh_rest_<reason>", "message": "Human readable", "data": { "status": <int> } }
```

Locked code enum (also defined as `SWH\Rest\Errors` class constants):

| Code | Status | When |
|---|---|---|
| `swh_rest_auth_required` | 401 | No / malformed `Authorization` header on a protected route |
| `swh_rest_auth_invalid` | 401 | Bearer token doesn't resolve to a valid, non-revoked key |
| `swh_rest_scope_insufficient` | 403 | Valid key but scope insufficient for route |
| `swh_rest_capability_required` | 403 | Logged-in WP user lacks the required capability |
| `swh_rest_rate_limited` | 429 | Per-key rate limit exceeded (Phase 7) |
| `swh_rest_not_found` | 404 | Resource lookup failed |
| `swh_rest_validation_failed` | 400 | Schema / input validation failure |
| `swh_rest_version_conflict` | 409 | `expected_version` on a PATCH no longer matches the ticket (v4.2.0). `data.current_version` carries the live version. |
| `swh_rest_server_error` | 500 | The ticket version could not be claimed or, for an empty patch, read because of a database error (v4.2.2, #590), or the write failed and was rolled back (4.2.3). Nothing was changed; retry. Never a conflict. |

### Endpoints

Documented per controller in Phases 3–5 / 8 of the v4.1.0 plan. Phase 2 ships the namespace + permission helper only — this section will grow as v4.1.0 lands.

#### `swh/v1/tickets` — Tickets CRUD (Phase 3, #362)

Controller: `simple-wp-helpdesk/src/Rest/V1/TicketsController.php`. Schema source of truth: `simple-wp-helpdesk/src/Rest/V1/Schemas/Ticket.php` (also feeds the Phase 8 OpenAPI `Ticket` component).

| Method | Path | Cap | Scope | Response |
|---|---|---|---|---|
| GET | `/swh/v1/tickets` | `edit_posts` | `read` | 200 + array of tickets, `X-WP-Total` + `X-WP-TotalPages` headers |
| GET | `/swh/v1/tickets/{id}` | `edit_posts` | `read` | 200 ticket / 404 |
| POST | `/swh/v1/tickets` | `edit_posts` | `write` | 201 ticket / 400 |
| PATCH | `/swh/v1/tickets/{id}` | `edit_posts` | `write` | 200 ticket / 400 / 404 |

**List filters (query params):**

- `status[]` — array of status labels (e.g. `status[]=Open&status[]=In Progress`).
- `priority` — single priority label.
- `assignee` — WP user ID.
- `category` — `helpdesk_category` term ID.
- `after` / `before` — ISO-8601 timestamps (inclusive).
- `search` — free-text search over subject + body.
- `page` (default 1) / `per_page` (default 20, max 100).

Pagination headers: `X-WP-Total` (total result count) and `X-WP-TotalPages` (total pages at current `per_page`).

**Ticket response shape (allowlist — no other keys appear):**

```json
{
  "id": 42,
  "subject": "PDF download broken",
  "status": "Open",
  "priority": "High",
  "assignee": { "id": 3, "display_name": "Jane Tech" },
  "requester": { "email": "client@example.com", "name": "Alice Client" },
  "category": { "id": 7, "name": "Billing", "slug": "billing" },
  "version": 6,
  "sla": { "due_at": 1779999999, "breached": false },
  "csat": { "score": null, "comment": null },
  "created_at": 1779800000,
  "updated_at": 1779880000,
  "first_response_at": null,
  "links": {
    "self":    "https://example.com/wp-json/swh/v1/tickets/42",
    "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
  }
}
```

Internal post meta (`_swh_unread`, `_swh_api_access_log`, `_ticket_token`, …) is intentionally excluded.

Since v4.2.0: `version` is the optimistic-lock counter (starts at 1). `sla.breached` is true when `_ticket_sla_status` is `breach`. `sla.due_at` is the creation time plus `swh_sla_breach_hours`, measured the way `swh_process_sla_check()` measures a breach, or `null` when breach hours is 0 or less. `csat.comment` is reserved and always `null`.

**POST `/swh/v1/tickets` body (minimum):**

```json
{ "subject": "Need help", "requester_email": "client@example.com" }
```

Optional: `body`, `requester_name`, `priority`, `status`, `assignee`, `category`, `cc_emails`. All optional fields are forwarded to `swh_update_ticket_fields()` after the post is created; any validation failure surfaces as `swh_rest_validation_failed` with the failing field key in `data.errors`.

**Label keys.** The inbox keys for status and priority come from `swh_normalize_label()`: lower case, every run of spaces, hyphens and underscores becomes one underscore, and (4.2.3) `ς` becomes `σ`, so a key for a label containing `ς` now holds `σ`. `MetaRow.jsx` mirrors this. Nothing stores these keys, and values sent in are compared through the same function. A settings list that holds both the `…ς` and the `…σ` form of one label is refused at save as a label collision, because both normalise to the same key.

**Inbox views (4.3.0, #678).** `view=unassigned`, `my_open` and `high_priority` of `GET /swh-admin/v1/tickets` list every configured status except the resolved and closed ones (`swh_open_statuses()`, see `contract-ticket-lifecycle.md`). The Reports "Open" KPI uses the same resolved/closed exclusion (`swh_done_statuses()`), but its figure can differ: it is limited to a created-date range and also counts stored statuses that are no longer configured. `view=status:<key>` takes the normalized form of a configured label. The response shape is unchanged.

**Inbox row indicators (4.2.3).** Each row of `GET /swh-admin/v1/tickets` also carries `unread` (boolean: `_swh_unread` is `'1'`) and `sla` (`''`, `'warn'` or `'breach'`: `_ticket_sla_status`, any other stored value becomes `''`). Both are read only and come from the post-meta cache that the row's other fields already prime, so they add no query. The admin inbox shows them as an unread dot and an SLA pill; the drawer clears the dot on its `mark_read` PATCH. These are `swh-admin/v1` fields, not part of the public `swh/v1` contract.

**PATCH `/swh/v1/tickets/{id}` body** — any subset of the keys above (no `subject` is required; PATCH is partial). Status / priority / assignee / category / subject / body / requester contact mutations all route through `swh_update_ticket_fields()` (invariant #19, design-document.md). Invalid values return `swh_rest_validation_failed`. Without `expected_version` the valid fields in the same request may already be saved (and the version raised), so a client must reload the ticket after a `400`; with `expected_version` the whole patch is refused and nothing is stored.

**`expected_version` (optional, v4.2.0)** — send the `version` from your last read. It is taken before anything is written, and the empty-patch comparison runs first. When the patch has fields, `TicketVersion::claim()` moves the version from the sent value to the next in one UPDATE, so of two requests with the same value exactly one wins (#590). A stale value returns `409` `swh_rest_version_conflict` with `data.current_version` (a fresh read); nothing is written and no event fires. A patch with no fields only compares (`TicketVersion::check()`, a fresh read), does not claim and does not raise the version; a database error there is `500` `swh_rest_server_error`, never `409`. A database error while claiming returns `500` `swh_rest_server_error`, never `409`. A value that is not a whole number of 1 or more, `null` included (`null`, `5.5`, `true`, `0`, `-1`, `"abc"`; the digit string `"5"` is accepted) returns `400` `swh_rest_validation_failed` with `data.errors.expected_version`. Leave the key out and the PATCH behaves as it did in v4.1; a key sent as `null` is not "left out". Without `expected_version`, a PATCH raises `version` by one only when it actually changes a stored field (a status change already does, and is not counted twice); applying the value a field already has changes nothing. With `expected_version` the claim itself is the one raise, even when the stored values turn out equal (the client asked for a lock); `swh_set_ticket_status()`, `swh_insert_helpdesk_reply()` and `swh_bump_version_if_fields_changed()` skip their own bump when `TicketVersion::claimed( $id )` is true. The drawer PATCH and reply (`swh-admin/v1`) and `POST /bulk-action` claim the same way; a database error there, or reading the version of a mark-read-only drawer patch, is a `500` (`version_unavailable`) for the drawer and a per-ticket `error: "server_error"` entry for bulk. Without `expected_version` this includes a patch that changes a field and then returns `400` because another field was invalid: the helper writes the valid fields first, and a silent write would defeat the check. With `expected_version`, `swh_validate_ticket_fields()` runs before the claim, so such a patch is a `400` that stores nothing and leaves the version alone (the drawer PATCH behaves the same and returns `validation_failed` with a `message`). The claim and the field writes commit together (4.2.3, `TicketTransaction::run()`, invariant #18): of the three versioned writers (this PATCH, the drawer PATCH and `POST /bulk-action`, one run per ticket) another connection never sees the new version with the old fields, a write that fails rolls the claim back with it (`500`, the version is unchanged), and `run()` releases the claim. A loser waits for the winner's row until its COMMIT and usually gets the `409` (if the winner rolls back, the waiter wins). In bulk, a ticket whose write fails is reported as `server_error` and the later tickets still run (with a transaction its writes are rolled back; without one they are kept); on the plain path an exception that is not a `RuntimeException` stops the batch. The drawer reply is the exception: it still claims outside the transaction and releases the claim itself, so its short window remains (a MyISAM site, or the filter `swh_ticket_write_transactions` returning false, keeps the 4.2.2 claim-then-write order for all of them). `swh_merge_tickets()` takes no expected version and is not a versioned writer.

**Error codes** (in addition to the standard `swh_rest_*` envelope from §"Error envelope"):

| Status | Code | When |
|---|---|---|
| 400 | `swh_rest_validation_failed` | Required field missing / unknown enum value / role check fails. Field keys are in `data.errors`. |
| 404 | `swh_rest_not_found` | Ticket ID unknown or post type mismatch. |
| 409 | `swh_rest_version_conflict` | PATCH `expected_version` is stale. `data.current_version` is the live version. |
| 500 | `swh_rest_server_error` | PATCH with `expected_version`: the version could not be claimed or, for an empty patch, read (database error), or the write failed and was rolled back. Nothing was written. The inbox drawer answers `version_unavailable` instead. |

#### `swh/v1/tickets/{id}/replies` — Replies subcollection (Phase 4, #363)

| Method | Path | Cap | Scope | Returns |
|---|---|---|---|---|
| GET | `/swh/v1/tickets/{id}/replies` | `edit_posts` | `read` | 200 + array of reply payloads / 404 if ticket unknown |
| POST | `/swh/v1/tickets/{id}/replies` | `edit_posts` | `write` | 201 + reply payload / 400 / 404 |
| GET | `/swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index}` | `edit_posts` | `read` (internal note: `write`) | 200 + file bytes / 404 |

Every insertion routes through `swh_insert_helpdesk_reply()` — the canonical reply-insert helper (invariant #20, design-document.md). The controller never calls `wp_insert_comment` directly. Body is `wp_kses_post`-sanitised at the helper boundary; attachment media IDs are validated (must exist, must be `attachment` post type, must pass the `swh_allowed_upload_mimes()` allowlist). Internal notes (`is_internal_note=true`) store `_is_internal_note=1` on the comment (if that fails, the comment is deleted and the call fails; if the delete also fails, the unmarked comment stays, the portal can show it, and the logged error needs investigation) and are excluded from GET responses returned to `read`-scope callers.

**Internal-note visibility note.** The v4.1.0 surface has only `read` and `write` scopes — there is no separate "client" scope. Internal notes are excluded from GET responses returned to `read`-scope callers (clients), except a note whose marker write and rollback delete both failed: it is unmarked, so it is returned to them too (see the insert notes above) and surfaced to `write`-scope callers (staff / trusted integrations). #363 originally framed the rule against a "client" scope; restated here for clarity.

**Reply response (the OpenAPI Phase 8 `Reply` component, locked in `src/Rest/V1/Schemas/Reply.php`):**

```json
{
  "id": 1001,
  "body": "Looking into it",
  "author": {
    "type": "staff",
    "id": 7,
    "display_name": "Tech",
    "email": "tech@example.com"
  },
  "is_internal_note": false,
  "created_at": 1716800000,
  "attachments": [
    { "id": null, "url": "https://example.com/wp-json/swh/v1/tickets/42/replies/1001/attachments/0", "filename": "file.pdf", "mime": null, "size": null }
  ],
  "links": {
    "self":   "https://example.com/wp-json/swh/v1/tickets/42/replies/1001",
    "ticket": "https://example.com/wp-json/swh/v1/tickets/42"
  }
}
```

**Attachment URLs (v4.2.1, #583).** `attachments[].url` of a file in the plugin's `swh-helpdesk/` folder is the address of the download route `GET /swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index}`, not the stored upload address (which the protected uploads folder refuses). A file attached through the API is a Media Library item (`uploads/YYYY/MM/`) and has no route: its `url` stays the public Media Library address, as before 4.2.1. `Reply::from_comment()` decides with `swh_resolve_upload_url()`, the same test the route applies. `index` is the zero-based position in the reply's stored list. The route needs the same access as reading the reply: `read` scope, `swh_user_can_access_ticket()` for a restricted technician, `write` scope for an internal note; the reply must belong to the ticket and not be in the Trash or marked as spam. Every other case, including an index that does not exist and a file outside `swh-helpdesk/`, is a `404` (`swh_rest_not_found`) with no file name in it. The webhook `ticket.replied` body carries the same URLs, so a receiver needs an API key with `read` scope to download a route file.

**POST `/swh/v1/tickets/{id}/replies` body:**

```json
{
  "body": "Looking into it",
  "is_internal_note": false,
  "attachments": [123, 456]
}
```

`body` is required unless at least one `attachments` media ID is supplied (mirrors the admin "Attached file(s)" fallback). `is_internal_note=true` requires the `write` scope (already gated by the route). `attachments` is an array of media IDs; each is validated server-side and a single bad ID rejects the whole POST with `swh_rest_validation_failed` and `data.errors.attachments` populated.

**Error codes:**

| Status | Code | When |
|---|---|---|
| 400 | `swh_rest_validation_failed` | Body missing without attachments; attachment ID invalid (`data.errors.attachments`). |
| 404 | `swh_rest_not_found` | Ticket ID unknown or post type mismatch. |

#### `swh/v1/users/technicians` — Technician roster (Phase 5, #364)

| Method | Path | Cap | Scope | Returns |
|---|---|---|---|---|
| GET | `/swh/v1/users/technicians` | `edit_posts` | `read` | 200 + array of technician payloads |

Read-only listing of users carrying the `edit_posts` capability. Response objects use a hard allowlist — exactly `{ id, display_name, email }`. `user_login`, `roles`, `capabilities`, and raw meta are never returned. Ordered by `display_name` ascending.

**Privacy lever — `swh_hide_staff_email` filter.** Add `add_filter( 'swh_hide_staff_email', '__return_true' )` and the `email` field is OMITTED from every object (the key disappears entirely; it is not null). Useful when client-scope keys consume this endpoint but the operator does not want staff inboxes exposed.

```json
[
  { "id": 7, "display_name": "Alice", "email": "alice@example.com" },
  { "id": 11, "display_name": "Bob",  "email": "bob@example.com" }
]
```

#### `swh/v1/categories` — Helpdesk categories (Phase 5, #364)

| Method | Path | Cap | Scope | Returns |
|---|---|---|---|---|
| GET | `/swh/v1/categories` | `edit_posts` | `read` | 200 + array of category payloads |

Read-only listing of `helpdesk_category` taxonomy terms. Response objects use a hard allowlist — exactly `{ id, name, slug, parent, count }`. Term description and meta are never returned. Ordered by `name` ascending. Empty taxonomy returns `[]` (not an error).

```json
[
  { "id": 3, "name": "Billing", "slug": "billing", "parent": 0, "count": 5 },
  { "id": 4, "name": "Bug",     "slug": "bug",     "parent": 0, "count": 12 }
]
```

#### `swh/v1/settings/public` — Public operator settings (Phase 5, #364)

| Method | Path | Auth | Returns |
|---|---|---|---|
| GET | `/swh/v1/settings/public` | **public** (no auth) | 200 + allowlisted subset |

The ONLY public (no-auth) endpoint in the v4.1.0 surface. The route registers `'permission_callback' => '__return_true'` — deliberate, see `security-model.md` → "Public settings allowlist". Every key in the response comes from `\SWH\Rest\V1\PublicSettingsAllowlist::resolve()`; the file is the single source of truth. Wildcards, prefix matches, and "loop all options" patterns are forbidden — see the no-wildcard static test.

Locked response (v4.1.0):

```json
{
  "priority_labels": ["Low", "Medium", "High"],
  "status_labels":   ["Open", "In Progress", "Resolved", "Closed"],
  "sla_thresholds":  { "low": null, "medium": 4, "high": 8, "urgent": null },
  "features":        { "csat": true, "portal": true, "attachments": true }
}
```

`sla_thresholds` keys are priority buckets; values are hours. Today the plugin stores a single warn/breach pair (not per-priority) — `medium` mirrors `swh_sla_warn_hours`, `high` mirrors `swh_sla_breach_hours`, `low` and `urgent` are null until per-priority thresholds ship in a future release.

`features` is **booleans only** — never the underlying config values. `portal` is true iff `swh_ticket_page_id > 0`; the page ID is not exposed. `attachments` is true iff `swh_max_upload_count > 0`; the cap is not exposed.

Phase 7 (#367) adds a per-IP rate limit of **20 requests / minute** to this route. The bucket key is `swh_rl_ip_<hash_hmac('sha256', $ip, wp_salt('nonce'))>` — see `security-model.md` for why the IP is hashed.

## Rate limiting (Phase 7, #367)

Two buckets:

- **Per-API-key bucket** (`swh_rl_api_<key_id>`) — applies to every authenticated `swh/v1/*` route. Default: **60 requests / minute**. Operators can override per-key in the *Settings → Integrations → API Keys* form (1–10000). The override on the key entry wins; absent override falls back to the 60/min default.
- **Per-IP bucket** (`swh_rl_ip_<hmac>`) — applies only to the anonymous `GET /settings/public` route. Fixed at **20 requests / minute**, not operator-configurable.

The two buckets are independent. Exhausting `/settings/public` from one IP does not affect that IP's authenticated calls; exhausting a key does not affect other keys, and does not affect logged-in WP-user auth on the same route.

**Window semantics.** Fixed 60-second rolling window keyed on first request. The 61st request in the window returns `429 swh_rest_rate_limited` and the response includes `Retry-After: <seconds-to-window-end>`. When the window expires, the counter resets to 1 on the next request and the reset timestamp jumps forward by 60 seconds.

**Response headers (emitted on every response — success AND 429):**

| Header | Value |
|---|---|
| `X-RateLimit-Limit` | the active budget (60 default, or per-key override, or 20 for the public route) |
| `X-RateLimit-Remaining` | `max(0, limit - count)` for the current window |
| `X-RateLimit-Reset` | unix timestamp when the current window ends |
| `Retry-After` | seconds-to-reset; emitted **only** when status is 429 |

**429 body** uses the standard error envelope (the Settings page's `swh_webhook_*` AJAX actions use a flat variant, `{ code, message, field?, subscription?, retry_after? }` in `data`; see `contract-settings.md`):

```json
{ "code": "swh_rest_rate_limited", "message": "API rate limit exceeded. Try again later.", "data": { "status": 429, "retry_after": 17 } }
```

**Storage.** WP transients with a `wp_options` floor (key prefix `_swh_rl_`). The floor exists so sites without persistent object cache still have a stable counter when the transient store evicts under memory pressure. The `RateLimiter::check()` return shape (`{ allowed, remaining, reset, limit }`) is the contract — the storage layer is private.

**Bucket-name privacy.** Raw client IPs **never** appear in transient keys — see `security-model.md` for the HMAC + salt rationale.

## REST envelope contract

All `swh/v1` endpoints follow a uniform envelope shape. JS clients (admin-inbox, portal-v2, reports-v2) rely on these shapes — changing one is a breaking change that must update consumers in the same PR. Contract tests in `tests/Unit/Rest/Contracts/` lock these shapes.

| Status | Envelope | Used by | Notes |
|---|---|---|---|
| `200` / `201` | resource-keyed: `{ view }`, `{ views }`, `{ tickets }`, full ticket payload | success | The HTTP status code carries the success bit; the body carries the resource. No `success: true` redundancy. |
| `200` (delete) | `{ deleted: bool }` | DELETE `/views/{id}` | Distinguishes "operation rejected" (would be 403) from "already gone" (`deleted: false` + 404). |
| `200` (bulk) | `{ succeeded: int[], conflicts: [{ id, version_now, error? }] }` | POST `/bulk-action` | Per-ticket conflicts carry `version_now`; `error` field is present only for non-version conflicts (`not_found`, `forbidden`, `server_error` (a database error while claiming or writing, 4.2.3: carries a `message`, "The ticket could not be updated because of a database error. Try again."; the ticket was not changed), `invalid_value`; `invalid_value` and `server_error` also carry a `message`). Absence of `error` ⇒ stale-version conflict, safe to retry. |
| `400` | `{ error: <code>, ...extras }` | validation failures | `extras` may include caps like `max`. Example: `{ error: 'too_many_tickets', max: 200 }`. The drawer reply returns `{ error: 'empty_reply', message }` when there is no text, no stored file and no `mark_resolved`, and `{ error: 'reply_too_long', message }` (since 4.2.3) when the body is over 64 KB; that check runs before any upload and before the ticket version is claimed. REST v1 `POST /swh/v1/tickets/{id}/replies` reports the same limit as `data.errors.body`. |
| `403` | `{ error: 'forbidden' }` | capability failures | Returned by `ViewsController` when a non-admin attempts a global-scope mutation. |
| `404` | `{ error: 'not_found' }` | missing ticket / view | Same shape used by `TicketController` and `ViewsController` update paths. |
| `409` | `{ error: 'version_conflict', current: <full ticket payload> }` | stale optimistic-lock | The `current` payload lets the React inbox reconcile without an extra round-trip. `current.version` reflects server state; client retries with that value. |
| `500` | `{ error: <code> }` | internal failure | Codes in use: `comment_insert_failed`, `resolve_failed`, `save_failed`. The drawer reply adds a translated `message` the drawer displays. `comment_insert_failed` also deletes the files that request uploaded. `resolve_failed` means the configured Resolved label is not a valid status; a reply sent with it is already saved. A drawer reply that was saved but could not be resolved answers `200` (since 4.2.1) with the normal ticket body plus `resolve_error: { code: 'resolve_failed', message }`; the `500` is kept for a resolve with no reply. A reply that was not saved still deletes its uploads; a saved one keeps them. |

Error envelopes have exactly the keys named above — no extras unless documented per-endpoint (`extras` column in the bulk row). The contract test base asserts both presence of required keys AND absence of undocumented ones.

## REST endpoints

> **The `helpdesk_ticket` CPT is intentionally NOT registered with `show_in_rest = true`.** The standard `/wp-json/wp/v2/helpdesk_ticket` routes do **not** exist for this post type — any request to them returns `404 rest_no_route`. Read/write access is via the plugin's custom `/swh/v1/...` endpoints (below) or via WP-CLI / direct DB access. This is by design — exposing the CPT through the default REST surface would bypass the plugin's `permission_callback` per-ticket gates. (#441)

> **All `swh/v1` endpoints authenticate via cookie OR application password — not raw HTTP Basic Auth with a regular WP password.** A curl invocation using a regular admin password as the Basic Auth secret will return `401 rest_forbidden` even when the user has full admin capabilities. For programmatic / integration access, operators MUST create an [application password](https://wordpress.org/documentation/article/application-passwords/) (Users → Profile → Application Passwords) and use that as the Basic Auth password. Example:
> ```bash
> curl -u "admin:xxxx xxxx xxxx xxxx xxxx xxxx" \
>      https://example.com/wp-json/swh/v1/palette/suggest?q=test
> ```
> (#442)

| Method | Path | Auth | Body | Response |
|---|---|---|---|---|
| `POST` | `/wp-json/swh/v1/inbound-email` | `Authorization: Bearer <swh_inbound_secret>` header. `permission_callback` is `__return_true` (auth enforced inside the handler). | Parsed-email JSON; the handler reads `sender`/`from`, `subject`, `body-plain`/`text` and optional `attachments[]` of `{filename, content_type, content}` with base64 `content` (Postmark names when ours are absent; in `docs/openapi.yaml` since 4.3.0; see `contract-inbound-webhook.md`). Subject must contain `[TKT-XXXX]`. Sender email is compared to `_ticket_email` of the matched ticket via `hash_equals`. | `200` `{success:true, attachments_saved, attachments_refused}` on an accepted reply, `200` `{success:false, error}` on a parse or match failure; `401` / `503` on auth and configuration; `413` when the request is over `post_max_size`. |
| `POST` | `/wp-json/swh/v1/bulk-action` | `edit_posts` | `{ action, params, ticket_ids[], version_map{} }` | `{ succeeded[], conflicts: [{ id, version_now, error?, message? }] }`. Cap: 200 tickets. Introduced 4.0.0 #353. |
| `GET` | `/wp-json/swh/v1/palette/suggest` | `edit_posts` | — | `{ tickets: [{ id, title, status }] }`. Param `q` (string). Up to 8 results. Introduced 4.0.0 #351. |
| `GET` | `/wp-json/swh/v1/views` | `edit_posts` | — | `{ views: [{ id, name, scope, filters, sort, columns }] }`. Introduced 4.0.0 #352. |
| `POST` | `/wp-json/swh/v1/views` | `edit_posts` (personal) / `manage_options` (global) | `{ name, scope, filters, sort, columns }` | `{ view }` at 201. Introduced 4.0.0 #352. |
| `PATCH` | `/wp-json/swh/v1/views/{id}` | `edit_posts` (personal) / `manage_options` (global) | `{ scope, patch }` | `{ view }` at 200. Introduced 4.0.0 #352. |
| `DELETE` | `/wp-json/swh/v1/views/{id}` | `edit_posts` (personal) / `manage_options` (global) | — | `{ deleted: bool }`. Param: `scope`. Introduced 4.0.0 #352. |

Registered at `simple-wp-helpdesk/simple-wp-helpdesk.php:213`. Handler at `simple-wp-helpdesk/includes/class-email.php:222`.

**Idempotency:** the handler does not de-duplicate inbound messages; the upstream MTA / inbound-parse provider is responsible for at-most-once delivery. The handler is safe to call repeatedly — it will insert a reply comment each time.

**Authorization header note:** Apache running in front of PHP-FPM strips the `Authorization` header by default. Operators must configure `.htaccess` or vhost to pass it through, or use a server-internal call path. Test section 47 documents the bypass used in CI (calling `swh_handle_inbound_email()` directly via `wp eval`).

## AJAX endpoints

| Action | Auth | Purpose |
|---|---|---|
| `wp_ajax_nopriv_swh_submit_csat` (also `wp_ajax_swh_submit_csat`) | nonce | Records a 1–5 CSAT rating into `_ticket_csat` post meta. **Public surface.** | 
| `wp_ajax_swh_merge_ticket` | `manage_options` + nonce | Admin-only ticket merge. **Internal.** |
| `wp_ajax_swh_send_test_email` | `manage_options` + nonce `swh_test_email_nonce` (field `nonce`) | Admin-only test email sender. Optional `template` param (4.2.3): a slug from `swh_get_email_template_registry()` (16 templates), default `admin_new`; an unknown slug returns 400. Always sends to the current user's email, never to an address in the request. **Internal.** |
| `wp_ajax_swh_report_data` | `manage_options` + nonce | Reporting data fetch with transient caching. **Internal.** |
| `wp_ajax_swh_api_key_generate`, `_revoke`, `_delete` | `manage_options` + nonce `swh_api_keys` (field `_nonce`) | REST API key management. `_delete` (4.2.3) removes a key that is already revoked: an active or unknown id returns 400 `swh_apikey_delete_failed`; success is `{ deleted: true }`. Plaintext is returned only by `_generate`. See `contract-settings.md` → API Keys section. **Internal.** |
| `wp_ajax_swh_webhook_save`, `_delete`, `_regenerate`, `_ping`, `_threshold`, `_log`, `_redeliver` | `manage_options` + nonce `swh_webhooks` (field `_nonce`) | Outbound webhook management (4.2.0). The signing secret is returned only by create and regenerate. `_log` returns the newest 100 deliveries of one webhook with a fixed list of fields and no body; `_redeliver` queues a copy of one finished delivery, 10 per minute per admin (429 beyond that), and refuses pings, queued or sending deliveries and paused webhooks. See `contract-settings.md` → Outbound webhooks section. **Internal.** |

**Webhook AJAX codes and warnings (4.2.1, #586).** New error: `swh_webhook_log_failed` (500) from `_log` when the delivery log cannot be read: `{ code, message }` only, no rows and no file names, and the screen shows its error state, never the empty one. A success response may carry `warnings`, always the same shape: `data.warnings` is a list of `{ code, message[, field] }`, where `message` is translated plain text for the browser to show escaped (an empty list when there is nothing to say). `_save` already used it for `swh_webhook_url_dns_failure`. New codes: `log_not_cleared` (from `_delete`: the webhook is deleted, part of its delivery log could not be removed and stays until a factory reset) and `queue_cleanup_pending` (from `_save` when it pauses: the webhook is paused, a few queued deliveries are failed by the next cron run, within a minute). `_delete` now answers `{ id, warnings }`.

> **Reports v2 (#359):** `swh_report_data` action accepts optional params:
> - `range_start`, `range_end` (ISO `Y-m-d` dates) — constrain the reporting window.
> - `compare_to_prior` (`1`/`0`; default `1`) — compute prior-period data.
>
> Response shape extends with `range`, `prior`, and `prior_range` keys when range params are supplied.
> The `kpi` type's `data` and `prior` objects carry `csat_avg` (float, one decimal, `0.0` when none) and `csat_count` (int) from 4.2.3. This is an admin-ajax payload, not a `swh/v1` route, so there is no OpenAPI change.
> Existing callers that ignore those keys keep working. Transient cache is bypassed when a custom range is provided.

Registered:

- `class-ticket.php:391-392` — CSAT.
- `simple-wp-helpdesk.php:173` — merge.
- `admin/class-settings.php:1035` — test email.
- `admin/class-reporting.php:12` — report data.

## Shortcodes

Both shortcodes are dispatched by separate handlers — `[submit_ticket]` → `swh_ticket_frontend()` and `[helpdesk_portal]` → `swh_helpdesk_portal_shortcode()`, both in `frontend/class-shortcode.php`.

| Shortcode | Attribute | Default | Effect |
|---|---|---|---|
| `[submit_ticket]` | `show_priority` | `yes` | Show/hide the priority select field. |
| `[submit_ticket]` | `default_priority` | `Medium` (from `swh_default_priority`) | Pre-select a priority value. |
| `[submit_ticket]` | `default_status` | `Open` (from `swh_default_status`) | Pre-set the new ticket status on save. |
| `[submit_ticket]` | `show_lookup` | `yes` | Show/hide the "lost your link?" lookup form below the submit form. |
| `[helpdesk_portal]` | (same attributes) | | When the URL lacks a `token`, renders either the My Tickets dashboard (logged-in users) or the lookup form (guests). |

> **Portal v2 (#354):** Portal v2 moves reply/close/reopen from inline PHP POST handling (same page) to dedicated `admin-post.php` handlers registered as both `admin_post_nopriv_*` and `admin_post_*`: `swh_portal_reply`, `swh_portal_close`, `swh_portal_reopen`, `swh_portal_csat`. All require `ticket_id` + `token` (verified via `hash_equals`) and `swh_portal_reply_nonce` (verified via `wp_verify_nonce`). On success, each handler redirects to the portal URL, except that a reply sent with `Accept: application/json` returns JSON. A request that saves nothing gets an error status and never a redirect; see `contract-portal.md`. The reply form field is `reply_body`; the nonce field is `swh_portal_reply_nonce`. The v2 JS sends the reply via `fetch()` and adds it to the thread once the server confirms the save. Without JS the form is submitted as a full page.

## Constants

| Constant | Type | Source of truth |
|---|---|---|
| `SWH_VERSION` | string | `simple-wp-helpdesk/simple-wp-helpdesk.php:19` |
| `SWH_PLUGIN_DIR` | string | bootstrap |
| `SWH_PLUGIN_URL` | string | bootstrap |
| `SWH_PLUGIN_FILE` | string | bootstrap |
| `SWH_ICON_1X`, `SWH_ICON_2X`, `SWH_MENU_ICON` | string | bootstrap (icon URLs) |

These are guaranteed across releases. Renaming or removing any of them is MAJOR.

## Deprecation policy

When a public hook or function must be removed:

1. The new replacement ships first, in a MINOR release.
2. The old name continues to fire (or function) for at least one MAJOR cycle, implemented in `simple-wp-helpdesk/includes/deprecations.php`.
3. Each shim calls `_deprecated_hook()` or `_deprecated_function()` once per page load (WP's own throttle) so debug logs surface usage.
4. The shim is removed only in the MAJOR release **after** the introduction MAJOR.

See `docs/developer/deprecations.md` for the current shim list.

## Update protocol

Update this doc when:
- Any item in the "public surface" lists above is added, removed, renamed, or changes signature.
- A new filter hook is introduced — add a row to the filter table.
- The SemVer taxonomy is amended.
- A deprecation enters or leaves `includes/deprecations.php`.
