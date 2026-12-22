# Data Dictionary

**Audience:** plugin contributors, data-protection / audit reviewers.

Every persistent piece of state the plugin owns. If a key is not in this doc and not owned by WordPress core, it does not exist.

## Storage map overview

The plugin uses **no custom database tables**. State lives in standard WordPress storage:

| Concept | Storage primitive | Table |
|---|---|---|
| Ticket | CPT (`helpdesk_ticket`) | `wp_posts` |
| Reply / internal note | Comment (`comment_type = 'helpdesk_reply'`) | `wp_comments` |
| Ticket field | Post meta | `wp_postmeta` |
| Reply field | Comment meta | `wp_commentmeta` |
| Webhook delivery | CPT (`swh_webhook_delivery`), child of its ticket | `wp_posts`, `wp_postmeta` |
| Plugin setting | Option | `wp_options` (autoloaded by default) |
| Cache / lock | Transient | `wp_options` (or object cache if available) |
| Rate-limit lock | Option `swh_rl_<hash>` (NOT a transient — survives cache flush) | `wp_options` |
| Category | Taxonomy term | `wp_terms`, `wp_term_taxonomy`, `wp_term_relationships` |
| Capability | Role (added at activation, removed at uninstall) | `wp_options` (`wp_user_roles`) |

See `design-document.md` invariant #1 for the rationale.

## Post meta keys

Cited from `grep -rEon "(update|get|delete)_post_meta\(...\)"` on `simple-wp-helpdesk/`. All keys begin with `_` (hidden meta).

