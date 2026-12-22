---
title: Hooks Reference
nav_order: 1
parent: Development Guide
---

# Hooks Reference

Simple WP Helpdesk exposes the following WordPress filters and actions for customization. All hooks use the `swh_` prefix.

---

## Filters

> ⚠️ **All filters on this page except `swh_sla_open_statuses` and `swh_webhook_allowed_hosts` are deprecated as of v4.0** and continue to fire only for back-compatibility (they emit `_doing_it_wrong` notices under `WP_DEBUG`). They still work in v4.2. Earliest scheduled removal: **v5.0**. New integrations should subscribe to **action hooks** (next section) and watch the [Deprecation Policy](developer/deprecations) for replacements as they land. If you're already hooked into one of these filters, please open a feature request describing your use case so we can shape the right replacement before removal.

### `swh_ticket_statuses`

Modify the array of available ticket statuses.

```php
add_filter( 'swh_ticket_statuses', function( array $statuses ): array {
    $statuses[] = 'Waiting on Client';
    return $statuses;
} );
```

**Parameters:** `$statuses` (array) — the current list of status strings.

---

### `swh_ticket_priorities`

Modify the array of available ticket priorities.

```php
add_filter( 'swh_ticket_priorities', function( array $priorities ): array {
    $priorities[] = 'Critical';
    return $priorities;
} );
```

**Parameters:** `$priorities` (array) — the current list of priority strings.

---

### `swh_allowed_file_types`

Modify the array of allowed file extensions for ticket attachments.

```php
add_filter( 'swh_allowed_file_types', function( array $types ): array {
    $types[] = 'zip';
    $types[] = 'csv';
    return $types;
} );
```

**Parameters:** `$types` (array) — default: `['jpg', 'jpeg', 'jpe', 'png', 'gif', 'pdf', 'doc', 'docx', 'txt']`.

---

### `swh_submission_data`

Filter the ticket data array immediately before the ticket post is created. Use this to add extra meta, override fields, or integrate with other plugins.

```php
add_filter( 'swh_submission_data', function( array $data ): array {
    // Add a custom meta value derived from the submission
    $data['my_extra_field'] = 'value';
    return $data;
} );
```

**Parameters:** `$data` (array) — associative array of ticket fields (name, email, title, message, priority, status, etc.).

---

### `swh_parse_template`

Filter the fully rendered email template string after all placeholders have been replaced.

```php
add_filter( 'swh_parse_template', function( string $template, array $data ): string {
    return str_replace( '{site_name}', get_bloginfo( 'name' ), $template );
}, 10, 2 );
```

**Parameters:** `$template` (string) — the rendered template; `$data` (array) — the placeholder data used during rendering.

---

### `swh_email_headers`

Modify the email headers array before any outgoing message is sent. Use this to add Reply-To, CC, or custom headers.

```php
add_filter( 'swh_email_headers', function( array $headers, string $to, string $subject ): array {
    $headers[] = 'Reply-To: support@example.com';
    return $headers;
}, 10, 3 );
```

**Parameters:** `$headers` (array), `$to` (string), `$subject` (string).

---

### `swh_autoclose_threshold`

Override the number of days after "Resolved" status before a ticket is automatically closed. Return `0` to disable auto-close entirely.

```php
add_filter( 'swh_autoclose_threshold', function( int $days ): int {
    return 7; // override to 7 days regardless of the Settings value
} );
```

**Parameters:** `$days` (int) — the value from Settings → General → Auto-Close Days.

---

### `swh_rate_limit_ttl`

Override the rate limit cooldown period (in seconds) for a specific action.

```php
add_filter( 'swh_rate_limit_ttl', function( int $ttl, string $action ): int {
    if ( 'submit' === $action ) {
        return 60; // 60-second cooldown for new ticket submissions
    }
    return $ttl;
}, 10, 2 );
```

**Parameters:** `$ttl` (int) — default TTL in seconds; `$action` (string) — the action key (e.g. `'submit'`, `'portal_reply_'`, `'portal_close_'`, `'portal_reopen_'`).

---

### `swh_sla_open_statuses`

Modify the list of statuses considered "open" for SLA breach calculations. Tickets in any of these statuses are checked against the warn/breach thresholds by the hourly cron.

```php
add_filter( 'swh_sla_open_statuses', function( array $statuses ): array {
    // Remove 'In Progress' from SLA tracking
    return array_diff( $statuses, array( 'In Progress' ) );
} );
```

