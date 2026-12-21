# Contract: Scheduled Work (Cron)

Every recurring job the plugin runs, what it does, what it touches, and how it's tested. Cron is invisible — this doc is how you avoid breaking it accidentally.

> Touch this contract before adding, removing, or changing the offset of a scheduled job.

---

## Job inventory

Four jobs are registered by `swh_ensure_cron_events()` (`simple-wp-helpdesk/includes/class-installer.php`), which `swh_activate()` calls and which the version-gated part of `swh_run_upgrade_routine()` calls too, so a site that was never reactivated still gets them. It returns true only when every event is scheduled afterwards; if one cannot be scheduled, the upgrade routine leaves `swh_db_version` unchanged and the next admin request tries again (4.2.1). They are cleared in `swh_deactivate()`. They run **hourly**, offset by 30 minutes from each other so they don't all fire in the same tick. The fifth, the webhook sender, runs **every minute** and is scheduled on demand. The sixth, the ticket version backfill (4.2.3), is a single event that reschedules itself until it finishes (see below).

| Hook | First-fire offset | Handler | Purpose |
|---|---|---|---|
| `swh_autoclose_event` | `time()` (immediate) | `swh_process_autoclose()` | Closes `Resolved` tickets after N days of inactivity |
| `swh_retention_tickets_event` | `time() + 1800` (+30 min) | `swh_process_retention_tickets()` | Deletes tickets inactive for N days |
| `swh_retention_attachments_event` | `time() + 3600` (+60 min) | `swh_process_retention_attachments()` | Deletes physical files older than N days |
| `swh_sla_check_event` | `time() + 5400` (+90 min) | `swh_process_sla_check()` | Flags tickets exceeding SLA warn / breach thresholds |
| `swh_webhook_dispatch` (v4.2.0) | Immediate, when a webhook is enabled | `SWH\Webhooks\Dispatcher::run()` | Sends queued webhook deliveries |
| `swh_seed_missing_versions` (v4.2.3) | Single event, scheduled by `swh_run_upgrade_routine()` while `swh_version_seeded_v1` is unset | `swh_process_seed_missing_versions()` | Seeds `_swh_version` = 1 on tickets that have no row, 1,000 per run |

The staggered offsets are deliberate. Don't change them without recomputing collisions.

---

## Auto-close — `swh_autoclose_event`

**Trigger:** hourly cron.

**Inputs:**
- `swh_autoclose_days` setting (0 = disabled).
- `swh_resolved_status` / `swh_closed_status` settings.

**Behavior:**
1. If `swh_autoclose_days <= 0`, exit.
2. Query `helpdesk_ticket` posts with `_ticket_status = swh_resolved_status` AND `_resolved_timestamp <= now − N × 86400`. Tickets without a `_resolved_timestamp` (legacy) are not auto-closed.
3. For each match: `swh_set_ticket_status( $ticket_id, $closed_status )`.
4. Send the client auto-close notification (`swh_em_user_autoclose_*`). **There is no separate admin auto-close template** — admins receive the standard `swh_ticket_closed` action signal instead.

**Batching:** capped at **2 tickets per tick** (intentionally conservative). Remaining tickets caught on subsequent hours.

**Hooks fired:** `swh_ticket_status_changed`, `swh_ticket_closed` (via `swh_set_ticket_status`).

**Failure modes:**
- Disabled (`days = 0`) → no-op.
- Status label mismatch (operator renamed but settings out of sync) → no tickets match; logs nothing.
- `wp_query` returns 0 → no-op.

---

## Ticket retention — `swh_retention_tickets_event`

**Trigger:** hourly cron, +30 min from auto-close.

**Inputs:**
- `swh_retention_tickets_days` setting (0 = disabled).