| Key | Type | Required? | Purpose | Since |
|---|---|---|---|---|
| `_ticket_status` | string | yes | Current status label (free string matching one of the configured statuses). Written only via `swh_set_ticket_status()` except for initial-create. | 1.0 |
| `_ticket_priority` | string | yes | Priority label from `swh_get_priorities()`. | 1.0 |
| `_ticket_name` | string | yes | Client display name from submission. | 1.0 |
| `_ticket_email` | string | yes | Client email address. Compared to inbound webhook sender. Compared to `wp_get_current_user()->user_email` for My Tickets. | 1.0 |
| `_ticket_token` | string | yes | Random token for portal access. Compared with `hash_equals`. | 1.0 |
| `_ticket_token_created` | int (unix ts) | no (grandfathered) | When the token was generated. Absence on a pre-v1.9.0 ticket means "never expire". | 1.9.0 |
| `_ticket_url` | string | optional | Stored permalink of the submission page; fallback for `swh_get_secure_ticket_link()` when `swh_ticket_page_id` is unset. | 1.0 |
| `_ticket_uid` | string | yes | Human-readable ticket UID (`TKT-XXXX`). Used in subjects, merge breadcrumbs, inbound webhook subject parsing. Written by `swh_bootstrap_ticket_identity()` for every source; tickets created through REST before 4.2.0 have none until their first admin save. | 1.0 |
| `_ticket_assigned_to` | int (user id) | no | Assignee user ID. `0` = unassigned. Set by `swh_apply_assignment_rules()` or manual admin edit. | 1.0 |
| `_ticket_attachments` | string[] (URLs) | no | URLs of root-level attachments (uploaded with the new ticket). Attachment retention clears it only after every file it names was deleted or kept for another user; a file that could not be deleted leaves it in place and parks the ticket (`_swh_retention_retry_after`, now + 1 day), so it is found again after a day. Each run tries up to 5 tickets. | 1.0 |
| `_ticket_attachment_url` | string | legacy | Pre-v2 single-attachment field. Still referenced for migration. | 1.0 |
| `_swh_retention_retry_after` | int (Unix time) | optional | Set by attachment retention on a ticket whose file could not be deleted (and in comment meta on a reply). The job skips the row until that time, one day ahead. Removed when the files are gone. | 4.2.1 |
| `_ticket_attachment_id` | int | legacy | Pre-v2 single-attachment field. | 1.0 |
| `_swh_merged_into` | int[] | optional | On a merged source ticket: IDs of the tickets its content moved to (appended on each merge, so a chain A into B into C is walked from A). | 4.2.0 |
| `_swh_merged_files` | array<{name:string, sha1:string, comment:int}> | optional | On a merged source ticket: one grant per moved file the source's own portal link may still open. `name` is the stored file name, `sha1` the file's SHA-1 when merged, `comment` the moved reply's comment ID (0 for a ticket-level file). A grant only counts while the file, the target chain and the reply it names still exist and still list the file. Public replies only; internal notes are never granted. | 4.2.0 |
| `_swh_attachment_orignames` | array<string,string> | optional | Map of attachment URL → original filename for new-ticket uploads. Falls back to `basename($url)` if missing (pre-v2.3.0). Since 4.2.2 the stored file name is `<stem>-<16 hex><ext>`, so this map is the only place the original name lives. | 2.3.0 |
| `_resolved_timestamp` | int (unix ts) | optional | Set when ticket transitions to the resolved status; used by the auto-close cron to detect tickets eligible for auto-close. | 1.0 |
| `_ticket_first_response_at` | int (unix ts) | optional | Unix timestamp of the first staff reply. Used by first-response-time reporting. | 3.0.0 |
| `_ticket_sla_status` | string (`warn`/`breach`) | optional | Latest SLA evaluation; set by `swh_sla_check_event`. Read by the inbox row (`sla`, 4.2.3); any value other than `warn` or `breach` shows as none. | 3.0.0 |
| `_ticket_cc_emails` | string (comma-sep) | optional | Comma-separated CC/watcher addresses. Read via `swh_get_cc_emails()` which sanitizes and validates. | 3.0.0 |
| `_ticket_template` | string | optional | Label of the ticket template selected at submission. | 3.0.0 |
| `_ticket_csat` | int (1–5) | optional | Client satisfaction rating; not set if the client dismisses the prompt. Written once per closure by `swh_record_csat()` (the `swh_submit_csat` AJAX handler, the only writer): the first rating is final and a second is refused with 409. Removed by `swh_set_ticket_status()` when the ticket leaves a closed status, so the next closure can be rated again; no history is kept. A reopen and a rating take turns on the per-ticket database lock `swh_csat_{id}`, which the reopen holds until it has committed (4.3.0, #653). Tickets reopened before 4.2.3 kept their rating; `swh_cleanup_stale_csat()` removes it once on update to 4.2.3 (flag `swh_csat_cleanup_v1`) from every ticket whose stored status is a current configured status other than the closed one (an old or unknown label keeps its rating). Read by `swh_report_csat_query()` (Reports CSAT tile, 4.2.3), which windows on the ticket's created date and skips a ticket that carries `_swh_merged_into` (merged away), so a conversation is counted once. | 3.0.0 |
| `_swh_unread` | string (`'1'`) | optional | Set to `'1'` when a client posts a reply; cleared when admin opens the ticket. Pairs with the `swh_unread_count` transient (see invariant #17). Read by the inbox row (`unread`, 4.2.3), never written there. | 3.1.0 |
| `_swh_last_activity_at` | int (unix ts) | optional | Updated on every status change and reply insert. Used by the inbox to sort by recency. Written by `swh_set_ticket_status()` and the user-visible reply paths (inbound email since 4.3.0). | 4.0.0 (#349) |
| `_swh_version` | int | absent on pre-4.0 tickets (treated as 1 by `TicketVersion::current()`) | Optimistic-concurrency version counter. An admin save, or a REST PATCH, bumps it once, and only when a field really changed. Created as `1` with the ticket (REST create and the public form); a missing row is seeded with `1` on first read, claim or bump, and a value that is not a positive integer (`0`, empty, text) is reset to `1` (guarded by `AND meta_value = <value read>`, logged by ticket ID). Changed only by one UPDATE by primary key (the canonical row id and value come from one plain SELECT, `LIMIT 2`; a claim reads once more after its UPDATE to confirm it landed on the lowest row): `claim()` (compare-and-set, `WHERE meta_value = <expected>`) or `bump()` (`meta_value + 1`), each followed by `wp_cache_delete( $id, 'post_meta' )` (#590). New tickets are seeded with `1` on `wp_insert_post` (`TicketVersion::seed_new_ticket()`, any creator), and the cron event `swh_seed_missing_versions` seeds old ones in batches. Duplicate rows (a seed race) are reduced to the lowest `meta_id`, which takes the highest version, before a claim, bump, `read()` or `check()`, and a claim that landed on a duplicate loses and removes it, so at most one claim wins per version. **Every user-visible ticket mutation MUST bump this** (invariant #18) — use `TicketVersion::bump()`. Mismatch with client-supplied `expected_version` returns 409 from the REST drawer endpoints. New in 4.0.0; absent on pre-4.0 tickets is expected and safe. See invariant #18. | 4.0.0 (#350) |
| `_swh_api_access_log` | `array<int, array>` (max 10) | optional | Opt-in per-ticket REST API access audit log. Written by `SWH\Admin\ApiAccessLog::record()` (Phase 9, #369) **only when** `swh_settings_integrations.api_audit_log_enabled` is `true`. FIFO-trimmed at 10 entries — oldest dropped on insert. Each entry: `{ ts: int (unix), key_id: string ('k_<uuid>' or 'wp_application_password'), key_label: string (operator-set label or current user_login), action: 'read'\|'write', route: string (path only, query string stripped) }`. **Privacy contract:** never contains request body, query string, IP address, or response body. Cascades on `wp_delete_post`. Disabling the toggle does NOT delete existing entries. Surfaced read-only via the "API Access" meta box on the ticket editor (also gated by the toggle). MUST NOT leak via any public REST surface — the v1 Ticket schema explicitly omits it. | 4.1.0 (#369) |
| `_edit_lock` | string | WP core | WordPress's own concurrent-edit lock. Not owned by this plugin. | WP core |

### Webhook deliveries — `swh_webhook_delivery` (v4.2.0, #373)

Queue, log and failed list in one post type. `SWH\Webhooks\Deliveries` is the only reader and writer. It has no admin screen, REST route, search result or export, and no role has its capabilities. See [ADR-0007](adr/0007-webhook-deliveries-as-posts.md).

| Post field | Holds |
|---|---|
| `post_parent` | Ticket ID, or 0 for a test ping |
| `post_content` | The JSON body, base64-encoded. **Contains personal data from the ticket**: name, email, reply text. Kept until trimmed (newest 100 finished per webhook), or deleted with its ticket, its webhook, a factory reset or an uninstall that deletes data |
| `post_name` | The delivery UUID |
| `post_modified_gmt` | Time of the last status change. While sending, this is the claim time |
| `post_status` | `swh_queued`, `swh_sending`, `swh_delivered` or `swh_failed` |

| Key | Type | Purpose |
|---|---|---|
| `_swh_webhook_subscription_id` | string (UUID) | Subscription the delivery belongs to |
| `_swh_webhook_event` | string | Event name, or `ping` |
| `_swh_webhook_delivery_id` | string (UUID) | Same as `delivery_id` in the body |
| `_swh_webhook_attempts` | int | Attempts started. Counted when claimed, before sending |
| `_swh_webhook_next_attempt_at` | int (unix ts) | Earliest time of the next attempt. A missing or impossible value counts as due |
| `_swh_webhook_code` | int | HTTP status of the last attempt, 0 for none |
| `_swh_webhook_duration_ms` | int | Duration of the last attempt |
| `_swh_webhook_error` | string | Short code only, such as `http_503`, `queue_full`, `interrupted` or `subscription_paused`. Empty after a success. `subscription_paused` on a delivery that is still `swh_sending` means it must not be tried again; it is written by `Deliveries::abandon()` (on a resume) and by `Deliveries::mark_sending_paused()` (on a plain Pause, which also marks in-flight rows). A delivered row never shows it: the log drops the error for a delivered row. Response text is never stored. Every delivery gets the row at insert; failing code re-creates a missing one only while the delivery is queued, and never over a pause mark |

A database error never counts as "nothing there": see the "Database errors" table in `contract-cron.md`. A delivery whose result or next attempt cannot be stored stays `swh_sending` and is reclaimed. A delivery is inserted as `swh_sending` and queued once its meta is written, so a half-written one is never sent. One left in `swh_sending` for five minutes returns to the queue with the error `interrupted`. It fails for good when its attempts are used up, or when it is three days old, because a database that cannot store the attempt count would otherwise cycle it forever. A subscription's secret is never stored in a delivery. A test ping stays `swh_sending` while it is sent and is never queued.

**Limits:** from 1,000 queued across the site, a subscription may queue more only up to its equal share, 1,000 divided by the number of stored subscriptions. Beyond both limits, deliveries are stored as failed with `queue_full`. The share guarantees a subscription only its first share of queued deliveries, not every event: with a large dead backlog and many subscriptions, another subscription can still hit `queue_full` after its share. The total stays at about 2,000 at most. Each subscription keeps the 100 deliveries that finished last. Queued ones are never trimmed.

**Removed by:** permanent deletion of the ticket (by any route), uninstall (when delete-on-uninstall is on) and the factory reset. Moving a ticket to the trash keeps them.

## Comment meta keys

The comment body is a MySQL `TEXT` column, so a reply or note is limited to 65,535 bytes (`SWH_REPLY_MAX_BYTES`, not filterable; counts bytes, not characters). `swh_insert_helpdesk_reply()` refuses a longer body instead of letting the database cut it. Comments carry these meta when `comment_type='helpdesk_reply'`. **Canonical writer (v4.1+):** `swh_insert_helpdesk_reply()` in `includes/insert-helpdesk-reply.php` is the only correct way to insert a `helpdesk_reply` comment and the only place that sets the meta keys below (invariant #20). The admin save-post path (`admin/class-ticket-editor.php`) and the public REST v1 controller (`src/Rest/V1/RepliesController.php`) both route through it, and since v4.2.0 so do the internal drawer, the portal and ticket merge. Cron notes insert directly. Inbound email goes through `swh_insert_helpdesk_reply()` since 4.3.0.

| Key | Type | Required? | Purpose | Since |
|---|---|---|---|---|
| `_is_internal_note` | string (`'1'`) | optional | Staff-only note. **Must be filtered out** of any frontend renderer. Written by `swh_insert_helpdesk_reply()` when `is_internal_note=true`. If the flag cannot be stored, the comment is deleted and the insert fails. If it cannot be deleted either, the unmarked comment stays and the portal can show it to the requester; one line without the note text goes to the error log, and you must investigate it. | 2.0.0 |
| `_is_user_reply` | string (`'1'` or `'0'`) | optional | `'1'` marks a portal-side or inbound-email reply (i.e. came from the client, not staff); `'0'` marks a public staff reply. Absent on internal notes and API-key replies. Used by reporting to attribute first-response time correctly. | 2.0.0 |
| `_swh_status_marker` | string (`'1'`) | optional | Marks a portal close or empty-reopen line, so webhook listeners can tell a status change from a real reply. | 4.2.0 |
| `_swh_retention_retry_after` | int (Unix time) | optional | Set by attachment retention on a reply whose file could not be deleted (now + 1 day; the same key is set on a ticket in post meta). The job skips the reply until that time and tries up to 5 per run. Removed when the files are gone. | 4.2.1 |
| `_swh_retention_note` | string (`'1'`) | optional | Marks the internal note that attachment retention adds. Ticket retention does not count it as activity. Written by `swh_add_retention_note()` in `includes/class-cron.php`. | 4.2.0 |
| `_swh_reply_orignames` | array<string,string> | optional | Per-comment map of attachment URL → original filename for replies (including inbound email, 4.3.0) and reopens. Falls back to `basename($url)` if missing. Since 4.2.2 the stored file name carries a random suffix, so this map holds the original name. | 2.3.0 |
| `_attachments` | string[] (URLs) | optional | Attachment URLs on the reply comment. | 1.0 |

### Comment isolation — `--post_id` vs `--post__in` gotcha (#443)

`swh_exclude_helpdesk_comments` (in `includes/class-ticket.php`, hooked to `comments_clauses`) hides `helpdesk_reply` rows from generic comment queries so widgets like "Recent Comments" or "comment moderation" never surface ticket activity. The filter short-circuits when the query targets a single helpdesk_ticket — but it only checks **one** query var:

```php
$post_id = isset( $query->query_vars['post_id'] ) ? (int) $query->query_vars['post_id'] : 0;
if ( $post_id && 'helpdesk_ticket' === get_post_type( $post_id ) ) {
    return $clauses; // skip the filter
}
```

It reads `query_vars['post_id']` (singular). It does **NOT** honor `post__in` (array), `post_author`, or any other targeting parameter. This is intentional — defense-in-depth against generic widgets that use array-form targeting — but it's a sharp edge for tooling:

| WP-CLI invocation | Behavior |
|---|---|
| `wp comment list --post_id=N` | ✅ Returns ticket replies (short-circuit fires) |
| `wp comment list --post__in=N` | ❌ Returns empty (filter strips `helpdesk_reply` rows) |
| `wp comment list --post__in=N,M` | ❌ Returns empty |

Same applies to any `WP_Comment_Query` from custom code. Use `'post_id' => $ticket_id` (singular), not `'post__in' => [ $ticket_id ]`, when querying ticket replies. The `CommentIsolationInvariantTest` test class locks this contract.

## User meta keys

Per-user data stored in `wp_usermeta`.

| Key | Type | Purpose | Capability | Since |
|---|---|---|---|---|
| `swh_personal_views` | array | Per-user saved views (`{ id, name, filters, sort, columns }`). Managed via `ViewsRepository::save_personal()` / `update_personal()` / `delete_personal()`. | `edit_posts` | 4.0.0 (#352) |
| `swh_hidden_global_views` | array | List of global view ids the user has hidden from their left rail. Managed via `ViewsRepository::set_hidden_for_user()`. | `edit_posts` (self) | 4.0.0 (#352) |
| `swh_default_view` | string | The view id the user opens by default. | `edit_posts` (self) | 4.0.0 |

**Removed by:** uninstall (when delete-on-uninstall is on), for every user, with `delete_metadata( 'user', 0, $key, '', true )` on each of the three keys (4.2.3). The keys carry no site prefix, so on multisite the view meta keys are network-wide and one call covers all users. The factory reset keeps them: they are user data. Ticket categories (the `helpdesk_category` terms) are removed by uninstall the same way and kept by the factory reset. On multisite, category terms belong to one site, so uninstall removes only the current site's.

## Options

Enumerated in `simple-wp-helpdesk/includes/helpers.php:19-121` (`swh_get_defaults()`). See `config-reference.md` for the exhaustive list with defaults, types, and admin UI location.

Categories:

- **General:** statuses, priorities, autoclose, max upload.
- **Assignment & Routing:** default assignee, fallback email, helpdesk page, token TTL, technician restriction.
- **Email Format:** format, logo URL.
- **Anti-Spam:** method, reCAPTCHA keys/type, Turnstile keys.
- **Data Retention & Tools:** retention windows, delete-on-uninstall.
- **Email Templates:** 16 subject/body pairs (see `config-reference.md`).
- **Messages:** success/error strings shown to clients.
- **Canned Responses:** structured array.
- **Ticket Templates:** structured array.
- **SLA:** warn/breach hours, notify email.
- **Assignment Rules:** JSON array of `{category_term_id, assignee_user_id}`.
- **Inbound Email:** Bearer secret.
- **Frontend Portal Appearance:** theme preference.

**Publicly readable settings (v4.1.0+).** A small subset of operator settings is exposed via `GET /swh/v1/settings/public` (Phase 5, #364) — the only public no-auth endpoint in `swh/v1`. The hard allowlist is `simple-wp-helpdesk/src/Rest/V1/PublicSettingsAllowlist.php` and is documented in `security-model.md` → "Public settings allowlist". The following options are read by the allowlist (and ONLY these — wildcard / prefix-match exposure is forbidden):

- `swh_ticket_priorities` — publicly readable via `/swh/v1/settings/public` as `priority_labels` (CSV → trimmed `string[]`).
- `swh_ticket_statuses` — publicly readable via `/swh/v1/settings/public` as `status_labels`.
- `swh_sla_warn_hours` — publicly readable via `/swh/v1/settings/public` as `sla_thresholds.medium`.
- `swh_sla_breach_hours` — publicly readable via `/swh/v1/settings/public` as `sla_thresholds.high`.
- `swh_csat_enabled` — publicly readable via `/swh/v1/settings/public` as `features.csat` (boolean only, the value itself is not exposed in any other form).
- `swh_ticket_page_id` — informs `features.portal` (boolean — true iff `> 0`). The page ID itself is NOT exposed.
- `swh_max_upload_count` — informs `features.attachments` (boolean — true iff `> 0`). The cap is NOT exposed.

Every other option in `swh_get_defaults()` is private to authenticated callers. Secret-bearing options (`swh_inbound_secret`, `swh_recaptcha_secret_key`, `swh_turnstile_secret_key`, `swh_recaptcha_api_key`, all email template bodies) are explicitly tested as NOT-in-allowlist via `PublicSettingsAllowlistTest::test_known_secrets_are_not_in_allowlist`.

Additionally:

- `swh_db_version` — installed plugin version; written only by `swh_run_upgrade_routine()`, and only after its steps and the cron scheduling succeeded (4.2.1; before, `\SWH\Settings\Migration::run()` also wrote it, which hid the version-gated upgrade steps from sites that updated straight from an old version). **Not** in `swh_get_defaults()` and **excluded** from bulk operations (`swh_get_all_option_keys()` filters it out).
- `swh_global_views` — array of admin-managed global saved views (`{ id, name, filters, sort, columns }`). Managed via `ViewsRepository::save_global()` / `update_global()` / `delete_global()`. Requires `manage_options`. Introduced 4.0.0 (#352).
- `swh_comment_type_v2`, `swh_tech_caps_v2` — one-time migration flags. Plain (flat) options read with `get_option()`; the installer sets each only after its migration ran. `swh_comment_type_v2` is set only when the comment `UPDATE` did not fail, so a failed run is tried again on the next admin request. Cleaned on uninstall and on factory reset.
- `swh_settings_version` — version of the grouped-settings migration (`'4.1.0'`), written only by `\SWH\Settings\Migration::run()` (4.2.1, #580). When it is missing and `swh_db_version` is already `4.1.0` or later, the migration is taken as done and is not run again. Cleaned on uninstall and on factory reset.
- `swh_assignee_merge_v1` — one-time flag for the 4.0.2 move of `_ticket_assigned` to `_ticket_assigned_to` (4.2.1, #580). The step runs when the flag is unset or `swh_db_version` is below `4.0.2`, and sets the flag only when it finished. It never replaces an assignee that is already set. Cleaned on uninstall and on factory reset.
- `swh_damaged_attachment_lists` — array of `{ ticket_id: int, at: int, deleted: bool }`, newest last, at most 50, one entry per ticket; autoload `no` (4.2.3). Written only by `swh_record_damaged_attachment_list()`, from the two attachment-retention branches and `swh_delete_ticket_files()` (`deleted: true`). Read by the Site Health test, which prunes this option only: entries whose ticket is gone or whose lists read fine again are dropped, and entries expire after 90 days when the ticket was deleted (`deleted: true`) or its list is gone (retention removed it). An entry whose list is still damaged stays. Holds IDs and times, never a file name. Deleted at uninstall and factory reset.
- `swh_csat_cleanup_failures` — int counter of clean-up passes whose deletes failed (4.2.3). After 5 failing passes the clean-up gives up, logs one line with a count, sets `swh_csat_cleanup_v1` and deletes the counter; a finished clean-up deletes it too. A database error on the SELECT is not counted. Cleaned on uninstall and on factory reset.
- `swh_csat_cleanup_v1` — one-time flag for the removal of old `_ticket_csat` ratings from tickets that are not closed (4.2.3; permanent deletion, maintainer-approved). Flat option, autoloaded like the other `*_v1` flags, set only after the label repair finished and the clean-up found nothing left to delete (500 tickets per admin request). Cleaned on uninstall and on factory reset.
- `swh_version_seeded_v1` — one-time flag for the first seeding of `_swh_version` on helpdesk tickets that have no row (4.2.3). Flat option. Set by the cron event `swh_seed_missing_versions` when a batch of 1,000 inserts fewer than 1,000 rows; the upgrade routine schedules that event while the flag is unset. Cleaned on uninstall and on factory reset (the event is cleared too).
- `swh_labels_repaired_v1` — one-time flag for the repair of wrongly stored `_ticket_status` / `_ticket_priority` values (4.2.0). Flat option, set only after a run without errors. Cleaned on uninstall and on factory reset (so the repair can run once more on the reset data).

Factory reset and uninstall delete all of these, plus every `swh_settings_*` group (`swh_delete_all_settings()`). A factory reset then writes the defaults again.

### Grouped settings (v4.0.0+) — `swh_settings_<group>`

Storage shape introduced by #356. Each group is a single top-level option holding an array of setting key → value pairs. Reads via `swh_get_option( $group, $key, $default )`; writes via `swh_set_option( $group, $key, $value )`. Both helpers live in `simple-wp-helpdesk/includes/helpers.php`. A one-shot upgrade routine in `simple-wp-helpdesk/src/Settings/Migration.php` runs on `plugins_loaded` priority 5 and seeds the bags from legacy flat options. It records its own progress in `swh_settings_version` (4.2.1; it no longer writes `swh_db_version`, which `swh_run_upgrade_routine()` advances only after every step succeeded). Idempotent. Legacy flat `swh_<key>` options REMAIN in storage after migration (forward-only policy — they become dead reads but allow rollback to v3.7).

| Option | Type | Contents |
|---|---|---|
| `swh_settings_general` | array | Statuses, priorities, autoclose, upload limits, user-facing messages. |
| `swh_settings_general.use_violet_theme` | bool | Opt-in for the v4.0 Violet theme. Default `false`. Toggled by site admins at Settings → General → Appearance. Introduced 4.0.0 (#355). |
| `swh_settings_email` | array | Email format, logo URL, 14+ template subject/body pairs (user + admin). |
| `swh_settings_portal` | array | `portal_theme` (auto/light/dark), `admin_theme` (light/dark/auto), `csat_enabled` (bool, default true), `csat_prompt`, `csat_thanks`, `csat_skip_label`. CSAT keys added 4.0.3 (#471) — see `config-reference.md` → Portal. |
| `swh_settings_notifications` | array | NOT seeded by the 4.0.0 migration — no call sites or defaults today. Future work. |
| `swh_settings_tools` | array | Spam method, reCAPTCHA/Turnstile keys, retention windows, delete-on-uninstall, canned responses, ticket templates, SLA thresholds. |
| `swh_settings_routing` | array | Default assignee, fallback email, ticket page id, token TTL, restrict-to-assigned, assignment rules. |
| `swh_settings_integrations` | array | `inbound_secret`, `api_keys`, `api_audit_log_enabled`. Outbound webhook config in v4.2+. |
| `swh_settings_integrations.api_keys` | `array<int, array>` | Operator-issued REST API keys. Default `[]`. **Writer:** `SWH\Rest\ApiKeys` only — operators do not edit this via the freeform settings save handler; UI ships in v4.1 Phase 6. **Sensitive:** entries contain bcrypt hashes; this list MUST NOT appear in any public REST surface (the `GET /settings/public` allowlist in Phase 5 excludes the entire `api_keys` sub-key). Each entry: `{ id: 'k_<uuid>', label: string≤60, scope: 'read'\|'write', prefix: string(12) (first 12 chars of plaintext), hash: bcrypt cost 12, created_at: unix, created_by: int, last_used_at: unix\|0, rate_limit: int\|null, revoked_at: unix\|null }`. An entry is removed in two steps: revoke (`revoked_at` set), then delete (4.2.3, `ApiKeys::delete()`, only when `revoked_at` is set). Plaintext is shown exactly once at generation and never persisted. See `security-model.md` → "API key authentication" for the auth flow. Introduced 4.1.0 (#365). |
| `swh_settings_integrations.api_audit_log_enabled` | bool | Opt-in toggle for the per-ticket API access audit log (Phase 9, #369). Default `false`. Operator-writable via the Integrations tab. When `true`, every successful REST request that resolves to a single ticket id appends one entry (max 10, FIFO) to that ticket's `_swh_api_access_log` post meta. Flipping the toggle to `false` does NOT delete existing entries — operators can re-enable to see prior history. The toggle also gates whether the "API Access" meta box renders on the ticket editor. Introduced 4.1.0 (#369). |
| `swh_webhook_subscriptions` | `list<array>` | Outbound webhook subscriptions (v4.2.0, #371). **Not autoloaded.** Each entry: `{ id: UUID v4, label: string 1–60, target_url: http(s) URL, secret: 'swhs_' + 40 letters/digits, events: list of the eight event names, enabled: bool, created_at: unix }`. **Sensitive:** the secret is stored recoverably because signing needs it; it is returned only by `Subscriptions::create()` and `regenerate_secret()` and never by a REST response, log or exception. **Writer:** `SWH\Webhooks\Subscriptions`. **Writes are compare-and-set** (v4.2.2, #587): `Subscriptions::mutate()` reads the stored value from the database, computes the change, and stores it only if the value is still the one read (one `UPDATE ... AND CAST( option_value AS BINARY ) = CAST( old AS BINARY )`; the `BINARY` operator is deprecated and raises warning 1287 on MySQL 8.0.27+); a lost race is redone on the fresh value, at most 5 tries, then the save reports failure. Reads return only well-formed entries. An entry whose fields can be coerced (`enabled` of `1`/`0`/`'1'`/`'0'`, a numeric-string `created_at`, an upper-case `id`) is listed and rewritten in the right types when it is saved; one that cannot be coerced is kept untouched when another entry is saved. **Duplicate ids:** the first entry wins (ids are compared lower-cased); `Subscriptions::delete()` removes every entry with the id. **Cache:** with a persistent object cache, a list read without `$fresh` can be stale until the next write; every decision (sending, pausing, counting a failure) reads fresh. **Read replicas:** With a read-replica plugin (HyperDB, LudicrousDB), a save right after another save can answer “Could not save the webhook”; saving again works. Send reads of `swh_webhook_*` options to the primary database to avoid it. Removed by uninstall and the factory reset. |
| `swh_webhook_state_{id}` | `array` | Running state of one subscription (v4.2.0, #371). **Not autoloaded.** `{ last_delivery_at: unix, failures: int, auto_paused: bool, ever_delivered: bool, resumed_at: unix, url_epoch: int }`. `url_epoch` (v4.2.3) counts the URL edits: `Subscriptions::update()` saves the list first and then, in a state write of its own, sets `failures` to 0 and adds 1 to `url_epoch` (only when the URL it stored differs from the one the list held at that write; a save that keeps the URL, even with different surrounding whitespace, changes nothing). `auto_paused` is not touched. A missing or invalid value reads as 0, so no migration is needed. `resumed_at` (v4.2.2, #587, #623) is the time the subscription was last switched on again, set by the same write that clears its failures and auto-pause when an admin enables it (`Dispatcher::set_enabled( true )` on a paused or auto-paused webhook); 0 when missing, so no migration is needed. A non-ping delivery stored before it (`post_date_gmt` earlier than `resumed_at`) is failed as `subscription_paused` instead of being sent; one stored in the same second is not failed by this rule. Written by `Subscriptions::record_success()` and `record_failure()`, and by `update()` when enabling a subscription clears its failures and auto-pause, always through `Subscriptions::mutate_state()`, the same compare-and-set as the list (v4.2.2, #587): two failures at once count two, and a failure's count and its auto-pause are one write. A result is meant to count only for the URL it was sent to: `record_failure()` and `record_success()` take that URL and check it in the compare-and-set callback, and change nothing when the subscription has another one by then (#623). The state `UPDATE` compares the whole stored state, so an edit that lands between the check and the write changes `url_epoch`, the `UPDATE` loses, the callback runs again and `still_sent_to()` refuses the old result. A result that lands between the list write and the state write is refused too. A result that read the old list before the list write and lands before the state write is counted, can set `auto_paused` (when it crosses the threshold), and is then zeroed by the bump; the bump leaves `auto_paused` alone, so that auto-pause stays. Delivery code never writes the subscriptions option, so a delivery cannot overwrite an admin's edit. An auto-pause sets `auto_paused` here and leaves `enabled` true on the subscription, so use `Subscriptions::is_active()` to decide whether to queue or send. Deleted with its subscription. |
| `swh_webhook_slow_{id}` | `'1'` | Exists while the last attempt for this subscription took 5 seconds or more (v4.2.0, #373). **Not autoloaded.** The sender then serves it last. Not a setting; any other value means not slow. Written by `Subscriptions::mark_slow()`, apart from the state option, so that it cannot undo a failure or auto-pause stored at the same moment. Deleted with its subscription. |
| `swh_webhook_pause_threshold` | int | Consecutive failed deliveries that auto-pause a subscription (v4.2.0, #371). Default 20, range 1–1000; an out-of-range stored value is clamped and a non-number reads as 20. **Not autoloaded.** Set in Settings → Integrations → Outbound webhooks (`swh_webhook_threshold` AJAX action). |

## Transients

| Key | TTL | Purpose | Set by | Cleared by |
|---|---|---|---|---|
| `swh_unread_count` | 5 min | Cached count of tickets with `_swh_unread=1`. | `swh_get_unread_reply_count()` at `helpers.php:740-764`. | Any write to `_swh_unread` (see invariant #17). |
| `swh_report_avg_resolution_time` | `HOUR_IN_SECONDS` | Reporting cache. | `admin/class-reporting.php`. | Hourly expiration. |
| `swh_report_first_response_time` | `HOUR_IN_SECONDS` | Reporting cache. | `admin/class-reporting.php`. | Hourly expiration. |
| `swh_report_<other types>` | `HOUR_IN_SECONDS` | Reporting cache for `status_breakdown`, `weekly_trend`, `kpi`. | `admin/class-reporting.php`. | Hourly expiration. |
| `swh_lock_clear_<post_id>` | 3 min | Suppresses unread-row highlight after admin opens a ticket. | `admin/class-ticket-editor.php:455`. | 3-minute expiration. |
| `swh_lock_autoclose` | cron-duration | Single-instance lock for the auto-close cron. | `class-cron.php:63`. | Cron handler on exit. |
| `swh_lock_retention_att` | cron-duration | Lock for the attachment-retention cron. | `class-cron.php:152`. | Cron handler on exit. |
| `swh_lock_retention_tkt` | cron-duration | Lock for the ticket-retention cron. | `class-cron.php:286`. | Cron handler on exit. |
| `swh_lock_sla` | cron-duration | Lock for the SLA-check cron. | `class-cron.php:338`. | Cron handler on exit. |
| `swh_tx_innodb` | `DAY_IN_SECONDS` | Per site: `array( 'innodb' => bool, 'mariadb' => bool )`, whether the four tables a ticket write touches (`postmeta`, `posts`, `term_relationships`, `term_taxonomy`) are all InnoDB and whether the server is MariaDB. Never stored when the probe fails or returns fewer than four tables or a NULL engine. The session state (autocommit, open transaction) is checked on every write and never cached. | `TicketTransaction::run()` (4.2.3). | One-day expiry; `swh_delete_all_settings()` (factory reset and uninstall) and the uninstall sweep of `_transient_swh_*`. |

**`swh_rl_*` are NOT transients** — they are stored as options whose value is the expiry time. `swh_release_rate_limit()` deletes a lock early when the portal action saved nothing. The key `portal_<action>_<id>_unsaved` limits email to staff about messages that could not be saved. Uninstall deletes `swh_rl_*` and `_swh_rl_*`. This is intentional: transients are flushed by aggressive object-cache resets that some hosts run. See `swh_is_rate_limited()` at `helpers.php:777-794`.

**Webhook orphan sweep (4.2.2, #587, #623).** Transient `swh_webhook_orphan_sweep` (value `1`, one day): keeps `Deliveries::sweep_orphans()` to one run a day. It only gates work; it is not a lock. Uninstall deletes `_transient_swh_*` options already.

**Webhook resend limit (4.2.0, #375).** `RateLimiter` bucket `swh_rl_wh_redeliver_<user_id>`: a transient plus the option floor `_swh_rl_swh_rl_wh_redeliver_<user_id>`, both holding `{ count, window_start }`. 10 resends per 60 seconds per admin. Only a resend that could work uses the allowance. Removed by uninstall (it deletes `_swh_rl_*`) and expired by its TTL.

## Taxonomy

| Slug | Type | REST | Rewrite | Show admin column | Registered at |
|---|---|---|---|---|---|
| `helpdesk_category` | hierarchical | no (`show_in_rest=false`) | no (`rewrite=false`) | yes | `class-installer.php:311-338` |

Assign with `wp_set_post_terms( $ticket_id, $term_ids, 'helpdesk_category' )`. Read with `wp_get_post_terms( $ticket_id, 'helpdesk_category', $args )`. Used by `swh_apply_assignment_rules()` to look up routing rules.

## Capabilities

| Capability | Granted to roles | Controls |
|---|---|---|
| `read` | Technician (added at activation) | basic WP login |
| `edit_posts` | Technician | base post editing |
| `edit_others_posts` | Technician | edit tickets created by others |
| `edit_published_posts` | Technician | edit tickets after publish (all of them; v1.0 status was a meta field, not post_status) |
| `publish_posts` | Technician | publish tickets |
| `delete_posts` | Technician | delete tickets (admin UI) |
| `upload_files` | Technician | attach files to replies |

The `Technician` role is created at `class-activate()` and removed at `class-uninstall()` (see `class-installer.php:18-41, 234-239`). Existing users in the role are reassigned to the site's default role (`get_option('default_role', 'subscriber')`) before role removal.

`manage_options` (WordPress core) gates all admin / settings / merge / test-email / reporting actions.

## Migration policy

- Meta keys are **load-bearing** and follow the same versioning as code (see `api-contract.md`).
- **Adding** a new meta key is MINOR. Document it here in the same PR.
- **Renaming** or **removing** a meta key is MAJOR. The change ships with an upgrade routine in `swh_run_upgrade_routine()` at `class-installer.php:87-148` that migrates old → new for existing installs.
- **Adding** a comment meta is MINOR.
- **Adding** an option is MINOR. **Adding** to `swh_get_defaults()` causes `add_option()` to seed it on next admin page load (line 113).
- **Removing** an option is MAJOR. Add a `delete_option()` in the upgrade routine.

## What is intentionally NOT here

- **No custom tables.** See `design-document.md` invariant #1.
- **No foreign keys.** WordPress does not enforce them.
- **No application-managed sequences.** Use `wp_insert_post()`.
- **No `register_post_meta()`.** Showing meta in REST is gated separately and not desired for these keys.
- **No JSON columns.** Where structured data is needed (assignment rules, canned responses, ticket templates, attachment origname maps) it is stored as a serialised PHP array via WP's standard option/meta serialization. Read/write is via `get_*` / `update_*` only — never raw `unserialize()` on the raw column value.

## Update protocol

Update this doc when:
- A new post meta, comment meta, option, transient, capability, or taxonomy term is added — bump the relevant table.
- An existing key is renamed or removed — strike the old row, note the migration version, document the upgrade routine that converts existing data.
- The migration policy itself is amended.