**Parameters:** `$open_statuses` (array) — the current list of open status strings.

---

### `swh_webhook_allowed_hosts`

*Since 4.2.0.* Let outbound webhooks reach specific hosts over plain HTTP or at a private address. By default, webhooks only go to HTTPS URLs on public addresses.

```php
add_filter( 'swh_webhook_allowed_hosts', function( array $hosts ): array {
    $hosts[] = 'automation.internal'; // A receiver on the private network.
    return $hosts;
} );
```

**Parameters:** `$hosts` (array) — hostnames or IP addresses. Default empty.

Each entry matches one host exactly. Subdomains, wildcards and CIDR blocks are not supported, so `automation.internal` does not allow `api.automation.internal`. An IPv6 address may be written in any form, with or without brackets. Every port on the host is allowed.

> ⚠️ Anyone who can manage webhooks can make your server send requests to these hosts. Add only hosts you control.

### `swh_file_search_dirs`

*Since 4.2.3.* Add an uploads folder where older ticket files can still be found, for example after you moved the uploads folder.

```php
add_filter( 'swh_file_search_dirs', function( array $dirs ): array {
    $dirs[] = '/var/www/old-uploads'; // Holds a swh-helpdesk/ folder.
    return $dirs;
} );
```

**Parameters:** `$dirs` (array) — uploads folders, the current one first. Each folder must contain a `swh-helpdesk/` folder. A file is served only from inside that folder. A later folder is used only when the file does not exist in the earlier ones.

### `swh_ticket_write_transactions`

*Since 4.2.3.* Turn off the database transaction that saves a ticket edit and its new version together. It is on by default and only used when the ticket tables are InnoDB, so most sites never need this. Turn it off if your host's database cannot take the extra locking and you see edits fail with a database error. Off, the claim is taken first and the writes follow it, each stored on its own (the 4.2.2 order). A write that fails is still reported as a failure (a `500`), and the writes made before the error are kept.

```php
add_filter( 'swh_ticket_write_transactions', '__return_false' );
```

**Parameters:** `$use` (bool) — default `true`; `$ticket_id` (int) — the ticket being saved.

With the filter off, a reader can briefly see the new version before the new field values, as in 4.2.2.

Inside the transaction, a tag change holds the shared term-count rows until COMMIT, so two tag edits on different tickets at the same moment can deadlock. The save is rolled back and answered as a server error (`503`, or `server_error` in a bulk action). Saving again works, and no data is lost.

A listener that throws from one of the four deferred hooks (`swh_ticket_status_changed`, `swh_ticket_closed`, `swh_ticket_reopened`, `swh_ticket_assigned`) throws after the change is stored. Since 4.3.0 the other queued hooks still run, the error is logged once (ticket ID, exception class, file and line), and REST (`swh/v1`), the drawer and bulk actions answer success for the stored change. Callbacks left on the same action as the failing one are still skipped, as for any WordPress action, so catch your own errors. Outside REST, PHP code that writes through `TicketTransaction::run()` receives `SWH\Concurrency\HookFailedAfterCommit` (a `RuntimeException`; `getPrevious()` is your exception).

---

## Actions

All actions follow WordPress conventions: register with `add_action()`, use the documented signature, and treat the action as fire-and-forget (return values are ignored).

### `swh_pre_ticket_create`

*Since 2.1.0.*

Fires immediately before a new ticket is inserted, after submission data has been sanitized and the `swh_submission_data` filter has run. Use this to validate or reject submissions before they hit the database.

```php
add_action( 'swh_pre_ticket_create', function ( array $data ) {
    if ( str_contains( strtolower( $data['title'] ?? '' ), 'http://' ) ) {
        wp_die( 'Links in titles are not permitted.', 'Submission blocked', array( 'response' => 400 ) );
    }
}, 10, 1 );
```

**Args:** `$data` (array) — sanitized submission fields: `name`, `email`, `title`, `message`, `priority`, `status`.

---

### `swh_ticket_created`

*Since 2.1.0. Fires for every source since 4.2.0.*

Fires once for each new ticket, whether it comes from the public form, the wp-admin editor or `POST /swh/v1/tickets`. It fires after the ticket's identity (UID, portal token) and default status and priority are saved. For the public form it also fires after attachments are stored, assignment rules applied and confirmation emails sent.

