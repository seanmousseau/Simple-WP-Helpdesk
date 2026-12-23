# Design Document

**Audience:** plugin contributors, AI coding agents.

## Architecture overview

Simple WP Helpdesk is a WordPress plugin that delivers a complete ticketing/helpdesk system **without introducing any custom database tables**. All persistent state is stored in WordPress core primitives:

- **Tickets** are posts of the custom post type `helpdesk_ticket` (`simple-wp-helpdesk/includes/class-installer.php:275`).
- **Replies and internal notes** are comments with `comment_type = 'helpdesk_reply'` (set in `simple-wp-helpdesk/includes/helpers.php` via merge logic and elsewhere in the codebase).
- **Ticket fields** (status, priority, assignee, token, etc.) are post meta keyed by `_ticket_*` and `_swh_*`.
- **Plugin settings** are options under the `swh_*` prefix (see `swh_get_defaults()` at `simple-wp-helpdesk/includes/helpers.php:19-121`).
- **Categories** are a custom taxonomy `helpdesk_category` (`class-installer.php:312`).

The result is a plugin that installs without schema changes, uninstalls cleanly via standard WP option/post/comment deletion, and ports between hosts via any WP-native export/import path.

The repository contains two distinct layers:

- **Repository root** — dev tooling, CI, tests, Docker stack, documentation, packaging scripts. Nothing here ships to end users.
- **`simple-wp-helpdesk/` subdirectory** — the actual plugin. This is what `release.yml` zips for distribution.

## Repository layout

```text
simple-wp-helpdesk/                     # repo root (dev tooling)
├── simple-wp-helpdesk/                 # plugin root (shipped artifact)
│   ├── simple-wp-helpdesk.php          # Bootstrap: constants, requires, lifecycle, AJAX/REST registration
│   ├── includes/
│   │   ├── helpers.php                 # Defaults, statuses, anti-spam, rate limiting, status transitions
│   │   ├── ticket-access.php           # Restrict-to-assigned: who may open which ticket (map_meta_cap + pre_get_posts)
│   │   ├── class-installer.php         # Activation, deactivation, uninstall, upgrade, CPT, taxonomy
│   │   ├── class-email.php             # Template parsing, send wrapper, HTML wrapper, inbound webhook
│   │   ├── class-ticket.php            # File proxy, uploads, deletion, comment filters, CSAT AJAX
│   │   ├── class-cron.php              # Auto-close, retention, SLA breach detection
│   │   └── deprecations.php            # Soft-deprecation shims for removed/renamed APIs
│   ├── admin/                          # Loaded only when is_admin() is true
│   │   ├── class-settings.php          # Tabbed settings UI + save handler
│   │   ├── class-ticket-editor.php     # Meta boxes, save_post, conversation UI
│   │   ├── class-ticket-list.php       # Columns, sorting, filters, admin styles
│   │   ├── class-reporting.php         # Reporting AJAX endpoints
│   │   ├── class-reporting-ui.php      # Reports submenu page + Chart.js
│   │   ├── class-webhooks-ui.php       # Outbound webhooks screen + AJAX (Settings → Integrations)
│   │   └── class-plugin-action-links.php
│   ├── frontend/
│   │   ├── class-shortcode.php         # [submit_ticket] + [helpdesk_portal] shortcodes
│   │   └── class-portal.php            # Client portal view
│   ├── vendor/                         # Composer + plugin-update-checker (bundled)
│   ├── assets/                         # CSS, JS, icons. Built JS lands in assets/dist/
│   ├── languages/                      # .pot / .po / .mo
│   ├── src/                            # PSR-4 namespaced classes (v3.7+ PoC; additive)
│   ├── composer.json                   # Runtime Composer manifest (autoload only)
│   └── readme.txt                      # WordPress.org-style readme
├── tests/Unit/                         # PHPUnit unit tests (WP_Mock)
├── testing/                            # Playwright E2E + helpers
├── docs/                               # User-facing + developer-facing + internal docs
├── docker/, docker-compose.test.yml    # Local Docker test stack (WP + MySQL + MailHog)
├── .github/workflows/                  # CI: php-tests, e2e, semgrep, coverage, release, claude
├── Makefile                            # test-docker, e2e, e2e-docker, bench, js-build, etc.
├── composer.json                       # Dev-time Composer (PHPCS, PHPStan, PHPUnit, WP_Mock)
├── phpstan.neon, phpunit.xml, .phpcs.xml
└── package.json                        # @wordpress/scripts JS build
```

Plugin-internal constants (defined in `simple-wp-helpdesk/simple-wp-helpdesk.php:19-27`):

