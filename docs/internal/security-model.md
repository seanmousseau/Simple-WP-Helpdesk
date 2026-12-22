# Security Model

**Audience:** plugin contributors and security reviewers.

## Trust boundaries

```text
                       ┌──────────────────────┐
  Anonymous internet ──┤ Submit form (POST)   │── nonce + antispam + rate limit ──> swh_pre_ticket_create
                       │ [submit_ticket]      │
                       └──────────────────────┘

                       ┌──────────────────────┐
  Anonymous + token ───┤ Portal (GET/POST)    │── token hash_equals + TTL + rate limit ──> reply/close/reopen
                       │ [helpdesk_portal]    │
                       └──────────────────────┘

                       ┌──────────────────────┐
  Anonymous internet ──┤ REST inbound-email   │── Authorization: Bearer + [TKT-XXXX] + sender hash_equals
                       │ POST /swh/v1/...     │
                       └──────────────────────┘

                       ┌──────────────────────┐
  WP user (any)     ───┤ CSAT AJAX (nopriv)   │── nonce + ticket_id match
                       │                      │
                       └──────────────────────┘

                       ┌──────────────────────┐
  WP user (logged in) ─┤ My Tickets dashboard │── user_email == _ticket_email
                       │                      │
                       └──────────────────────┘

                       ┌──────────────────────┐
  Technician           ┤ Admin ticket editor  │── edit_post + (optional) restrict-to-assigned (all staff surfaces)
                       │                      │
                       └──────────────────────┘

                       ┌──────────────────────┐
  Administrator        ┤ Settings + Tools     │── manage_options + nonce (two separate nonces)
                       │                      │
                       └──────────────────────┘
```

Everything to the left of the box is untrusted. The bullet to the right of the box is the mitigation that must hold or the boundary fails.

## Threats and mitigations