Before 4.2.0 only the public form fired it. Listeners now also receive admin-created and REST-created tickets. A ticket that was created through REST in v4.1 and is saved in wp-admin for the first time does not fire it.

A ticket that is first saved as a **draft** in wp-admin fires `swh_ticket_created` (and sends the `ticket.created` webhook) at that first save, not when it is published later. Publishing the draft fires nothing more.

A REST create that is rolled back because a field was invalid fires nothing.

```php
add_action( 'swh_ticket_created', function ( int $ticket_id, array $data ) {
    my_crm_create_ticket( $ticket_id, $data['email'], $data['title'] );
}, 10, 2 );
```

**Args:** `$ticket_id` (int) — the new ticket post ID; `$data` (array) — ticket data with these keys:

| Key | Value |
|---|---|
| `name`, `email`, `title`, `message` | Client name, client email, subject and body. |
| `status`, `priority` | The saved values. |
| `ticket_id` | The ticket UID (`TKT-0042`), not the post ID. |
| `ticket_url` | The client portal link, or an empty string when none can be built. |
| `admin_url` | The wp-admin link to the ticket. |

Tickets from the public form pass the submission data as before, so extra keys added by `swh_submission_data` are still present.

---

### `swh_ticket_replied`

*Since 3.7.0.*

Fires after a `helpdesk_reply` comment is inserted on a ticket. Triggered for staff replies, client replies, inbound-email replies, and system-generated comments. The `$is_staff_reply` argument is `true` only when the comment author has the `edit_post` capability on the ticket.

```php
add_action( 'swh_ticket_replied', function ( int $ticket_id, int $comment_id, bool $is_staff_reply ) {
    if ( $is_staff_reply ) {
        return;
    }
    // Notify Slack on client replies only.
    my_slack_notify( $ticket_id );
}, 10, 3 );
```

**Args:** `$ticket_id` (int), `$comment_id` (int), `$is_staff_reply` (bool).

*Since 4.3.0* an inbound-email reply already has its files when the hook fires: the URLs are in the `_attachments` comment meta, and the original names in `_swh_reply_orignames`. The ticket's last activity time and version are also updated before the hook.

---

### `swh_ticket_status_changed`

*Since 3.7.0.*

Fires whenever a ticket's `_ticket_status` changes to a different value. Does **not** fire on initial ticket creation (use `swh_ticket_created`) or on no-op writes. In a versioned write these fire after the whole change is stored, and see every field of it (the one exception is the inbox drawer's reply with Mark resolved, which still fires them during the write). A listener that changes the same ticket from one of these hooks does not raise its version; a client that already holds the new version can overwrite that change.

```php
add_action( 'swh_ticket_status_changed', function ( int $ticket_id, string $old_status, string $new_status ) {
    my_crm_set_ticket_status( $ticket_id, $new_status );
}, 10, 3 );
```

**Args:** `$ticket_id` (int), `$old_status` (string), `$new_status` (string).

> Always mutate `_ticket_status` via `swh_set_ticket_status()` — direct `update_post_meta()` bypasses this hook.

---

### `swh_ticket_closed`

*Since 3.7.0.*

