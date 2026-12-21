# v4.2.2 — Concurrency & Security Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Close the remaining ways a ticket file can be served under a reused name, make the REST ticket version check atomic, remove the webhook races, and clear the open Dependabot and code-scanning alerts.

**Architecture:** No new subsystems and no custom tables. File names: new uploads get a random suffix, so a deleted name is never issued again. Concurrency: every check-then-write that can race becomes one conditional SQL `UPDATE` (compare-and-set) on the row that holds the state: `_swh_version` post meta, the `swh_webhook_subscriptions` and `swh_webhook_state_{id}` options, and delivery meta. The loser of a race is told (409 or a retry), never silently overwritten.

**Tech Stack:** PHP 8.0+, WordPress 6.0+, PHPUnit 9 with WP_Mock and the `tests/Support/*Wpdb.php` fakes, Playwright (pytest), `@wordpress/scripts` 37.3.

**Spec:** GitHub issues #619, #590, #587, #623, #622, #614 of seanmousseau/Simple-WP-Helpdesk. There is no separate design spec: this plan is the design. Code maps the plan was written from (`dev` at `6446144`): see "Verification of every point" below.
**Milestone:** v4.2.2 "Concurrency & security". Out of scope (v4.2.3 "Polish"): #593, #596, #597.
**Baseline:** `dev` at `6446144`; branch `release/v4.2.2`.

## Global Constraints