| Constant | Purpose |
|---|---|
| `SWH_VERSION` | Single source of truth for the version string (`4.3.0` at HEAD). |
| `SWH_PLUGIN_DIR` | `plugin_dir_path(__FILE__)` of the bootstrap. Module files use this, never `__FILE__`. |
| `SWH_PLUGIN_URL` | `plugin_dir_url(__FILE__)`. |
| `SWH_PLUGIN_FILE` | The bootstrap path. Passed to `register_*_hook()` and `plugin_basename()`. |
| `SWH_ICON_1X`, `SWH_ICON_2X`, `SWH_MENU_ICON` | Bundled brand assets — no CDN dependency. |

## Module map

| File | Responsibility |
|---|---|
| `simple-wp-helpdesk.php` | Bootstrap only. Defines constants, requires modules, registers lifecycle hooks (`register_activation_hook` etc.), configures plugin-update-checker, hosts the ticket-merge AJAX and REST inbound-email registration. |
| `includes/helpers.php` | All `swh_*` global functions: defaults, options getters, status transitions, anti-spam, rate limiting, IP detection, portal link builder, merge, CC parsing, assignment rules, format helpers. |
| `includes/class-installer.php` | Activation (Technician role + cron events), deactivation (cron cleanup), uninstall (full purge gated by `swh_delete_on_uninstall`), upgrade routine (`swh_db_version` advances only after all steps and cron scheduling succeeded; the settings migration has its own `swh_settings_version`), CPT + taxonomy registration. |
| `includes/class-email.php` | `swh_send_email()` template-driven mailer, `swh_wrap_html_email()` HTML wrapper with inlined CSS, inbound email REST callback. |
| `includes/class-ticket.php` | File proxy `swh_serve_file()`, upload handling, ticket deletion (post + files), CSAT AJAX, comment list-table filters. |
| `includes/class-cron.php` | Cron callbacks: auto-close, ticket retention, attachment retention, SLA check. Each guarded by a `swh_lock_*` transient. |
| `includes/deprecations.php` | Soft-deprecation shims kept so old hook names still fire during a deprecation window. |
| `admin/class-settings.php` | Tabbed settings page, render + save handler. Three distinct forms (main settings, Tools retention, Danger Zone) with separate nonces — see invariant 9 below. |
| `admin/class-ticket-editor.php` | Meta boxes (status, priority, assignee), `save_post` handler, conversation rendering. |
| `admin/class-ticket-list.php` | Admin list table customisation: columns, sorting, filters, badges. |
| `admin/class-reporting.php` | `wp_ajax_swh_report_data` endpoint; caches via `swh_report_*` transients. |
| `admin/class-reporting-ui.php` | Reports submenu render + Chart.js enqueue. |
| `admin/class-webhooks-ui.php` | Outbound webhooks section of Settings → Integrations: management, test ping, delivery log, Resend. Admin-AJAX only; nonce `swh_webhooks`, `manage_options`. |
| `admin/class-plugin-action-links.php` | "Settings" link on the Plugins screen row. |
| `src/Webhooks/Subscriptions.php` | Stored webhooks, their secrets and running state (failures, auto-pause, slow mark). |
| `src/Webhooks/Events.php` | Listens to the eight ticket actions, collects events during a request, stores them as deliveries on `shutdown`. |
| `src/Webhooks/Payload.php` | Builds the JSON body of an event. Never returns an internal note. |
| `src/Webhooks/Signer.php` | The `X-SWH-*` headers and the HMAC-SHA256 signature. |
| `src/Webhooks/Deliveries.php` | The `swh_webhook_delivery` post type: queue, claims, log, limits, cleanup. |
| `src/Webhooks/Dispatcher.php` | The one-minute cron run: retries, auto-pause, ping, redelivery. |
| `src/Webhooks/UrlGuard.php`, `src/Webhooks/Transport.php` | The address check, and the one request that goes to the receiver, pinned to a checked address. |
| `frontend/class-shortcode.php` | `[submit_ticket]` and `[helpdesk_portal]` rendering and POST handling. |
| `frontend/class-portal.php` | Token-authenticated portal: conversation view, reply, close/reopen, CSAT prompt. |

## Load-bearing invariants

If you violate one of these, something visible breaks. Cite line ranges before changing the surrounding code.