**Behavior:**
1. If `days <= 0`, exit.
2. Find one `helpdesk_ticket` that was last modified **and** got its last reply or note more than N days ago. Notes from attachment retention (`_swh_retention_note`) do not count as activity. A note whose marker cannot be stored is deleted, logged by comment ID and not announced. **No status filter is applied.** Every post status counts, Trash and auto-drafts included (`swh_find_ticket_ids_in_any_status()`), and open tickets that have been inactive long enough will also be deleted. Operators must set `swh_retention_tickets_days` to a value high enough that this matches their policy.
3. Delete the ticket, all its comments, and its files (`swh_delete_ticket_and_files()`). Files that something else uses stay; see `contract-file-uploads.md`.
4. Bypass trash (force delete).

**Batching:** **1 ticket per tick.** Intentionally conservative — each deletion involves several filesystem ops and a deep WP cleanup.

**Hooks fired:** standard WP `deleted_post`, `delete_attachment`. No SWH-specific delete hook today (potential roadmap item).

**Safety:**
- Files are deleted only through `swh_delete_ticket_file()`; see "Which files are deleted" in `contract-file-uploads.md`.
- The files of the ticket are checked before any is deleted. A database error while checking stops the job, logs it, and releases its lock. The ticket and all its files stay, and the next run tries again.
- Just before the deletion the job asks again whether the ticket is still old and without a reply (`swh_find_ticket_ids_in_any_status()` with the same two conditions and `id`). A ticket that got a reply in the meantime is kept.
- If a file cannot be deleted, the ticket is deleted anyway and the job logs `a file of a deleted ticket could not be deleted or read`. The file stays in the uploads folder. If `wp_delete_post()` does not return the post, the job stops and logs it; a hook that cancels the deletion therefore makes it stop on the same lowest-ID ticket every run, after that ticket's files are gone.

---

## Attachment retention — `swh_retention_attachments_event`

**Trigger:** hourly cron, +60 min from auto-close.

**Inputs:**
- `swh_retention_attachments_days` setting (0 = disabled).

**Behavior:**
1. If `days <= 0`, exit.
2. Find **one ticket** with root-level attachments (`_ticket_attachments` meta) last modified more than N days ago, and **one reply** with attachments (`_attachments` comment meta) older than N days. Tickets in every post status count, Trash and auto-drafts included.
3. Delete each file with `swh_delete_ticket_file()`, then clear the matching meta keys. A file that a newer ticket or reply also uses, or that belongs to the Media Library, stays on disk; only the reference goes. Exception: a pre-1.0 ticket's `_ticket_attachment_id` item is deleted from the Media Library unless it is attached to another post or another ticket or reply links to its file. The check does not see another pre-1.0 ticket that points at the same item.
4. Add a "System Maintenance" internal note for the ticket or the reply (`swh_add_retention_note()`). **The text of a reply is never changed:** under cron, `wp_update_comment()` strips HTML and backslashes from it.

**Batching:** **1 ticket and 1 comment per tick.** The job walks the dataset slowly to avoid timeouts; a backlog catches up over many ticks.

**Safety:** same file rules as ticket retention. On a database error the job stops, logs it, and releases its lock. The ticket or reply still lists its files, so the next run tries again. If a file cannot be deleted (`swh_delete_ticket_file()` returns false, or the pre-1.0 item is not deleted), the job logs the ticket or reply ID once (`could not be deleted; retention will try again in a day`). The ticket or reply keeps all its references and gets no note, and is parked: `_swh_retention_retry_after` holds a Unix time one day ahead, and the selection queries skip a row until then. The job goes on to the next ticket or reply in the same run (up to five tries per run), so one undeletable file does not stop retention for the others. After the day the row is tried again; the marker is removed when its files are gone. If `delete_post_meta()` fails for a key, the ticket's file step stops without a log and the job goes on to reply cleanup. Earlier keys of that ticket may already be cleared, and the files that were eligible may already be deleted, including a pre-1.0 `_ticket_attachment_id` Media Library item; other shared and Media Library files stay. **Parked rows fail closed (v4.2.1):** when a parked row's list is cut to the files that are still on disk (`swh_keep_only_failed_files()`), a freed name is no longer listed. If that write fails, the old list may still name a deleted file whose name another ticket's upload has taken. So the client token path (`swh_ticket_has_file()` without the staff flag, and merged grants) treats a ticket with `_swh_retention_retry_after` post meta, and a reply with `_swh_retention_retry_after` comment meta, as owning no file. Staff access is unchanged.