Fires after `swh_ticket_status_changed` when the transition takes the ticket into the configured closed status. In a versioned write these fire after the whole change is stored, and see every field of it (the one exception is the inbox drawer's reply with Mark resolved, which still fires them during the write). A listener that changes the same ticket from one of these hooks does not raise its version; a client that already holds the new version can overwrite that change.

```php
add_action( 'swh_ticket_closed', function ( int $ticket_id, string $previous_status ) {
    pagerduty_resolve_incident( get_post_meta( $ticket_id, '_pagerduty_incident_id', true ) );
}, 10, 2 );
```

**Args:** `$ticket_id` (int), `$previous_status` (string).

---

### `swh_ticket_reopened`

*Since 3.7.0.*

Fires after `swh_ticket_status_changed` when the transition takes the ticket from closed back into any non-closed status. In a versioned write these fire after the whole change is stored, and see every field of it (the one exception is the inbox drawer's reply with Mark resolved, which still fires them during the write). A listener that changes the same ticket from one of these hooks does not raise its version; a client that already holds the new version can overwrite that change.

```php
add_action( 'swh_ticket_reopened', function ( int $ticket_id, string $previous_status ) {
    pagerduty_trigger_incident_from_ticket( $ticket_id );
}, 10, 2 );
```

**Args:** `$ticket_id` (int), `$previous_status` (string).

---

### `swh_ticket_assigned`

*Since 3.7.0.*

Fires whenever `_ticket_assigned_to` changes. Does **not** fire on `0 → 0`. Fires on `0 → user`, `user → 0`, and `userA → userB`. In a versioned write these fire after the whole change is stored, and see every field of it (the one exception is the inbox drawer's reply with Mark resolved, which still fires them during the write). A listener that changes the same ticket from one of these hooks does not raise its version; a client that already holds the new version can overwrite that change.

```php
add_action( 'swh_ticket_assigned', function ( int $ticket_id, int $old_user_id, int $new_user_id ) {
    if ( $new_user_id > 0 ) {
        my_slack_dm_user( $new_user_id, $ticket_id );
    }
}, 10, 3 );
```

**Args:** `$ticket_id` (int), `$old_user_id` (int, 0 if unassigned), `$new_user_id` (int, 0 if unassigned).

---

### `swh_sla_breached`

*Since 3.7.0.*

Fires the first time a ticket transitions to SLA breach state during the hourly `swh_sla_check_event` cron run. Will not fire again on subsequent runs for the same ticket unless the breach flag is manually cleared.

```php
add_action( 'swh_sla_breached', function ( int $ticket_id, int $minutes_over ) {
    pagerduty_trigger_incident( sprintf( 'Ticket %d is %d minutes over SLA.', $ticket_id, $minutes_over ) );
}, 10, 2 );
```

**Args:** `$ticket_id` (int), `$minutes_over` (int).

---

### `swh_csat_submitted`

*Since 3.7.0.*

Fires after a client successfully submits a CSAT rating via the post-close prompt. It fires once per closure: a ticket that is already rated refuses a second rating (HTTP 409) and the hook does not fire again. Reopening the ticket clears the rating, so the next close can be rated and fires it again.

```php
add_action( 'swh_csat_submitted', function ( int $ticket_id, int $rating ) {
    metrics_warehouse_record_event( 'helpdesk.csat', array(
        'ticket_id' => $ticket_id,
        'rating'    => $rating,
    ) );
}, 10, 2 );
```

**Args:** `$ticket_id` (int), `$rating` (int, 1–5).

---

### `swh_webhook_failed`

*Since 4.2.0.*

Fires when one outbound webhook delivery fails for good. It does not mean the endpoint is down or the webhook is paused: a later delivery to the same webhook can succeed, and a webhook is auto-paused separately, after the failure threshold. It does not fire for a delivery failed because its webhook was paused, including one paused while the request was in flight. It does not fire for test pings. A receiver can be fine for most events and fail one. An auto-pause fails the other queued deliveries as `subscription_paused` without firing this action. To watch an endpoint, count failures over time or read the delivery log.

```php
add_action( 'swh_webhook_failed', function ( string $delivery_id, string $subscription_id, string $event, string $reason ) {
    error_log( sprintf( 'Webhook %s: %s was not delivered (%s).', $subscription_id, $event, $reason ) );
}, 10, 4 );
```

**Args:** `$delivery_id` (string, UUID of the delivery, as sent in the `X-SWH-Delivery-ID` header), `$subscription_id` (string, UUID of the webhook), `$event` (string, for example `ticket.created`), `$reason` (string, a short code). It fires at most once per delivery, after the last attempt, not for every attempt. If PHP stops just after the failure was stored, it does not fire.

| Reason | Meaning |
|---|---|
| `http_404`, `http_503` and so on | The status of the last answer |
| `dns_failure`, `curl_error_28` and similar | The receiver could not be reached |
| `blocked_address`, `https_required`, `invalid_url` | The URL is not allowed |
| `queue_full` | 1,000 deliveries were already waiting, and this webhook had its equal share of them |
| `interrupted` | PHP stopped during the last attempt |
| `exception` | Code of another plugin threw an exception during the last attempt |
| `invalid_body`, `invalid_delivery` | The stored delivery is damaged |

More reasons may be added. Treat an unknown one as a failure.

---

## Stability policy

These hook signatures are public API and will not change within the v4.x line. Removal or signature changes follow the [Deprecation Policy](developer/deprecations): a two-minor-release deprecation window before removal.
