# ADR-0007: Store webhook deliveries as private posts

- **Status:** Accepted
- **Date:** 2026-12-16
- **Deciders:** Sean Mousseau

## Context

Outbound webhooks (v4.2.0, #373) need a queue that survives a crash, a delivery log, and a list of failures. [ADR-0001](0001-no-custom-db-tables.md) rules out a custom table, and with it Action Scheduler. Several processes write at once: web requests add deliveries while cron runs claim them.

## Decision

Each delivery is one `swh_webhook_delivery` post whose parent is the ticket. Its post status is its place in the queue: `swh_queued`, `swh_sending`, `swh_delivered` or `swh_failed`. The JSON body is base64 in `post_content`. Everything else is post meta.

Status changes are single `UPDATE` statements that name the expected status, so only one process can claim a delivery. `Deliveries` reads and writes these rows with prepared SQL, except for the first insert, which uses `wp_insert_post()`.

## Consequences

### Costs

- Deliveries share `wp_posts` with site content. Limits keep this small: 1,000 queued across the site, 100 finished per subscription. Above 1,000, each subscription may still queue its equal share, so the total stays at about 2,000 at most.
- Base64 makes a stored body a third larger. WordPress would otherwise strip its backslashes and could strip its HTML.
- Bodies hold personal data from tickets. Deleting a ticket must delete its deliveries.
- Direct SQL skips post hooks, so other plugins do not see status changes or deletions.

### Benefits

- Concurrent writes are safe without locks.
- One record serves as queue entry, log line and failure.
- The parent link makes cleanup by ticket one query.
- Uninstall works without registered post types.

## Alternatives considered

- **One array in `wp_options`.** Rejected. Concurrent writes lose deliveries, and every change rewrites the whole list.
- **One option per delivery.** Rejected. Due retries, trimming and ticket cleanup would all need pattern matching on option names.
- **Comments on the ticket.** Rejected. Every reply query would have to exclude them.

## See also

- `data-dictionary.md` — statuses and meta keys.
- `security-model.md` — who can reach a delivery.