**Write-ahead marker (v4.2.1):** before it deletes the first file of a ticket or reply, the job writes `_swh_retention_retry_after` (value `0`, so the row stays selectable in this run) and checks the write. If the write fails, nothing is deleted and the ID is logged. The marker now means "purge in progress or parked". It is set to one day ahead when a file cannot be deleted or a database error stops the job (a failed update leaves the earlier marker, which still hides the files), and it is removed only after the attachment keys are cleared. While it exists, the client token path and the REST attachment route (for callers who are not logged-in staff) open none of the row's files. A ticket's client files, including those of its replies, therefore stay hidden while the ticket is parked or being purged; a reply's marker hides only that reply's files.

**Orphan markers (v4.2.1):** a failed marker delete is logged by ID. At the start of each run, `swh_clear_orphan_retention_markers()` removes a marker (up to 10 tickets and 10 replies) that is due (`<=` now) and whose row has no attachment key left, since the purge queries need a key to select a row. A marker in the future is left alone. **Cannot starve (v4.2.2):** the sweep reads each table in `meta_id` order, 10 rows per run, and logs the ticket or reply ID when a delete fails. When a batch is full, the transient `swh_orphan_marker_cursor` (one day) keeps the last `meta_id` of each table, and the next run starts after it, so ten markers that cannot be deleted do not keep later ones from being cleared. The transient only gates work; it is not a lock. A short batch removes it, so a failed row is tried again from the start. **Failed trims (v4.2.2):** when `swh_keep_only_failed_files()` returns false, the caller still parks the row one day ahead, logs the ID (never a file name) and never removes the marker. A failed trim writes one log line (`swh_keep_only_failed_files()` logs it; the park step adds only the `could not be deleted` line and a failed retry-time write). If the park write also fails, the marker written before the purge (`0`) stays and the files stay hidden from clients. A failed key delete leaves the marker as well. Technicians who may open a ticket (staff path, merged grants included) are not affected by the marker.

**Damaged lists (4.2.3):** when a stored attachment list cannot be read (`$damaged`), the job removes it, adds the "damaged" note and records the ticket in the option `swh_damaged_attachment_lists` (`swh_record_damaged_attachment_list()`: `{ticket_id, at, deleted:false}`, 50 newest, one entry per ticket). Site Health shows the entry until the ticket's lists read fine again; an entry whose list retention removed has nothing left to re-read and expires after 90 days; an entry whose list is still damaged stays. Read paths never write the option. See `contract-file-uploads.md`.

**Difference from ticket retention:** this deletes binaries only; ticket retention deletes the whole ticket. Operators can run both with different thresholds (e.g. wipe binaries after 30 days, wipe tickets after 365).

---

## SLA check — `swh_sla_check_event`

**Trigger:** hourly cron, +90 min from auto-close.

**Inputs:**
- `swh_sla_warn_hours` setting (0 = disabled).
- `swh_sla_breach_hours` setting (0 = disabled).
- `swh_sla_open_statuses` filter — default is the literal list `['Open', 'In Progress', 'Pending']`. **Custom statuses are not included unless the operator (or an integrator) extends this list via the filter.**

