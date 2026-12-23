# Configuration Reference

**Audience:** internal contributors and AI agents.

> Operators: see `docs/configuration.md` and the rest of `docs/*.md` for end-user / site-admin guidance. This page is the developer-facing reference that mirrors `swh_get_defaults()` in code.

> **Storage change in 4.0.0 (#356):** Settings now live in 7 grouped options (`swh_settings_general`, `swh_settings_email`, `swh_settings_portal`, `swh_settings_notifications`, `swh_settings_tools`, `swh_settings_routing`, `swh_settings_integrations`) — each is an array of setting key → value. Operators querying the database directly should read `swh_settings_<group>`; legacy flat `swh_<key>` options remain in storage after upgrade but are no longer written to. The one-shot migration runs on `plugins_loaded` priority 5 and is idempotent via `swh_settings_version`. See `data-dictionary.md` for the canonical storage map.

## Source of truth

`swh_get_defaults()` at `simple-wp-helpdesk/includes/helpers.php:19-121`. This document reflects that function. **If they disagree, the function wins** — fix the doc.

Options are seeded on first admin page load (`add_option()` loop at `class-installer.php:112-114`). The static cache in `swh_get_defaults()` makes per-request reads cheap.

## Reading options correctly

Use `swh_get_option( $group, $key, $default )` (defined at `helpers.php:139-142`):

```php
$autoclose_days = swh_get_option( 'general', 'autoclose_days', 3 );
$assignee       = swh_get_option( 'routing', 'default_assignee' );
$rules          = swh_get_option( 'routing', 'assignment_rules', array() );
```

The `$key` argument is the option name **without** the `swh_` prefix. The `$group` selects the `swh_settings_<group>` storage bucket in v4.0+ (was advisory in v3.7; v4.0 #356 made it the storage discriminator), so always pass the correct group at call time.

For typed reads use `swh_get_string_option()` / `swh_get_int_option()` (`helpers.php:494-509`) — both wrap `get_option()` with a `is_scalar` guard for PHPStan L9 compliance.

## Settings groups (v3.7+ taxonomy)

The group argument is one of: `general`, `email`, `portal`, `notifications`, `tools`, `routing`, `integrations`. The same option can belong to multiple groups conceptually — pass the group that matches the caller's context.

### General

| Option key | Default | Type | Admin UI tab | Purpose |
|---|---|---|---|---|
| `swh_ticket_priorities` | `Low, Medium, High` | comma-string | General | Comma-separated priority labels. Filter: `swh_ticket_priorities`. |
| `swh_default_priority` | `Medium` | string | General | Default priority for new tickets. |
| `swh_ticket_statuses` | `Open, In Progress, Resolved, Closed` | comma-string | General | Comma-separated status labels. Filter: `swh_ticket_statuses`. Two labels that normalize alike (`swh_normalize_label()`, for example `In Progress` and `in_progress`) are refused on save (4.2.1). |
| `swh_default_status` | `Open` | string | General | Default status on new submission. |
| `swh_resolved_status` | `Resolved` | string | General | Status considered "resolved" — used by the auto-close cron. |
| `swh_closed_status` | `Closed` | string | General | Status considered "closed" — used by status transition logic. |
| `swh_reopened_status` | `Open` | string | General | Status set when a client reopens a closed ticket. |
| `swh_autoclose_days` | `3` | int | General | Days a `Resolved` ticket waits before auto-close. Filter: `swh_autoclose_threshold`. |
| `swh_max_upload_size` | `5` | int (MB) | General | Per-file upload size limit. |
| `swh_max_upload_count` | `5` | int | General | Per-submission upload count limit. |

Inbound email is also limited by PHP's `post_max_size` for the whole request (larger → HTTP 413); for its attachments, set `memory_limit` to at least 5× `post_max_size`. The 413 needs PHP's `display_errors` off (with it on, PHP sends a 200 with its warning first).

### Appearance

| Key | Type | Default | UI location | Notes |
|---|---|---|---|---|
| `use_violet_theme` | bool | `false` | Settings → General → Appearance | Site-wide opt-in for the v4.0 Violet theme. Requires hard-refresh after toggle to load Geist Sans fonts. Affects admin + client portal; emails unaffected. |

### Assignment & Routing

| Option key | Default | Type | Admin UI tab | Purpose |
|---|---|---|---|---|
| `swh_default_assignee` | `''` | int (user id) or empty | Assignment & Routing | Fallback assignee when no rule matches. |
| `swh_fallback_email` | `''` | string (email) | Assignment & Routing | Email address that receives admin notifications when no assignee is set. |
| `swh_ticket_page_id` | `0` | int (post id) | Assignment & Routing | Page hosting `[helpdesk_portal]`. `0` falls back to `_ticket_url` post meta. |
| `swh_token_expiration_days` | `90` | int | Assignment & Routing | Portal token TTL in days. `0` disables expiration. |
| `swh_restrict_to_assigned` | `no` | `yes`/`no` | Assignment & Routing | A `technician` (not also an `administrator`) reaches only tickets assigned to them, on the staff surfaces: classic list and edit screen, inbox, palette, drawer, bulk actions, REST. The client portal's "My Tickets" and lookup queries (`swh_portal_query`) are exempt, so a restricted technician whose email is a ticket's requester sees that ticket there while it is open. Stored as `routing/restrict_to_assigned`. See invariant #13 and `includes/ticket-access.php`. |
| `swh_assignment_rules` | `[]` | array of `{category_term_id, assignee_user_id}` | Assignment & Routing | First matching rule wins; falls back to `swh_default_assignee`. |

### Email Format

| Option key | Default | Type | Admin UI tab | Purpose |
|---|---|---|---|---|
| `swh_email_format` | `html` | `html`/`plain` | Email Templates | Send HTML-wrapped or plain emails. |
| `swh_email_logo_url` | `''` | string (URL) | Email Templates | Logo shown in the HTML email header. Falls back to `get_site_icon_url(48)`. |

### Anti-Spam

| Option key | Default | Type | Admin UI tab | Purpose |
|---|---|---|---|---|
| `swh_spam_method` | `honeypot` | `honeypot`/`recaptcha`/`turnstile` | Anti-Spam | Active anti-spam method. |
| `swh_recaptcha_site_key` | `''` | string | Anti-Spam | Site key. |
| `swh_recaptcha_secret_key` | `''` | string | Anti-Spam | Secret (v2 / v3). |
| `swh_recaptcha_type` | `v2` | `v2`/`enterprise` | Anti-Spam | reCAPTCHA flavor. |
| `swh_recaptcha_project_id` | `''` | string | Anti-Spam | Enterprise project ID. |
| `swh_recaptcha_api_key` | `''` | string | Anti-Spam | Enterprise API key. |
| `swh_recaptcha_threshold` | `0.5` | float-as-string | Anti-Spam | Enterprise score threshold (0.0 to 1.0). |
| `swh_turnstile_site_key` | `''` | string | Anti-Spam | Cloudflare Turnstile site key. |
| `swh_turnstile_secret_key` | `''` | string | Anti-Spam | Cloudflare Turnstile secret. |

Misconfigured credentials fail **closed** — see `security-model.md`.

### Data Retention & Tools

These belong to the **Tools** form (separate nonce — see `design-document.md` invariant #9).

| Option key | Default | Type | Admin UI tab | Purpose |
|---|---|---|---|---|
| `swh_retention_attachments_days` | `0` | int | Tools | Attachment retention window. `0` disables. |
| `swh_retention_tickets_days` | `0` | int | Tools | Ticket retention window. `0` disables. |
| `swh_delete_on_uninstall` | `no` | `yes`/`no` | Tools | When `yes`, uninstall wipes all options, posts, files, personal views (user meta), ticket categories, and the Technician role (4.2.3 adds the views and categories). The factory reset keeps views and categories. |

### Email Templates

16 subject/body pairs. Templates support `{placeholder}` substitution and `{if key}…{endif key}` conditional blocks (see `swh_parse_template` filter).

| Option key | Default | Purpose |
|---|---|---|
| `swh_em_user_new_sub` / `_body` | (see `swh_get_defaults()`) | Sent to the client on new ticket creation. |
| `swh_em_user_reply_sub` / `_body` | … | Sent to client when staff replies. |
| `swh_em_user_status_sub` / `_body` | … | Sent to client on status-only change. |
| `swh_em_user_reply_status_sub` / `_body` | … | Sent to client on combined reply + status change. |
| `swh_em_user_resolved_sub` / `_body` | … | Sent to client when ticket is marked resolved. |
| `swh_em_user_reopen_sub` / `_body` | … | Sent to client when ticket is reopened. |
| `swh_em_user_autoclose_sub` / `_body` | … | Sent to client on auto-close. |
| `swh_em_user_closed_sub` / `_body` | … | Sent to client when they close their own ticket via the portal. |
| `swh_em_admin_new_sub` / `_body` | … | Sent to admin/assignee on new ticket. |
| `swh_em_admin_reply_sub` / `_body` | … | Sent to admin/assignee on client reply. |
| `swh_em_admin_reopen_sub` / `_body` | … | Sent to admin/assignee on client reopen. |
| `swh_em_admin_closed_sub` / `_body` | … | Sent to admin/assignee when client closes. |
| `swh_em_assigned_sub` / `_body` | … | Sent to the new assignee on assignment change. |
| `swh_em_user_lookup_sub` / `_body` | … | Sent in response to the lookup form (open tickets list). |
| `swh_em_admin_sla_breach_sub` / `_body` | … | Digest sent when SLA cron finds breaches. |
| `swh_em_user_merged_sub` / `_body` | … | Sent to source-ticket client when their ticket is merged into a target. |

**These defaults are operator-editable content and are intentionally not translated** — see `coding-guide.md` "i18n".

### Messages (client-facing strings)

| Option key | Default | Purpose |
|---|---|---|
| `swh_msg_success_new` | `Your ticket has been submitted successfully! …` | After new submission. |
| `swh_msg_success_reply` | `Your reply has been added.` | After portal reply. |
| `swh_msg_success_reopen` | `Your ticket has been successfully re-opened. …` | After portal reopen. |
| `swh_msg_success_closed` | `Your ticket has been successfully closed.` | After portal close. |
| `swh_msg_err_spam` | `Anti-spam verification failed. Please try again.` | When `swh_check_antispam()` rejects. |
| `swh_msg_err_missing` | `Please fill in all required fields.` | When required fields are missing. |
| `swh_msg_err_invalid` | `Invalid or expired ticket link.` | When token compare fails. |
| `swh_msg_err_expired` | `This ticket link has expired. …` | When `swh_is_token_expired()` returns true. |
| `swh_msg_success_lookup` | `If we have tickets on file for that email …` | Lookup form (deliberately ambiguous — no email enumeration). |

### Canned Responses / Templates

| Option key | Default | Type | Purpose |
|---|---|---|---|
| `swh_canned_responses` | `[]` | array | Saved reply templates available in the ticket editor. |
| `swh_ticket_templates` | `[]` | array | Pre-configured submission types with pre-filled descriptions. |

### SLA

| Option key | Default | Type | Purpose |
|---|---|---|---|
| `swh_sla_warn_hours` | `4` | string (numeric) | Warn threshold in hours. Ignored while it is not less than the breach threshold (the settings screen shows a notice). |
| `swh_sla_breach_hours` | `8` | string (numeric) | Breach threshold in hours. |
| `swh_sla_notify_email` | `''` | string (email) | Recipient of the SLA breach digest. |

### Integrations

| Option key | Default | Type | Purpose |
|---|---|---|---|
| `swh_inbound_secret` | `''` | string | Bearer token required by the inbound-email REST endpoint. Empty disables the endpoint (every call fails auth). |
| REST API rate limit (per key) | `60` requests / minute | integer | v4.1.0 Phase 7 (#367). Hard-coded default; per-key override exposed in *Settings → Integrations → API Keys* (range 1–10000). Stored on the key entry as `rate_limit` (null = use default). Override wins when present. The settings-form input has `placeholder="60"` and helper text reminds operators of the default. |
| REST public-route rate limit (per IP) | `20` requests / minute | integer | v4.1.0 Phase 7 (#367). Applies to `GET /swh/v1/settings/public` only. **Not** operator-configurable — locked in `Bootstrap::PUBLIC_IP_RATE_LIMIT`. Buckets are keyed by `hash_hmac('sha256', $ip, wp_salt('nonce'))`; the raw IP is never stored. |
| Enable API access log | `false` (off) | bool | v4.1.0 Phase 9 (#369). UI: *Settings → Integrations → "Enable API access log"*. Stored at `swh_settings_integrations.api_audit_log_enabled`. When enabled, records the last 10 API requests against each ticket on `_swh_api_access_log` post meta. **Privacy:** captures route (path only — query string stripped), key id+label (or `wp_application_password` + user_login for App Password / cookie auth), action (`read`/`write`), and unix timestamp. **No request body, no query string, no IP, no response body.** Disabling the toggle does NOT delete existing log entries — operators can re-enable to view prior history. Also gates whether the "API Access" meta box appears on the ticket editor. |
| `swh_webhook_pause_threshold` | `20` | integer | v4.2.0 (#371). Consecutive failed deliveries that auto-pause a webhook subscription. Range 1–1000; a stored value outside it is clamped, and a value that is not a number reads as 20. Set in Settings → Integrations → Outbound webhooks → Auto-pause, through the `swh_webhook_threshold` AJAX action; not in `swh_get_defaults()`, so the settings save handler never touches it. Not autoloaded. |
| `swh_webhook_subscriptions`, `swh_webhook_state_{id}`, `swh_webhook_slow_{id}` | none | array; `'1'` for the last | v4.2.0 (#371, #373). Webhook subscriptions, their running state, and the mark of a slow receiver. Managed by `SWH\Webhooks\Subscriptions` only; the settings form never writes them. See `data-dictionary.md`. All are removed by uninstall (when delete-on-uninstall is on) and by the factory reset, as are all stored deliveries. |

### Portal (`swh_settings_portal`)

UI: Settings → Portal tab. Groups frontend portal appearance and CSAT widget controls.

| Option key | Default | Type | Purpose |
|---|---|---|---|
| `swh_portal_theme` | `auto` | `auto`/`light`/`dark` | `auto` follows `prefers-color-scheme`; `light`/`dark` force the corresponding `data-swh-theme` on `.swh-helpdesk-wrapper`. |
| `swh_admin_theme` | `light` | `light`/`dark`/`auto` | Admin theme override. `auto` follows WP admin color scheme. Stored under `portal.admin_theme` despite the "admin" name — same group covers all theme settings. |
| `swh_csat_enabled` | `true` | bool | Show the 1–5 star CSAT widget after a client closes a ticket. When `false`, only the close-success message renders (no DOM emission, no AJAX surface). Stored as PHP bool. Settings UI maps `isset($_POST[...])` directly to a bool via `swh_set_option('portal', 'csat_enabled', $csat_on)` (admin/class-settings.php:273-274). |
| `swh_csat_prompt` | `How was your support experience?` | string | Heading shown above the star buttons. |
| `swh_csat_thanks` | `Thanks for your feedback!` | string | Confirmation shown after a rating submits. |
| `swh_csat_skip_label` | `Skip` | string | Text for the link that dismisses the widget without rating. |

## Excluded from defaults but managed

| Option | Source of truth |
|---|---|
| `swh_db_version` | `swh_run_upgrade_routine()` in `class-installer.php`. Gates the version-based upgrade work; advances only after the work and the cron scheduling succeeded, so a failure is retried on the next admin request. Not in `swh_get_all_option_keys()`. |
| `swh_settings_version` | `\SWH\Settings\Migration::run()`. Marks the grouped-settings migration (`4.1.0`). Seeded from `swh_db_version` when that is already `4.1.0` or later (4.2.1). Deleted at uninstall and factory reset. |
| `swh_assignee_merge_v1` | One-time flag for the 4.0.2 assignee-key step (set by `swh_run_upgrade_routine()` after a run without errors; deleted at uninstall and factory reset). |
| `swh_comment_type_v2` | One-time migration flag (set at `class-installer.php:104`; deleted at uninstall). |
| `swh_tech_caps_v2` | One-time migration flag (set at `class-installer.php:176`; deleted at uninstall). |
| `swh_damaged_attachment_lists` | Tickets whose attachment list was damaged, for the Site Health test "Helpdesk attachment lists" (autoload off; written by retention and ticket deletion, pruned by the Site Health test; deleted at uninstall and factory reset). Not a setting; there is nothing to configure. |
| `swh_labels_repaired_v1` | One-time flag for the 4.2.0 repair of wrongly stored status and priority labels (set by `swh_run_upgrade_routine()` after an error-free run; deleted at uninstall and factory reset). |
| `swh_csat_cleanup_v1` | One-time flag for the 4.2.3 removal of old satisfaction ratings from tickets that are not closed (set by `swh_run_upgrade_routine()` once the clean-up finished; deleted at uninstall and factory reset). |
| `swh_rl_<hash>` | Rate-limit locks from `swh_is_rate_limited()`, stored as options. Deleted at uninstall. v4.1.0 Phase 7 (#367) adds two more transient families with the same prefix: `swh_rl_api_<key_id>` (per-API-key) and `swh_rl_ip_<hmac>` (per-IP) — all expire on a 60s TTL and need no explicit cleanup. |
| `_swh_rl_<bucket>` | v4.1.0 Phase 7 (#367) `wp_options` floor for `SWH\Rest\RateLimiter` — written alongside the transient so the counter survives sites whose persistent cache evicts under memory pressure. No TTL on the option row, but the floor is window-validated on read (`now < window_start + 60`) so stale entries cannot block a fresh request. Operators on cache-less sites may see these rows accumulate slowly. Deleted at uninstall. |

## Host tuning (filters)

Filters that change how the plugin talks to the database or host, not settings. None has an admin screen.

| Filter | Default | Effect |
|---|---|---|
| `swh_ticket_write_transactions` (4.2.3) | `true` | Ticket edits commit the version claim and the field writes together in one InnoDB transaction (`TicketTransaction::run()`). `false` gives the 4.2.2 claim-then-write order without a transaction: the claim first, then autocommitted writes. A write error is reported as a `500` / `server_error` on both paths; off, the writes made before the error are kept. The transaction is also skipped, whatever the filter says, when one of `postmeta`, `posts`, `term_relationships`, `term_taxonomy` is not InnoDB, when autocommit is already off or a MariaDB transaction is open, and while WordPress installs or imports. On a proxy database layer such as HyperDB or LudicrousDB, where `DATABASE()` is not the schema of these tables, the engine probe finds no rows, is never cached and costs two extra queries per write: turn the transaction off with the filter there. The engine check is cached per site in the transient `swh_tx_innodb` for a day. |

## Override pattern (wp-config constants)

`grep -nE "defined\(\s*'SWH_" simple-wp-helpdesk/` reveals only the bootstrap constants (`SWH_VERSION`, `SWH_PLUGIN_DIR`, `SWH_PLUGIN_URL`, `SWH_PLUGIN_FILE`, and the icon URL constants). **No setting can currently be overridden via `wp-config.php` constants.** All options are admin-UI only. If constant overrides are added (e.g. for the inbound secret), document them here and treat the change as MINOR.

## Adding a new option

1. Add the key with its default to `swh_get_defaults()` at `simple-wp-helpdesk/includes/helpers.php`.
2. Pick the correct group (`general`, `email`, `portal`, `notifications`, `tools`, `routing`, `integrations`). The group selects the storage bucket in v4.0+ (advisory in v3.7).
3. Render and persist the field in the matching tab of `admin/class-settings.php`. If it is destructive, put it on the **Tools** form (separate nonce).
4. If a write path other than the settings form touches it, document that path in the PR.
5. Update this doc. Update `data-dictionary.md` if the new option is structured (array / JSON).
6. Add a Playwright section under `testing-guide.md` if the option has user-visible effect.

## Removed options

None recorded in the v3.x line. When an option is removed:

- Document it here with: removed in version, reason, migration notes.
- Add a `delete_option()` in `swh_run_upgrade_routine()`.
- Bump MAJOR per `api-contract.md`.

| Option | Removed in | Reason | Migration |
|---|---|---|---|
| _none yet_ | | | |

## Update protocol

Update this doc when:
- An option is added, removed, or has its default changed in `swh_get_defaults()` — keep in lock-step.
- A new settings group is introduced.
- A constant-override path is added.
- A migration removes or renames an option — record it in the "Removed options" table.
