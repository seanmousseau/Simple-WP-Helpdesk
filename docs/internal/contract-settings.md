# Contract: Settings

The 10-tab admin Settings page. Every operator-tunable knob in the plugin is here. This contract describes the page's structure, how saves are gated, and the rules for adding a new setting.

> Touch this contract before adding a new tab, a new setting, or changing how saves are dispatched.

---

## Surface

| Entry point | Path |
|---|---|
| Admin page render | `simple-wp-helpdesk/admin/class-settings.php` |
| Save handler | `swh_handle_settings_save()` in the same file |
| Defaults | `swh_get_defaults()` in `simple-wp-helpdesk/includes/helpers.php` |
| Operator-facing doc | end-user `docs/configuration.md` |
| Internal reference | `config-reference.md` (full key list with types and defaults) |

The page lives under **Tickets → Settings** (capability: `manage_options`).

---

## Tab inventory

| Tab | `data-tab` | Group key (in `swh_get_option`) |
|---|---|---|
| General | `tab-general` | `general` |
| Assignment & Routing | `tab-routing` | `routing` |
| Portal | `tab-portal` | `portal` |
| Email Templates | `tab-emails` | `email_templates` |
| Messages | `tab-messages` | `messages` |
| Anti-Spam | `tab-spam` | `antispam` |
| Integrations | `tab-integrations` | `integrations` |
| Canned Responses | `tab-canned` | `tools` |
| Templates | `tab-templates` | `tools` |
| Tools | `tab-tools` | `tools` |

**Send Test Email picker (4.2.3).** The top of the Email Templates tab has `<select id="swh-test-email-template">` (default `admin_new`), filled from `swh_get_email_template_registry()`. The Send Test Email button posts `template` with the nonce to `swh_send_test_email`. The sample uses the saved text, so the help text asks to save first. See `contract-email-templates.md` → Test send.

