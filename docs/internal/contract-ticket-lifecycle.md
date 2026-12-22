# Contract: Ticket Lifecycle

The lifecycle of a ticket from submission through resolution, closure, reopening, and deletion. This is **the** authoritative description of what a ticket *is* and how it moves between states.

> Touch this contract before changing how tickets are created, statused, assigned, merged, or deleted.

---

## Storage shape

| Element | Storage | Notes |
|---|---|---|
| The ticket itself | `wp_posts` row with `post_type = helpdesk_ticket` | Title = summary, content = description |
| Status | `wp_postmeta._ticket_status` | String, matches one of the labels in `swh_get_statuses()` |
| Priority | `wp_postmeta._ticket_priority` | String, matches `swh_get_priorities()` |
| Client name | `wp_postmeta._ticket_name` | Sanitized text |
| Client email | `wp_postmeta._ticket_email` | Sanitized email |
| Unique ID | `wp_postmeta._ticket_uid` | `TKT-<numeric>` format. Used by inbound webhook + URLs |
| Portal token | `wp_postmeta._ticket_token` | 20-char alphanumeric (`wp_generate_password`). Rotates on lookup |
| Token created-at | `wp_postmeta._ticket_token_created` | Unix timestamp; expiry computed against `swh_token_expiration_days` (default 90; 0 disables). Pre-v1.9.0 tickets without this meta are grandfathered and never expire. |
| Assignee | `wp_postmeta._ticket_assigned_to` | WP user ID (0 = unassigned) |
| CSAT rating | `wp_postmeta._ticket_csat` | Int 1–5, or absent. Written once per closure; removed when the ticket is reopened |
| Replies (public) | `wp_comments` with `comment_type = helpdesk_reply` | Includes client, technician, and inbound-email replies |
| Internal notes | `wp_comments` with `comment_type = helpdesk_reply` **and** `comment_meta._is_internal_note = 1` | Must be filtered from frontend |
| Attachment IDs | `wp_postmeta._ticket_attachments` | Serialized array of attachment post IDs |
| Unread flag | `wp_postmeta._swh_unread` | `'1'` when client has replied since last admin view |

The new inbox reads the flag, and `_ticket_sla_status`, without writing either: the row shows an unread dot (with the hidden text "Unread") and a bold title when `_swh_unread` is `'1'`, and an "SLA warning" or "SLA breach" pill for `warn` or `breach`. `_swh_unread` stays owned by `swh_insert_helpdesk_reply()` and the editor. When the drawer's `mark_read` PATCH succeeds, the inbox store clears `unread` on the cached row, so the dot goes without a refetch.

Full meta catalog: `data-dictionary.md`.

---

## Status machine

Statuses are operator-configurable but always include four logical states (whose labels are also configurable in **Settings → General**):

| Logical state | Default label | Behavior |
|---|---|---|
| Open | `Open` | Default for new tickets and for reopened tickets |
| In Progress | `In Progress` | Operator-driven |
| Resolved | `Resolved` | Triggers auto-close countdown (if enabled); shows the close block in the portal |
| Closed | `Closed` | Takes no reply (4.2.3): the portal shows the Reopen notice instead of the reply box, and a posted reply is refused (HTTP 409 in v2); reopening restores the reply box |

The "Resolved" and "Closed" labels are tracked in `swh_resolved_status` and `swh_closed_status` options so the plugin can match against operator-renamed labels.

### Open and closed statuses (4.3.0, #678)

`swh_closed_statuses()` is the one lookup for "closed": the grouped `closed_status` setting, else the flat `swh_closed_status` option, else `Closed`. `swh_done_statuses()` is the resolved status (looked up the same way, default `Resolved`) plus the closed one. `swh_open_statuses()` is every label of `swh_get_statuses()` that is not done: neither resolved nor closed, compared with `swh_normalize_label()`. The Reports "Open" KPI counts tickets whose status is not in `swh_done_statuses()`. `swh_set_ticket_status()` (reopen and closed hooks), the CSAT submit handler, `swh_record_csat()` and the stale-rating clean-up use the closed lookup; the clean-up also spares the literal `Closed` and labels that normalize alike. A Resolved ticket is not closed, so the clean-up removes its rating. Other readers of the two statuses still read the options themselves.