**Behavior:**
1. If both warn and breach are 0, exit.
2. Take the lock, then run two passes. Each has its own query, `swh_sla_find_tickets()`: open tickets (status in `swh_sla_open_statuses`) created before a UTC time (`post_date_gmt`, so a site east of UTC is not late), oldest first.
3. **Breach pass** (only when breach hours > 0): tickets older than the breach time that are not yet `breach`, whatever their level. Warned tickets are included. Each one gets `_ticket_sla_status = breach`.
4. **Warning pass** (only when warn hours > 0 and either breach is off or warn hours < breach hours): tickets older than the warn time with no `_ticket_sla_status` yet. Each one gets `warn`. Warned tickets cannot fill this batch. The breach pass runs first, so a ticket that just breached is not warned. When warn hours are not less than breach hours the warning pass is skipped, no `warn` level is stored, and the settings screen shows a notice (`.swh-sla-order-notice`). The breach still arrives at the breach time.
   - **absent** (under both limits — no meta is written)
   - `warn` (between warn and breach)
   - `breach` (above breach threshold)
5. A breach counts only after the `breach` level is stored: if `update_post_meta()` returns `false`, the job logs `SLA level of ticket N could not be stored.` and moves on, with no event, no digest line and no count. The next run tries again. A ticket already at `breach` is skipped even if the query returns it.
6. On first transition into `breach`, fire `swh_sla_breached( $ticket_id, $minutes_over )`. Subsequent ticks for the same ticket do not re-fire.
7. Aggregate a digest of breached tickets and send to the fallback alert address.

**Batching:** each pass is capped at **20 tickets per tick**. A ticket already at the pass's final level is left out of its query, so finished tickets never fill a batch. Busy sites catch up over the following hourly runs.

**Hooks fired:** `swh_sla_breached` (first transition only).

**UI side effects:**
- Status badge classes (`.swh-badge-sla-warn`, `.swh-badge-sla-breach`) rendered based on `_ticket_sla_status` meta.
- Polite ARIA-live announcement on the badge when it transitions.

---

## Webhook sender — `swh_webhook_dispatch` (v4.2.0, #373)

**Trigger:** every minute, on the plugin's own `swh_every_minute` schedule.

**When it is scheduled:** while at least one subscription has its stored `enabled` flag on. An auto-paused subscription counts, because deliveries left by a crash still have to be reclaimed. `Dispatcher::sync_schedule()` adds or clears the event. It runs on `admin_init`, so a plugin update needs no reactivation. Code that saves or deletes a subscription must call it too. When the subscriptions cannot be read, it changes nothing.

**Enabling and pausing:** only through `Dispatcher::set_enabled()`, never `Subscriptions::update()` directly. Nothing stored before a pause is sent after it, except a delivery that is already in flight: its request may still reach the receiver after the pause. Pausing fails the queue. A crash can still leave deliveries behind, so enabling a subscription that is not active first fails what is queued and marks what is `swh_sending` with the error `subscription_paused`. A marked delivery still counts as delivered if its request succeeds, but is never tried again. If this cannot be done, the subscription stays paused and `set_enabled()` returns false.

`Dispatcher::boot()` registers the schedule on **every** request. WordPress reschedules a recurring event only while its schedule exists, and cron requests are not admin requests.

**Behavior:**
1. Return deliveries stuck in `swh_sending` for five minutes to the queue, or fail them when their attempts are used up.
2. Pick the earliest due delivery, up to 50 in total. Slow subscriptions come last, see below.
3. For each one, read the subscription from the database again. If it is paused or disabled, fail its queue with `subscription_paused`. If it is gone, delete its deliveries. If the read fails, leave the delivery for the next run. Read it once more after claiming, so that a pause at that moment counts too.
4. Claim the delivery, sign the stored body with the current secret and time, and send it.
5. Store the result:

| Result | What happens |
|---|---|
| 2xx | Delivered. Resets the subscription's failure count (for the URL the delivery was sent to: a result for a URL that was edited meanwhile is not counted) |
| 429, 5xx, DNS or connection error, or an exception from another plugin's hook | Queued again after 1 min, 5 min, 30 min, 2 h, then 6 h, counted from the end of the attempt. After the sixth attempt it fails for good |
| Anything else | Fails for good |