| # | Invariant | What breaks if violated | Code location | Since |
|---|---|---|---|---|
| 1 | No custom database tables. Tickets, replies, fields, settings all live in WP core tables (`wp_posts`, `wp_comments`, `wp_postmeta`, `wp_commentmeta`, `wp_options`, `wp_term_*`). | Clean-install / clean-uninstall promise; backup/restore portability; the "zero-privilege" plugin install posture. | No `CREATE TABLE` exists anywhere — verified by absence in `class-installer.php`. | 1.0 |
| 2 | All `wp_options` use the `swh_` prefix; all post meta use `_ticket_*` or `_swh_*`; all comment meta use `_is_*` / `_swh_*`. | Uninstall sweep relies on prefix `LIKE` queries (`class-installer.php:228-229`). Mis-prefixed keys persist forever. | `class-installer.php:228-244`; `helpers.php` getters. | 1.0 |
| 3 | Status transitions go through `swh_set_ticket_status()`. It diffs old vs new, fires `swh_ticket_status_changed`, `swh_ticket_closed`, `swh_ticket_reopened`, and is a no-op when old equals new. **Initial-create** sites call `update_post_meta()` directly so `swh_ticket_created` is the single source of truth for creation. | Integrations subscribed to `swh_ticket_closed` miss events; double-fires on no-op writes; spurious "closed" events fire on initial create. | `helpers.php:164-213`. | 3.7.0 |
| 4 | Reply comments are inserted with `comment_type = 'helpdesk_reply'`. The `swh_run_upgrade_routine()` v2 migration overwrites stale comment_type values to repair pre-v2 installs. Internal notes additionally carry `_is_internal_note = 1` comment meta and must be filtered out of frontend rendering. | Replies leak into the site's default comment templates; or staff-only notes leak to the client portal. | `helpers.php:668-684` (merge inserts); upgrade in `class-installer.php:92-105`. | 2.0.0 |
| 5 | `_ticket_token` must be compared with `hash_equals()`, never `==`. Tokens missing `_ticket_token_created` are grandfathered (pre-v1.9.0) and never expire. | Timing oracle on token compare; or every pre-v1.9.0 ticket's portal link breaks the day expiration is enabled. | `helpers.php:336-346` (`swh_is_token_expired`); portal code uses `hash_equals`. | 1.9.0 |
| 6 | Files are served only via `swh_serve_file()` (action `init` priority 1, `class-ticket.php:21`). The proxy validates the resolved path starts inside `wp_get_upload_dir()['basedir']`. Direct upload URLs in the browser must not be linkable to clients. | Authorization bypass / path traversal / unattenuated public reads of attached files. | `class-ticket.php:21-` (file proxy). | 2.0.0 |
| 7 | `swh_get_client_ip()` is the only correct way to read the client IP. It honours `HTTP_CF_CONNECTING_IP` then `HTTP_X_FORWARDED_FOR` then `REMOTE_ADDR`. Never read `$_SERVER['REMOTE_ADDR']` directly. | Rate limiting and anti-spam misattribute when sitting behind a CDN or reverse proxy. | `helpers.php:356-365`. | 2.1.0 |
| 8 | Email always goes through `swh_send_email( $to, $subject_key, $body_key, $data, $attachments, $ticket_id )`. It runs template parsing (`{placeholder}` + `{if key}…{endif key}`), applies the HTML wrapper, and dispatches `swh_email_headers` filter. Never call `wp_mail()` directly from feature code. | Skips branding wrapper; skips conditional-block parsing; bypasses the `swh_email_headers` filter; site-wide template overrides do not apply. | `class-email.php:90-` (send wrapper). | 1.0 |
| 8.1 | The HTML wrapper inlines all CSS. No `<link>` and no `<style>` blocks are sent — webmail clients strip them. Email-client dark mode is opted into via `<meta name="color-scheme" content="light dark">` + an inline `@media (prefers-color-scheme: dark)` block (only Apple Mail / iOS Mail honour it). | Webmail clients render unstyled HTML. | `class-email.php:145-` (`swh_wrap_html_email`). | 3.6.0 |
| 9 | **Three** distinct settings forms render on the settings page, each with its own nonce: (a) **main settings** — `swh_save_settings_action` / `swh_settings_nonce`; (b) **Tools retention** — `swh_save_tools_action` / `swh_tools_nonce`, owns `swh_retention_*` and `swh_delete_on_uninstall`; (c) **Danger Zone** — `swh_danger_action` / `swh_danger_nonce`, gates GDPR delete, ticket purge, and factory reset. Mixing fields across forms either silently drops the value or invokes the wrong handler. The danger-zone segregation is the strongest gate: a bug in the main save handler cannot trigger a purge. | Settings save silently no-ops; or destructive Tools options fire from the main form without the right nonce. | `admin/class-settings.php` render + save handlers. | 2.2.0, danger-zone formalized 4.0.0 |
| 10 | `swh_save_ticket_data()` in `admin/class-ticket-editor.php` is the only place admin-side ticket edits flow through. It detects changes and dispatches emails. Adding a new ticket field means: (a) add the meta to `data-dictionary.md`, (b) wire save here, (c) handle the change detection if it triggers email. | New ticket fields silently fail to persist or fail to notify. | `admin/class-ticket-editor.php` (`swh_save_ticket_data`). | 1.0 |
| 11 | New cron events use **unique scheduled offsets** so they do not all fire at the same second. Current offsets at activation: `swh_autoclose_event` = now, `swh_retention_tickets_event` = now + 1800, `swh_retention_attachments_event` = now + 3600, `swh_sla_check_event` = now + 5400. Each callback is guarded by a `swh_lock_*` transient. | Concurrent execution thrashes WP option locks; one cron event blocks the others. | `class-installer.php:42-53`; locks at `class-cron.php:63, 152, 286, 338`. | 2.0.0 / 3.0.0 |
| 12 | `pre_get_posts` with a `meta_key` argument implicitly filters out posts lacking that meta. Setting `meta_key` to drive ordering or filtering on the ticket list will silently hide tickets without that meta. Use `meta_query` with `NOT EXISTS` if you need to include nulls. | Admin list silently shows a subset of tickets. | Multiple `pre_get_posts` callers in `admin/class-ticket-list.php`. | 1.0 |
| 13 | Technician restriction (`routing/restrict_to_assigned = yes`) is defined once in `includes/ticket-access.php` (4.2.0+): `swh_is_restricted_to_assigned()` and `swh_user_can_access_ticket()`, enforced by a `map_meta_cap` filter (`read_post`, `edit_post`, `delete_post` on a ticket) and a `pre_get_posts` filter (every query for `helpdesk_ticket`, any context, except the client portal's queries flagged `swh_portal_query`: a restricted technician whose email is a ticket's requester still sees it while it is open in the portal's "My Tickets"). New code that lists or opens a ticket by any other route (direct `$wpdb` SQL, a REST route that does not go through `current_user_can( 'edit_post' )`) must call `swh_user_can_access_ticket()` itself. REST `swh/v1` answers an unreachable ticket as not found. | A technician sees or changes unassigned tickets through the inbox, drawer, search, bulk actions or REST. | `includes/ticket-access.php`; `admin/class-ticket-list.php`; `src/Rest/V1/*Controller.php`. | 2.4.0 |
| 14 | `swh_get_secure_ticket_link()` requires `_ticket_token` post meta to be present. **Order matters**: always `update_post_meta($id, '_ticket_token', $token)` before calling `swh_get_secure_ticket_link($id)`. If called first the function returns `false` and the email body falls back to a broken or wrong URL. | First confirmation email contains a broken link. | `helpers.php:308-325`. | 1.9.0 |
| 15 | Portal rate-limit keys are **per-action**: `portal_close_`, `portal_reopen_`, `portal_reply_` + ticket id. Sharing a key across actions blocks immediate reopen after close. | Client cannot reopen a ticket they just closed (or vice versa). | `helpers.php:777-794`; portal handlers in `frontend/class-portal.php`. | 2.1.0 |
| 16 | Original filenames live in **two** parallel locations: post meta `_swh_attachment_orignames` (new-ticket uploads, keyed by file URL), and comment meta `_swh_reply_orignames` (reply uploads — one meta entry per comment, keyed by file URL). Pre-v2.3.0 tickets have neither and must fall back to `basename($url)`. | Conversation UI shows hashed upload filenames instead of human-readable ones. | Merge code at `helpers.php:655-660`; ticket save handler. | 2.3.0 |
| 17 | The `_swh_unread` post meta and the `swh_unread_count` 5-minute transient are paired. Whenever code sets or clears `_swh_unread` it MUST `delete_transient('swh_unread_count')`. | Admin unread badge displays a stale count for up to 5 minutes. | `helpers.php:740-764` (read); ticket-editor + portal handlers (write). | 3.1.0 |
| 18 | Every user-visible ticket mutation MUST bump `_swh_version` via `SWH\Concurrency\TicketVersion::bump( $id )`, or, where a client sent an expected version, take it with `TicketVersion::claim( $id, $expected )`. Both change the counter in one UPDATE by primary key (`meta_value = meta_value + 1`), after one plain `SELECT meta_id, meta_value ... ORDER BY meta_id ASC LIMIT 2` reads the canonical row and its value (the usual path is one SELECT and one UPDATE per bump; a claim reads once more after its UPDATE to confirm it landed on the lowest row, so it is two SELECTs and one UPDATE (inside `TicketTransaction::run()` that second read is the verify after the field writes); the seed insert runs only when no row exists; no subquery or derived table inside the UPDATE: MySQL 8.0 deadlocks on it under concurrent claims). Each updates only that row, the lowest `meta_id` for the ticket, because `wp_postmeta` has no unique key and a seed race can leave a second `_swh_version` row; `claim` adds `AND meta_value = <expected>` and wins when at least one row changed, which together with the single canonical row means at most one row changes and a duplicate row can never make the ticket unclaimable. First seeding converges by three rules (4.2.3). (1) A new helpdesk ticket is seeded with `1` on `wp_insert_post` whatever created it (`TicketVersion::seed_new_ticket()`; a row `meta_input` already wrote is kept), and a cron event `swh_seed_missing_versions` backfills old tickets in batches of 1,000 (`swh_seed_missing_versions()`, flag `swh_version_seeded_v1`; no admin request runs it). (2) Duplicate rows (two requests seeding the same ticket can, on MySQL with `innodb_autoinc_lock_mode=2`, commit inserts out of id order) are reduced to the lowest `meta_id` by `TicketVersion::prepare_row()` before every claim and bump, and by `read()` and `check()` too, so a read-only path can delete duplicate rows. The reduction never lowers the version: it reads every row of the ticket, first raises the lowest row to the highest canonical value with a guarded UPDATE (`... WHERE meta_id = <lowest> AND meta_value = <value read>`), counts a numeric non-canonical value such as `05` as its number (as `repair()` does) so the version never goes backwards, then deletes each duplicate only while it still holds the value read (`DELETE ... WHERE meta_id = %d AND meta_value = %s`, autocommit, no transaction). A guarded statement that changes nothing means another process wrote meanwhile: read again, at most 3 tries, then a `RuntimeException` logged as `dedupe` (ticket ID only). Without this a late-committed lower row would delete a higher row that already won a claim, and the version would go back. (3) A won claim re-reads the canonical row; if it is not the row the claim raised, the claim landed on a duplicate: the claim returns false (409) and runs the same guarded reduction as rule (2), which raises the lowest row to the highest version and removes the duplicate only while it holds the value read; no statement in this class deletes a version row unguarded. Together these leave one winner per version. A stored value that is not a canonical positive integer (`0`, an empty string, `NULL`, text, `05`) is repaired before use: `UPDATE ... SET meta_value = <n> WHERE meta_id = <id> AND meta_value = <value read>` (`IS NULL` for a NULL), where `<n>` keeps the number `current()` shows (`05` becomes `5`, so the version never moves backwards) and is `1` otherwise, so a value another process wrote first is kept; the repair is logged by ticket ID. Without it such a ticket could never be claimed. `TicketVersion::read()` and `check()` read fresh from the database and throw on a database error; the read-only paths (an empty patch, mark-read) answer `500`, never `409`. It is never a read-add-write, and a database error is never read as a conflict. A `bump()` that fails on a database error is logged by ticket ID and leaves the version unchanged after a change that was already stored, so a stale client can win a later `claim()`; the `error_log` line is the only signal. `swh_set_ticket_status()` bumps internally; reply insert sites and direct meta edits (REST PATCH) must call it explicitly. A request that won a `claim()` has already raised the version (`TicketVersion::claimed( $id )`), so `swh_set_ticket_status()`, `swh_insert_helpdesk_reply()` and `swh_bump_version_if_fields_changed()` skip their bump: one request raises the version once. A request with no claim counts its own bumps (`TicketVersion::bumps_so_far()`, only a `bump()` whose UPDATE changed a row, per request and ticket; a failed bump is not counted): `swh_bump_version_if_fields_changed( $id, $before, $bumps_before )` skips only when this request already bumped, never because another process moved the version meanwhile. Every caller that has an expected version ends in `claim()` before it writes, never a separate check-then-write (an empty patch only reads). System-generated breadcrumb comments MUST NOT bump — they are informational only and bumping would invalidate user drafts spuriously. Portal status markers (`is_status_marker`) MUST NOT bump either: `swh_set_ticket_status()` has already bumped for the change they describe. **Claim and write commit together (4.2.3, `TicketTransaction::run()`).** The claim and the field writes run in one database transaction, so another connection never sees the new version with the old fields, and a failed write rolls the claim back with it. Sequence: (1) `prepare_row()` in autocommit, before the transaction, so a new seed row is visible to other claimers at once; (2) the transaction is used only when the filter `swh_ticket_write_transactions` allows it, `postmeta`, `posts`, `term_relationships` and `term_taxonomy` are all InnoDB (one `information_schema` query, cached per request and in the transient `swh_tx_innodb` for a day; a failed or short probe caches nothing), the session has autocommit on and, on MariaDB, no open transaction (checked on every run), and WordPress is not installing or importing; (3) `SET autocommit = 0` (not `START TRANSACTION`: after a server-side rollback such as deadlock 1213, later statements stay in a new uncommitted transaction that is discarded, instead of autocommitting); (4) `claim()`, which inside the transaction skips its own confirming read, because (5) the writes run under a temporary `query` filter that records an error that ends or breaks the transaction (errno 1213 deadlock, 1205 lock wait timeout, 2006 server gone, 2013 connection lost; they do not throw: `$wpdb` records them and the code carries on outside the claim), the last statement is checked too, and such an error rolls everything back; other statement errors are left to the code that ran them, as in 4.2.2, and the version check is the backstop; then one plain read after the writes (`SELECT meta_id, meta_value ... ORDER BY meta_id ASC LIMIT 1`, no `FOR UPDATE`; it sees the snapshot as of the first read after the claim, so a duplicate row committed later can be missed) confirms that the claimed row is still the lowest row (another row is a lost claim, as in rule (3) above) and holds `expected + 1` (anything else means the server rolled the transaction back: a failure); (6) `COMMIT` and `SET autocommit = 1`, then the post meta, post and term caches are cleaned (a concurrent reader may have cached the old rows meanwhile) and the hooks that were deferred during the writes (`TicketTransaction::defer()`), or on any failure `ROLLBACK`, the post meta, post and term caches cleaned, the deferred hooks dropped and a `RuntimeException` (logged by ticket ID); if the ROLLBACK itself fails the connection is closed and opened again, never `SET autocommit = 1`, which would commit the half-written transaction; (7) the claim is released after the hooks ran (listeners still see `claimed()`, so a listener that changes the same ticket from one of those hooks does not raise its version: a client that already holds the new version can overwrite that change, as in 4.2.2; a run a listener starts for the same ticket does not release the outer claim, and a run for another ticket inside an open run hands its hooks to the outer commit). A loser rolls back (409): when its UPDATE changed no row it runs no write; when the verify found a duplicate its write ran and was rolled back; the duplicate reduction of rule (3) runs after the `ROLLBACK`, because inside the transaction it would be rolled back with it. Without a transaction (MyISAM, filter off, a transaction that is not ours) the 4.2.2 path runs unchanged: the claim with its confirming read, then autocommitted writes, and the deferred hooks run after the writes return or throw. Locking: the claim is one UPDATE by primary key, so a loser blocks on that one row and holds nothing else and two claimers cannot form a cycle; the winner holds the row until COMMIT, which with the hooks deferred is the time of the field writes. Core's own `updated_post_meta`, `save_post` and `set_object_terms` still run inside the transaction. **`exit` or `die` inside the writes (4.3.0, #651)** skips every `catch` and `finally`, so the first transactional run of a request hooks `TicketTransaction::shutdown_rollback()` on `shutdown` at `PHP_INT_MIN`: if a run still has its transaction open it rolls back, turns autocommit on again (so later `shutdown` listeners' writes are stored), releases the claims, removes the temporary `query` filter, cleans the ticket caches, drops the deferred hooks and logs `SWH: ticket write abandoned at shutdown (ticket N); rolled back.` for each ticket in that transaction. An exit in a hook replayed after COMMIT, or without a transaction, leaves the stored writes and logs nothing. A fatal error is not covered: WordPress's fatal error handler runs first and can end the request before `shutdown`; the database server then rolls the open transaction back when the connection closes, and no log line is written. Not covered: reply inserts (`create_reply()` stays outside, so its window remains), and a transaction opened by someone else is detected with `SET TRANSACTION READ WRITE`, which MySQL and MariaDB refuse (error 1568) while one is in progress (MariaDB also reports `@@in_transaction`; a missing answer counts as not free). If one were ever missed, our COMMIT, or our ROLLBACK on a failure, would end that caller's transaction too and commit or discard its writes with ours. A silent reconnect is only partly covered. Core `wpdb` reconnects silently only after error 2006; a 2013 keeps its errno on the connection, and the `query` filter catches it. If `$wpdb` reconnects on its own in the middle of a run after a 2006, the server has already rolled the transaction back, and statements sent after the reconnect autocommit outside it, so a field write can be stored without the claim. The defence is the verify read before `COMMIT`: the claimed row no longer holds `expected + 1`, so the run throws, and the caller sees a failure, not a lost claim. Sub-case: after the silent rollback a rival can claim the same version and leave `expected + 1` in the row; the verify then passes (it compares the value, and the lowest row is still the same one), so both saves report success and the first one's field writes are stored without its claim. A write that autocommitted before that read stays stored, and the version does not cover it. | Stale drafts, silently dropped concurrent edits, 409 false positives or false negatives on REST save. | `src/Concurrency/TicketVersion.php`; `includes/helpers.php:195`; `admin/class-ticket-editor.php`; `frontend/class-portal.php`; `includes/class-email.php`; `src/Rest/TicketController.php`. | 4.0.0 (#350) |
| 19 | `swh_update_ticket_fields( int $ticket_id, array $fields, array $context = [] ): array` is the only correct way to mutate ticket fields (status, priority, assignee, category, subject, body, requester email/name, CC list) from feature code. Direct `update_post_meta()` writes to `_ticket_status` / `_ticket_priority` / `_ticket_assigned_to` / `_ticket_email` / `_ticket_name` / `_ticket_cc_emails` are forbidden in all callers (admin save, internal REST drawer, public REST v1). The helper is the single mutation choke point so validation, status hooks, assignment hooks, and resolved-timestamp bookkeeping all live in exactly one place. Callers are responsible for their own capability + nonce checks before calling. | Bypasses status-change lifecycle hooks (invariant #3); skips role validation on assignee; duplicates resolved-timestamp logic; makes the v4.1 OpenAPI spec lie about behaviour. | `includes/ticket-update-fields.php`; the only deliberate exception (also to invariant #1) is the one-time `swh_repair_stored_ticket_labels()` in `class-installer.php` (4.2.0), which fixes wrongly stored labels in SQL without hooks; called from `admin/class-ticket-editor.php` (save-post path), `src/Rest/TicketController.php` (internal drawer PATCH), `src/Rest/V1/TicketsController.php` (public REST v1 POST/PATCH). | 4.1.0 (#362) |
| 20 | `swh_insert_helpdesk_reply( int $ticket_id, array $data, array $context = [] ): int\|false` is the only correct way to insert a `helpdesk_reply` comment. Direct `wp_insert_comment()` calls with `comment_type='helpdesk_reply'` are forbidden in all callers (admin form, portal, internal REST drawer, public REST v1, ticket merge, inbound email). `ReplyInsertInvariantTest` allows only one exception: cron notes (`includes/class-cron.php`). The helper is the single insertion choke point so body sanitisation (`wp_kses_post`, or `sanitize_textarea_field` for plain-text portal bodies), attachment validation, email dispatch via `swh_send_email()` (invariant #2), `_swh_unread` semantics, `_ticket_first_response_at` bookkeeping, the `swh_ticket_replied` lifecycle action, and `_swh_version` bump all happen in exactly one place. A reply whose `_attachments` link cannot be stored is deleted again and the helper returns `false` (`attachments` in the last error); the caller deletes its uploads with `swh_discard_uploads()`. Callers are responsible for their own capability + nonce checks before calling. | Bypasses attachment validation; skips email dispatch or fires `wp_mail()` directly (invariant #2 violation); leaves `_swh_unread` / `_ticket_first_response_at` inconsistent; never fires `swh_ticket_replied` so v3.7 listeners miss the reply. | `includes/insert-helpdesk-reply.php`; called from `admin/class-ticket-editor.php` (save-post path), `src/Rest/V1/RepliesController.php` (public REST v1 POST). Since v4.2.0 also called from `src/Rest/TicketController.php` (internal drawer), `frontend/class-portal.php` (through `swh_portal_insert_reply()`), `swh_merge_tickets()` in `includes/helpers.php`, and since v4.3.0 `swh_handle_inbound_email()` in `includes/class-email.php`. | 4.1.0 (#363) |
| 21 | Webhook deliveries are stored only by `SWH\Webhooks\Deliveries` and sent only by `SWH\Webhooks\Transport::send()`. Events get in through `Deliveries::enqueue()`; the only other ways in are `Deliveries::copy()` (Resend) and `Deliveries::open_ping()` (a test), and `Dispatcher` is the only caller of `Transport::send()`. Never call `wp_remote_post()` for a webhook, and never insert a `swh_webhook_delivery` post yourself. | The address check (SSRF) and the pin to the checked address are skipped, redirects may be followed, internal notes can leave the site, and the queue limits and cleanup on ticket deletion do not apply. | `src/Webhooks/Deliveries.php`, `src/Webhooks/Transport.php`, `src/Webhooks/Dispatcher.php` | 4.2.0 |

## Design decisions

These are embedded rationale notes, not separate ADRs. Each decision answers a recurring "why is it like this?" question.

### No custom DB tables

The plugin promises "zero-privilege install, clean uninstall, WP-native portability". Custom tables would require `dbDelta()` migrations, separate backup/restore paths, and host-level CREATE privileges. Restricting ourselves to CPT + comments + meta + options keeps the install footprint identical to any other plugin, makes any WP backup tool a complete backup of the helpdesk, and reduces the uninstall surface to "delete all rows with our prefix". The trade-off is performance: meta-based filtering does not scale past tens of thousands of tickets. `performance-baseline.md` records the measured limits. Migration to indexed tables is parked for v4.x — see `release_v4.x.x_roadmap.md`.

### Storage map: CPT vs comments vs meta vs options

| Concept | Storage | Why not the other choices |
|---|---|---|
| Ticket | CPT (`helpdesk_ticket`) | Inherits WP's editor, auth model, list table, REST infrastructure. Alternative would be a custom table, rejected per above. |
| Reply / internal note | Comment (`comment_type = 'helpdesk_reply'`) | Inherits WP's threading, moderation, author tracking. CPT-per-reply was rejected as it would explode the post count and break the editor screen. |
| Ticket field (status, priority, etc.) | Post meta | Each ticket has 10+ fields; storing them as columns on a custom table was rejected per above. `register_post_meta` is intentionally not used because show-in-REST is gated separately. |
| Plugin setting | Option | Settings are global, not per-post. The Settings API does not work with meta. |
| Categorization | Taxonomy (`helpdesk_category`) | Hierarchical categories are exactly what custom taxonomies are for. Rolling our own would lose admin column rendering and term-query optimisation. |
| Caching of expensive reads | Transient | TTL-based eviction is exactly what transients give us. Persistent option storage was rejected because it bloats `wp_options`. |
| Rate-limit lock | Option (`swh_rl_*`, not a transient) | The lock value (an epoch timestamp) must survive `wp_cache_flush()` calls and object-cache flushes that some hosts run aggressively. Transients are cleared by these flushes; options are not. |

### `swh_send_email()` is the only mail dispatcher

Templates ship as 16 option pairs (`*_sub` / `*_body`), parsed with placeholder + `{if}/{endif}` substitution, then wrapped in an HTML shell with inlined CSS, then dispatched. Calling `wp_mail()` directly skips all three layers. The `swh_email_headers` filter (`class-email.php:109`) is the supported integration point.

### PSR-4 additive coexistence with `require_once`

v3.7.0 introduces a `src/` PSR-4 namespace (`SWH\…`) as a proof-of-concept while leaving the existing `require_once` calls intact. The autoloader (`vendor/autoload.php`) is required at bootstrap (`simple-wp-helpdesk.php:30-32`). Both styles coexist — new code can land in either form. Full migration is deferred to v4.x.

### Three settings forms, three nonces

The Tools tab houses two categories of operation that must each be segregated from the main settings save:

1. **Retention** — data retention (which can delete tickets and attachments on a cron) and `delete_on_uninstall`. Owns `swh_save_tools_action` / `swh_tools_nonce`.
2. **Danger Zone** — GDPR delete, ticket purge, factory reset. Owns `swh_danger_action` / `swh_danger_nonce` (shared across all three actions; discriminated by the per-action POST flag `swh_gdpr_delete` / `swh_purge_tickets` / `swh_factory_reset`).

Plus the **main settings** form which uses `swh_save_settings_action` / `swh_settings_nonce`.

Three physically separate `<form>` elements, three nonces. This prevents accidental save of one when the user intended another, and structurally guarantees that a bug in the main save handler cannot trigger a purge.

Recorded as [ADR-0004](adr/0004-two-form-save-on-settings.md) (which now describes the three-form evolution).

## Release engineering

**Versioning:** SemVer (https://semver.org/). Versions are bumped in **three** places that must all match:

1. `simple-wp-helpdesk/simple-wp-helpdesk.php` — `Version:` header (line 5) and `SWH_VERSION` constant (line 19).
2. `simple-wp-helpdesk/readme.txt` — `Stable tag:` line.
3. `CHANGELOG.md` — new entry at the top.

Also keep the version in `docs/openapi.yaml` (then run `bash bin/openapi-sync.sh`), `README.md`, `CLAUDE.md` and `docs/index.md` in step.

`docs/` files for any changed behaviour are also updated in the same PR.

**Build:** `.github/workflows/release.yml` triggers on any `v*.*.*` tag push and produces `simple-wp-helpdesk.zip` as a GitHub Release asset. **There is no manual zip step.**

**Process:**

1. Branch `release/vX.Y.Z` from `main`.
2. Bump versions in the three places above and update `CHANGELOG.md`.
3. Run `make test-docker` and `make e2e-docker` locally. Both must pass.
4. Ask the user before opening a PR.
5. Open PR to `main`. Close addressed GitHub issues from the PR.
6. Run CodeRabbit review (`/review`). Address all actionable findings.
7. Merge.
8. Push the tag: `git tag vX.Y.Z && git push origin vX.Y.Z`.
9. `release.yml` builds and publishes the GitHub Release automatically. Do not monitor; wait for user confirmation.

**Auto-updater:** the plugin embeds `yahnis-elsts/plugin-update-checker` (`simple-wp-helpdesk/vendor/plugin-update-checker/`). It polls the GitHub releases of `seanmousseau/Simple-WP-Helpdesk` on the `main` branch and surfaces updates via the standard WP Dashboard → Updates UI.

## Update protocol

Update this doc when:
- A new module is added under `simple-wp-helpdesk/{includes,admin,frontend}/`.
- A new load-bearing invariant is introduced or an existing one is relaxed/removed.
- The repository layout changes at the top-two levels.
- The release engineering pipeline changes (new gate, new artifact, changed branch model).
- A design decision is overturned — strike the old rationale, add the new one.

Cite real file:line references for every claim. If you cannot cite, drop the claim.