The inbox views **Unassigned**, **My Open** and **High priority** list the open statuses. A `status:<key>` view resolves the key to a configured label with `swh_resolve_label()`, so `status:in_progress` lists `In Progress`.

### Transition rules

- Any → any is allowed structurally. Status validation is by **label match**, not by graph.
- Initial creation: status = `swh_default_status` (default `Open`).
- Client `Close` action on a Resolved ticket: status → `swh_closed_status`.
- Client `Reopen` action on a Closed ticket: status → `swh_reopened_status` (default `Open`). Any change from a closed status to another status goes through `swh_set_ticket_status()`, which deletes `_ticket_csat` before it fires `swh_ticket_reopened`, so the next closure can be rated again.
- A reopen and a rating share the lock `{$wpdb->prefix}swh_csat_{id}` (`swh_csat_lock()`, 4.3.0, #653). `swh_set_ticket_status()` takes it **before** it writes `_ticket_status`, so a rating cannot hold the lock while it waits for the reopen's row locks. It holds it until the reopen is committed (`TicketTransaction::on_end()`; released at once outside a run) and, before releasing it, deletes `_ticket_csat` again if the ticket is not closed, because the transaction's snapshot can hide a rating stored just before. `swh_record_csat()` re-reads `_ticket_status` under the lock and stores nothing on a ticket that is no longer closed (400 "Ticket is not closed."). A reopen that cannot take the lock within 5 s logs one line and deletes the rating anyway. Inside a run the lock is released after the deferred hooks have replayed, so a rating sent while those listeners run can wait up to 5 s and then get 503.
- Client reply on a Resolved ticket: status → `swh_reopened_status`, but only after the reply is saved and only if a fresh status read still shows Resolved. Best-effort, not atomic (#587, #590).
- Inbound email reply on Resolved/Closed: status → first label in `swh_get_statuses()` (default `Open`).
- Auto-close cron: Resolved → Closed after `swh_autoclose_days` days of inactivity (0 disables).

### Entry points that mutate ticket fields

Every entry point below ultimately routes through `swh_update_ticket_fields()` (invariant #19 in `design-document.md`). The helper validates input + dispatches `swh_set_ticket_status()` / `swh_ticket_assigned` / resolved-timestamp bookkeeping.

| Entry point | File | Auth |
|---|---|---|
| Admin save-post (`save_post_helpdesk_ticket`) | `admin/class-ticket-editor.php` (`swh_save_ticket_data`) | WP nonce + `edit_post` capability |
| Internal REST drawer (`PATCH /swh/v1/tickets/{id}`) | `src/Rest/TicketController.php` | Logged-in `edit_posts` capability |
| **Public REST v1** (`POST /swh/v1/tickets`, `PATCH /swh/v1/tickets/{id}`) | `src/Rest/V1/TicketsController.php` | `swh_rest_require( 'write' )` — logged-in `edit_posts` or `write`-scoped API key |
| Bulk action controller (`POST /swh/v1/bulk-action`) | `src/Rest/BulkController.php` | Logged-in `edit_posts`. The inbox sends the configured label; goes through `swh_update_ticket_fields()` with the configured labels; `close` stores the first configured closed status; a value that is not configured is reported as a `invalid_value` conflict |
| Inbound email webhook | `simple-wp-helpdesk.php` + `class-email.php` | Bearer token (`swh_inbound_secret`) |
| Portal close / reopen | `frontend/class-portal.php` (admin-post handlers) | `_ticket_token` (`hash_equals`) + WP nonce |
| Auto-close cron | `includes/class-cron.php` | n/a (server-side) |

### Entry points that insert a reply (`helpdesk_reply` comment)

Every entry point below routes through `swh_insert_helpdesk_reply()` (invariant #20 in `design-document.md`). The helper handles body sanitisation (`wp_kses_post`, or `sanitize_textarea_field` for portal text), attachment validation, `_swh_unread` / `_ticket_first_response_at` bookkeeping, email dispatch via `swh_send_email()` (invariant #2), and firing `swh_ticket_replied`.

| Entry point | File | Auth |
|---|---|---|
| Admin form ("Add Reply" / "Add Internal Note") | `admin/class-ticket-editor.php` (`swh_save_ticket_data`) | WP nonce + `edit_post` capability |
| **Public REST v1** (`POST /swh/v1/tickets/{id}/replies`) | `src/Rest/V1/RepliesController.php` | `swh_rest_require( 'write' )` — logged-in `edit_posts` or `write`-scoped API key |
| Internal REST drawer (`POST /swh-admin/v1/tickets/{id}/reply`) | `src/Rest/TicketController.php` | Logged-in `edit_posts` |
| Portal reply, close and reopen | `frontend/class-portal.php` (`swh_portal_insert_reply`) | `_ticket_token` (`hash_equals`) + WP nonce |
| Inbound email webhook (when matched to an existing ticket) | `simple-wp-helpdesk.php` + `class-email.php` | Bearer token + sender match. Stores any attached files first; sends its own staff email |
| Merge breadcrumb | `includes/helpers.php` (`swh_merge_tickets`) | n/a (server-side, fired by admin merge UI) |

The version rises once for an admin edit (editor save, Quick Edit or Bulk Edit), a REST PATCH, an inbox drawer PATCH or a bulk tag change that changes a field (status, priority, assignee, requester, CC list, title, content or category), and, without an expected version, not at all when the saved values equal the stored ones. The admin edit compares against values read in `pre_post_update`, before core writes the title, content and categories; `swh_finish_ticket_save()` bumps once, after the whole save. Autosaves, revisions, new tickets and `wp_update_post()` calls from other code (REST, merge) are not counted there. A title or description changed through XML-RPC or WP-CLI does not raise the version. A request that sends an expected version (REST PATCH, inbox drawer PATCH and reply, bulk action) takes it with `TicketVersion::claim()` before it writes, which is the one raise for that request: `swh_set_ticket_status()`, `swh_insert_helpdesk_reply()` and `swh_bump_version_if_fields_changed()` skip their bump when `TicketVersion::claimed( $id )` is true. Without a claim, `swh_bump_version_if_fields_changed()` skips only when this request has already bumped the ticket (`TicketVersion::bumps_so_far()`, for example the bump inside `swh_set_ticket_status()`); a version another process raised meanwhile never suppresses it. A patch with no fields only compares the version and does not claim it. A claim that fails on a database error is a 500, never a conflict. A request refused for bad input (a status, priority, assignee, category, subject or requester email that is not valid) never raises the version when it carries an expected version: the REST PATCH (with `expected_version`) and the drawer PATCH (always) run `swh_validate_ticket_fields()` and answer 400 before they claim, and a patch that mixes valid and invalid fields is refused whole. A v1 PATCH without `expected_version` still stores the valid fields, raises the version and then answers 400. Only a valid request that then stores nothing (the same values again, a failed reply insert, a bulk value refused by the helper) leaves the version raised, which costs other editors one reload and loses no edit. A reply bumps it through `swh_insert_helpdesk_reply()`. If the internal-note flag of a note cannot be stored, the note is deleted and the helper returns `false` before the version, the hook or any email. In the ticket editor the staff member then sees an error notice after the redirect (`swh_note_failed`). Close and empty-reopen comments carry `_swh_status_marker = 1`. Merge notes are system notes: internal, with no version bump, unread flag or activity update; the merge itself raises the target's version once (it gained the source's replies and files) and the source's through its close. The merge moves `_ticket_attachments` and `_swh_attachment_orignames`: the source no longer lists the files, so deleting it leaves them alone. It also records `_swh_merged_into` and one `_swh_merged_files` grant per moved public file, so the source's old link still opens them, with the original file name: `swh_original_file_name()` looks in the source's own maps first, and, only for a file the source holds a grant for, in those of the tickets it was merged into (see `contract-file-uploads.md`). If either of those two writes fails, the merge returns `false` before it moves anything, and the admin sees "Merge failed. Check that both tickets exist, then try again. Running the merge again finishes any part that was left." (the same text covers a failure part way through the replies) Replies keep their stored HTML: `wp_update_comment()` filters the content again, which would strip the HTML of notes written by staff without `unfiltered_html`, so while one comment moves, `swh_keep_stored_comment_content()` (on `wp_update_comment_data`, priority 10) puts its stored content back. It acts only on the comment being moved (`swh_moving_comment_id()`) and is removed in a `finally`. Pending (unapproved) replies are not moved. If a move fails (`wp_update_comment()` returns `false` or a `WP_Error`), the merge returns `false` before the notes, the version bump and the close: the source stays open and the tickets are left part way, with the replies that already moved on the target. A retry is safe: it finds only the replies still on the source, moves them once and then finishes; the target gets no duplicates. The source's own file list and name map move only after all replies.

**One-time repair of stored labels (4.2.0).** Before 4.2.0 the inbox bulk actions stored values such as `closed` or `in_progress` instead of the configured label. `swh_repair_stored_ticket_labels()`, called once from `swh_run_upgrade_routine()` (flag `swh_labels_repaired_v1`), rewrites a stored `_ticket_status` / `_ticket_priority` only when it is not a configured label and exactly one configured label equals it after lower-casing and treating space, hyphen and underscore alike. No match, or more than one, leaves it unchanged; `closed` is not mapped onto a renamed closed status. It compares case-sensitively, covers `helpdesk_ticket` posts in every post status including Trash, and runs one UPDATE per wrong value. It is a deliberate exception to invariants #1 and #19: it writes `_ticket_status` / `_ticket_priority` in SQL, fires no hooks, writes no `_resolved_timestamp` and changes no other field. Effects: a repaired In Progress ticket rejoins the SLA check and staff may get a breach email; a repaired Closed ticket can be rated and reopened by its client again (also by email); a repaired Resolved ticket gets no resolved time, so auto-close skips it unless it still carries an old one from an earlier proper resolve. Matching uses `swh_normalize_label()` (multibyte lower case, runs of space, hyphen and underscore as one) and `swh_resolve_label()` (an exact label wins; otherwise exactly one label may match). Values stored through `sanitize_key()` that lost non-ASCII letters cannot be matched and are left alone.

**Assignee key repair (4.0.2 step, run once more in 4.2.1).** Versions 4.0.0 and 4.0.1 stored the assignee under `_ticket_assigned`; everything else reads `_ticket_assigned_to`. `swh_merge_orphan_assignees()` (called from `swh_run_upgrade_routine()`) copies each old value to `_ticket_assigned_to` only when that key is empty, then deletes the old rows. Because `swh_db_version` used to be advanced early by the settings migration, sites that updated straight from an old version skipped it (#580). The flag `swh_assignee_merge_v1` makes it run once for them. An assignee set later is never overwritten.

**Drawer "Mark resolved on send":** the reply is inserted first, then `swh_update_ticket_fields()` applies the configured `swh_resolved_status` label and stores `_resolved_timestamp`, which auto-close needs. With no text or file, the ticket is resolved without adding a reply. If the configured label is not a valid status, the request fails with `resolve_failed` and the client never gets the "resolved" email. When a reply was saved, the answer is `200` with the ticket and a `resolve_error` (4.2.1); with no reply it stays `500`.

---

## Invariants

**These hold or the system breaks. Listed full in `design-document.md` — restated here because they're load-bearing for this contract.**

1. **`swh_set_ticket_status( int $ticket_id, string $new_status ): void`** is the ONLY correct way to mutate `_ticket_status` after creation. Direct `update_post_meta()` bypasses `swh_ticket_status_changed` / `swh_ticket_closed` / `swh_ticket_reopened` hooks, the unread-flag logic, the CSAT prompt trigger, and the auto-close timer. Initial creation in `swh_create_ticket()` is the documented exception.

2. **`swh_send_email( $to, $subject_key, $body_key, $data, $attachments=array(), $ticket_id=0 ): bool`** is the ONLY correct mail dispatcher for ticket-related mail. Direct `wp_mail()` calls skip the template parser, conditional `{if}` blocks, the HTML wrapper, and the watcher-CC injection.

3. **Portal URL ordering:** when creating or re-creating a portal URL, store `_ticket_token` (and `_ticket_token_created`) **before** calling `swh_get_secure_ticket_link( $ticket_id )`. Otherwise the helper returns `false` and the email falls back to a wrong URL.

4. **Token comparison uses `hash_equals()`**, never `==`.

5. **Rate-limit keys are per-action with ticket_id appended**: `portal_close_<id>`, `portal_reopen_<id>`, `portal_reply_<id>`, `submit` (no id). Shared keys break the close-then-immediate-reopen flow.

6. **Comment-type isolation:** the frontend MUST filter `helpdesk_reply` comments out of unrelated comment listings, and MUST hide `_is_internal_note=1` comments from non-staff viewers.

---

## Hooks fired

Documented in `docs/hooks.md`. Summary per lifecycle event:

| Event | Action(s) fired |
|---|---|
| Pre-create | `swh_pre_ticket_create( $data )` |
| Created | `swh_ticket_created( $ticket_id, $data )`, once per ticket from the public form, the admin editor and REST v1 (see "Created event" below) |
| Any reply inserted | `swh_ticket_replied( $ticket_id, $comment_id, $is_staff_reply )` |
| Status changed | `swh_ticket_status_changed( $ticket_id, $old, $new )` |
| Transitioned to closed | `swh_ticket_closed( $ticket_id, $previous_status )` |
| Transitioned from closed | `swh_ticket_reopened( $ticket_id, $previous_status )` |
| Assignee changed | `swh_ticket_assigned( $ticket_id, $old_user_id, $new_user_id )` |
| SLA breach (first time; found at the breach time even when the warn hours are larger) | `swh_sla_breached( $ticket_id, $minutes_over )` |
| CSAT submitted | `swh_csat_submitted( $ticket_id, $rating )`, once per closure (a second rating is refused with 409 and does not fire it) |

**Hook timing (4.2.3).** In a versioned write these fire after the whole change is stored, and see every field of it. The four status and assignee actions go through `swh_do_ticket_action()`: inside `TicketTransaction::run()` they are queued and replayed in order after COMMIT (and after the cache clean), with the claim still held; a rolled-back or lost write fires none. Without a transaction (MyISAM, filter off) they replay after the write returns or throws, because what was written stays written. A listener's exception does not stop the queued hooks after it (4.3.0, #652); `run()` then throws `HookFailedAfterCommit`, which the REST writers answer as success and other callers see propagate. The data is already committed. A listener that starts its own `run()` for the same ticket does not release the outer claim. An unversioned write fires them at once.

**PHP exit during a write (4.3.0, #651).** `exit` or `die` while `TicketTransaction::run()` is writing inside its transaction rolls the write and the version claim back at `shutdown`, fires none of the queued actions, and logs `SWH: ticket write abandoned at shutdown (ticket N); rolled back.` Without a transaction, what was already written stays written. A fatal error is not covered: WordPress's fatal error handler runs first and can end the request before `shutdown`; the database server then rolls the open transaction back when the connection closes, and no log line is written.

Signatures are public API; see `api-contract.md`.

### Created event

`swh_ticket_created` fires exactly once per ticket, through `swh_fire_ticket_created()`, after `swh_bootstrap_ticket_identity()` has stored `_ticket_uid`, `_ticket_token`, `_ticket_token_created` and, when a portal page is configured, `_ticket_url`.

| Source | When it fires |
|---|---|
| Public form | After meta, attachments, assignment rules and both emails. The form keeps `_ticket_url` as the permalink of the page holding the form. |
| Admin editor | In the save that gives the ticket its identity, and only when the ticket had no status and no UID before that save. The check reads `_ticket_status` before the same save writes it. Autosaves, auto-drafts, revisions, Quick Edit and bulk edit never fire it. |
| REST `POST /tickets` | After identity (written before the field patch), the field patch and the seeded defaults, before the response is built. A create rolled back for an invalid field deletes the post and does not fire `swh_ticket_created`; the hooks of the field changes that were made before the rollback have already fired. |

A ticket created through REST in v4.1 has a status but no UID. Its first admin save writes the identity and does not fire the event.

The event never comes with a status-changed event: initial-create sites write the first status directly or through `swh_set_ticket_status()`, which stays silent when there was no prior status.

---

## Failure modes

| Scenario | Behavior |
|---|---|
| Submission without nonce | Rejected before any insert |
| Submission while rate-limited | Rejected with a friendly message; no DB write |
| Reply or note body over 64 KB (`SWH_REPLY_MAX_BYTES`, 65,535 bytes) | `swh_insert_helpdesk_reply()` returns `false` with `last_error['body']`, before any insert. Admin editor redirects with `swh_reply_failed=too_long` or `swh_note_failed=too_long`; REST v1 answers 400 `data.errors.body`; the drawer answers 400 `reply_too_long` without claiming the ticket version; the portal answers 400 and releases its rate-limit lock. The limit counts bytes, so non-Latin text reaches it sooner |
| Submission with disallowed file type | Submission proceeds, file silently skipped |
| Token expired on portal load | Lookup form rendered; focus moved to the email field |
| Ticket deleted for good (*Delete permanently*, *Empty trash*, `wp post delete --force`) | `before_delete_post` (priority 9) deletes the ticket's and its replies' files first; a file another ticket lists stays. Trashing does not delete files. A database error is logged with the ticket ID and the delete goes on, leaving the files. See `contract-file-uploads.md` |
| `swh_set_ticket_status` called with current status | No-op; no hooks fired |
| `wp_insert_post` fails inside `swh_create_ticket` | Rolls back any pre-inserted meta; user sees error |

---

## Outbound webhook events (v4.2.0)

`SWH\Webhooks\Events` listens to the eight lifecycle actions at priority 20. A listener only notes the event. On `shutdown` the plugin reads the finished ticket and stores one delivery per active webhook that wants the event.

- `ticket.created` is stored before the ticket's other events. The rest keep the order in which they fired.
- The body describes the ticket as it was at the end of the request. Its `timestamp` is when the action fired.
- `changes` is present on `ticket.status_changed` (`status`) and `ticket.assigned` (`assignee`, where `null` means unassigned).
- A ticket or reply that is gone by then sends nothing. Internal notes and portal status lines are never sent.
- A fatal error can lose the events of that request.

---

## What integrators may rely on

- The hook signatures listed above will not change within v4.x.
- The meta key names listed in the Storage shape table will not change within v4.x.
- `helpdesk_ticket` will remain a CPT with `'public' => false`.
- `swh_set_ticket_status` will remain the sole status-mutation entry point.
- Comment-type `helpdesk_reply` will remain the storage for both public replies and internal notes.

---

## What integrators may NOT rely on

- The wire format of `wp_options` storing canned responses or ticket templates (PHP serialized today; may change).
- Internal helper functions whose names start `_swh_` or that are not documented in `docs/hooks.md`.
- The HTML structure of the admin ticket editor (it's WordPress meta-box markup — WP itself reserves the right to change it).

---

## Routing

| You are about to … | Read also |
|---|---|
| Add a new ticket status or change defaults | `config-reference.md` + this doc's [status machine](#status-machine) |
| Add a new meta key | `data-dictionary.md` + the installer upgrade routine |
| Change how replies are inserted | This doc + `contract-portal.md` (client path) + `contract-inbound-webhook.md` (email path) |
| Touch the auto-close cron | This doc + `release_v4.x.x_roadmap.md` for any in-flight changes |
| Touch SLA evaluation | This doc + `design-document.md` invariants |
