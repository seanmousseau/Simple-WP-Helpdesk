# v4.3.0 "Email attachments & fixes" Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Inbound email replies keep their file attachments (#383, #386); the 4.2.3 leftovers (#651–#653, #660–#664, #666, #670) are fixed; the 27 Dependabot alerts from the Semgrep pin are cleared (#672). Nothing 4.2.3 guarantees may regress.

**Architecture:** Six themed PRs into `release/v4.3.0`, run one at a time. PR 1 moves the gate to a new Semgrep so every later PR runs on it. PR 3 is the feature: the inbound endpoint decodes base64 files from its JSON body, stores them through the same checks as portal uploads (one shared implementation, sideload instead of upload), then inserts the reply once through `swh_insert_helpdesk_reply()`. PR 2 hardens `TicketTransaction` and the CSAT lock.

**Tech stack:** PHP 8.0+ / WordPress 6.0+, `@wordpress/scripts` admin bundles, PHPUnit + WP-Mock (unit), wp-phpunit (integration, `make test-integration-docker`), Playwright (Python), MySQL 8.0 / MariaDB 10.6 / 11.4.

**Spec:** `docs/superpowers/specs/2026-12-21-v4.3.0-email-attachments-design.md` (approved 2026-12-21; local file, `docs/superpowers/` is git-ignored). Read it with this plan: its decisions and "my call" notes bind every task. The decisions it records are repeated under Rulings below so this plan stands alone in the repo.

## Global constraints

- Hot invariants in `CLAUDE.md` and `design-document.md`, especially #1 `swh_set_ticket_status()`, #2 `swh_send_email()`, #3 `hash_equals()`, #6 no custom tables, #7 comment isolation, #18 version CAS, #19 `swh_update_ticket_fields()`, #20 `swh_insert_helpdesk_reply()`.
- WP 6.0+, PHP 8.0+. SQL works on MySQL 8.0, MariaDB 10.6 and 11.4, and on MyISAM tables. CI E2E runs WP 6.0 and latest.
- No new runtime or dev dependency. The Semgrep version bump (PR 1) changes an existing pinned tool and is covered by #672.
- No PHPStan baseline entries; no `nosemgrep` where code can be fixed.
- No new third-party requests from admin or portal.
- Every user-facing string translatable; admin JS strings through the existing localised objects.
- WCAG 2.2 AA (`accessibility.md`): 4.5:1 text, 3:1 UI parts, visible focus, keyboard reachable.
- Process (`planning-and-release-process.md`): one PR at a time, each cut from `release/v4.3.0` after the previous merges; `make test-docker` and `make e2e-docker` before each merge; Opus reviews PR 2 and PR 3, Sonnet the rest; every approval covers one action.
- Test data starts with `CLAUDE-TEST-`. Never print or commit a secret.

## Rulings (from the approved design, 2026-12-21)