**Label collision (4.2.1, #599).** `swh_find_label_collision()` checks the statuses and priorities lists on save. If two entries have the same `swh_normalize_label()`, that list is not saved (the earlier value stays), the other settings are, and the redirect carries `swh_notice=label_collision` with the two labels. `swh_render_settings_notices()` shows an error notice naming the pair. The inbox drawer also lists such a label once.

**SLA order notice (4.2.1).** On the General tab, `swh_render_sla_order_notice()` prints `<p class="description swh-sla-order-notice" role="status">` under the SLA fields when both thresholds are above 0 and the warning hours are not less than the breach hours. The hourly check skips warnings in that case. Nothing blocks the save.

10 tabs total. Tabs render as semantic `role="tab"` buttons in a `role="tablist"`; panels are `role="tabpanel"`. Keyboard arrow-key navigation is supported.

The Canned/Templates/Tools group key collision is historical and documented in `config-reference.md`.

### REST-managed sub-keys (do NOT route through the freeform save handler)

A small number of sub-keys live inside grouped settings bags but are **never** written via the multi-form `swh_handle_settings_save()` path. They have a dedicated writer class and (in most cases) a dedicated admin UI surface. The freeform save handler MUST skip these keys — letting an unrelated form post overwrite them would clobber operator state that was set out-of-band.

| Bag.sub-key | Writer | Surface | Notes |
|---|---|---|---|
| `integrations.api_keys` | `SWH\Rest\ApiKeys` (at `simple-wp-helpdesk/src/Rest/ApiKeys.php`) | Integrations tab → REST API keys section (v4.1.0 Phase 6, issue #365 UI half) + REST routes (Phase 2+) | Default `[]`. Entries store bcrypt hashes — see `security-model.md` → "API key authentication" and `data-dictionary.md`. Introduced 4.1.0 Phase 1. |

### API Keys section (Integrations tab)

Lives inside `tab-integrations` and is rendered by `swh_render_api_keys_section()` in `admin/class-settings.php`. The section is **outside** the freeform main settings form — it never POSTs to `swh_handle_settings_save()`. All mutation goes through three admin-AJAX endpoints handled by `SWH\Admin\ApiKeysAjax`:

| Endpoint (`action=`) | Method | Gate | Body | Success payload |
|---|---|---|---|---|
| `swh_api_key_generate` | POST | `check_ajax_referer( 'swh_api_keys', '_nonce' )` + `manage_options` | `label` (1–60), `scope` (`read`\|`write`), `rate_limit` (blank or 1–10000) | `{ plaintext, entry }` — `entry.hash` is stripped by `ApiKeys::generate()` |
| `swh_api_key_revoke` | POST | same gate | `id` matching `^k_<uuid>$` | `{ revoked_at: int }` |
| `swh_api_key_delete` (4.2.3) | POST | same gate | `id` matching `^k_<uuid>$`; the key must already be revoked | `{ deleted: true }` |

Locked error envelope: `{ code, message[, field] }`. Codes: `swh_apikey_bad_nonce`, `swh_apikey_forbidden`, `swh_apikey_label_required`, `swh_apikey_label_too_long`, `swh_apikey_scope_invalid`, `swh_apikey_rate_limit_out_of_range`, `swh_apikey_id_invalid`, `swh_apikey_revoke_failed`, `swh_apikey_delete_failed` (400, "Only revoked keys can be deleted."), `swh_apikey_generate_failed`.

The shared nonce action is `swh_api_keys` (constant: `\SWH\Admin\ApiKeysAjax::NONCE_ACTION`). The nonce field name in the POST body is `_nonce` (constant: `\SWH\Admin\ApiKeysAjax::NONCE_FIELD`). Both are localized to the page via `wp_localize_script` on the `swhApiKeys` global.

**Plaintext lifecycle invariants:**

- The plaintext key is returned ONLY in the `swh_api_key_generate` AJAX response body. It is never server-rendered into any page.
- The browser holds the plaintext in a closure-scoped variable + the modal's readonly input value, and only while the modal is open. Both are wiped on close.
- No write to `localStorage` / `sessionStorage` / `window`.
- Revocation is permanent — `ApiKeys::revoke()` sets `revoked_at` and the row is greyed-out in the table. There is no unrevoke endpoint. From 4.2.3 a revoked row also shows a **Delete** button (`.swh-api-key-delete-btn`, confirmation modal `#swh-apikey-delete-modal`, same keyboard behaviour as the revoke modal) that calls `swh_api_key_delete` through `ApiKeys::delete()`. The server refuses an active key whatever the UI offers. When the last row is deleted the JS re-inserts the "No API keys yet" row. Revoke and delete are unlocked read-modify-write updates of the options row: two administrators acting at the same moment can overwrite each other's change. This is accepted, as for revoke.

**Asset enqueue:** `swh-api-keys.css` + `swh-api-keys.js` (vanilla, no build) load via `swh_api_keys_enqueue()` on hook `helpdesk_ticket_page_swh-settings` only, gated again on `manage_options`. Modal pattern is the **"Shown-once secret modal"** in `component-inventory.md`.

### Outbound webhooks section (Integrations tab)

Added in 4.2.0 (#371 UI, #376). Rendered by `swh_render_webhooks_section()` in `admin/class-webhooks-ui.php`, below the API access audit log. The markup sits inside the Integrations tab, which is inside the main settings form, but the section never posts to `swh_handle_settings_save()`. **Every** input in it, including the readonly secret field in the modal, carries `form="swh-webhooks-form"`. That is an empty anchor form printed after the main form by `swh_render_webhooks_anchor_form()` (only the anchor is outside). So a required webhook field cannot block **Save Changes**, and Enter in any of them cannot submit the main form. A test checks this for every input. The API Keys section does the same with `swh-api-keys-generate-form`.

All changes go through seven admin-AJAX actions handled by `SWH\Admin\WebhooksAjax`. Every one needs nonce action `swh_webhooks` in `_nonce` and `manage_options`. There are no `nopriv` variants.

| Action | Body | Success payload |
|---|---|---|
| `swh_webhook_save` | Create: `label`, `target_url`, `events[]`, `enabled`. Update: `id`, plus any of `label`, `target_url`, `events[]`, `enabled` | `{ created, subscription, ping, warnings[], secret? }`. `secret` only on create |
| `swh_webhook_delete` | `id` | `{ id }` |
| `swh_webhook_regenerate` | `id` | `{ secret, subscription }` |
| `swh_webhook_ping` | `id` | `{ ping, subscription }` |
| `swh_webhook_threshold` | `value` (whole number, 1 to 1000) | `{ threshold }` |
| `swh_webhook_log` | `id` | `{ id, active, limit, deliveries[] }` |
| `swh_webhook_redeliver` | `id`, `delivery` (the delivery's post ID) | `{ outcome: 'queued', message, delivery }` |

Errors use the API Keys envelope `{ code, message, field?, subscription?, retry_after? }`. The extras are flat keys of `data`, next to `code` and `message`, not nested. The 429 also sends a `Retry-After` header with the same number of seconds. Codes: `swh_webhook_bad_nonce`, `_forbidden`, `_id_invalid`, `_not_found`, `_label_invalid`, `_events_invalid`, `_url_invalid_url`, `_url_https_required`, `_url_blocked_address`, `_save_failed`, `_enable_failed`, `_delete_failed`, `_regenerate_failed`, `_threshold_invalid`, `_threshold_failed`, `_nothing_to_save`, `_input_invalid` (a field sent as an array; `field` names it), `_delivery_invalid` (400), `_delivery_not_found` (404), `_redeliver_ping` (409), `_redeliver_pending` (409), `_redeliver_paused` (409), `_redeliver_queue_full` (503), `_redeliver_failed` (500), `_rate_limited` (429, with `retry_after` in seconds). Field errors carry `field`: `label`, `target_url`, `events`, `threshold`, `id` (`_id_invalid`) or `delivery` (`_delivery_invalid`). A failed update (`_save_failed` or `_enable_failed`) also carries `subscription` with the stored state, so the page can show it; the value is `null` when it could not be read. A failed create returns `_save_failed` without `subscription`. No message contains the target URL, which may hold a token.

**Rules the handlers keep:**

- **The secret** is in the create and regenerate responses only. Every other response, and the localized page data, is built from `Subscriptions::redact()`. It is never rendered, logged or put in a data attribute.
- **Network check.** `UrlGuard::check()` runs before every create and before every update that sends `target_url`. A rejected address is a field error on `target_url`. `dns_failure` only adds a warning, because DNS may come up later.
- **A URL edit** (v4.2.3) resets the failure count and adds 1 to `url_epoch` in the state option, so the results of requests still in flight to the old URL are not counted. `auto_paused` is not touched: an auto-pause stays until the admin resumes the webhook. Saving without a change of URL resets nothing. If the state write fails after the list was saved, the admin sees "Could not save the changes." while the new URL is already stored, and saving again with the same URL does not reset the count (the URL no longer differs).
- **Enabling and pausing** go through `Dispatcher::set_enabled()` and nowhere else; `Subscriptions::update()` is never given `enabled`. An update that does not send `enabled` leaves the state alone; the edit form sends it only when the admin changed the box, so a pause or auto-pause since the form opened is not undone. The request is compared with `Subscriptions::is_active()`, so saving the form of an auto-paused webhook with the box unticked keeps it paused, and ticking it resumes it. A new webhook is created with its `enabled` value and the cron event is then synced with `Dispatcher::sync_schedule()`. A `false` from `set_enabled()` is an error; the webhook keeps its old state. Enabling a paused webhook also stores `resumed_at` in its state option (v4.2.2): a delivery stored before that moment is failed as `subscription_paused` whenever it is found, queued or being settled, and never sent. A delivery stored in the same second as the resume is not failed by this `resumed_at` rule (a pause mark or any other failure still can). A plain Pause also marks the non-ping deliveries in flight (`swh_sending`) through `Deliveries::mark_sending_paused()`, so a request that is open when the admin pauses is not counted or announced as an endpoint failure.
- **Saving sends a test.** A create, or an update of `label`, `target_url` or `events`, ends with `Dispatcher::ping()`. A failed test does not undo the save; the row stays **Never delivered** until a delivery succeeds. A request that only changes `enabled` sends nothing.
- **Delete** removes the webhook first, then its deliveries (`Deliveries::delete_for_subscription()`), then syncs the cron event. If the webhook cannot be deleted, its log stays.
- **Threshold** is stored in `swh_webhook_pause_threshold`, not autoloaded. Saving an unchanged value is a success.
- **Cache and duplicates** (v4.2.3). With a persistent object cache, a list read without `$fresh` can be stale until the next write; every decision reads fresh. A list that holds one id twice shows it once (the first entry wins), and a delete removes every entry with the id. With a read-replica plugin (HyperDB, LudicrousDB), a save right after another save can answer “Could not save the webhook”; saving again works. Send reads of `swh_webhook_*` options to the primary database to avoid it.

- **Delivery log** (#375). `swh_webhook_log` returns the newest `WebhooksAjax::LOG_LIMIT` (100) deliveries of one webhook, newest first, from `Deliveries::for_subscription()`, which leaves the body out and primes the meta cache in one query. `WebhooksAjax::present_delivery()` builds each row from a fixed list of fields, never from the stored delivery as a whole, so a field added to a delivery later cannot reach the browser. A row has no body, headers, secret, target URL or ticket ID. Fields: `id`, `delivery_id`, `event`, `status` (`queued`, `sending`, `delivered`, `failed`), `status_label`, `code`, `attempts`, `duration_ms`, `error`, `error_text`, `time`, `time_text`, `next_retry`, `next_retry_text` (queued only), `can_resend`, `resend_blocked` (`''`, `ping`, `pending` or `paused`). Times are in the time zone and format of the site. A known error code becomes a sentence; an unknown one is shown as it is.
- **Resend** (#375). `swh_webhook_redeliver` calls `Dispatcher::redeliver()`, which queues a copy; the next cron run sends it, within about a minute. The server refuses, whatever the browser offers: a test ping, a delivery that is `queued` or `sending` (a second copy would deliver it twice), a delivery of another webhook, and a webhook that is not active. Those refusals come first and do not use up the allowance. Then the limit: 10 per 60 seconds per admin, `RateLimiter` bucket `swh_rl_wh_redeliver_{user_id}`; the 11th is a 429 that says how many seconds to wait. After the call the new delivery is read back: `queued` is a success; a copy stored already failed with `queue_full` is a 503 that says the queue is full. The message depends on where the copy stands when the answer is built, because the cron run can reach it first (HTTP 200, `outcome` is `queued` in every case): `queued` keeps the text above; `sending` says "The copy is being sent now."; `delivered` says "The copy was delivered."; a copy that has already failed says it was queued but has already failed, gives the reason from the same mapper as the log row, and points to the delivery log. A queued answer never says "sent".

**Row status** is one word of four, each with its own shape: Enabled, Paused (switched off), Auto-paused (stopped after the threshold), Never delivered (active, nothing delivered yet). Built by `WebhooksAjax::present()`.

**Asset enqueue:** `swh-webhooks.css` + `swh-webhooks.js` (vanilla, no build) load via `swh_webhooks_enqueue()` on `helpdesk_ticket_page_swh-settings` only, gated on `manage_options`. The rows and strings reach the script through `swh_webhooks_script_data()` on the `swhWebhooks` global. The script draws the table with `textContent`; it has no `innerHTML`. Each webhook is its own `<tbody class="swh-webhook-item">` with a `.swh-webhook-detail` row, hidden until the **Deliveries** button (`aria-expanded`, `aria-controls`) opens it. The log loads when the panel opens, with a loading, an empty and an error state (with **Try again**), and **Refresh** loads it again. After a resend, a test, a pause or a resume the open log is kept in step; a failed reload shows the log's own Try again and does not replace the result of the action. An event that is empty shows a dash, not an empty `<code>`. A webhook that is deleted takes its open log with it.

---

## Multi-form save pattern

The settings page has **three** independent form-submission paths, each with its own nonce. This is a hard invariant — moving fields between paths silently resets them on save.

| Form | Nonce action | Nonce field | Owns |
|---|---|---|---|
| Main settings | `swh_save_settings_action` | `swh_settings_nonce` | All tabs except the Tools tab |
| Tools — retention | `swh_save_tools_action` | `swh_tools_nonce` | `swh_retention_*`, `swh_delete_on_uninstall` |
| Tools — danger zone | `swh_danger_action` | `swh_danger_nonce` | Purge All Tickets, GDPR / Client Data Purge (button: Delete Client Data), Factory Reset (one shared nonce; each action discriminates on its own POST flag) |

Why separate: the Tools tab handles **dangerous** operations (purge, reset). They are intentionally segregated from the main save handler so that an unrelated save can't trigger them, and the danger-zone actions share a single dedicated nonce to keep destructive operations behind a clearly-named action key.

---

## Adding a new setting

Five steps. Skipping any of them is a release blocker.

1. **Add the key + default to `swh_get_defaults()`** in `includes/helpers.php`. Choose a name with the `swh_` prefix.
2. **Document it in `config-reference.md`** — name, type, default, group, where it's used.
3. **Add the field markup** to the appropriate tab in `admin/class-settings.php`. Use semantic `<fieldset>` + `<legend>` for grouped fields. Use the `swh_field()` helper where applicable.
4. **Add the save block** to `swh_handle_settings_save()`. Pick the right form — main or Tools — based on the rules above.
5. **Sanitize and validate.** Every input goes through `sanitize_text_field` / `sanitize_email` / `absint` / `wp_kses_post` as appropriate. No raw `$_POST` writes to options.

The installer's upgrade routine (`swh_upgrade`) reads `swh_get_defaults()` to register any new keys with `add_option`, so existing sites get the new option on plugin update without code changes.

---

## Defaults are the single source of truth

`swh_get_defaults()` returns the canonical list of every option the plugin owns. Used by:

- The installer (registers options on activation + upgrade).
- The factory reset action (`swh_reset_settings()`: deletes every setting, then writes the defaults to the flat options and the `swh_settings_*` groups). It returns false, and writes nothing, when the group names cannot be read or an option is still there after the delete; the handler then redirects with `swh_notice=reset_incomplete`, because the tickets are gone and some settings may be too (a failure while deleting tickets still redirects with `delete_failed`, "your settings were not changed").
- The uninstall routine (4.2.3: after the ticket loop it also deletes the three personal-view user meta keys for every user and every `helpdesk_category` term, before the webhook purge and the settings delete, so a retry keeps the opt-in flag; a term that cannot be deleted is logged by ID and does not stop the uninstall; the factory reset keeps both) (`swh_delete_all_settings()`: deletes every option listed and every `swh_settings_*` group; returns false on a failed read or a leftover option, and uninstall then logs and stops with a message about the settings). The Tools group (`swh_settings_tools`, with `delete_on_uninstall`) and the flat `swh_delete_on_uninstall` go last, and only when every other option is confirmed gone, so a retry of the uninstall (activate, deactivate, delete) still knows it was asked to delete data. A failed factory reset can leave some options deleted and writes no defaults; run it again. Both the factory reset and the uninstall also check `Subscriptions::purge_all()` and `Deliveries::delete_all()` (4.2.1, #586): each is true only when a final count from the database finds nothing left. When either is false, the factory reset redirects with `swh_notice=reset_incomplete` (before it resets the settings) and the uninstall logs and stops with a message about the webhook data, keeping the plugin and the uninstall switch.
- `swh_get_option( $group, $key, $fallback )` and `swh_get_string_option( $key, $fallback )` helpers.

Not adding a new option here means the option will:

- Not be registered on fresh installs.
- Not be reset by Factory Reset.
- Not be cleaned up on uninstall.
- Survive plugin removal as orphan data.

---

## Anti-spam conditional rendering

The Anti-Spam tab conditionally shows rows based on the selected method:

- `recaptcha` → show site/secret keys, type radio (v2 / Enterprise).
- `recaptcha` + Enterprise → additionally show project ID, API key, threshold.
- `turnstile` → show site/secret keys.

This is implemented via inline JS that toggles `style.display` on rows with `.swh-recaptcha-row`, `.swh-recaptcha-enterprise-row`, `.swh-recaptcha-v2-row`, `.swh-turnstile-row` classes. State is rebuilt on every change of `swh_spam_method` or `swh_recaptcha_type`.

Servers-side, irrelevant fields are still **read and stored** — they're just hidden. This avoids the "saved-then-lost" antipattern.

---

## Save flow

1. POST hits `swh_handle_settings_save()`.
2. Capability check: `current_user_can( 'manage_options' )`.
3. Nonce check: appropriate to the form. Failed → redirect with error notice.
4. Each save block reads `$_POST`, sanitizes, calls `update_option` (or `swh_set_option` for grouped keys).
5. Redirect with `?swh_notice=saved` → triggers the toast on page load. The URL param is removed via `history.replaceState` so a refresh doesn't re-trigger.

---

## Toast notifications

Globally available on any page that loads `swh-admin.js`:

```js
swhToast( message, type = 'success', duration = 4000 /* success and info only; warning and error stay until dismissed */ )
```

| Param | Type | Notes |
|---|---|---|
| `message` | string | Text to display |
| `type` | `'success'` \| `'error'` \| `'info'` \| `'warning'` | Visual variant. A success that carries warnings is shown as `'warning'`, not `'error'` (4.2.3) |
| `duration` | number | ms; defaults to 4000, or 8000 for `'warning'` |

Auto-dismisses, dismissable via the × button, slides in from bottom-right. Used for save confirmations, Send Test Email feedback, and reset operations.

---

## Tools tab — the danger zone

Three actions, each behind a confirmation dialog, all sharing the `swh_danger_action` nonce (discriminated by the per-action POST flag — `swh_purge_tickets`, `swh_gdpr_delete`, `swh_factory_reset`):

| Action | Effect |
|---|---|
| Purge All Tickets | Deletes every ticket, attachment, and reply, in every post status including Trash. No recovery. |
| GDPR / Client Data Purge (button: Delete Client Data) | Deletes all tickets, replies, and files of one client email address, in every post status including Trash. The address must match exactly, except for upper and lower case. The notice shows the number of tickets deleted. When files could not be deleted, the notice says so and does not claim that all files are gone (`swh_render_settings_notices()`). |
| Factory Reset | Does what Purge All Tickets does, then deletes every setting (API keys, inbound secret and shared views included) and restores the defaults. |

Each requires `manage_options`. Each must be approved by the user in the operator UI via a JS confirm prompt before the form submits.

---

## Invariants

1. **Two forms, two nonces.** Don't merge them.
2. **Defaults are sole source.** Every option appears in `swh_get_defaults()`.
3. **`manage_options` capability check** runs before any save.
4. **Sanitize at the boundary** — never trust `$_POST`.
5. **Toast is the universal save feedback** — no inline "Settings saved" banners.
6. **Tab markup is semantic** — `role="tablist"`, `role="tab"`, `role="tabpanel"`, arrow-key nav.
7. **Conditional rows still save.** Hiding ≠ ignoring on POST.

---

## What integrators may rely on

- The `swh_save_settings_action` + `swh_save_tools_action` nonce action names within v4.x.
- The `swh_get_defaults()` shape (associative array, top-level keys).
- The `manage_options` capability gate.

## What integrators may NOT rely on

- The DOM structure of individual tab markup (we may rework with React in a future major).
- The inline conditional-row JS (private impl detail).
- The specific class names like `.swh-recaptcha-enterprise-row`.

---

## Routing

| Touching … | Read also |
|---|---|
| Add a setting | This doc + `config-reference.md` + `data-dictionary.md` + `i18n.md` (label) |
| Add a tab | This doc + `design-guide.md` + `accessibility.md` (tablist semantics) |
| Touch the save handler | This doc + `security-model.md` (nonce + sanitisation) |
| Touch the toast | `component-inventory.md` + this doc |
| Add a dangerous action | This doc + `security-model.md` (capability + confirmation) |

## Restrict technicians to assigned tickets

**Settings migration and upgrade steps (4.2.1).** `\SWH\Settings\Migration::run()` runs on `plugins_loaded` priority 5 and tracks itself with `swh_settings_version`. It no longer writes `swh_db_version`. A site with no `swh_settings_version` and a `swh_db_version` of `4.1.0` or later is marked as migrated and the migration is not re-run, so values saved since are kept. `swh_run_upgrade_routine()` owns `swh_db_version`: it advances only after its steps ran and `swh_ensure_cron_events()` returned true. The 4.0.2 assignee step is guarded by the flag `swh_assignee_merge_v1`, so a site that updated past 4.0.2 without it gets it once. Factory reset and uninstall delete both new options.

The Assignment & Routing checkbox `swh_restrict_to_assigned` is stored as `swh_settings_routing[restrict_to_assigned]` (`yes`/`no`; the legacy flat key is mirrored). Since 4.2.0 it covers the staff surfaces, not only the classic list. The client portal's "My Tickets" queries (`swh_portal_query`) are exempt: a restricted technician whose email is a ticket's requester sees it there while it is open. See `security-model.md` and `includes/ticket-access.php`. A save that leaves the box unticked stores `no`. Readers must use `swh_get_option( 'routing', 'restrict_to_assigned', 'no' )` (through `swh_is_restricted_to_assigned()`), not the flat key.