A delivery that fails for good counts once toward auto-pause, however many attempts it took, and fires `swh_webhook_failed`. It reports one delivery that failed for good. It does not mean the endpoint is down or the webhook is paused: a later delivery to the same webhook can succeed, and a webhook is auto-paused separately, after the failure threshold. It does not fire for a delivery failed because its webhook was paused, including one paused while the request was in flight. An auto-pause fails everything else the subscription has queued, without firing the hook.

**Batching:** **50 deliveries per tick**, and none is *started* once 30 seconds have passed since the run began. One that is already being sent may finish. So a run can last about 60 seconds with a slow DNS server and a slow receiver, and longer with several DNS servers, because the 30 seconds cover reclaiming and starting deliveries but not the last one.

**Slow receivers go last.** An attempt that takes 5 seconds or more, DNS lookup included and whatever its result, marks the subscription as slow in the option `swh_webhook_slow_{id}`. A faster attempt clears it. Test pings count too. A run first sends everything due for the other subscriptions. Slow ones share the rest of the 30 seconds and the 50 deliveries: each gets one delivery per round, the one waiting longest first. Turns are not remembered between runs, so when three or more receivers hang at once, a webhook that works but is slow can wait hours, until the hanging ones are auto-paused. Nothing is lost. The mark never pauses anything. A receiver that refuses at once is not slow.

**Queue limit.** A new delivery fails as `queue_full` only when the site has 1,000 queued and its own subscription has its equal share of that queued. That guarantees each webhook only its equal share of queued deliveries, not every event: once a webhook has its share queued, further deliveries fail as `queue_full` even if a dead receiver's backlog caused the site total to reach 1,000. See `data-dictionary.md`.

**No run lock.** Runs may overlap. Claiming is one conditional `UPDATE`, so only one run can send a delivery, and it also refuses a delivery that another run has just rescheduled. A lock left behind by a crash would stop all sending.

**At least once, not exactly once.** If PHP dies after the receiver answered but before the result is stored, the delivery is sent again with the same `X-SWH-Delivery-ID`.