| Threat | Mitigation | Code location |
|---|---|---|
| Reply spam with a leaked ticket link | Accepted risk. The portal has no CAPTCHA, so someone who has the link can post replies on that ticket, at most one every 30 seconds per IP address. Token expiry ends access, and "Resend my ticket links" creates a new token. | `swh_check_antispam( false )` in `frontend/class-portal.php`. |
| Spam ticket submission | Honeypot field (`swh_website_url_hp`) zero-config + optional reCAPTCHA v2/Enterprise / Cloudflare Turnstile + per-IP rate limit. | `swh_check_antispam()` at `includes/helpers.php:375-458`; `swh_is_rate_limited()` at `helpers.php:777-794`. |
| Portal token replay | Constant-time compare with `hash_equals`; optional TTL via `swh_token_expiration_days` (default 90; 0 disables). Pre-v1.9.0 tickets grandfathered (no `_ticket_token_created` → never expired). | `swh_is_token_expired()` at `helpers.php:336-346`; portal handlers in `frontend/class-portal.php`. |
| Direct file URL access | `swh_serve_file()` proxy validates with `swh_file_is_inside()` that the resolved path is a file below the real `swh-helpdesk/` folder (the folder path plus a directory separator, so `swh-helpdesk-old/` is outside; a failed `realpath()` is refused). Every 200 sends `Cache-Control: no-store, private` and `X-Content-Type-Options: nosniff` (4.2.1, #599). Attached files are served only through this proxy. Since 4.2.0 a ticket link opens only files that ticket owns: its own list, a public reply's list, or a file moved by a merge (a grant tied to the moved reply's comment ID or to the ticket-level list, to the file's SHA-1, and to an intact merge chain). Staff with `edit_posts` open any file. Remaining cases: a file removed outside the plugin (for example by FTP) whose name is then reused for a new file, which a stale name in the ticket's own list would still match; and a byte-identical file re-uploaded under the same name to the target opens through the old link, which only shows that client content they already had. Since 4.2.2 new uploads are stored with a random 16-hex suffix (`swh_unique_upload_name()`), so a name that was deleted is never issued again and the reuse case cannot arise for them; only files uploaded before 4.2.2 keep the old exposure (#619). Since 4.2.3 several uploads folders are searched (a subsite never searches another site's folder, so a bare name cannot reach the main site's file) (`swh_file_search_dirs()`, `swh_locate_plugin_file()`): the access decision still runs first and only the location of an authorised name is looked up. The name must be a bare file name; the resolved path must be inside the real `swh-helpdesk/` of the folder it was found in (the same containment rule); a fallback folder is consulted only when the path does not exist in the earlier folders, and a link out of the tree is refused. A linked (symlinked) `swh-helpdesk` folder itself is followed for serving, and uninstall skips a linked folder instead of deleting through it. `.htaccess` + `index.php` are written under `wp-content/uploads/swh-helpdesk/` to block direct listing. | `includes/class-ticket.php:21` (action priority 1 on `init`); `swh_ensure_upload_protection()` called from `swh_activate()` at `class-installer.php:55`. |
| Inbound webhook spoofing | Three-factor: `Authorization: Bearer <swh_inbound_secret>` header; `[TKT-XXXX]` UID parsed from the subject; sender email compared to `_ticket_email` with `hash_equals`. All three must pass. The address is the one in the last `<…>` at the end of the value (or the bare value); since 4.3.0 it is refused if `sanitize_email()` would change it or what precedes it is not empty, one quoted string, or a phrase without `"()<>,;:@\` (one mailbox only), the value is over 1,000 bytes or the pattern fails (fail closed) (`swh_inbound_parse_sender()`), and the reference adapter sends only the single parsed `From` address, refusing groups and encoded words in the address. They do not authenticate the mail sender: DKIM, SPF and DMARC are checked upstream or not at all. | `swh_handle_inbound_email()` at `includes/class-email.php:222-`. |
| Files sent by email (4.3.0) | Decoded (strict base64) only after the secret, ticket and sender checks. Count and size limits apply before decoding. Temp files come from `wp_tempnam()` with no name argument, so a sent name cannot shape a path, and are deleted on every path. Storage is `swh_store_files()` in `sideload` mode: same type list, random stored name and protected folder as portal uploads. Control characters are removed from names. Request size is capped by `post_max_size` (`413`, checked after the secret). No malware scan. | `swh_inbound_parse_attachments()`, `swh_inbound_store_attachments()` in `includes/class-email.php` |
| CSRF on form submission | `wp_verify_nonce()` on every POST handler. `check_ajax_referer()` on AJAX. REST endpoints either rely on cookie+nonce (capability callback) or the Bearer secret. | Throughout. Canonical: AJAX merge at `simple-wp-helpdesk.php:184`. |
| Privilege escalation via ticket comments | Reply comments are typed `helpdesk_reply` so they never leak into the site's default comment templates. Internal notes (`_is_internal_note=1`) are filtered out of frontend renderers in `frontend/class-portal.php`. | Comment-type migration at `class-installer.php:92-105`. |
| XSS on rendered ticket content | `esc_html()` for text, `esc_attr()` for attributes, `wp_kses_post()` for admin-edited HTML fields. Translations with HTML use `wp_kses()` with an explicit allowlist (e.g. `<code>` only) — see `simple-wp-helpdesk.php:136`. | Throughout. |
| Mass-assignment on ticket save | `swh_save_ticket_data()` in `admin/class-ticket-editor.php` reads only the documented input fields by name; no `$_POST` loop. | `admin/class-ticket-editor.php`. |
| File upload abuse | Extension allowlist via `swh_allowed_file_types` filter (`jpg, jpeg, jpe, png, gif, pdf, doc, docx, txt` by default — `class-shortcode.php:57, 517`). Size/count limits (`swh_max_upload_size`, `swh_max_upload_count`). Uploads confined to `wp-content/uploads/swh-helpdesk/`. Retention cron prunes orphans. | `frontend/class-shortcode.php` upload handlers; retention cron at `includes/class-cron.php`. |
| Reply or mail flooding through failed portal saves | The rate-limit lock is held while a request is processed and released only when nothing was saved, so each client IP has at most one attempt per ticket and action in progress. Email to staff about unsaved messages has its own 30-second lock. | `swh_release_rate_limit()` in `includes/helpers.php`; `swh_portal_may_email_unsaved()` in `frontend/class-portal.php`. |
| Personal data left after deletion | Every delete tool finds tickets in all post statuses, Trash and auto-drafts included. The query is fixed to the `helpdesk_ticket` post type, and a per-email delete compares the address again in PHP, because database collations can treat `é` and `e` as equal. Factory reset and uninstall delete every `swh_settings_*` group, which hold API key hashes and the inbound secret. On a database error every tool stops and reports it, and factory reset and uninstall then keep the settings. | `swh_deletion_query()`, `swh_find_ticket_ids_in_any_status()` and `swh_find_client_ticket_ids()` in `includes/class-ticket.php`; `swh_delete_all_settings()` in `includes/class-installer.php`. |
| Deleting data that is still needed | A file is deleted only when no other ticket or reply lists it, and never when it belongs to the Media Library. One exception: a pre-1.0 ticket's `_ticket_attachment_id` item is deleted unless it is attached to another post or another ticket or reply links to its file (`swh_delete_legacy_attachment()`); see `contract-file-uploads.md`. Retention counts in UTC, keeps tickets with a recent reply, and never changes reply text. Since 4.2.3 deleting a ticket for good through core (Delete permanently, Empty trash, `wp post delete --force`) runs the same plan first (`swh_delete_files_before_ticket_delete()` on `before_delete_post`), so no file is left behind with no ticket to find it; trashing keeps the files. If the check fails with a database error, the ticket ID is logged and the delete goes on, so the files remain until someone removes them. | `swh_delete_ticket_file()` and `swh_older_than_sql()` in `includes/class-ticket.php`; `includes/class-cron.php`. |
| SQL injection | All raw SQL is parameterised through `$wpdb->prepare()`. The plugin runs no string-concatenated queries; direct queries (e.g. the comment-type migration at `class-installer.php:94-103` and the uninstall sweeps at `class-installer.php:228-229`) use `prepare()` or static string literals with no user input. | `class-installer.php:94-103, 228-229, 119`. |
| Misconfigured anti-spam | Fails **closed**. Missing reCAPTCHA Enterprise credentials, invalid JSON response, or missing success flag all return `true` (i.e. "block submission"). | `helpers.php:392-393, 404, 421-422, 435-437, 453-455`. |
| SSRF through an outbound webhook URL | HTTPS only, every resolved address must be public, the connection is pinned to a checked address, redirects are never followed. See [Outbound webhook requests](#outbound-webhook-requests-v420-374). | `src/Webhooks/UrlGuard.php`, `src/Webhooks/Transport.php`. |
| Script changed on someone else's server | Scripts and styles ship with the plugin. Only the CAPTCHA widgets load from their provider. | `ScriptOriginInvariantTest` |
| Side-channel timing on token compare | `hash_equals()` is used everywhere portal tokens are compared. | Portal handlers. |

## Capability matrix

| Action | Required capability | Additional gate |
|---|---|---|
| Submit a ticket | none (anonymous) | nonce + antispam + rate limit |
| View own ticket via portal | none (token-authenticated) | `hash_equals` on token + TTL |
| Reply via portal | none (token-authenticated) | `hash_equals` + honeypot check (no CAPTCHA) + rate limit (per-action key) |
| Close own ticket via portal | none (token-authenticated) | `hash_equals` + link expiry + rate limit (`portal_close_*`) + `swh_check_antispam( false )` (v2) + status guard (403 if already closed) |
| Reopen own ticket via portal | none (token-authenticated) | `hash_equals` + link expiry + rate limit (`portal_reopen_*` — distinct from close so immediate reopen is not blocked) + `swh_check_antispam( false )` (v2) + status guard (403 if not Closed) |
| Submit CSAT rating | none (nopriv AJAX) | nonce + ticket_id match |
| View "My Tickets" dashboard | logged-in user | `wp_get_current_user()->user_email` equals `_ticket_email` of each shown ticket |
| Edit a ticket (admin) | `edit_post` on the ticket | (optional) `routing/restrict_to_assigned = yes` (4.2.0+): a `technician` who is not an `administrator` gets `do_not_allow` for `read_post`, `edit_post` and `delete_post` on a ticket not assigned to them (`map_meta_cap`), and every staff ticket query is narrowed by `pre_get_posts` (see `includes/ticket-access.php`). Covers the classic list and edit screen, the inbox, palette, drawer, bulk actions and REST. Client portal queries (`swh_portal_query`) are exempt. |
| Read or change a ticket (REST `swh/v1`) | logged-in `edit_posts`, or API key | A restricted technician gets 404 `swh_rest_not_found` for a ticket not assigned to them, the same answer as a missing ticket. The `swh-admin/v1` routes answer 403 through the `edit_post` check. API keys and other callers with no technician as current user are not narrowed. |
| Bulk status change | `edit_post` on each ticket | nonce |
| Inbound email webhook | none (Bearer-authenticated) | `Authorization: Bearer` + subject `[TKT-XXXX]` + sender `hash_equals` |
| Merge tickets | `manage_options` | nonce |
| Send test email | `manage_options` | nonce |
| Save settings (main form) | `manage_options` | nonce (main) |
| Save Tools / destructive options | `manage_options` | nonce (Tools — distinct from main) |
| Read reporting | `manage_options` | nonce on AJAX |

## REST authentication

**Per-request permission cache (4.2.0).** `Auth::check_request()` caches its answer per request and scope (WP calls `permission_callback` again to build the `Allow:` header). The cache is a private static `WeakMap` keyed by the request object. It must never live in request parameters: `get_param()` also reads the client's JSON body, query string and form body, so a parameter-based cache could be forged (`{"_swh_auth_result_write": true}` passed the check in 4.1.0 and 4.1.1). **Rule: no server state in request parameters.** The auth result, the rate-limit state, the API-key entry and the `settings/public` result live in `SWH\Rest\RequestState` (a `WeakMap` keyed by the request). Never `set_param()` a value the server decided, and never `get_param()` a name the server writes. Forged `_swh_rate_limit_state`, `_swh_api_key` and `_swh_settings_public_auth_result` values are covered by unit tests. Staff file serving: a technician restricted to assigned tickets opens a file only if it belongs to the ticket in the link (internal-note files included) and the ticket is theirs.

All `swh/v1` endpoints authenticate via standard WP REST `permission_callback` (except `inbound-email`, which uses a `Bearer` token in the header — see #441 / #442 callouts in `api-contract.md`). This means:

- **Cookie auth** — works for browser-based requests (admin UI calls).
- **Application passwords** — work for programmatic / integration access. Operators create one at *Users → Profile → Application Passwords* and pass it as the Basic Auth password.
- **Raw HTTP Basic Auth with a regular WP password** — does **not** work. The `wp_authenticate()` flow only accepts the user password for the login form, not for REST. A curl invocation using a regular admin password returns `401 rest_forbidden` even when the user has full admin capabilities.

Operators integrating with the REST API (Zapier, Make, custom scripts) MUST use application passwords. The `testing/extended/` runbook scripts use WP-CLI over SSH for this reason — they skip the REST surface entirely to avoid the Basic Auth confusion. (#442)

### API key authentication (v4.1.0+)

The v4.1.0 REST surface introduces operator-issued API keys as a second-class auth mechanism alongside WP Application Passwords. Application Passwords remain the preferred path for users who have WP accounts; API keys exist for integrations that should not impersonate a real WP user (CI bots, dashboards, third-party connectors).

**Bearer-token verification idiom.** Mirrors the inbound-email webhook precedent (`includes/class-email.php`): the client presents the plaintext key in the `Authorization: Bearer <plaintext>` header; the plugin extracts the first 12 chars as a prefix, narrows candidate entries with `hash_equals()` on the stored prefix (invariant #3), and then runs `password_verify()` against the stored bcrypt hash. All comparisons are constant-time.

**Storage.** Keys live inside the `swh_settings_integrations` option bag under the `api_keys` sub-key. `SWH\Rest\ApiKeys` (at `simple-wp-helpdesk/src/Rest/ApiKeys.php`) is the only writer — operators do not edit the list via the freeform settings save handler. Each entry stores a bcrypt hash (cost 12), a 12-char prefix, a scope (`read` or `write`), the issuing WP user id, timestamps, an optional per-key rate-limit override, and a `revoked_at` field. See `data-dictionary.md` for the exact shape.

**Plaintext lifetime.** The full plaintext (`swhk_<base62 32-char>`) is returned exactly once from `ApiKeys::generate()` and is **never** persisted, logged, or echoed elsewhere. The prefix is the only key-derived value safe to display in the operator UI after generation — it identifies the key without enabling its use.

**Scopes.** Two scopes are defined: `read` and `write`. `write` implies `read`. Phase 2's permission helper rejects scope mismatches with `swh_rest_scope_insufficient` (HTTP 403). There is intentionally no "client" or "owner" scope — see plan §14 / open question #6.

**Revocation.** `ApiKeys::revoke( $id )` is permanent — `revoked_at` is set and never cleared. `find_by_plaintext()` returns `null` for revoked entries so the request fails closed at `permission_callback`. There is no unrevoke path. **Deletion (4.2.3).** `ApiKeys::delete( $id )` removes only an entry whose `revoked_at` is set; it returns false for an active or unknown id, so a forged request cannot delete a live key. The `swh_api_key_delete` handler runs the same `assert_request()` as the other key endpoints (nonce `swh_api_keys`, then `manage_options`) before it reads the id, and never returns or logs a hash. The access log stores a key's id and label as plain values, so deleting a key does not break log rows.

**Write-rate-limiting.** `ApiKeys::touch_last_used()` is internally rate-limited to once per 5 minutes per key via a `swh_apikey_touch_<id>` transient guard, preventing write amplification when a single key drives high-RPS traffic.

**Allowlist contract for `GET /settings/public`.** The Phase 5 settings allowlist excludes the entire `api_keys` sub-key. Bcrypt hashes never appear on any unauthenticated surface. Operators or auditors verifying this should grep `PublicSettingsAllowlist` for wildcards — there are none over the integrations bag.

#### Permission helper logic (v4.1.0 Phase 2)

`SWH\Rest\Auth::check_request()` is the single check every `swh/v1` route runs via `swh_rest_require( $scope )`. Controllers MUST NOT call `current_user_can()` inline — the helper is the only seam. Logic order:

1. **Logged-in WP user with `edit_posts`** → success (cookie auth or Application Password).
2. **Logged-in WP user without `edit_posts`** → `swh_rest_capability_required` (403). Does NOT fall through to the API key path — a session that already authenticated as a low-cap user cannot smuggle a higher-cap bearer token to elevate.
3. **No / malformed `Authorization` header** → `swh_rest_auth_required` (401).
4. **Bearer token that does not start with `swhk_`** → `swh_rest_auth_invalid` (401). The prefix is public — a wrong prefix is a malformed token, not a credential leak.
5. **Bearer token that does not resolve to an active entry** → `swh_rest_auth_invalid` (401). Revoked keys collapse into this code path because `ApiKeys::find_by_plaintext()` returns `null` for them.
6. **Scope mismatch** (`read` key on a `write` route) → `swh_rest_scope_insufficient` (403). `write` keys satisfy both `read` and `write` routes.
7. On success: `ApiKeys::touch_last_used()` runs (write-rate-limited inside ApiKeys), the full key entry is stored in `RequestState` (never in a request parameter) for Phase 9 audit-log attribution, and the helper returns `true`.

The helper never logs the bearer token. The plaintext exists only in the in-memory request scope.

#### Reply attachment download (v4.2.1, #583)

`GET /swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index}` is as strict as reading the reply. Checks, in order, each answering the same `404` without a name or path: the caller passed `swh_rest_require( 'read' )`; the ticket exists and `swh_user_can_access_ticket()` allows it (restricted technicians); the reply is a `helpdesk_reply` on this ticket and approved or pending (not Trash or spam); an internal note needs `write` scope, read from `RequestState`, never from request parameters; the `index`th stored URL resolves with `swh_resolve_upload_url()` to a file whose real path is inside `swh-helpdesk/` (a Media Library file is never served here). The response is `Content-Disposition: attachment`, `no-store, private`, `nosniff`. Each download is written to the API access log as a `read`.

#### Parked retention rows (v4.2.1, #613)

A ticket or reply that attachment retention parked (`_swh_retention_retry_after`) is not trusted on the client token path (`swh_ticket_has_file()`, including merged-grant lookups). Its stored list may still name a deleted file when rewriting the list failed, and uploads in `swh-helpdesk/` share one folder, so a later upload on another ticket can take the freed name. Failing closed means the old token gets `404` instead of that file. Staff and the restricted-technician check pass `$include_internal = true` and are unchanged.

#### Per-route capability matrix (v4.1.0)

The matrix below is **documented here** and **enforced per-route** by each phase's controller via `swh_rest_require( 'read' | 'write' )`.

| Route group | Logged-in user | API key scope |
|---|---|---|
| `GET /tickets*`, `GET /replies*` | `edit_posts` | `read` |
| `POST /tickets`, `PATCH /tickets/*`, `POST /replies` | `edit_posts` | `write` |
| `GET /replies/{reply_id}/attachments/{index}` | `edit_posts` | `read`; an internal note's file needs `write` |
| `GET /users/technicians`, `GET /categories` | `edit_posts` | `read` |
| `GET /settings/public` | **public** (no auth) | n/a |
| `GET /openapi.json` | **public** | n/a (Phase 8) |

### REST rate limiting (v4.1.0 Phase 7, #367)

Enforced by `SWH\Rest\RateLimiter` (`simple-wp-helpdesk/src/Rest/RateLimiter.php`). Two buckets, both fixed 60-second rolling windows:

- **Per-API-key bucket** — key `swh_rl_api_<key_id>`. Default budget **60 req/min**, overridable per-key via `Settings → Integrations → API Keys` (1–10000). Triggered from `Auth::check_request()` after the scope check.
- **Per-IP bucket** — key `swh_rl_ip_<hash>` where `hash = hash_hmac('sha256', $ip, wp_salt('nonce'))`. Budget **20 req/min**, not operator-configurable. Triggered from `Bootstrap::settings_public_permission()` — wraps the public `settings/public` route only.

**Why hash the IP?** Two reasons:

1. **Privacy / log hygiene.** Transient keys land in `wp_options` (or the persistent object cache). Without hashing, any operator with DB read access could enumerate every visitor IP that hit the public route in the last 60 seconds. Hashing the IP with `wp_salt('nonce')` produces a value that's deterministic *within a site* (same IP always hashes to the same bucket) but not reversible from the bucket key alone.
2. **Bucket-key forgery resistance.** A pre-image attacker who learned a victim IP could not, even with DB access, write a transient row that would block-or-allow that IP without also knowing the site's nonce salt.

The salt source is locked to `wp_salt('nonce')` because (a) it is already required to be set on a production WP site and (b) rotating it (operator-initiated) cleanly invalidates all open rate-limit windows — useful when responding to a DDoS attempt.

**Headers.** Every response — success or 429 — carries `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset`. The 429 response additionally carries `Retry-After: <seconds-to-window-end>`. Integrators rely on these to back off; the 429 path emits them via `Bootstrap::attach_rate_limit_headers()` (rest_post_dispatch filter), success path via `SWH\Rest\V1\ResponseDecorator::with_rate_limit_headers()`.

**What is NOT rate-limited.** Logged-in WP-user requests (the WP Application Password path) are NOT subject to the per-API-key bucket — they are already gated by core WP capability checks and core's own login throttling. Rate limiting in v4.1.0 targets the two anonymous attack surfaces: stolen API keys and unauthenticated public requests.

**Per-request idempotency.** WP REST's `rest_send_allow_header()` (wp-includes/rest-api.php:866-898) re-invokes a route's `permission_callback` once per registered handler on the matched route to build the response `Allow:` header. There is no filter to opt out — it is part of WP's REST contract. Without protection, `RateLimiter::check()` (which always increments on call) would fire 2-3× per HTTP request, halving the effective rate limit. Both `Auth::check_request()` and `Bootstrap::settings_public_permission()` therefore cache their computed result (true or WP_Error) in `SWH\Rest\RequestState`, a `WeakMap` keyed by the request object, and short-circuit at the top (4.2.0; the result is per scope for Auth, because handlers on the same route may require different scopes). Before 4.2.0 the result was cached with `WP_REST_Request::set_param()` (`_swh_auth_result_<scope>`, `_swh_settings_public_auth_result`), which a client could forge; see the per-request permission cache above. `RateLimiter::check()` itself remains "always increments"; the dedupe lives in the callers.

**Anti-patterns explicitly forbidden:**

- Raw IPs in transient keys (privacy).
- Sharing a bucket key across read and write paths of the same API key — the limit is on total requests, not per-action.
- Suppressing `X-RateLimit-*` headers on the 429 path — integrators need them to back off cleanly.

## Public settings allowlist

`GET /swh/v1/settings/public` (v4.1.0 Phase 5, #364) is the **only** publicly readable endpoint in the v4.1.0 REST surface. Every key in its response goes through a **hard, explicit allowlist** defined in `simple-wp-helpdesk/src/Rest/V1/PublicSettingsAllowlist.php`. This subsection captures the rules; the file is the source of truth.

### Why an allowlist (not a denylist)

A denylist defaults *open* — every new setting added in some future release would be publicly readable unless someone remembered to add it to the denylist. The plugin already stores webhook secrets, API keys, SMTP credentials, and email template bodies in the same options bag as harmless labels; a single forgotten denylist entry leaks the secret to the internet.

The allowlist defaults *closed*: settings are private unless someone makes a deliberate decision to expose them. New settings can never accidentally leak.

### Locked allowlist keys (v4.1.0)

| Response key | Source option(s) | Shape |
|---|---|---|
| `priority_labels` | `swh_ticket_priorities` | `string[]` (CSV → trimmed array) |
| `status_labels` | `swh_ticket_statuses` | `string[]` |
| `sla_thresholds` | `swh_sla_warn_hours`, `swh_sla_breach_hours` | `{ low:int\|null, medium:int\|null, high:int\|null, urgent:int\|null }` (hours) |
| `features` | `swh_csat_enabled`, `swh_ticket_page_id`, `swh_max_upload_count` | `{ csat:bool, portal:bool, attachments:bool }` |

The `features` sub-shape is **booleans only** — never the underlying values. `portal` is `true` iff a portal page is configured; the page ID is not exposed. `attachments` is `true` iff uploads are allowed; the size/count caps are not exposed.

### Adding a key — review burden

Adding a key to the allowlist is a deliberate decision. The PR that adds one MUST:

1. Edit `PublicSettingsAllowlist::map()` and add a reader method that returns ONLY the public-safe shape (never the raw option value).
2. Update this subsection — add a row to the locked-keys table above.
3. Extend the `LOCKED_KEYS` constant in `tests/Unit/Rest/V1/PublicSettingsAllowlistTest.php`. The drift-detector test `test_allowlist_only_contains_locked_keys()` fails immediately if step 3 is skipped, forcing reviewers to notice the security review burden.
4. In the PR description, justify why the option's value can never carry secrets — and propose a future-proofing test if the value could in principle become secret-bearing (e.g. an admin-customisable label that some operator might use as a free-text field).

### Known-secret exclusion (negative test)

The drift-detector suite also asserts that **none** of the following option keys can be in the allowlist:

- `swh_inbound_secret` / `inbound_webhook_secret` — bearer token for the inbound email webhook.
- `api_keys` — v4.1.0 API key entries (Phase 6 surface).
- `swh_webhook_subscriptions` — v4.2.0 outbound webhook subscriptions; every entry holds a signing secret. The per-subscription `swh_webhook_state_{id}` and `swh_webhook_slow_{id}` options and `swh_webhook_pause_threshold` are never read by the public endpoint either; `test_webhook_options_are_not_in_public_settings` fails if a webhook option is read or its content appears in the response.
- `smtp_password`, `smtp_user`, `smtp_host` — third-party SMTP-plugin patterns.
- `swh_recaptcha_secret_key`, `swh_recaptcha_api_key`, `swh_turnstile_secret_key` — anti-spam provider secrets.
- `swh_em_user_new_body`, `swh_em_admin_new_body`, etc. — operator-authored email template bodies, which may contain internal phrasing, signed URLs, or workflow details.

If a future PR adds any of these to the allowlist, `test_known_secrets_are_not_in_allowlist` fails in CI.

### No-wildcard guarantee (static check)

`test_no_wildcard_or_prefix_match` reads the `PublicSettingsAllowlist` source file and asserts it contains **none** of: `preg_match`, `preg_match_all`, `fnmatch`, `str_starts_with`, `str_ends_with`, `wp_load_alloptions`, or a `foreach` over `$wpdb`. The allowlist must remain an explicit array of named keys. Anyone trying to introduce "expose all `swh_settings_general` keys" fails CI.

### Outbound webhook secrets (v4.2.0, #371)

Each subscription has a signing secret, `swhs_` plus 40 letters and digits, drawn with `random_int()` (IDs use `random_bytes()`). It is stored recoverably in `swh_webhook_subscriptions`, because signing needs it. This matches the inbound secret and differs from API keys, which store only a hash.

- **Shown once.** `Subscriptions::create()` and `regenerate_secret()` return it; nothing else does. `find()` and `all()` include it for server-side code, and `Subscriptions::redact()` strips it before anything is serialised to a REST response.
- **Never logged.** Exception messages are short codes (`invalid_label`, `invalid_url`, `invalid_events`, `invalid_secret`); none contains a secret or a ticket's content.
- **Regenerating** replaces the secret immediately, including for queued retries: the sender reads the URL and secret from the database again for every attempt, and signs at that moment.
- **Delivery results cannot undo it.** `record_success()` and `record_failure()` write only the state option. An auto-pause is a flag in the state, not a rewrite of the subscription, so a delivery that runs for minutes cannot restore a secret the admin has since regenerated. These two methods read past WordPress's per-process options cache, and the admin writers read fresh just before writing. A small window remains between a check and a write; the worst outcome is one stray state update, not an overwrite of settings.
- **Internal notes are never sent.** `Payload::ticket_data()` throws for a reply whose `_is_internal_note` meta is anything other than empty or zero, so an unexpected value fails closed.
- **URL checks are not here.** `Subscriptions` checks only that a URL is well formed http or https. The caller must run the network check before saving, and the sender checks again before every attempt.
- **Cleanup.** Uninstall and the factory reset both call `Subscriptions::purge_all()`, which deletes the subscriptions, every state option and slow mark found by prefix (including orphans) and the threshold.
- **Failed saves.** When `update_option()` returns false, the option is read back, because false means either a failed write or an unchanged value. A save that did not store is reported as a failure (`create()` throws `save_failed`, `update()` and `delete()` return false, `regenerate_secret()` returns `''`), so the caller never shows a secret that is not in use.

- **Management screen (#371 UI).** The five `swh_webhook_*` AJAX actions need nonce `swh_webhooks` and `manage_options`, and have no `nopriv` variant. Only the create and regenerate responses carry a secret; every other response and the localized page data go through `redact()`, and the page never renders one. `UrlGuard::check()` runs before every create and every update that sends a URL; a rejected address is a field error, and no message contains the URL. The URL is read as typed (a text sanitiser would drop percent-encoded characters) and validated by `UrlGuard`. The script shows labels and URLs with `textContent`.

### Related privacy lever

`GET /swh/v1/users/technicians` (also v4.1.0 Phase 5) is gated by `read` scope but the email field can be a privacy concern for some operators. The `swh_hide_staff_email` filter, when it returns `true`, OMITS the `email` key from every object in the response. Default is `false` (email exposed to authenticated `read`-scope callers).

### Stored webhook deliveries (v4.2.0, #373)

A delivery holds the ticket's data: subject, requester name and email, and the reply text.

- **No access from outside the plugin.** The post type has no screen, REST route, search result or export. Its capabilities belong to no role, so generic post tools and XML-RPC refuse it, also for administrators.
- **Internal notes are checked last.** `Events` reads the note flag at the end of the request, when comment meta is final, and `Payload::ticket_data()` checks again. WordPress returns an empty value for a meta read that failed, which looks like a public reply. `Payload::is_internal()` therefore also asks the database directly, and a reply whose flag cannot be read is not sent.
- **Removed with the ticket.** `Events` deletes a ticket's deliveries on `before_delete_post` and again on `deleted_post`, to catch one that another request stored in between. Moving a ticket to the Trash does not fire the deletion hooks, so its deliveries and bodies stay until the ticket is deleted permanently. This covers permanent deletion from the admin, the retention job, the per-email purge and a rolled-back REST create.
- **A deleted ticket's deliveries are never sent.** If the delete at ticket deletion failed, the sender checks the ticket before it claims a delivery and deletes the delivery instead of sending it. A ticket that cannot be read leaves the delivery queued. A failed delete is logged by ticket ID only.
- **Logs stay empty of data.** A failure to store or send logs only the event name and the exception class.
- **Delete Client Data matches the requester.** A client address that appears only in the CC list of another ticket is not found.
- **No WordPress privacy tools.** The plugin registers no personal data exporter or eraser, for tickets or deliveries. Use **Delete Client Data** on the Tools tab; it deletes the deliveries of the tickets it deletes.
- **How long a body stays.** A delivery's body is kept for as long as the delivery exists. A delivery that is waiting is never trimmed. Once finished (delivered or failed) it is one of the newest 100 finished deliveries of its webhook; each new one pushes the oldest out and deletes it. It is also deleted with its ticket, with its webhook, by the factory reset, and by uninstalling with **Delete all Plugin Data when uninstalled**. A webhook that rarely fires keeps old bodies for a long time. The body has the requester's name and email and the text of replies. A receiver stores its own copy, which this plugin cannot delete.
- **The receiver guide** is [docs/developer/webhooks.md](../developer/webhooks.md). It tells receivers to check the signature on the raw body, to limit replays to five minutes and to drop repeated delivery IDs.

## Outbound webhook requests (v4.2.0, #374)

An administrator chooses the webhook URL and the server sends the request, so the URL is treated as untrusted. `UrlGuard` decides whether a URL may be contacted. `Transport` sends the request. Both run on every attempt, not only when the URL is saved.

### URL and address rules

| Rule | Rejected with |
|---|---|
| Printable ASCII only. No spaces, backslashes, fragments, credentials or percent-encoded hosts. Internationalised names must be in `xn--` form. | `invalid_url` |
| HTTPS only. | `https_required` |
| A host whose last label is a number must be a plain dotted IPv4 address. `2130706433`, `0x7f.1`, `0177.0.0.1` and `127.1` are refused. | `blocked_address` |
| Every A and AAAA address must be public. One blocked or unreadable address rejects the URL. | `blocked_address` |
| The host must resolve. | `dns_failure` |

Blocked IPv4 ranges: `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10`, `127.0.0.0/8`, `169.254.0.0/16`, `172.16.0.0/12`, `192.0.0.0/24`, `192.0.2.0/24`, `192.168.0.0/16`, `198.18.0.0/15`, `198.51.100.0/24`, `203.0.113.0/24`, `224.0.0.0/4`, `240.0.0.0/4`.

IPv6 works the other way round: only `2000::/3` is allowed, minus `2001::/32`, `2001:db8::/32` and `2002::/16`. This also blocks loopback, link-local, unique-local, multicast, NAT64 and IPv4-mapped addresses.

There are two exemptions:

- `localhost` and `127.0.0.1` while `WP_DEBUG` is true. They may use HTTP, but must still resolve to loopback.
- Hosts returned by the `swh_webhook_allowed_hosts` filter (exact match). It is empty by default and has no setting, so an administrator account alone cannot use it.

Do not use `swh_ip_in_list()` on its own as a block list. It returns `false` for input it cannot compare, which lets the address through. `UrlGuard` validates the address first and compares each IP family only with its own ranges.

### Request rules

- **Pinning.** `CURLOPT_RESOLVE` ties the connection to the first checked IPv4 address, or the first IPv6 address if there is none. A name that resolves differently a moment later (DNS rebinding) has no effect. The URL that is sent is rebuilt from the host and port that were checked.
- **No pin, no request.** This also holds for sites with a WordPress HTTP proxy. The result is `failed` with `pin_unavailable` when cURL or its SSL support is missing, when WordPress has switched to another transport, or when cURL refuses the option. Pinning a name to an IPv6 address needs libcurl 7.57 or newer.
- **Environment proxies are ignored.** cURL reads `https_proxy` and similar variables by itself. `Transport` turns that off because a proxy does its own DNS lookup.
- **Fixed limits.** No redirects, 10-second timeout, TLS verification on. They are applied again after other `http_request_args` and `https_ssl_verify` filters. A custom certificate bundle is kept.
- **cURL options are put back.** Another plugin's `http_api_curl` hook may already have changed the handle. `Transport` runs last and resets the options that decide where the connection goes (URL, port, `CONNECT_TO`, Unix socket, proxies, redirects) and whether TLS is checked. Other options are left as they are.
- **The response body is dropped as it arrives.** Only the status code is used. Requests decompresses any body it keeps, with no size limit, so a reply of about 2 KB could otherwise exhaust PHP's memory. For the same reason cURL's own decompression is off. The transfer stops when the response headers pass 256 KB.
- **Only its own request.** A random fragment on the URL marks the request. The receiver never sees it, and filters cannot remove it. The hooks ignore every URL without the mark, and a `finally` block removes them.
- **No Referer.** WordPress before 6.2 would send the webhook URL, which may hold a secret, as the `Referer` header. `Transport` removes it.
- **No secrets in results.** Error values are short codes. They never contain the URL or a raw error message.

### Known limitations

- **HTTP proxy.** When `WP_PROXY_HOST` and `WP_PROXY_PORT` apply to the URL, the proxy does the DNS lookup and the pin has no effect. The address check still runs, but a name that changes between the check and the proxy's lookup can reach whatever the proxy can reach. Sites that use a proxy should block private addresses on the proxy itself.
- **The site's own public address** is allowed. A service that listens there and trusts the server's IP can be reached.
- **Other code on the site is trusted.** A plugin that sends the request itself from `pre_http_request`, adds its own hook after ours, or sets a cURL option that is not listed above, is outside this boundary.
- **DNS lookups** use PHP's resolver and are not covered by the 10-second limit.

### Ticket write transactions (v4.2.3)

No change in trust. `TicketTransaction::run()` only changes when a ticket edit becomes visible: the version claim and the field writes commit together, and a failed write rolls both back. It adds no input, no route and no capability. A failure is logged by ticket ID only. The engine probe reads `information_schema.TABLES` for the site's own four tables. One residual remains: if `$wpdb` reconnects silently in the middle of a run, the server has already rolled the transaction back, and later writes autocommit outside it. Core reconnects silently only after error 2006; a 2013 keeps its errno and the `query` filter catches it. The verify read before `COMMIT` catches the 2006 case, because the claimed row no longer holds the new version, and the save fails with no commit. A write that autocommitted before that read stays stored. Sub-case: after the silent rollback a rival can claim the same version and leave `expected + 1`, so the verify passes and both saves report success.

## No third-party runtime fetches

The plugin's own assets request nothing from another host. The API reference page uses the vendored Redoc bundle with its Redocly logo replaced by an inline `data:` image (`bin/patch-redoc.sh`) and system font stacks, so no CDN, Google Font or logo request leaves the browser. `ApiReferencePageTest` checks the bundle; e2e section 82 records every request the page makes. WordPress core's own admin-bar avatar (Gravatar) is outside the plugin.

## Explicit non-threats

The plugin does **not** defend against:

- **End-user impersonation via a shared inbox account.** If two clients use the same email address they will see each other's tickets through the lookup form. Email ownership is the site operator's concern.
- **WP admin compromise.** A user with `manage_options` can already do everything destructive the plugin offers (delete tickets, drop options, run uninstall). Site-level hardening is out of scope.
- **DDoS at network layer.** Rate limiting is per-IP at application layer for spam mitigation; CDN/edge filtering is the operator's responsibility.
- **Side-channel timing of `hash_equals` itself.** Assumed sufficient.
- **Mailbox spoofing where SPF / DKIM / DMARC are not enforced upstream of the inbound webhook.** The webhook compares the parsed sender to `_ticket_email`. If the inbound mail pipeline accepts spoofed `From:` headers, the webhook will accept the spoof. Operators must enforce SPF/DKIM/DMARC at their MTA. Since 4.3.0 a spoofed email can also add files. Verifying DKIM in the plugin is not planned: it never sees the original message.

## Security audit history

No formal external audit. Continuous SAST coverage via:

- Semgrep MCP server (developer-side, before commit).
- `.github/workflows/semgrep.yml` on every PR.
- PHPCS WordPress.Security rules.
- PHPStan level 9.

Findings are addressed in the PR that introduces or surfaces them.

## Reporting vulnerabilities

See `SECURITY.md` at the repository root.

## Update protocol

Update this doc when:
- A new untrusted input surface is added (new public REST/AJAX endpoint, new shortcode handler, new file upload path).
- An auth/authz flow changes (new capability check, new token type, new bypass path closed).
- A mitigation is added, removed, or substantively changed.
- A new explicit non-threat is recognised and documented.
- A security audit (internal or external) produces findings worth recording.