1. **Format:** base64 files inside the existing JSON body, `attachments: [{filename, content_type, content}]`. Postmark aliases accepted only when ours are absent: `From`, `Subject`, `TextBody`, `Attachments[].Name|ContentType|Content`.
2. **Out of scope:** DKIM (not planned: the mail service's job), threading (#671, parked), Basic auth (#673, parked), multipart uploads (Mailgun/SendGrid files), #384 (closed, done), #385 (parked). #385 and #671 are reviewed after 4.3.0 ships.
3. **Inbound moves onto `swh_insert_helpdesk_reply()`.** Files are stored first, then one reply insert. Text shortened to 64 KB before the helper. `dispatch_email => false`; inbound keeps its own staff notification. Accepted side effects: `_swh_last_activity_at` is set; the version bump happens before `swh_ticket_replied`.
4. **Photo with no text is accepted** as "Attached file(s)". All files refused and no text: the reply holds only the refusal note. No text and no attachments: `empty_body` as today.
5. **Inline images: save everything.** No inline flag; over-limit files get the refusal note.
6. **Oversized request → HTTP 413**, error `payload_too_large`. Documented limit for senders without a retry step.
7. **No new file-type setting.** The hard-coded list becomes one shared function; the copy in `insert-helpdesk-reply.php` uses it.
8. **Text-only senders keep working unchanged** (same reply, author, notification and response keys; new keys only added).
9. **#652:** REST callers answer success with the committed result; non-REST callers keep 4.2.3's contract (the exception propagates).
10. **#661:** show the last results at once while the new fetch runs; debounce 150 → 80 ms; keep the 200 ms target.
11. **#666:** every toast pauses on hover/focus; `warning` and `error` stay until dismissed.
12. **Docs are thorough:** behaviour-change CHANGELOG entry, upgrade note, every inbound example updated, reference adapter, OpenAPI entry for the route.

## Rulings made while planning

13. **#652 replay runs every queued hook** even when one throws, then throws `HookFailedAfterCommit` chaining the first error. Today the first exception stops the replay, so later listeners (and their webhooks) never run for a change that is already stored.
14. **#653's lock is held until the reopen commits.** Releasing it right after the delete, inside an open transaction, would let a rating land on the not-yet-committed reopen. `TicketTransaction` gains `on_end()`; outside a run the lock is released at once.
15. **#664 `_ssh.py`: no subprocess wrapper.** The module uses paramiko on purpose (Semgrep `dangerous-subprocess-use-tainted-env-args`). Instead it reloads `<key>-cert.pub` from disk on every connection and fails with a clear "certificate expired, refresh it" message, so the operator keeps a `bao-ssh` refresher running in another terminal.
16. **Next free browser sections** are 100 (`inbound_email_attachments`), 101 (toast), 102 (portal title); 93 and the light-contrast section get the contrast checks.

## Review focus

Ranked by how likely they are to bite a real user; each has a test in the task named.

1. **A 4.2.3 sender posting text only after the upgrade** must get the same reply, author name and staff email. Task 3.4 `test_text_only_post_is_unchanged_from_4_2_3` compares stored comment fields, meta and the response keys to a recorded 4.2.3 baseline.
2. **A file whose name carries path parts or control characters** (`../../wp-config.php`, `a\0.php.jpg`, a 300-byte name): stored under a safe unique name, original label kept, nothing written outside `swh-helpdesk/`. Task 3.3 `test_hostile_file_names_are_stored_safely`.
3. **A file whose sent `content_type` lies** (`image/jpeg` on a PHP file): refused by WordPress's own type check. Task 3.3 `test_the_sent_content_type_is_not_trusted`.
4. **A reply that fails to save after files were stored** must leave no orphan files. Task 3.4 `test_a_failed_reply_insert_discards_stored_files`.
5. **A ticket whose status-change listener throws during bulk** must still report each other ticket correctly. Task 2.2 `test_bulk_reports_each_ticket_when_one_listener_throws`.

## PR table

| PR | Theme | Tasks | Reviewer | Size |
|---|---|---|---|---|
| 1 | Semgrep gate (#672) | 1.1–1.2 | Sonnet | S |
| 2 | Ticket save & CSAT (#651–#653) | 2.1–2.3 | **Opus** | M |
| 3 | Inbound attachments (#383, #386) | 3.1–3.7 | **Opus** | L |
| 4 | Reports, palette, portal title (#660–#662) | 4.1–4.3 | Sonnet | S |
| 5 | Contrast, toast, dark mode (#663, #666, #670) | 5.1–5.3 | Sonnet | M |
| 6 | Runbook, tooling, planning docs (#664) | 6.1–6.3 | Sonnet | M |

After PR 6: Opus whole-release review, Gate 2 release PR into `dev`, Gate 3 (extended suite, visual sweep), then `dev` → `main` and the `v4.3.0` tag, each on the maintainer's go-ahead.

---

## PR 1 — Semgrep gate (#672)

### Task 1.1: Semgrep at the newest release, hash-pinned for both platforms

**Files:**
- Modify: `docker/phptest/semgrep-requirements.txt` (regenerate), `docker/phptest/Dockerfile` (only if the base image must change), `.github/dependabot.yml`
- Docs: `docs/internal/dependencies.md`, `CHANGELOG.md`

- [ ] **Step 1: Record the baseline.** On `release/v4.3.0` before the bump: `make semgrep > /tmp/semgrep-before.txt` (findings list, rule count).
- [ ] **Step 2: Regenerate** the file as its header describes, with `semgrep==<newest>` (1.190.0 at planning; check PyPI for newer) for `linux/amd64` and `linux/arm64`, union the `--hash` lines, keep the header. Expected pins: `pyjwt>=2.15.0`, `opentelemetry-api~=1.45.2`, `mcp==1.29.0` (or newer if Semgrep allows), `wcmatch~=8.3`.
- [ ] **Step 3: Rebuild and run:** `docker compose -f docker-compose.test.yml build phptest && make semgrep > /tmp/semgrep-after.txt`. Expected: same findings as Step 1 (same rule set, locked). A difference is investigated, not suppressed.
- [ ] **Step 4: Dependabot:** add a `pip` entry for `directory: "/docker/phptest"`, `target-branch: "dev"`, weekly, 7-day cooldown, limit 5, like the `/testing` entry.
- [ ] **Step 5: Docs:** `dependencies.md` (Semgrep version, why its transitive pins can't be bumped alone, which alerts are dismissed and why); CHANGELOG "Security (dev tooling)" line.
- [ ] **Step 6:** `make test-docker` passes. Commit `build(deps): bump the gate's Semgrep to <version> to clear Dependabot alerts (#672)`.

### Task 1.2: Close the leftovers after merge

- [ ] **Step 1:** Comment on and close Dependabot PR #668 with a link to the PR 1 pull request.
- [ ] **Step 2:** On `dev` after merge, list open alerts for `docker/phptest/semgrep-requirements.txt`. Each one still open on `main` closes when 4.3.0 merges to `main`; leave those.
- [ ] **Step 3:** Alerts the new pins cannot fix (planning count: 5 mcp, fixed only in 1.30.0; 1 wcmatch, fixed only in 11.2): **ask the maintainer**, then dismiss each as `tolerable_risk` with the comment "Dev-only: Semgrep pins this version; `semgrep scan` does not use <MCP server mode | wcmatch on untrusted names>. Re-check at the next Semgrep bump (#672)."

---

## PR 2 — Ticket save & CSAT (#651, #652, #653)

### Interfaces produced (used across PR 2)

- `final class SWH\Concurrency\HookFailedAfterCommit extends \RuntimeException` in `src/Concurrency/HookFailedAfterCommit.php`, with `public function __construct( int $ticket_id, array $outcome, \Throwable $previous )`, `public function ticket_id(): int`, `public function outcome(): array` (the `array{won: bool, result: mixed}` that `run()` would have returned).
- `TicketTransaction::on_end( int $ticket_id, callable $callback ): void` — inside a run for `$ticket_id`, the callback runs in `run()`'s `finally` after COMMIT or ROLLBACK; outside a run it runs at once.
- `swh_csat_lock( int $ticket_id, int $timeout ): bool` and `swh_csat_unlock( int $ticket_id ): void` in `includes/class-ticket.php`, lock name `$wpdb->prefix . 'swh_csat_' . $ticket_id` (the name `swh_record_csat()` uses today).

### Task 2.1: A PHP exit inside a ticket transaction leaves the connection clean (#651)

**Files:**
- Modify: `src/Concurrency/TicketTransaction.php` (`run_in_transaction()`, new `private static function shutdown_rollback(): void`, static `$shutdown_registered`)
- Test: `tests/Integration/Concurrency/TicketTransactionExitTest.php` (new; child process via `tests/Integration/Support/race-child.php` pattern)
- Docs: `design-document.md` (invariant #18 note), `contract-ticket-lifecycle.md`

- [ ] **Step 1: Failing test** `test_an_exit_inside_the_write_rolls_back_and_restores_autocommit`: a child process runs `TicketTransaction::run()` whose callback writes `_ticket_priority` then calls `exit;`. A `shutdown` callback registered by the test at priority `PHP_INT_MAX` records `SELECT @@autocommit` and writes a CLAUDE-TEST option. Assert: the priority write is not stored; recorded autocommit is `1`; the option write is stored; the error log holds `ticket write abandoned at shutdown` with the ticket ID.
- [ ] **Step 2:** `make test-integration-docker` → fails (autocommit 0, option lost).
- [ ] **Step 3: Implement.** On the first `run_in_transaction()` call per request, `add_action( 'shutdown', array( self::class, 'shutdown_rollback' ), PHP_INT_MIN )`. `shutdown_rollback()`: if `self::$stack` is not empty, `ROLLBACK`, `SET autocommit = 1`, log `SWH: ticket write abandoned at shutdown (ticket %d); rolled back.` for each stacked ID, clear the stack and release claims. Must be public for `add_action`; mark `@internal`.
- [ ] **Step 4:** Test passes; full integration suite passes on MySQL 8.0 and MariaDB 10.6.
- [ ] **Step 5:** Commit `fix(concurrency): roll back an abandoned ticket transaction at shutdown (#651)`.

### Task 2.2: A listener exception after COMMIT is reported as saved (#652)

**Files:**
- Create: `src/Concurrency/HookFailedAfterCommit.php`
- Modify: `src/Concurrency/TicketTransaction.php` (`replay()`, `run_in_transaction()`, `run_plain()`), `src/Rest/TicketController.php:355-366`, `src/Rest/V1/TicketsController.php:467-480`, `src/Rest/BulkController.php:160-175`
- Test: `tests/Unit/Concurrency/` (TicketTransaction replay test file), `tests/Unit/Rest/TicketControllerTest.php`, `tests/Unit/Rest/V1/TicketsControllerTest.php`, `tests/Unit/Rest/BulkControllerTest.php` (or the existing bulk test file)
- Docs: `docs/hooks.md` and `docs/internal/api-contract.md` (replace 4.2.3's "a listener exception propagates" text with the new REST behaviour; non-REST unchanged), `contract-ticket-lifecycle.md`

- [ ] **Step 1: Failing tests**
  - `test_replay_runs_every_hook_when_one_throws`: two queued hooks, the first listener throws; assert the second listener ran, and `run()` throws `HookFailedAfterCommit` whose `outcome()` is `['won' => true, 'result' => <callback result>]`, `getPrevious()` is the listener's exception, `ticket_id()` matches.
  - `test_a_hook_failure_is_logged_once_with_the_ticket_id`.
  - Drawer: `test_patch_answers_200_with_the_ticket_when_a_listener_throws_after_commit` (not 503).
  - V1: same, status 200 with the updated ticket body (not 500).
  - Bulk: `test_bulk_reports_each_ticket_when_one_listener_throws` (Review focus 5): three tickets, the listener throws for the second; all three report `updated`, none `server_error`.
  - Non-REST: `test_a_direct_run_caller_still_sees_the_exception` (a plain `run()` caller receives `HookFailedAfterCommit`, which is a `RuntimeException`).
- [ ] **Step 2:** `vendor/bin/phpunit --filter 'TicketTransaction|TicketController|TicketsController|Bulk'` → fail.
- [ ] **Step 3: Implement.** `replay()` wraps each `do_action_ref_array()` in try/catch `\Throwable`, keeps the first, runs the rest, then throws `HookFailedAfterCommit( $ticket_id, $outcome, $first )`. Callers catch `HookFailedAfterCommit` **before** `\RuntimeException` and continue as for a won outcome (`$e->outcome()`). Nested-run hand-off to the outer run is unchanged.
- [ ] **Step 4:** Tests pass; `make test-docker`.
- [ ] **Step 5:** Commit `fix(rest): report a stored change as saved when a listener throws after commit (#652)`.

### Task 2.3: A rating can't land on a ticket that staff are reopening (#653)

**Files:**
- Modify: `includes/helpers.php:420-430` (`swh_set_ticket_status()`, around `delete_post_meta( $ticket_id, '_ticket_csat' )`), `includes/class-ticket.php:1716-1750` (`swh_record_csat()`: use the new lock functions; re-read `_ticket_status` under the lock), `src/Concurrency/TicketTransaction.php` (`on_end()`, run in `run()`'s `finally`)
- Test: `tests/Integration/Csat/CsatReopenRaceTest.php` (new, `DbTestCase::run_pair()`), `tests/Unit/CsatAjaxTest.php`, Unit test for `on_end()`
- Docs: `contract-ticket-lifecycle.md` (CSAT section), `data-dictionary.md` (`_ticket_csat` note)

- [ ] **Step 1: Failing tests**
  - `CsatReopenRaceTest::test_a_rating_never_stays_on_a_reopened_ticket`: `run_pair()` 50 iterations of (a) `swh_record_csat( $id, 5 )` and (b) reopen through `TicketTransaction::run()` + `swh_set_ticket_status()`; reset closes the ticket and clears the rating. After each: if status is open, `_ticket_csat` is empty.
  - `test_record_csat_refuses_when_the_ticket_is_no_longer_closed_under_the_lock` (unit): status read under the lock is open → returns the existing "not closed" result, nothing stored.
  - `test_on_end_runs_after_commit_and_after_rollback` and `test_on_end_outside_a_run_runs_at_once`.
- [ ] **Step 2:** Run integration + unit filters → fail.
- [ ] **Step 3: Implement.** `swh_set_ticket_status()`: before deleting the rating take `swh_csat_lock( $id, 5 )`; release through `TicketTransaction::on_end( $id, fn() => swh_csat_unlock( $id ) )`. If the lock is not taken, log and delete anyway (the submit-side re-check covers it). `swh_record_csat()`: after locking, re-read `_ticket_status`; not closed → release and return the not-closed result.
- [ ] **Step 4:** Tests pass on MySQL 8.0 and MariaDB 10.6; `make test-docker`.
- [ ] **Step 5:** Commit `fix(csat): hold the rating lock until a reopen commits (#653)`.

---

## PR 3 — Inbound attachments (#383, #386)

### Interfaces produced (used across PR 3)

- `swh_allowed_upload_mimes(): array<string,string>` (`includes/class-ticket.php`): the extension→MIME list now inside `swh_handle_multiple_uploads()`, unchanged values.
- `swh_store_files( array $files, string $mode, ?array &$orig_names, ?array &$rejected ): string[]` (`includes/class-ticket.php`): the body of today's upload loop. `$files` are normalized `{name,type,tmp_name,error,size}` arrays; `$mode` is `'upload'` (`wp_handle_upload`) or `'sideload'` (`wp_handle_sideload`). Same count/size/type checks, `swh_custom_upload_dir`, `swh_unique_upload_name`, `swh_ensure_upload_protection()`. `$rejected` keys `size`, `count`, `other`, plus `decode` (sideload only, set by the caller).
- `swh_handle_multiple_uploads()` keeps its signature and becomes `swh_store_files( swh_normalize_files_array( $file_array ), 'upload', … )`.
- `swh_inbound_parse_attachments( array $params ): array{files: array<int,array{name:string,type:string,tmp_name:string,error:int,size:int}>, refused: array<int,array{name:string,reason:string}>}` (`includes/class-email.php`): reads ours then Postmark's list, strict-decodes each to a `wp_tempnam()` file. `reason` ∈ `decode`, `size`, `count`.
- `swh_inbound_refusal_note( array $refused ): string`: the note appended to the reply, exact copy below.
- `swh_inbound_payload_too_large(): bool`: `CONTENT_LENGTH` above `wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) )` with an empty body.

Exact copy (translatable):
- Note header: `[Some attached files were not added to this reply:]`
- One line per file: `- %1$s: %2$s` (name, reason)
- Reasons: `the file type is not allowed`, `the file is larger than %s MB`, `more than %d files were attached`, `the file could not be read`, `the file could not be saved`
- 413 body: `{"success":false,"error":"payload_too_large","message":"The email is larger than this server accepts (post_max_size). Ask the site administrator to raise the limit."}`

### Task 3.1: One shared file-store path for uploads and sideloads

**Files:**
- Modify: `includes/class-ticket.php:855-950` (`swh_handle_multiple_uploads()` → `swh_store_files()` + `swh_allowed_upload_mimes()`), `includes/insert-helpdesk-reply.php:232` (use `swh_allowed_upload_mimes()` values)
- Test: `tests/Unit/UploadNamingTest.php`, a new `tests/Unit/StoreFilesTest.php`
- Docs: `contract-file-uploads.md` (one implementation, two modes)

- [ ] **Step 1: Failing tests** in `StoreFilesTest`: `test_sideload_mode_uses_wp_handle_sideload_with_the_same_overrides` (asserts `test_form=false`, the mimes list, `unique_filename_callback='swh_unique_upload_name'`); `test_size_count_and_type_refusals_match_upload_mode` (data provider over both modes); `test_allowed_upload_mimes_match_the_4_2_3_list`.
- [ ] **Step 2:** `vendor/bin/phpunit --filter 'StoreFilesTest|UploadNamingTest|InsertHelpdeskReplyTest'` → new tests fail, old pass.
- [ ] **Step 3: Implement** the extraction. No behaviour change for upload mode.
- [ ] **Step 4:** All portal, drawer and REST upload tests still pass (`make test-docker`); browser section 98 passes.
- [ ] **Step 5:** Commit `refactor(files): share one store path between uploads and sideloads (#383)`.

### Task 3.2: Parse and decode attachments from the inbound JSON

**Files:**
- Modify: `includes/class-email.php` (new `swh_inbound_parse_attachments()`, field reading for Postmark aliases in `swh_handle_inbound_email()`)
- Test: `tests/Unit/Email/InboundAttachmentsParseTest.php` (new)

- [ ] **Step 1: Check Postmark's current inbound JSON docs** (field names and nesting); note the URL and date in the test file header.
- [ ] **Step 2: Failing tests**
  - `test_our_format_decodes_each_file_to_a_temp_file` (name, type, size = decoded length, contents byte-equal).
  - `test_postmark_names_are_read_when_ours_are_absent` and `test_ours_win_when_both_are_present`.
  - `test_postmark_from_subject_textbody_are_read`.
  - `test_invalid_base64_is_refused_as_decode` (`base64_decode( $s, true ) === false`; also whitespace-only and empty `content`).
  - `test_size_is_measured_on_decoded_bytes`: a file of `swh_max_upload_size` MB + 1 byte decoded is refused as `size` **before** writing a temp file.
  - `test_files_over_the_count_limit_are_refused_as_count` (count 5, send 7: 5 files, 2 refused).
  - `test_a_non_array_attachments_value_is_ignored` and `test_items_without_content_or_name_are_refused_as_decode`.
  - `test_temp_files_are_removed_when_parsing_fails_midway`.
- [ ] **Step 3:** Run → fail. **Step 4: Implement.** Decode one file at a time; `unset()` each decoded string after writing. **Step 5:** Pass. Commit `feat(inbound): read base64 attachments from the inbound JSON (#383)`.

### Task 3.3: Store inbound files through the shared path

**Files:**
- Modify: `includes/class-email.php`
- Test: `tests/Unit/InboundEmailTest.php`, `tests/Integration/Reply/InboundAttachmentsTest.php` (new, real sideload into `swh-helpdesk/`)

- [ ] **Step 1: Failing tests**
  - `test_the_sent_content_type_is_not_trusted` (Review focus 3): PHP source sent as `image/jpeg` named `x.jpg` → refused (`other` → "the file type is not allowed"), not stored.
  - `test_hostile_file_names_are_stored_safely` (Review focus 2): `../../wp-config.php.txt`, a name with `\0`, a 300-byte name → stored only under `uploads/swh-helpdesk/`, names from `swh_unique_upload_name()`, original labels sanitized in `_swh_reply_orignames`.
  - Integration `test_an_inbound_file_is_stored_with_its_original_name`: file exists on disk, URL in comment `_attachments`, label in `_swh_reply_orignames`, served by `swh_serve_file()` to the token holder.
- [ ] **Step 2–4:** Run, implement (`swh_store_files( $parsed['files'], 'sideload', … )`), pass.
- [ ] **Step 5:** Commit `feat(inbound): store inbound files with the portal's checks (#383)`.

### Task 3.4: Inbound reply goes through `swh_insert_helpdesk_reply()`

**Files:**
- Modify: `includes/class-email.php:320-400` (replace the direct `wp_insert_comment()` block; keep reopen and the staff notification)
- Test: `tests/Unit/InboundEmailTest.php`, `tests/Integration/Reply/InboundEmailLengthTest.php`
- Fixture: `tests/fixtures/inbound-4.2.3-baseline.json` (new: comment fields, meta and response recorded from 4.2.3 for a fixed text-only post)

- [ ] **Step 1: Record the baseline** on a 4.2.3 checkout with `tests/Integration` (one text-only post; store comment author, author email, content, type, approved, meta `_is_user_reply`, ticket `_swh_unread`, response JSON).
- [ ] **Step 2: Failing tests**
  - `test_text_only_post_is_unchanged_from_4_2_3` (Review focus 1): same fields as the fixture; response has the 4.2.3 keys with equal values (new keys allowed). `_swh_last_activity_at` now set (ruling 3).
  - `test_files_are_stored_before_the_reply_and_the_replied_hook_sees_them`: `swh_ticket_replied` listener reads `_attachments` and gets the URLs.
  - `test_a_failed_reply_insert_discards_stored_files` (Review focus 4): helper returns false → `swh_discard_uploads()` called with the stored URLs; response `comment_insert_failed`.
  - `test_a_photo_with_no_text_is_saved_as_attached_files` (ruling 4).
  - `test_no_text_and_every_file_refused_saves_the_refusal_note_only`.
  - `test_no_text_and_no_files_still_answers_empty_body`.
  - `test_refused_files_are_named_in_the_reply_and_the_staff_email` (exact copy above).
  - `test_response_counts_saved_and_refused` (`attachments_saved`, `attachments_refused`).
  - `test_nothing_is_decoded_before_auth_and_sender_checks` (bad token, wrong sender, no tag: `swh_inbound_parse_attachments()` not called).
  - Existing 64 KB tests still pass with the helper (text shortened before the call).
- [ ] **Step 3–4:** Run, implement, pass. Helper args: `body` (kses'd, shortened, plus note), `author_email`, `author_name` (parsed display name, else the address), `attachment_urls`, `attachment_names`, `dispatch_email => false`.
- [ ] **Step 5:** `make test-docker`; `make test-integration-docker`. Commit `feat(inbound): save inbound replies through the shared reply helper (#383)`.

### Task 3.5: Too-large requests answer 413

**Files:**
- Modify: `includes/class-email.php` (check at the top of `swh_handle_inbound_email()`, after the secret check)
- Test: `tests/Unit/InboundEmailTest.php`

- [ ] **Step 1: Failing tests** `test_a_body_over_post_max_size_answers_413_payload_too_large` (exact body above, status 413, logged once); `test_a_bad_token_still_answers_401_before_413` (no information to unauthenticated callers).
- [ ] **Step 2: Measure peak memory** with 5 × 5 MB files at default limits in the integration stack (`memory_get_peak_usage(true)` logged in a test-only run). If above 128 MB, add a total decoded-bytes cap of `swh_max_upload_size × swh_max_upload_count` and record it in `config-reference.md` and the contract; otherwise record the measured figure in `performance-baseline.md`.
- [ ] **Step 3–4:** Implement, pass. Commit `feat(inbound): answer 413 when the email is larger than the server accepts (#383)`.

### Task 3.6: Docs, OpenAPI and the reference adapter

**Files (every inbound example is updated):**
- End-user: `docs/inbound-webhook.md` (full format reference: every field, Postmark aliases, limits, refusal note, response keys incl. 413, server settings `post_max_size` / `LimitRequestBody` / `client_max_body_size`, "sender authentication is your mail service's job", inline images are saved, troubleshooting, **Upgrading to 4.3.0** section), `docs/configuration.md`, `docs/security.md`, `docs/usage.md`, `docs/rest-api.md`, `docs/hooks.md` (replied hook now sees inbound files), `docs/index.md`, `README.md`, `simple-wp-helpdesk/readme.txt`
- Reference adapter (new): `docs/examples/inbound-email/README.md`, `docs/examples/inbound-email/dovecot-sieve/helpdesk-webhook.sieve`, `docs/examples/inbound-email/dovecot-sieve/webhook-notify.py` (Python 3 stdlib only: parse MIME, every part with a filename and content, base64, POST via `urllib.request` with the body in the request not argv, timeout 60 s; on 413 retry once without attachments and with a line listing the file names; secret from an env file, not the script), plus sections for a Postfix pipe, serverless relays and Postmark
- OpenAPI: `docs/openapi.yaml` (add `POST /swh/v1/inbound-email`: bearer security, both field sets, responses 200 success/soft-error, 401, 413, 503), then `bash bin/openapi-sync.sh`
- Internal: `contract-inbound-webhook.md` (rewrite step 9; attachments; 413 exception to the 200 rule), `contract-file-uploads.md`, `security-model.md` (DKIM upstream, decoded files, temp files), `api-contract.md`, `adr/0005-bearer-auth-inbound-webhook.md` (note pointing to #673; decision unchanged), `data-dictionary.md` (if any meta changes), `config-reference.md` (if a cap is added), `glossary.md` (reference adapter), `i18n.md`
- CHANGELOG: `### Behaviour change` entry (files stored, larger bodies, new response keys, 413, inline images, inbound uses the shared reply helper and now sets last activity) and `### Added`

- [ ] **Step 1:** Write the docs and adapter. Test the adapter with `python3 -I docs/examples/inbound-email/dovecot-sieve/webhook-notify.py < testing/fixtures/inbound-with-attachments.eml` against the Docker stack (new fixture: a text part, a PDF and an inline PNG).
- [ ] **Step 2:** `make test-docker` (OpenApiSpecTest, DocLabelsTest), CI `openapi` job green.
- [ ] **Step 3:** Semgrep-scan the adapter. Commit `docs(inbound): document attachments, the 413 answer and a reference adapter (#383)`.

### Task 3.7: Browser and runbook coverage (#386)

**Files:**
- Modify: `testing/scripts/test_helpdesk_pw.py` (new `test_100_inbound_email_attachments`; update `test_47_inbound_email_webhook` only if its expectations change), `testing/extended/webhook_direct_post.py` (`--attach PATH` option), `testing/extended/README.md`, `testing/scripts/bench.sh` (only if its payload is affected)
- Docs: `extended-test-plan.md` (real mailcow round trip with an attachment; a too-large post; Postmark-shaped post), `visual-regression-suite.md` (refusal note in admin and portal), `testing-guide.md`, `test-coverage-matrix.md`

- [ ] **Step 1: Section 100** posts through `wp eval` (as section 47 does): our format with a PNG → file chip in admin and portal v2, downloadable; Postmark format with a PDF → same; a `.php` named `.jpg` and an oversize file → reply kept, note names both; text-only post → unchanged reply.
- [ ] **Step 2:** `make e2e-docker` three consecutive passes; suite time < 8 min locally.
- [ ] **Step 3:** Commit `test(inbound): browser section 100 for email attachments (#386)`.

---

## PR 4 — Reports, palette, portal title (#660, #661, #662)

### Task 4.1: Weekly Trend counts every day of each week (#660)

**Files:** Modify `admin/class-reporting.php:370-400` (`swh_report_weekly_trend_query()`: add `'inclusive' => true` to both `date_query` clauses). Test `tests/Unit/Reports/` (weekly trend test file) or `tests/Integration/` (real posts).

- [ ] **Step 1: Failing test** `test_tickets_on_the_first_and_last_day_of_a_week_are_counted`: tickets at Monday 00:00:00, Sunday 23:59:59 and Wednesday noon (GMT) → that week's `opened` is 3; one closed Sunday counts in `closed`.
- [ ] **Step 2–4:** Run, fix, pass. Check the KPI and other `date_query` uses in the file already pass `inclusive` (line 178 does). Commit `fix(reports): count tickets on the first and last day of each week (#660)`.

### Task 4.2: Palette shows results within 200 ms (#661)

**Files:** Modify `assets/src/admin-inbox/components/CommandPalette.jsx:55-70` (debounce 150 → 80; keep `lastResults` in a ref and render it at once for a query that extends the previous one, filtered client-side by the new text, until the fetch answers). Test: `testing/scripts/test_helpdesk_pw.py` (extend the palette section, 5.5 timing). Docs: `extended-test-plan.md` 5.5 unchanged target; `component-inventory.md` if it lists the debounce.

- [ ] **Step 1: Failing browser check** `test_palette_suggestions_appear_within_200ms`: type a 3-letter query after a 2-letter one; measure keypress → first option visible; median of 5 < 200 ms.
- [ ] **Step 2–4:** Implement, `make js-build`, pass. Stale results never stay after the fetch answers (assert the final list equals the server's). Commit `perf(palette): show results at once and shorten the debounce (#661)`.

### Task 4.3: The portal page title names the ticket (#662)

**Files:** Modify `frontend/class-portal.php` (new `swh_portal_document_title( array $parts ): array` on `document_title_parts`, resolving `swh_ticket` + `token` the same way as `swh_render_client_portal()` lines 215-221, with `hash_equals()`; cache the result per request). Test `tests/Unit/Frontend/PortalTitleTest.php` (new), browser `test_102_portal_title`.

- [ ] **Step 1: Failing tests** `test_a_valid_token_titles_the_page_with_uid_and_subject` (`title` part = `[TKT-0042] Printer jam`); `test_no_token_leaves_the_title_unchanged`; `test_a_wrong_token_leaves_the_title_unchanged_and_leaks_nothing`; `test_an_expired_token_leaves_the_title_unchanged` (`swh_is_token_expired()`); `test_the_subject_is_escaped_text`.
- [ ] **Step 2–4:** Implement, pass. Docs: `contract-portal.md`, `accessibility.md` (2.4.2). Commit `feat(portal): name the ticket in the page title (#662)`.

---

## PR 5 — Contrast, toast, dark mode (#663, #666, #670)

### Task 5.1: Light-mode contrast (#663)

**Files:** the portal file-hint rule (find the selector rendering "Allowed file types"; the colour comes from `--swh-color-muted` `#767676` in `assets/swh-shared.css:21`, so change the hint's own colour, not the shared token, unless a measured sweep shows the token is safe everywhere); `assets/swh-api-keys.css:109-120` (`.swh-api-key-row--revoked`: move opacity to non-action cells as #659 did for dark; the "Revoked" label ≥ 4.5:1). Test: light-mode contrast browser section (extend with measured checks).

- [ ] **Step 1: Failing checks** `portal file hint ≥ 4.5:1` and `revoked key label ≥ 4.5:1` (computed colours, opacity composited, as the dark sections do).
- [ ] **Step 2–4:** Fix, pass; dark mode sections 93/94 still pass. Commit `fix(a11y): light-mode contrast for the portal file hint and revoked API keys (#663)`.

### Task 5.2: Toasts can be read at the user's pace (#666)

**Files:** Modify `assets/src/toast/index.js` (pause on `mouseenter`/`focusin`, resume with the remaining time on `mouseleave`/`focusout` when focus has left the toast; `warning` and `error` set no timer; the existing dismiss button stays and gets a visible focus ring), `assets/swh-admin.css` (focus ring only). Test: browser `test_101_toast_timing`. Docs: `component-inventory.md` (toast contract), `accessibility.md` (2.2.1).

- [ ] **Step 1: Failing checks** `success toast stays while hovered past 4 s, then closes about 4 s after leave`; `focused toast stays`; `warning and error toasts stay until dismissed`; `the live-region announcement still happens once` (`role=status`, `aria-live=polite`).
- [ ] **Step 2–4:** Implement, `make js-build`, pass. Callers passing an explicit `duration` keep it for success/info. Commit `fix(a11y): pause toasts on hover and focus; keep warnings until dismissed (#666)`.

### Task 5.3: Dark-mode leftovers (#670)

**Files:** admin dark CSS for each item (the files #659/#665 touched: `assets/swh-admin.css`, `assets/swh-shared.css`, settings CSS). Test: section 93 gains one measured check per item.

- [ ] **Step 1: Failing checks** in section 93, one per #670 checklist item: no light strip between admin bar and inbox header (sampled pixel is the dark canvas); Canned Responses and Templates inputs dark with ≥ 4.5:1 text; legacy list checkboxes dark; Anti-Spam page body dark below the panel; Tools tab row does not touch the heading (≥ 8 px gap); select chevrons ≥ 3:1; skip link ≥ 4.5:1.
- [ ] **Step 2–4:** Fix in dark-mode selectors only; light-mode sections unchanged. Commit `fix(dark): clear the v4.2.3 visual-sweep leftovers (#670)`.
- [ ] **Step 5:** Retake the affected visual-suite shots; record in `visual-regression-suite.md`.

---

## PR 6 — Runbook, tooling, planning docs (#664)

### Task 6.1: Runbook steps match the product (#664)

**Files:** `docs/internal/extended-test-plan.md`.

- [ ] 5.2 rewritten around the "My Open" view; 8.5.4 says to run with other plugins off or ignore other plugins' handles (Elementor `elementor-one-admin-fonts-css` named); 8.6.1–8.6.4 document a test-only mu-plugin adding the receiver host through `swh_webhook_allowed_hosts`, with its removal step; 8.7.1/8.7.3/8.7.4 describe setting up a disposable 4.0.1 site and snapshot; 2.4–2.6 assert the logged rejection reason. Commit.

### Task 6.2: Tooling gaps (#664)

**Files:** `testing/extended/_ssh.py`, `testing/extended/email_delivery_check.py`, tests `testing/extended/test_*.py`.

- [ ] **Step 1: Failing tests** `test_cert_is_reloaded_on_every_connection` (rewrite the `-cert.pub` file between two `ssh_run()` calls; the second uses the new one); `test_an_expired_cert_fails_with_a_refresh_message`; `test_since_option_widens_the_search_window` (`--since 600`).
- [ ] **Step 2–4:** Implement (ruling 15: no subprocess), pass; `extended/README.md` documents running a `bao-ssh` refresher alongside. Commit.

### Task 6.3: Planning docs

**Files:** `docs/internal/parked_features.md` (#385 Integrations page, #671 threading, #673 Basic auth; DKIM recorded as not planned with the reason; all reviewed after 4.3.0 ships), `docs/internal/roadmap.md` (4.3.0 entry rewritten to this scope), `docs/internal/release_v4.x.x_roadmap.md` (4.3.0 section), `docs/internal/security-model.md` (DKIM upstream; can land with Task 3.6 instead).

- [ ] Write, link the issues, commit `docs(plan): record v4.3.0 scope and parked features`.

---

## Release-time

- [ ] Opus whole-release review of `release/v4.3.0`; fixes in one PR.
- [ ] Gate 2: release PR into `dev` (all checks, CodeRabbit if available).
- [ ] Gate 3: deploy `dev` to the test site (keep a 4.2.3 backup), extended suite incl. the new inbound steps with a real mailcow email, visual sweep.
- [ ] Doc review per `planning-and-release-process.md` Gate 2 list.
- [ ] On the maintainer's go-ahead: `dev` → `main`, tag `v4.3.0`, verify the ZIP; confirm the Semgrep alerts closed on `main`; main → `dev` sync.
- [ ] Hand-off to the maintainer: install the new adapter on cowmail for dev and pupness.ca (infrastructure repo change; replaces `--data "$PARSED"`), then send a test email with an attachment to each.
- [ ] After release: review #385 and #671 (keep or drop), per the maintainer.