**Orphan meta sweep (4.2.2, #587, #623).** `reclaim_stale()` starts with `Deliveries::sweep_orphans()`, which runs at most once a day (transient `swh_webhook_orphan_sweep`, one day; it only gates work and is not a lock). It deletes up to 1,000 rows of the eight delivery meta keys whose post no longer exists, in one prepared `DELETE`: `remove()` deletes the post first, so a failed second statement leaves meta behind. A full batch leaves the transient unset so the next run continues; a database error makes `reclaim_stale()` write one `error_log` line with the code `orphan_sweep_failed` (no names or text), and the sweep is retried on the next run because the transient stays unset. No new cron event: it rides on `swh_webhook_dispatch`, so it runs only while a webhook is enabled.

**Schedule upkeep.** `swh_activate()` calls `Dispatcher::sync_schedule()` too, so a reactivated site gets the event back, and the one-minute schedule is already known then, because `Dispatcher::boot()` runs as the plugin file loads. A test ping that is open counts as work to do, so an interrupted ping is cleaned up even when no subscription is enabled; `run()` and `ping()` call `sync_schedule()` after they settle. Before it claims a delivery, a run checks the 30-second budget again, because selecting the next one can take long. A successful result is recorded for the subscription only when the delivery was really finished by this run. **Settling (4.2.2, #587, #623).** Before it writes a result, a run takes its claim again with one conditional `UPDATE` that gives the delivery a new claim time (always different from the old one) and fails if a sweep reclaimed the delivery before this step: then nothing is written over the sweep's result. A sweep that lands after the retake finds a fresh claim time and leaves the delivery alone. The status changes only under the new claim time, and the new time restarts the five minutes after which a sweep may reclaim. Just before the HTTP request, `attempt()` reads the pause mark of `Deliveries::abandon()` once more, so a pause followed by a resume after the claim is not sent; a pause that lands after that read, during the request, is accepted: a plain Pause (`Dispatcher::set_enabled( false )`) marks the non-ping `swh_sending` rows through `Deliveries::mark_sending_paused()`, like a resume does through `abandon()`, so that request's failure is neither counted nor announced.

**Database errors (4.2.1, #586).** `Deliveries` reports a failed read or write; it never treats one as "nothing there".

| Case | What `Deliveries` does | What is retried |
|---|---|---|
| A `DELETE` on `wp_posts` fails | `remove()` returns false at once; the `wp_postmeta` `DELETE` does not run, so a row never loses its meta while it keeps its ticket data. The delete methods return false. | The delivery stays listed and findable; the next delete or the send-time check removes it. |
| The ID query of a delete fails | `delete_for_subscription()`, `delete_for_ticket()` and `fail_queued()` return false. | The caller can repeat the call. |
| `delete_all()` | Returns true only when a fresh count finds no delivery post and none of the eight meta keys. | Repeat the call. |
| The result of a send cannot be stored | `finish()` and `reschedule()` return false before the status changes. The delivery stays `swh_sending` under its claim. | Reclaimed after five minutes and sent again. |
| The `queue_full` failure cannot be stored | The new row is deleted and `save_failed` is thrown; no `swh_webhook_failed` fires. | Nothing is kept; `Events` logs it. |
| The paused failure cannot be stored | A delivery stored while its webhook was paused and resumed is failed as `subscription_paused`. When that move fails twice, the row is deleted and `save_failed` is thrown; no `swh_webhook_failed` fires. | Nothing is kept; `Events` logs it. |
| The ticket lookup fails while storing | The row is deleted and `ticket_unreadable` is thrown. | Nothing is kept; `Events` logs it. |
| The log query fails | `for_subscription()` throws `log_unreadable`. | The caller shows an error, not an empty log. |
| The receiver answered 2xx but the result cannot be stored | `finish()` returns false. The delivery stays `swh_sending`. | Re-sent after the 5-minute stale window with the same delivery ID, so receivers drop it as a repeat. After the attempt limit or 3 days it fails as `interrupted` and counts toward auto-pause. |
| The subscription list cannot be read | `Subscriptions::is_gone()` is false for a failed read, so `Dispatcher` never deletes a queue or fails a delivery as "deleted" on one. `may_send()` answers "not now" and changes nothing; `attempt()` returns a retry with `subscription_unreadable`. | The next run reads again. |
| The cron event cannot be scheduled | `Dispatcher::sync_schedule()` returns false (WordPress refused, or the list was unreadable). `ping()` then stores the ping as failed with `save_failed` and sends nothing, because no run could clean up after it. The sync after a ping is logged and never changes its result. | The admin tries again. |
| A pause cannot fail every queued delivery | `set_enabled( $id, false )` still returns true: the webhook is paused. `Dispatcher::last_cleanup_complete()` is false, and the screen warns `queue_cleanup_pending`. | `may_send()` fails the rest on the next run, within a minute. |
| A deleted webhook's log cannot be cleared | The webhook is gone and the screen warns `log_not_cleared`. | Left until a factory reset (an orphan sweep is planned for v4.2.2, #593). |
| A ticket was deleted but its deliveries were left behind | `Dispatcher` deletes them instead of sending them. | A ticket that cannot be read leaves its deliveries queued for the next run. |
| The resume time of a webhook cannot be read (4.2.3, #630) | `Subscriptions::resumed_at()` returns null and `Deliveries::predates_resume()` returns null, not "never resumed". `Dispatcher::process()` returns without sending, and `Deliveries::add_to_queue()` leaves the delivery queued; nothing is failed on a guess. | The next run reads it again: a delivery stored before the last resume then fails as `subscription_paused`, any other is sent. |

**Failure counting (4.2.3):** `Subscriptions::record_failure()` reads the subscription (`enabled`, URL) and the pause threshold inside its compare-and-set callback, so a retry decides on what is stored now: a failure that lands just after an admin pause is counted but does not auto-pause. The callback only reads, apart from setting the pause flag it returns.

**Hosting note (read replicas, 4.2.3):** With a read-replica plugin (HyperDB, LudicrousDB), a save right after another save can answer “Could not save the webhook”; saving again works. Send reads of `swh_webhook_*` options to the primary database to avoid it.

**Not sent by this job:** test pings. `Dispatcher::ping()` sends them at once and stores them as already being sent, so cron cannot pick them up.

---

**Damaged delivery rows (4.2.3):** a webhook delivery without its `_swh_webhook_error` row is repaired by `Deliveries::insert_meta_if_absent()` when `fail_paused()`, `fail_queued()` or `store_meta()` meets it. One `INSERT ... SELECT ... WHERE NOT EXISTS` adds the row only if absent and, for the first two, only while the delivery is `swh_queued`, so a row claimed meanwhile gets nothing and a pause mark written by another process is not overwritten by this insert. (Since 4.2.3 `abandon()` and a plain Pause mark through the conditional `Deliveries::mark_sending_paused()`, and `is_abandoned()` reads any error row, so a second row no longer hides the mark. `reclaim()` writes its error with the same keep-pause write.) Under REPEATABLE READ the `NOT EXISTS` probe takes shared next-key locks, and two inserters for one delivery can deadlock on MySQL 8.0 (ERROR 1213), and MariaDB 10.6 can fail the auto-increment read (ERROR 1467): the statement is run once more (it then finds the other's row and inserts nothing), and a second failure leaves the status alone. `tests/Integration/Webhooks/InsertIfAbsentTest.php` races two inserters 30 times.

## Ticket version backfill — `swh_seed_missing_versions` (v4.2.3, #630)

A single event, not a recurring one. `swh_run_upgrade_routine()` schedules it (`time()`) on any admin request while the flag `swh_version_seeded_v1` is unset and no event is pending; no admin request runs the backfill itself. Each run calls `swh_seed_missing_versions( 1000 )`, one plain SELECT of the IDs (no lock) then one multi-row INSERT that gives `_swh_version` = `1` to up to 1,000 `helpdesk_ticket` posts without a row (lowest ID first). A batch that inserted 1,000 rows, or a database error (`false`), schedules the next run 60 seconds later and leaves the flag unset; a batch of fewer than 1,000 sets the flag and schedules nothing. Until it finishes, `TicketVersion` seeds a missing row on demand. A ticket seeded by both a claim and the backfill can get two rows; the next claim or bump reduces them to the lowest. Deactivation and uninstall clear the event; uninstall and factory reset delete the flag.

---

## Invariants

1. **No orphan jobs.** The four hourly hooks are registered on activation. `swh_webhook_dispatch` is scheduled on demand and cleared when no subscription is enabled. Deactivation and uninstall clear all six (the version backfill event too).
2. **Offsets of the hourly jobs are staggered.** 0 / +30 / +60 / +90 min. Don't change without recomputing.
3. **Each hourly job is idempotent.** Re-firing the same hook for the same ticket in the same tick must produce the same end state.
4. **Each job is bounded.** Batch caps exist on every job that touches multiple records.
5. **Retention deletes files only through `swh_delete_ticket_file()`.** It validates the path with `realpath()` and keeps files that are still in use.
6. **Status mutations always use `swh_set_ticket_status()`.** Direct `update_post_meta` would skip lifecycle hooks.
7. **Retention jobs never use `WP_Query` to find tickets.** `post_status => 'any'` leaves out Trash and auto-drafts.
8. **Age is measured in UTC** (`swh_older_than_sql()`). Site time can be up to 12 hours behind, which deletes data early. Drafts have no UTC date, so their site-time date is used with 12 hours added.
9. **A failed query is not an empty result.** Tools that delete data read through `swh_deletion_query()`, which throws on a database error.
10. **All four hourly jobs respect their "0 = disabled" semantic.** Setting any of `swh_autoclose_days`, `swh_retention_*_days`, `swh_sla_*_hours` to 0 fully disables that job's effects (the cron still ticks; it just no-ops).

---

## Testing

### Unit (PHPUnit)

- Each handler has a unit test that:
  - Verifies the disabled-setting code path (no-op).
  - Verifies the happy path on a fixture-built ticket.
  - Verifies the batch cap.
- Tests live in `tests/Unit/Cron/`.
- The webhook sender is covered by `tests/Unit/Webhooks/DispatcherTest.php`. Its clock is replaced with `Dispatcher::use_clock()`, so no test waits.

### E2E

- Triggered via `wp cron event run <hook>` inside the Docker test container, then asserted via the admin UI or REST.
- The auto-close and SLA flows have dedicated Playwright sections.

### Manual

- WP_DEBUG-enabled dev instance: change cron schedule to `oneminute` via the `swh_cron_schedule` filter (dev only), or trigger via `wp cron event run` to verify.

---

## Failure modes

| Scenario | Behavior |
|---|---|
| WordPress cron not firing | Jobs simply don't run. Documented in end-user troubleshooting (set a real cron via `curl wp-cron.php`). |
| Setting at 0 | Job ticks but no-ops. |
| Cron runs less than once a minute | Webhooks wait for the next run. Retries come later than scheduled, never earlier. |
| Last webhook disabled while a crashed delivery is still `swh_sending` | Nothing reclaims it until a webhook is enabled again. The log shows it as sending until then. If its own webhook is enabled, it then fails as `subscription_paused`, uncounted and without the hook. It is not sent. |
| PHP dies between saving a pause and failing the queue | The queued deliveries fail as `subscription_paused` in the next run, or when the webhook is enabled again. |
| Status label out of sync (operator renamed `Resolved` to `Done` but didn't update setting) | Auto-close finds no matches; user-visible regression. Document this in `config-reference.md`. |
| A file cannot be deleted during attachment retention | The ID is logged once. The ticket or reply keeps its references and gets no note, so the file stays findable, and is skipped for a day. Other rows are processed in the same run. Files that were deleted stay deleted. |
| A file cannot be deleted during ticket retention, the per-email delete, the purge or factory reset | The ticket is deleted. The tool reports that some files could not be removed (the `swh_files_left` notice), or the job logs it. |
| A reply arrives while ticket retention is deleting a ticket | The job asks again before the first deletion and keeps the ticket. |
| Database error during retention | The job stops, deletes nothing more, and logs the error. The next run tries again. Ticket retention checks every file of a ticket before it deletes one, so an error there leaves the ticket and its files untouched. Attachment retention keeps the references of files it did not delete. |
| `delete_post_meta()` fails while clearing a ticket's attachment keys | Nothing is logged. Keys cleared before the failure stay cleared, and the job continues with the reply cleanup. |
| `wp_query` timeout on a huge site | Mitigated by batch caps. If reproducibly hit, lower the cap. |

---

## Adding a new cron job

Five steps:

1. **Pick a unique offset** that doesn't collide with the existing four. Current free slots within the first hour: +15 min, +45 min. Don't reuse 0 / +30 / +60 / +90.
2. **Register in `swh_activate()`**: `wp_schedule_event( time() + OFFSET, 'hourly', 'swh_<event>' );`.
3. **Clear in `swh_deactivate()`**: `wp_clear_scheduled_hook( 'swh_<event>' );`.
4. **Hook the handler**: `add_action( 'swh_<event>', 'swh_process_<event>' );`.
5. **Add a unit test** in `tests/Unit/Cron/` covering disabled / happy-path / batch-cap.

Update this doc with the new job in the inventory table.

---

## Routing

| Touching … | Read also |
|---|---|
| Auto-close behavior | This doc + `contract-ticket-lifecycle.md` |
| Retention | This doc + `contract-file-uploads.md` + `data-dictionary.md` |
| SLA logic | This doc + `contract-ticket-lifecycle.md` |
| Adding a new scheduled job | This doc + `data-dictionary.md` (any new state meta) + the relevant feature contract |
| Cron debugging | End-user `docs/troubleshooting.md` (operator-facing) + this doc |