- No custom database tables. No new runtime dependencies. npm `overrides` (Task 11) change dev tooling only and are recorded in `dependencies.md`.
- PHP 8.0 syntax floor; PHPStan level 9 (`phpVersion: 80100`); PHPCS clean. `declare(strict_types=1)` in `src/` classes.
- Hot invariants hold: `swh_set_ticket_status()` (#1), `swh_send_email()` (#2), `hash_equals()` for tokens (#3), `swh_update_ticket_fields()` (#19), `swh_insert_helpdesk_reply()` (#20), webhook deliveries stored only by `Deliveries` and sent only by `Transport::send()` (#21).
- Every compare-and-set is ONE SQL statement whose `WHERE` holds the expected old value. Success means exactly 1 affected row. Direct SQL is followed by `wp_cache_delete()` for the touched object (`post_meta`, `comment_meta`, `options`/`alloptions`/`notoptions`). A decision is never taken from a cached read.
- String compares in a CAS `WHERE` are binary (`BINARY option_value = %s`), because the default collation ignores case.
- No lock rows, no `GET_LOCK()`, no transient locks: they are not atomic in WordPress or not supported by the test fakes, and a crashed holder blocks everyone.
- A failure message or log line never contains ticket text, a file name, a secret or an address. IDs and codes only.
- Tests that need a race or a database failure use the existing seams: `SqliteWpdb::$fails` and `before_query`, `TicketTablesWpdb::$fail_on`, `OptionStore` `before_write`/`external_write`, `Dispatcher::use_clock`. Teach `SqliteWpdb` and `FakeWpdb` the conditional `UPDATE` forms these tasks issue; do not invent a new failure mechanism. `tests/Integration/` cannot run (#597): every new test is a Unit test or a Playwright section.
- Each PR adds a `## [Unreleased]` CHANGELOG entry (renamed `## [4.2.2]` in Task 12), updates its rows in `docs/internal/test-coverage-matrix.md`, and passes `make test-docker` and `make e2e-docker` before merging into `release/v4.2.2`.
- Scan new PHP with Semgrep (`make semgrep`, inside `make test-docker`).
- Each merge to `dev`, the merge to `main` and the tag push each need Sean's own approval. Implementation does not start before Sean approves this plan.

## Review Focus

1. **Two admins edit the same webhook at once**, one of them choosing "New secret": both changes survive, and the secret shown is the one stored. (Task 6)
2. **Two REST clients PATCH the same ticket with the same `expected_version`:** exactly one gets 200, and the other gets 409 with `current_version`. Neither change is lost without a 409. (Tasks 4, 5)
3. **A webhook is paused and resumed while a delivery is in flight:** nothing produced or picked up before the pause is sent after the resume. (Tasks 8, 9)
4. **An upload named like a file that retention deleted earlier** (`invoice.pdf` today, `invoice.pdf` again next month on another ticket): the old ticket's link answers 404, never the new file. (Task 1)
5. **A site upgraded from 4.2.1** with existing tickets, files, webhooks and versions: every old link, version and webhook keeps working, with no migration step. (Tasks 1, 4, 6, 9)

## Task and PR map

| PR | Branch (into `release/v4.2.2`) | Tasks | Issues | Size | Depends on |
|---|---|---|---|---|---|
| 1 | `fix/v4.2.2-file-identity` | 1, 2, 3 | #619 | M | — |
| 2 | `fix/v4.2.2-atomic-ticket-version` | 4, 5 | #590 | M | — |
| 3 | `fix/v4.2.2-webhook-cas` | 6, 7 | #587 (1, 2, 3), #623 (2) | M | — |
| 4 | `fix/v4.2.2-webhook-delivery-interlock` | 8, 9 | #587 (4, 5, 7, 8) | L | 3 (state CAS for `resumed_at`) |
| 5 | `fix/v4.2.2-webhook-small` | 10 | #587 (6), #623 (1, 3, 4) | S | 3, 4 (same files) |
| 6 | `chore/v4.2.2-alerts-and-release` | 11, 12 | #622, #614, release | M | 1–5 for Task 12 |

PRs 1, 2 and 3 can run in parallel. PRs 4 and 5 follow 3 in order. Task 12 is last and carries the version bump.

## Verification of every point (current code, `6446144`)

Paths under `simple-wp-helpdesk/`. Every point below was read in the code and is **Open**.

| Issue | Point | Where (file:line) | Task |
|---|---|---|---|
| #619 | Upload names come from WordPress's default `wp_unique_filename()`, which is unique only among files on disk now, so a deleted name can be issued again | `includes/class-ticket.php:562-636` (`swh_handle_multiple_uploads`, overrides at :586-589, `wp_handle_upload` :620) | 1 |
| #619 | Variant: merged reply whose chain ticket is marked by retention. The comment-grant query checks only the reply's own marker | `includes/class-ticket.php:221-228`; ticket marker checked only for the source at :290 | 2 |
| #619 | Variant: restricted technician on a stale list (`swh_ticket_has_file(..., true)` skips markers) | `includes/class-ticket.php:343`, :290, :298, :305 | 1 (closed by the suffix for new files), Q3 |
| #619 | Variant: `swh_keep_only_failed_files()` returns false on a failed write and all five callers ignore it | `includes/class-cron.php:400-450`; callers :223, :232, :240, :344, :352 | 3 |
| #619 | Orphan-marker sweep: no `ORDER BY`, delete result ignored, so stuck rows starve others | `includes/class-cron.php:283-293` | 3 |
| #619 | Missing tests: "a later marker update fails", "a key delete fails" | `tests/Unit/FileAccessTest.php`, `DataDeletionTest.php` | 3 |
| #590 | Check, write and bump are three steps; the whole `swh_update_ticket_fields()` call is the race window | `src/Rest/V1/TicketsController.php:438, 457, 464`; `src/Concurrency/TicketVersion.php:31-39` (bump is read+1+write) | 4, 5 |
| #590 | Same window in the drawer PATCH, drawer reply and inbox bulk | `src/Rest/TicketController.php:256, 339`; `src/Rest/BulkController.php:144-147` | 5 |
| #590 | Merge target is changed (files moved, note added) without a version bump | `includes/helpers.php:1040-1083` | 5 |
| #587-1 | Subscriptions list is read-modify-write on one option; two saves can drop each other, including a new secret | `src/Webhooks/Subscriptions.php:210-214, 309-330, 551, 568-578` | 6 |
| #587-2 | Per-webhook state option is read-modify-write; a ping can clear an auto-pause, two failures count as one | `src/Webhooks/Subscriptions.php:413-448, 588, 621-632` | 6 |
| #587-3 | A failure at the old URL is counted after the URL changed | `src/Webhooks/Dispatcher.php:440-451, 488-519`; `Subscriptions.php:434` | 7 |
| #623-2 | Entries with `enabled` `"1"`, a string `created_at` or an upper-case id are dropped from `all()` and never repaired | `src/Webhooks/Subscriptions.php:640-674` | 7 (Q6) |
| #587-4 | `settle()` writes result meta before its final guarded move; a reclaim in between gets run 1's result | `src/Webhooks/Deliveries.php:450-487, 848-890` | 8 |
| #587-7 | The pause mark is read before `is_active()` and not again before sending | `src/Webhooks/Dispatcher.php:368-375, 423-451` | 8 |
| #587-5 | `settle()` overwrites the `subscription_paused` mark and requeues the row | `src/Webhooks/Deliveries.php:544-549, 621-635, 848-867` | 9 |
| #587-8 | An event stored across a pause and resume is queued under the resumed webhook | `src/Webhooks/Deliveries.php:230-250`; `Dispatcher.php:263-276` | 9 |
| #587-6 | Resend reports "paused" for any failed copy that is not `queue_full` | `src/Admin/WebhooksAjax.php:322-331` | 10 |
| #623-1 | A `referer` key in another letter case survives next to the blank `Referer` | `src/Webhooks/Transport.php:160-167` | 10 |
| #623-3 | `remove()` deletes posts, then meta; a failed second query leaves orphan meta nobody can find | `src/Webhooks/Deliveries.php:925-939` | 10 |
| #623-4 | `fail_queued()` runs 3–5 queries per delivery on the admin's click | `src/Webhooks/Deliveries.php:590-608` | 10 |
| #622 | 7 npm alerts. None clears with `npm update` or `@wordpress/scripts` 38. Overrides tested in a lab copy clear all of them, and the build output is byte-identical | `package.json`, `package-lock.json` | 11 |
| #622 | CodeQL #35 `AutoAddPolicy`; #28 and #29 are false positives (lengths only) | `testing/extended/_ssh.py:93`; `testing/extended/verify_env.py:263`; `testing/scripts/test_helpdesk_pw.py:276, 6285` | 11 |
| #622 | `dependabot.yml` has no `target-branch`; 11 open PRs against `main` (6 still wanted, 5 obsolete incl. #550) | `.github/dependabot.yml` | 11 |
| #614 | No `releases/` ignore rule; the 15 tracked v4.1.1 visual files stay tracked | `.gitignore` | 11 |

---

## PR 1 — File identity (#619)

### Task 1: New uploads never reuse a name

**Files:**
- Modify: `simple-wp-helpdesk/includes/class-ticket.php:562-636` (`swh_handle_multiple_uploads`)
- Test: `tests/Unit/FileAccessTest.php`, `tests/Unit/UploadNamingTest.php` (new)
- Docs: `docs/internal/contract-file-uploads.md`, `docs/internal/data-dictionary.md` (naming note), `docs/internal/security-model.md` (file-access row), `CHANGELOG.md`

**Interfaces:**
- Produces: `swh_unique_upload_name( string $dir, string $name, string $ext ): string`, used as `unique_filename_callback` in the `wp_handle_upload()` overrides. Returns `<sanitized stem>-<16 lower-case hex from random_bytes(8)><ext>`. If that name exists in `$dir`, it draws again, at most 5 times, then falls back to `wp_unique_filename()`.

- [ ] **Step 1: Write the failing tests**
  - `test_an_uploaded_file_gets_a_random_suffix`: the stored URL basename matches `/^invoice-[0-9a-f]{16}\.pdf$/` for an upload named `invoice.pdf`.
  - `test_two_uploads_with_the_same_name_get_different_names`.
  - `test_a_deleted_name_is_not_issued_again`: upload `a.pdf` on ticket 1, delete the file, upload `a.pdf` on ticket 2; ticket 1's old token request for the old name answers 404.
  - `test_the_original_name_is_kept_for_display`: `_swh_attachment_orignames` maps the new URL to `invoice.pdf`.
  - `test_a_long_name_stays_within_255_bytes`: a 250-character stem is shortened before the suffix.
- [ ] **Step 2: Run them and see them fail** (`make phpunit` filtered to the two classes).
- [ ] **Step 3: Implement `swh_unique_upload_name()`** and pass it in the overrides at `:586-589`. The stem goes through `sanitize_file_name()` before the suffix is added. Display paths already read `_swh_attachment_orignames` / `_swh_reply_orignames`. Check that every label fallback that uses `basename($url)` (`class-email.php:131,173`, `admin/class-ticket-editor.php:276,395,815`, portal) prefers the original-names map, and add the lookup where it is missing.
- [ ] **Step 4: Run the tests and see them pass; run `make test-docker`.**
- [ ] **Step 5: Playwright:** extend the existing attachment section. An upload shows its original name in the portal and the admin, and the link downloads the file.
- [ ] **Step 6: Commit.**

### Task 2: A merged reply under a marked chain ticket is refused to clients

**Files:**
- Modify: `simple-wp-helpdesk/includes/class-ticket.php:199-244` (`swh_merged_grant_holds`, comment-grant branch :221-228)
- Test: `tests/Unit/FileAccessTest.php`

**Interfaces:**
- Consumes: `swh_not_parked_reply_sql()`, the existing ticket marker check.

- [ ] **Step 1: Failing test** `test_a_token_gets_404_for_a_merged_reply_file_whose_chain_ticket_is_marked`. Next to it, the existing `test_a_restricted_technician_still_gets_a_merged_file_whose_target_is_marked...` (:545) stays green: staff keep access (Q3).
- [ ] **Step 2: Run it and see it fail.**
- [ ] **Step 3:** on the client path (`$staff === false`), join the reply's `comment_post_ID` to post meta and require that the chain ticket has no `_swh_retention_retry_after`, in the same query. A `NOT EXISTS` subquery keeps it one statement.
- [ ] **Step 4: Run the tests and see them pass. Commit.**

### Task 3: Retention trims report failure; the orphan-marker sweep cannot starve

**Files:**
- Modify: `simple-wp-helpdesk/includes/class-cron.php:223, 232, 240, 283-293, 344, 352`
- Test: `tests/Unit/DataDeletionTest.php`, `tests/Unit/FileAccessTest.php`
- Docs: `docs/internal/contract-cron.md`

- [ ] **Step 1: Failing tests**
  - `test_a_failed_trim_keeps_the_marker_and_logs_the_id`, for a ticket and a reply. Make `swh_keep_only_failed_files()` fail with `TicketTablesWpdb::$fail_on`. The marker stays, set one day ahead, and the log line names only the ID.
  - `test_a_later_marker_update_failure_leaves_the_files_hidden`: the 0-marker write succeeds and the park write fails, so a token still gets 404.
  - `test_a_key_delete_failure_keeps_the_marker`.
  - `test_the_orphan_sweep_moves_past_a_row_whose_marker_delete_keeps_failing`: 11 orphan rows, and the first one's delete always fails. Two runs clear the other 10, and the failure is logged by ID.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3:**
  - The five callers branch on `false`: park the row, log, and never remove the marker.
  - The sweep adds `ORDER BY m.meta_id ASC` and skips a row whose delete returned false for the rest of the run, logging its ID. The next run starts after it by keeping `swh_orphan_marker_cursor`, a transient holding the last `meta_id`, for one day.
- [ ] **Step 4: Run the tests and see them pass; `make test-docker`. Commit.**

## PR 2 — Atomic ticket version (#590)

### Task 4: `TicketVersion::claim()` and an atomic `bump()`

**Files:**
- Modify: `simple-wp-helpdesk/src/Concurrency/TicketVersion.php`; ticket creation sites that seed `_swh_version` = 1 (REST create `TicketsController.php:371-389`, `frontend/class-shortcode.php` create, inbound create if any)
- Test: `tests/Unit/Concurrency/TicketVersionTest.php` (moves the bump/claim tests onto `SqliteWpdb`)
- Docs: `docs/internal/design-document.md` invariant #18, `docs/internal/data-dictionary.md` (`_swh_version`)

**Interfaces:**
- Produces:
  - `TicketVersion::claim( int $ticket_id, int $expected ): bool`. It runs one `UPDATE {$wpdb->postmeta} SET meta_value = meta_value + 1 WHERE post_id = %d AND meta_key = '_swh_version' AND meta_value = %s`. It returns true only when exactly 1 row changed, then calls `wp_cache_delete( $ticket_id, 'post_meta' )`.
  - `TicketVersion::bump( int $ticket_id ): int`, now an unconditional `meta_value = meta_value + 1` followed by a fresh read.
  - `TicketVersion::ensure_row( int $ticket_id ): void`, which seeds `1` with `add_post_meta( ..., true )` when the row is missing. `current()` calls it lazily.

- [ ] **Step 1: Failing tests on `SqliteWpdb`**
  - `test_two_claims_with_the_same_expected_version_have_exactly_one_winner`.
  - `test_a_claim_with_a_stale_version_fails_and_changes_nothing`.
  - `test_two_bumps_add_two`. Interleave with `before_query`; today's read-add-write loses one.
  - `test_a_ticket_without_a_version_row_starts_at_1_and_can_be_claimed`.
  - `test_claim_ignores_a_cached_version`: prime the cache with a stale value.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement.** Seed the row at every ticket-creation site. Check for a database error after each `UPDATE`: `$wpdb->last_error` means the operation fails, and it is never treated as a conflict.
- [ ] **Step 4: Run the tests and see them pass. Commit.**

### Task 5: Every versioned writer claims before it writes

**Files:**
- Modify: `src/Rest/V1/TicketsController.php:424-523`; `src/Rest/TicketController.php:256, 339`; `src/Rest/BulkController.php:144-147, 206-208, 244`; `includes/ticket-update-fields.php:316-326` (`swh_bump_version_if_fields_changed`); `includes/helpers.php:287-289` (`swh_set_ticket_status` bump), `:1040-1083` (merge target)
- Test: `tests/Unit/Rest/V1/TicketsControllerTest.php`, `DrawerPatchVersionTest.php`, `BulkControllerStateTest.php`, `UpdateTicketFieldsTest.php`, `TicketEditorVersionTest.php`; Playwright section 77
- Docs: `docs/rest-api.md:48`, `docs/openapi.yaml:192-197, 507, 667-673` + `bash bin/openapi-sync.sh`, `docs/internal/api-contract.md:212`, `docs/internal/contract-ticket-lifecycle.md`, `CHANGELOG.md`

**Interfaces:**
- Consumes: `TicketVersion::claim()`, `bump()` (Task 4).
- Produces: a request-scoped "already claimed" flag, `TicketVersion::claimed( int $ticket_id ): bool`. `swh_bump_version_if_fields_changed()` and `swh_set_ticket_status()` skip their own bump when it is set, so one request raises the version once.

- [ ] **Step 1: Failing tests**
  - `test_two_patches_with_the_same_expected_version_one_gets_409`. Uses a REST controller seam; the second claim runs inside the first's `before_query`.
  - `test_a_claimed_patch_raises_the_version_once`.
  - `test_an_empty_patch_with_a_matching_version_does_not_raise_it`, per Q4.
  - The same two-writer test for the drawer PATCH and for bulk.
  - `test_merging_raises_the_target_version`.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement.**
  - When `expected_version` is present and the patch changes something, `claim()` replaces `check()`, before any field write. A false result gives today's 409 `version_conflict`, with `current_version` from a fresh read.
  - When `expected_version` is absent, behaviour is unchanged, apart from the atomic bump.
  - An empty patch keeps today's read-only check (Q4).
- [ ] **Step 4: Playwright section 77:** two PATCHes with the same `expected_version`, sent in parallel threads. One gets 200 and the other 409. Assert that the final ticket matches the 200 request.
- [ ] **Step 5: Update the docs.** `rest-api.md:48` drops "the check is not a lock" and states the guarantee: one winner, and the rest get 409. Run `bash bin/openapi-sync.sh`.
- [ ] **Step 6: `make test-docker`, `make e2e-docker`. Commit.**

## PR 3 — Webhook compare-and-set (#587 1–3, #623-2)

### Task 6: One CAS helper for the subscriptions list and the per-webhook state

**Files:**
- Modify: `simple-wp-helpdesk/src/Webhooks/Subscriptions.php` (create :210, delete :309, store :551, apply :568, record_success :413, record_failure :434, write_state :588, reset_failures :621)
- Test: `tests/Unit/Webhooks/SubscriptionsTest.php`, `DispatcherTest.php`; `tests/Support/SqliteWpdb.php`, `FakeWpdb.php` (conditional `UPDATE wp_options`)
- Docs: `docs/internal/data-dictionary.md:192-193` (writes are CAS), comment block `Subscriptions.php:30-46`

**Interfaces:**
- Produces:
  - `Subscriptions::mutate( callable $change ): bool`, for the list.
  - `Subscriptions::mutate_state( string $id, callable $change ): ?array`, for `swh_webhook_state_{id}`. It returns the stored state, or null after 5 lost tries or a database error.
  - Both do the same loop:
    1. Read the raw serialized value straight from `{$wpdb->options}`, bypassing the cache.
    2. Call `$change( array $current ): ?array`. A return of null means "no change".
    3. `UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s`.
    4. On 0 rows, re-read and retry, at most 5 tries. A missing option is created with `add_option( ..., 'no' )`, and a false result there counts as a lost try.
    5. Finally `wp_cache_delete( $name, 'options' )`.

- [ ] **Step 1: Failing tests**, injecting a second writer with `OptionStore` `before_write`/`external_write` after the last read:
  - `test_a_secret_regenerated_during_a_label_save_survives`.
  - `test_two_creates_at_once_keep_both`.
  - `test_a_ping_success_does_not_clear_an_auto_pause_written_meanwhile`.
  - `test_two_failures_at_once_count_two`.
  - `test_a_resume_and_a_failure_at_once_keep_both_effects`.
  - `test_five_lost_tries_report_failure_without_writing`.
- [ ] **Step 2: Run them and see them fail on today's code.**
- [ ] **Step 3: Route every list and state write through the two helpers.** `record_failure` decides to pause inside the closure, so the pause and the count are one write.
- [ ] **Step 4: Run the tests and see them pass; `make test-docker`. Commit.**

### Task 7: Results count only for the URL they were sent to; repair coercible entries

**Files:**
- Modify: `src/Webhooks/Dispatcher.php:423-519` (attempt/settle); `src/Webhooks/Subscriptions.php:413-448, 640-674`
- Test: `tests/Unit/Webhooks/DispatcherTest.php` (model: `test_url_and_secret_changed_during_a_run...` :647), `SubscriptionsTest.php`
- Docs: `data-dictionary.md:192` (repair wording, Q6), CHANGELOG

**Interfaces:**
- Produces:
  - `Subscriptions::record_failure( string $id, ?string $url = null ): bool` and `record_success( string $id, bool $is_ping, ?string $url = null )`. Inside the CAS closure, a `$url` that differs from the stored `target_url` changes nothing.
  - The attempt result carries the URL it used.

- [ ] **Step 1: Failing tests**
  - `test_a_failure_at_the_old_url_after_a_url_change_is_not_counted`: failures stay 0, there is no auto-pause, and the queue is untouched.
  - Per Q6:
    - `test_an_entry_with_string_enabled_and_created_at_is_listed_and_repaired_on_save`;
    - `test_an_upper_case_id_is_lower_cased`;
    - `test_an_entry_that_cannot_be_coerced_is_still_kept_untouched` (the existing `test_saving_one_subscription_keeps_a_malformed_entry` stays).
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement.** `normalise()` coerces `enabled` ∈ {true, false, 1, 0, '1', '0'}, a numeric `created_at` to int, and the id to lower case before `UUID_RE`. Anything else stays "damaged, kept as is".
- [ ] **Step 4: Run the tests and see them pass. Commit.**

## PR 4 — Delivery interlock (#587 4, 5, 7, 8)

### Task 8: `settle()` re-takes its claim; the pause mark is re-read before sending

**Files:**
- Modify: `src/Webhooks/Deliveries.php:378, 450-487, 658 (is_abandoned → public), 848-890`; `src/Webhooks/Dispatcher.php:368-375, 423-451`
- Test: `tests/Unit/Webhooks/DeliveriesTest.php`, `DispatcherTest.php` (models :316, :346, :380, :687)
- Docs: `docs/internal/contract-cron.md:162`

- [ ] **Step 1: Failing tests**
  - `test_a_sweep_between_settle_and_its_meta_write_finds_a_fresh_claim_and_keeps_the_result`: `SqliteWpdb::before_query` runs `reclaim_stale(now+301)` at settle's first meta write. Assert `_swh_webhook_error` = `interrupted` and `_code` = 0.
  - `test_a_pause_and_resume_after_the_claim_is_not_sent`: inside the `is_active` read, pause then resume. Assert there is no HTTP call and the row fails with `subscription_paused`.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement.**
  - `settle()` first does `move( SENDING, SENDING, $claim, $new_token )`. On false it returns false and writes nothing. It then writes meta, and its final move uses `$new_token`.
  - `attempt()` calls `Deliveries::is_abandoned( $post_id )` after `is_active()` and immediately before `Transport::send()`.
  - The docblock states that a pause landing after that read, during the HTTP call, is accepted.
- [ ] **Step 4: Run the tests and see them pass. Commit.**

### Task 9: The pause mark survives `settle()`; events stored across a pause are dropped

**Files:**
- Modify: `src/Webhooks/Deliveries.php:230-250, 544-549, 621-635, 848-867`; `src/Webhooks/Subscriptions.php` (state gains `resumed_at`; set in `set_enabled(true)`/`reset_failures` via `mutate_state`); `src/Webhooks/Dispatcher.php:263-276, process()`
- Test: `DeliveriesTest.php`, `DispatcherTest.php` (with `Dispatcher::use_clock`)
- Docs: `data-dictionary.md:193` (`resumed_at`), `contract-settings.md`, `State` phpstan type `Subscriptions.php:49`

**Interfaces:**
- Consumes: `Subscriptions::mutate_state()` (Task 6).
- Produces: `resumed_at`, a Unix time in the state option, 0 when missing, so no migration is needed. A delivery with `post_date_gmt < resumed_at` counts as abandoned.

- [ ] **Step 1: Failing tests**
  - `test_a_pause_mark_written_during_settle_is_not_overwritten_and_the_row_is_not_requeued`. `abandon()` runs from `before_query` on settle's first meta write. The final state is `swh_failed` / `subscription_paused`.
  - `test_an_event_stored_across_a_pause_and_resume_is_not_sent`. `set_enabled(false)` and then `set_enabled(true)` run from `before_query` on the `UPDATE ... swh_queued` in `add_to_queue`.
  - `test_a_queued_delivery_older_than_resumed_at_fails_paused`.
  - `test_a_delivery_created_in_the_same_second_as_the_resume_is_sent`: ties go to "after".
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement.**
  - The error meta write is conditional: `... AND meta_value <> 'subscription_paused'`.
  - The `move( SENDING, QUEUED )` in `reschedule()` gets the `$extra` condition `AND NOT EXISTS (… _swh_webhook_error = 'subscription_paused')`. When it fails for that reason, the row goes to `finish( FAILED, PAUSED )`.
  - `add_to_queue()` and `process()` apply the `resumed_at` rule.
- [ ] **Step 4: Run the tests and see them pass; `make test-docker`, `make e2e-docker`. Commit.**

## PR 5 — Small webhook items (#587-6, #623 1, 3, 4)

### Task 10: Resend outcome, Referer case, orphan meta, fast pause

**Files:**
- Modify: `src/Admin/WebhooksAjax.php:322-331`; `src/Webhooks/Transport.php:160-167`; `src/Webhooks/Deliveries.php:450 (reclaim_stale), 590-608, 925-939`
- Test: `WebhooksAjaxTest.php`, `TransportTest.php` (:360-374 model), `DeliveriesTest.php`, `DispatcherTest.php:1083`
- Docs: `api-contract.md` (resend outcome row, if listed), CHANGELOG

- [ ] **Step 1: Failing tests**
  - `test_a_resend_whose_copy_cron_already_failed_with_http_400_reports_success_not_paused`.
  - `test_a_lower_case_referer_header_from_a_filter_is_removed`: only `Referer => ''` remains.
  - `test_orphan_delivery_meta_is_swept`: the meta `DELETE` in `remove()` fails via `SqliteWpdb::$fails`, then `reclaim_stale()` runs. Assert the 8 keys are gone for the missing post.
  - `test_pausing_with_1000_queued_deliveries_uses_few_queries`: fewer than 15 statements. The existing pause-cleanup tests stay green.
- [ ] **Step 2: Run them and see them fail.**
- [ ] **Step 3: Implement.**
  - Resend reports paused only when the error is `Deliveries::PAUSED`.
  - Drop every header key whose `strtolower()` is `referer` before adding `'Referer' => ''`.
  - `Deliveries::sweep_orphans()` runs from `reclaim_stale()` at most once a day (transient `swh_webhook_orphan_sweep`). It runs `DELETE FROM postmeta WHERE meta_key IN (the 8 keys) AND post_id NOT IN (SELECT ID FROM posts) LIMIT 1000`.
  - `fail_queued()` works in chunks of 200 IDs: one meta `UPDATE ... IN (...)` first, then one posts `UPDATE ... IN (...) AND post_status = 'swh_queued'`, then `trim()` once.
- [ ] **Step 4: Run the tests and see them pass; `make test-docker`. Commit.**

## PR 6 — Alerts, hygiene, release (#622, #614)

### Task 11: npm overrides, CodeQL, Dependabot target branch, ignore rule

**Files:** `package.json`, `package-lock.json`, `docs/internal/dependencies.md`; `testing/extended/_ssh.py:93`, `testing/extended/README.md`; `testing/extended/verify_env.py:133-160, 263`; `testing/scripts/test_helpdesk_pw.py:6285`; `.github/dependabot.yml`; `.gitignore`, `docs/internal/visual-regression-suite.md`

- [ ] **Step 1: npm.** Stay on `@wordpress/scripts` 37.3 (38 clears nothing) and add `overrides`: `markdownlint-cli ^0.50.1`, `katex ^0.18.2` and `css-what ^8.1.0`, plus `glob ^14.0.6` per Q8. Then:
  - `npm install`;
  - `npm audit` → 0;
  - `make js-build` → `git status simple-wp-helpdesk/assets/dist` clean;
  - every entry's gzip size ≤ 40 KB;
  - `make e2e-docker`.
  Record each override and its reason in `dependencies.md`.
- [ ] **Step 2: CodeQL.**
  - #35: remove `AutoAddPolicy` (paramiko defaults to `RejectPolicy`) and keep `load_system_host_keys()`. The README gains a "pin the dev host key first" step (`ssh-keyscan -t ed25519 <host> >> ~/.ssh/known_hosts`) and the exact error an operator sees without it.
  - #28: print only the variable names that mismatch, never `len()`.
  - #29: replace the detail at `:6285` with a constant string.
  - Check that `verify_env.py` still passes on the test site.
- [ ] **Step 3: Dependabot.**
  - Add `target-branch: "dev"` to all four ecosystems.
  - Close #550, #551, #554, #561 and #562 with a comment ("`dev` already has X").
  - Apply #600–#605 on this branch: setup-node, paramiko, actions/cache, playwright, setup-python, and wordpress-stubs per Q9. Then close those six PRs with a link to this one.
- [ ] **Step 4: `.gitignore`:** add `releases/*/visual/`, and add one line to `visual-regression-suite.md` about the rule.
- [ ] **Step 5: `make test-docker`. Commit.** After merge, `gh api repos/:owner/:repo/dependabot/alerts?state=open` and `code-scanning/alerts?state=open` both return `[]`. Check this at Gate 2.

### Task 12: Release metadata

- [ ] Version 4.2.2 in the plugin header, the `SWH_VERSION` constant, `readme.txt` Stable tag, `package.json` and `VersionConstantsTest`.
- [ ] CHANGELOG: `## [Unreleased]` becomes `## [4.2.2] — <date>`, with Changed / Fixed / Security groups.
- [ ] Regenerate the `.pot`.
- [ ] Move `plan_v4.2.1.md` to `docs/internal/archive/` with `git mv`.
- [ ] Release-time doc review per `planning-and-release-process.md` Gate 2.

---

## Open questions (recommendation first)

1. **#619 design.** Recommended: a random suffix on new upload names (Task 1). One function changes, with no migration and no per-download cost, and a deleted name can never be issued again.
   - Alternative: store a sha1 fingerprint per attachment and compare it on every download. That is larger. It touches upload, merge, trim and REST. It also can't protect files uploaded before the upgrade, because there is no trustworthy fingerprint to compare them with.
2. **Old files (uploaded before 4.2.2).** Recommended: unchanged behaviour. Their names stay as they are, and only a pair that already collided before the upgrade stays exposed. Every new upload uses a name no old file can have.
   - Alternative: also add an admin tool that lists names stored on more than one ticket.
3. **Restricted technicians.** Recommended: keep the 4.2.1 rule, where staff aren't blocked by retention markers. CodeRabbit asked for that rule in round 4. With suffixed names, a stale entry on a new file points to a missing file and answers 404 anyway.
   - Alternative: apply the markers to restricted technicians too, which partly reverses 4.2.1.
4. **A PATCH that changes nothing, sent with a matching version.** Recommended: keep today's documented behaviour. The check stays read-only and the version doesn't rise. Only a PATCH that writes something claims the version.
5. **The classic ticket editor has no `expected_version`.** Recommended: out of scope. WordPress's own post-edit lock already warns when two people edit the same ticket. File a 4.2.3 issue if you want a version check there.
6. **#623-2, damaged webhook entries.** Recommended: repair what can be coerced safely: `"1"`/`1` → true, a numeric string date → int, an upper-case id → lower case. Keep anything else untouched, as today.
   - Alternative: keep every damaged entry untouched and close the item as "by design".
7. **#587-8, events stored across a pause and resume.** Recommended: add a `resumed_at` time to the webhook's state, and drop deliveries created before it. The change is additive, so no migration is needed.
   - Alternative: a generation number stored on every delivery. That is exact to the request rather than the second, but heavier.
8. **The `glob` override.** `glob` 14 would break `wp-scripts plugin-zip`, which this repo never runs. Recommended: override it, and note that in `dependencies.md`.
   - Alternative: leave glob out and dismiss that alert as "dev-only, unreachable".
9. **wordpress-stubs 7.2 (#603).** This changes the `composer.json` constraint from `^6.9`, and PHPStan may report new findings. Recommended: take it, and fix any fallout in Task 11.
   - If the fallout turns out to be more than a few lines, I'll come back to you before moving it to 4.2.3.

## Checked, no change

- Unrestricted staff (`edit_posts`) can read every file in the folder by design (S1(b)). Unchanged.
- The webhook sender stays without a run lock (`Dispatcher.php:19`, `contract-cron.md:162`). Compare-and-set replaces locking.
- `mark_read`, system notes and SLA/retention meta don't raise the ticket version. That is deliberate (invariant #18) and unchanged.
- `npm run lint:js` already fails on `dev` (35 errors), and no workflow runs it. That's out of scope here; noted for #593 in 4.2.3.
