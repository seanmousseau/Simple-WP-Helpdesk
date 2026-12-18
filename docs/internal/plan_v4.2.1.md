# v4.2.1 — Correctness Patch Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix the wrong or silent results found by reading the v4.2.0 code: wrong SLA timing, skipped update steps, and deletes, file writes and webhook writes that report success after a database error.

**Architecture:** No new subsystems. Each fix makes an existing helper report failure (`bool`, a thrown `RuntimeException`, or a re-read) and makes its callers stop or retry instead of carrying on. The one new route (#583) reuses the REST reply controller and the file checks already in `includes/class-ticket.php`.

**Tech Stack:** PHP 8.0+, WordPress 6.0+, PHPUnit 9 with WP_Mock and `tests/Support/*Wpdb.php` fakes, Playwright (pytest), `@wordpress/scripts` for `assets/src/`. `assets/swh-webhooks.js` is plain JS, not built.

**Spec:** GitHub issues #599, #583, #580, #581, #582, #586, #588, #589 of seanmousseau/Simple-WP-Helpdesk, and the CodeRabbit comments they link on PRs #598 and #607. There is no separate design spec: this plan is the design.
**Milestone:** v4.2.1 "Correctness patch". Out of scope (v4.2.2): #587, #590, #593, #596, #597.
**Baseline:** `dev` at `27ef857`; branch `release/v4.2.1`.

## Global Constraints

- No custom database tables. No new runtime or dev dependencies.
- PHP 8.0 syntax floor; PHPStan level 9 (`phpVersion: 80100`); PHPCS clean. `declare(strict_types=1)` in `src/` classes.
- Hot invariants hold: `swh_set_ticket_status()` (#1), `swh_send_email()` (#2), `swh_update_ticket_fields()` (#19), `swh_insert_helpdesk_reply()` (#20), and webhook deliveries stored only by `Deliveries` and sent only by `Transport::send()` (#21). Nothing in this plan writes `_ticket_status` or a reply comment directly.
- Rate-limit keys stay per-action with the ticket ID (#5).
- Every new user-facing string uses text domain `simple-wp-helpdesk` and goes through `esc_html__()`/`esc_attr__()`.
- A failure message or log line never contains ticket text, a file name, a secret or an address. IDs and codes only.
- Tests that need a database failure use `SqliteWpdb::$fails` (callable on the SQL string) or `TicketTablesWpdb::$fail_on` (substring); do not invent a third mechanism. `tests/Integration/` cannot run (#597, out of scope): every new test is a Unit test or a Playwright section.
- JS under `assets/src/` is rebuilt with `make js-build` and the new `assets/dist/` files are committed in the same PR. Each entry point stays under 40 KB gzip.
- Each PR: updates `CHANGELOG.md` under a new `## [Unreleased]` section at the top (renamed `## [4.2.1]` in Task 17), adds or updates its row in `docs/internal/test-coverage-matrix.md`, and passes `make test-docker` and `make e2e-docker` before merging into `release/v4.2.1`.
- Scan new PHP with Semgrep (`make semgrep`, or MCP `semgrep_scan`).
- Each merge to `dev`, merge to `main` and tag push needs its own approval from Sean. Implementation does not start before Sean approves this plan.

## Review Focus

1. **A database error in the middle of a delete:** the tool stops, says so, and leaves the data it did not delete listed and findable, never "done". (Tasks 9, 12, 13)
2. **A ticket with `warn_hours` greater than or equal to `breach_hours`:** the breach alert still arrives at the breach time, and no "SLA Warning" badge appears. (Task 5)
3. **A site that jumped from 4.0.0 to 4.2.x:** every ticket assigned through inbox bulk assign shows its assignee after the update, and an assignee set later is not overwritten. (Task 7)
4. **A stalled or lost reply request in the portal or the webhook screen:** the client keeps the draft, is told to check before sending again, and no duplicate is sent for them. (Tasks 11, 14, 16)
5. **A request that saves nothing leaves the world as it was:** no uploaded file, no half-saved comment, no changed status, no queued webhook. (Tasks 10, 11, 12)

## Task and PR map

| PR | Branch (into `release/v4.2.1`) | Tasks | Issues | Depends on |
|---|---|---|---|---|
| 1 | `fix/v4.2.1-rest-and-docs` | 1, 2, 3, 4 | #599 (docs, test marks, null version), #583 | — |
| 2 | `fix/v4.2.1-cron-and-upgrade` | 5, 6, 7 | #581, #582, #589, #580 | — |
| 3 | `fix/v4.2.1-delete-and-file-failures` | 8, 9, 10, 11 | #588, #599 (portal, files, cron) | — |
| 4 | `fix/v4.2.1-webhook-failures` | 12, 13, 14 | #586, #599 (Dispatcher, `swh-webhooks.js`) | — |
| 5 | `fix/v4.2.1-scripts-and-release` | 15, 16, 17 | #599 (drawer, portal v2), release | 3 (same controller), 1, 2, 4 for Task 17 |

PRs 1–4 can run in parallel. Task 17 is last and carries the version bump.

## Verification of every point (current code, `27ef857`)

Status: **Open** = still wrong, fixed by the named task. **Fixed** and **No change** are listed in "Checked, no change".

| Issue | Point | Status | Where (file:line) | Task |
|---|---|---|---|---|
| #599 | `faq.md:111` shared-file exception | Open | `docs/faq.md:111`; code `includes/class-ticket.php:784-786, 907-916` (in-use check skips `_ticket_attachment_id`) | 1 |
| #599 | `contract-cron.md:83` same | Open | `docs/internal/contract-cron.md:83` | 1 |
| #599 | `testing-guide.md:242` security marks | Open: rows 76, 79, 80, 81, 84, 86, 87 have no decorator (only 6 tests carry the mark: 16, 17, 24, 25, 26, 27) | `testing/scripts/test_helpdesk_pw.py:5326, 5588, 5645, 5698, 6173, 6470, 6565` | 2 |
| #599 | `openapi.yaml:634` explicit `null` | Open | `src/Rest/V1/TicketsController.php:493-495` (`null === $raw` means "omitted") | 3 |
| #583 | REST reply `attachments[].url` is the raw upload URL | Open | `src/Rest/V1/Schemas/Reply.php:166-181`; reused by `src/Webhooks/Payload.php:112` | 4 |
| #599 | `class-portal.php:609` `link_text` not escaped | Open | `frontend/class-portal.php:603-611` | 11 |
| #599 | `class-portal.php:712` reply reopens from a stale status | Open (also classic branch) | `frontend/class-portal.php:654 (read), 711-713 (write)`; classic `:312` | 11 |
| #599 | `class-cron.php:309` retention-note marker unchecked | Open | `includes/class-cron.php:309` | 10 |
| #599 | `class-ticket.php:301` / `:340` path prefix has no separator | Open (both checks) | `includes/class-ticket.php:299-301, 347-349` | 8 |
| #599 | `class-ticket.php:340` no `Cache-Control` | Open | `includes/class-ticket.php:353-360` | 8 |
| #599 | `TicketController.php:395` upload left after failed insert | Open (same in the ticket editor) | `src/Rest/TicketController.php:394-397`; `admin/class-ticket-editor.php:750-775` | 10 |
| #599 | `TicketController.php:451` `resolve_failed` leaves stale draft and version | Open | `src/Rest/TicketController.php:443-455`; `assets/src/admin-inbox/store/drawer.js:151-169` | 15 |
| #599 | `MetaRow.jsx:27` labels that tokenize alike collide | Open (pathological labels only) | `assets/src/admin-inbox/components/MetaRow.jsx:21-40`; `includes/helpers.php:440-453` | 15 (Q3) |
| #599 | `drawer.js:203` `SAVE_SUCCESS` clears another operation's error | Open | `assets/src/admin-inbox/store/drawer.js:194-200` | 15 |
| #599 | `portal-v2/index.js:215` Remove buttons live while sending | Open | `assets/src/portal-v2/index.js:140-147, 208-217` | 16 |
| #599 | `portal-v2/index.js:242` stalled body locks the composer | Open | `assets/src/portal-v2/index.js:229-243` | 16 |
| #599 | `swh-webhooks.js:638` focus lost after failed log refresh | Open | `assets/swh-webhooks.js:633-640` | 14 |
| #599 | `swh-webhooks.js:681` unanswered Resend treated as "did not run" | Open | `assets/swh-webhooks.js:671-689` | 14 |
| #599 | `swh-webhooks.js:853` edit re-sends the old URL | Open | `assets/swh-webhooks.js:843-860`; server already accepts partial fields `src/Admin/WebhooksAjax.php:344-377` | 14 (Q7) |
| #599 | `swh-webhooks.js:1141` clipboard failure not announced | Open | `assets/swh-webhooks.js:1131-1141` | 14 |
| #599 | `Dispatcher.php:340` failed read deletes the queue | Open at two sites | `src/Webhooks/Dispatcher.php:340-341, 381-384` (`Subscriptions::is_gone()` exists, `Subscriptions.php:141`, unused here) | 13 |
| #599 | `Dispatcher.php:105` `ping()` ignores a failed schedule | Open | `src/Webhooks/Dispatcher.php:96-109, 206` | 13 |
| #599 | `Dispatcher.php:216` final `sync_schedule()` outside the handler | Open | `src/Webhooks/Dispatcher.php:216` | 13 |
| #580 | `Migration::run()` writes `swh_db_version` before the installer reads it | Open | `src/Settings/Migration.php:203, 251`; `simple-wp-helpdesk.php:138`; `includes/class-installer.php:235, 252, 281-306` | 7 |
| #581 | SLA batch refilled by warned tickets | Open | `includes/class-cron.php:396-428` (`$final_levels` is `breach` only while breach is on) | 5 |
| #582 | `date_query.before` uses the warn time | Open | `includes/class-cron.php:424` | 5 |
| #586 | Reset, uninstall and webhook delete report success | Open | `admin/class-settings.php:248-249`; `includes/class-installer.php:436-438`; `src/Admin/WebhooksAjax.php:154-158`; `Subscriptions::purge_all()` and `Deliveries::delete_all()` return `void` | 12, 13 |
| #586 | Meta removed, row with ticket data left | Open | `src/Webhooks/Deliveries.php:808-819` (posts first, results unread) | 12 |
| #586 | Both clean-up queries fail, deliveries sent later | Open | `src/Webhooks/Events.php:156-165`; no ticket check at send, `Dispatcher.php:302-320` | 12 |
| #586 | `queue_full` refusal can stay `swh_sending` | Open | `src/Webhooks/Deliveries.php:230-243` (`finish()` result ignored) | 12 |
| #586 | Retry too early / stale log values when meta not stored | Open | `src/Webhooks/Deliveries.php:759-776` (`update_post_meta()` result ignored) | 12 |
| #586 | Unreadable ticket counts as deleted | Open | `src/Webhooks/Deliveries.php:703-706, 297-301` | 12 |
| #586 | Pause reports success with deliveries still queued | Open | `src/Webhooks/Dispatcher.php:262-280`; `Deliveries::fail_queued()` returns `void` (`:567-576`) | 13 (Q5) |
| #586 | Log shows "No deliveries yet" after a failed query | Open | `src/Webhooks/Deliveries.php:544-558`; `src/Admin/WebhooksAjax.php:237-250` | 12 |
| #588 | File not deletable, reference removed anyway | Open | `includes/class-ticket.php:891` (`wp_delete_file()` unchecked); `includes/class-cron.php:254-266, 361-367` | 9 |
| #588 | Second file's in-use check fails after the first is gone | Open | `includes/class-ticket.php:1051-1057` | 9 |
| #588 | `wp_delete_post()` `null` counts as deleted | Open | `includes/class-ticket.php:1058` | 9 |
| #588 | Reply arriving during ticket retention is deleted with it | Open | `includes/class-cron.php:340-352` | 9 |
| #588 | File-only portal reply succeeds without the file link | Open | `includes/insert-helpdesk-reply.php:303-308` | 10 |
| #588 | Factory reset keeps settings when the names cannot be read | Open | `includes/class-installer.php:349-360` | 9 |
| #588 | Merge ignores a failed grant save | Open | `includes/helpers.php:1005-1015` | 10 |
| #588 | Classic portal emails staff file links that do not open, keeps the files | Open (portal v2 already discards) | `frontend/class-portal.php:293-301, 338-343` (v2: `:737-744`) | 10 (Q8) |
| #589 | Missed hourly event stays missing | Open | `includes/class-installer.php:308-310` (version stored whatever the result) | 7 |
| #589 | Label repair stops half way, caches stale | Open | `includes/class-installer.php:126-136, 145-150` | 7 |
| #589 | SLA breach not stored, email sent again | Open | `includes/class-cron.php:429-433` | 6 |

## Checked, no change

- **#599, 13 documentation points are already fixed** by #607 (`27ef857`): `configuration.md:298`, `faq.md:20`, ADR-0001:39, `api-contract.md:210` and `:227`, `config-reference.md:62`, `contract-cron.md:153`, `contract-file-uploads.md:78`, `contract-portal.md:80`, `contract-anti-spam.md:32`, `contract-settings.md:248`, `data-dictionary.md:94`, `design-document.md:121`. Task 1 only re-reads them after the code changes.
- **#588 `contract-cron.md:88`** (meta-deletion failure not described): described since #607 (`docs/internal/contract-cron.md:85-86, 144`). Task 9 rewrites that paragraph because the behaviour changes.
- **#588 portal v2 unsaved reply** (`class-portal.php:286`, v2 half): the v2 handler already emails the text without file links and deletes the files (`frontend/class-portal.php:737-744`). Only the classic branch is open (Task 10).
- **#586 "Saving a label and switching on a paused webhook can save only the label":** `WebhooksAjax::update()` already says so ("The other changes were saved, but the webhook could not be turned on") and returns the fresh row (`src/Admin/WebhooksAjax.php:409-426`); the script redraws from it (`assets/swh-webhooks.js:857-860`). No code change; Task 13 keeps a test that pins it.
- **#599 `swh-webhooks.js:853`, the `enabled` half:** an edit already sends `enabled` only when the box changed (`assets/swh-webhooks.js:857-860`). Task 14 extends the same rule to the other fields.

## Open questions (need Sean's answer before the task starts)

- **Q1 (#583, Task 4): how do API clients download a reply attachment?**
  - A. New access-checked route `GET /swh/v1/tickets/{id}/replies/{reply_id}/attachments/{index}` and `attachments[].url` points at it. Webhook bodies carry the same URL; the receiver needs an API key with `read` scope.
  - B. Return the portal proxy link (`swh_get_file_proxy_url()`). Rejected by me: it puts the ticket's portal token into every API response and every stored webhook body.
  - C. Keep the raw URL and only document it (what `docs/developer/webhooks.md:91` says today).
  - **Recommend A.** It is the only option that checks access. Plan Task 4 is written for A. This changes API and webhook output, so it needs the changelog line and OpenAPI update in the task.
- **Q2 (#599, Task 3): explicit `"expected_version": null`.** A. Return `400` (as any other non-integer). B. Treat as omitted and document it. **Recommend A:** a client that sends `null` expecting protection would silently lose it.
- **Q3 (#599, Task 15): two configured labels that normalize alike** (`In Progress` and `in_progress`). A. Refuse such a pair when settings are saved, and drop the later duplicate from the drawer dropdown. B. Carry the exact stored label through the admin REST response and the PATCH. **Recommend A:** `swh_resolve_label()` already treats such a pair as ambiguous (`includes/helpers.php:440-453`), B changes the drawer API shape, and A touches only pathological configurations.
- **Q4 (#586, Task 13): webhook deleted but its deliveries could not be cleared.** The clean-up cannot be repeated because the webhook is gone. A. Answer success with a warning naming the problem. B. Also sweep deliveries of unknown webhooks from the one-minute cron. **Recommend A in 4.2.1** and leave B to #593 ("orphan delivery meta rows"), which is v4.2.2. The warning tells the admin the log entries stay until a factory reset.
- **Q5 (#586, Task 13): pause when some queued deliveries could not be failed.** A. Keep it paused, answer success plus a warning; the next cron run fails the rest (`Dispatcher::may_send()` already does). B. Roll the pause back and answer "still active". **Recommend A:** the stored state is what the admin asked for, and B has its own failure case (the rollback write fails).
- **Q6 (#599, Task 11): reopening on a reply that races a close.** A. Re-read the status fresh after the reply is saved and only then reopen (narrows the window to milliseconds). B. Compare-and-set in SQL inside `swh_set_ticket_status()`. **Recommend A.** B changes the central invariant function and belongs with the concurrency work in #587/#590 (v4.2.2).
- **Q7 (#599, Task 14): editing a webhook in a stale form.** A. The edit form sends only the fields the admin changed (label, URL, events), as it already does for `enabled`. B. Reject saves against an outdated revision. **Recommend A.** B needs a per-webhook revision, which is #587's territory.
- **Q8 (#588, Task 10): classic portal reply that cannot be saved.** A. Email staff the text without file links and delete the files, as portal v2 does. B. Keep the files and make the links work. **Recommend A:** no comment references the files, so the proxy cannot authorise them.
- **Q9 (#580, Task 7): sites that already updated past 4.0.2.** The issue asks to run the skipped assignee step once. The pre-2.0.0 steps (email text, old transients) can also be run once; they only touch unchanged default texts and `_transient_swh_gh_release_*` rows. **Recommend running only the assignee step once** (as the issue says); the pre-2.0.0 steps run from the new gate for sites that have not updated yet.
- **Q10 (#582, Task 5): `warn_hours` greater than or equal to `breach_hours`.** A. Skip the warning level (no badge) and show the notice. B. Still write `warn` first. **Recommend A:** a warning after the breach is meaningless.
- **Q11 (housekeeping): `docs/internal/plan_v4.1.0.md`, `v4.1.0-discovery.md` and `v4.1.0-issue-snapshots/` were never archived.** The process says plans move to `archive/` after the release. Archive them in Task 17 as well? **Recommend yes.** It is a `git mv` only; `tests/Unit/Rest/AuthTest.php`, `ErrorsTest.php` and `simple-wp-helpdesk/src/Rest/Auth.php` cite the old path in comments and get the new path.

---

## PR 1 — REST contract and documentation

### Task 1: Qualify the shared Media Library file exception (#599)

**Files:**
- Modify (docs): `docs/faq.md:111` and `:20`, `docs/configuration.md:309`, `docs/security.md:98`, `docs/internal/contract-cron.md:83`, `docs/internal/security-model.md:62`, `docs/internal/contract-file-uploads.md:122`

**Interfaces:** none (wording only).

The fact to state, in the words of `docs/configuration.md:298` (already correct): a pre-1.0 ticket's `_ticket_attachment_id` Media Library item is deleted by retention and ticket deletion unless it is attached to another post or another ticket or reply links to its file; the check does not see another pre-1.0 ticket that points at the same item. Everything else stays "kept".

- [ ] **Step 1:** `grep -rn "still references\|another ticket still uses\|no other post or\|are never deleted" docs README.md` and list every sentence that says shared or Media Library files are always kept. Expected: the seven locations above.
- [ ] **Step 2:** Edit each to qualify the sentence with the exception, or link to `configuration.md#...` (the `Data` section holding line 298). Keep the end-user pages (`faq.md`, `configuration.md`, `security.md`) free of function names.
- [ ] **Step 3:** Re-run the grep. Expected: no sentence left that promises "never deleted" without the exception.
- [ ] **Step 4:** Commit: `docs: qualify the shared pre-1.0 Media Library file exception (#599)`.

### Task 2: Mark the security Playwright sections (#599)

**Files:**
- Modify: `testing/scripts/test_helpdesk_pw.py` (decorators), `docs/internal/testing-guide.md:157` (sentence "Marks: …")
- Test: `cd testing && pytest scripts/test_helpdesk_pw.py --collect-only -m security -q`

- [ ] **Step 1: Failing check.** Run the command above. Expected today: 6 tests collected (16, 17, 24, 25, 26, 27).
- [ ] **Step 2:** Add `@pytest.mark.security` above `test_76_rest_auth`, `test_79_rest_ancillary`, `test_80_rest_rate_limit`, `test_81_rest_capability`, `test_84_webhooks_signing`, `test_86_webhooks_ssrf`, `test_87_restrict_assigned_everywhere`.
- [ ] **Step 3:** Re-run. Expected: 13 collected, and the id list equals the "security" rows of the table in `testing-guide.md:176-245`. Unfiltered CI (`.github/workflows/e2e.yml:99`) is unchanged.
- [ ] **Step 4:** Commit: `test: mark the seven security sections the guide lists (#599)`.

### Task 3: Reject an explicit `null` `expected_version` (#599, Q2 = A)

**Files:**
- Modify: `src/Rest/V1/TicketsController.php` (`parse_expected_version( WP_REST_Request $request )`, `:483-509`), `docs/openapi.yaml:~630` (`expected_version`), `docs/rest-api.md:47`, `docs/internal/api-contract.md:210`
- Run: `bash bin/openapi-sync.sh` (regenerates `docs/openapi.json` and `simple-wp-helpdesk/openapi.json`)
- Test: `tests/Unit/Rest/V1/TicketsControllerTest.php`, `testing/scripts/test_helpdesk_pw.py` (`test_77_rest_tickets_crud`)

**Interfaces:** `parse_expected_version()` keeps its signature `: int|null|\WP_Error`. New rule: key absent returns `null`; key present with value `null` returns `validation_error( array( 'expected_version' => ... ) )` with the existing message.

- [ ] **Step 1: Write the failing test**

```php
public function test_patch_with_explicit_null_expected_version_is_400_and_writes_nothing(): void
// JSON body {"expected_version":null,"subject":"x"} -> WP_Error swh_rest_validation_failed, status 400,
// data.errors has key 'expected_version'; swh_update_ticket_fields() never called.
public function test_patch_without_expected_version_still_skips_the_check(): void // regression, unchanged behaviour
```

- [ ] **Step 2:** `vendor/bin/phpunit --filter TicketsControllerTest`. Expected: the first test FAILS (subject written).
- [ ] **Step 3:** Use `$request->has_param( 'expected_version' )` (true for an explicit `null`) before the `null === $raw` shortcut.
- [ ] **Step 4:** In `test_77_rest_tickets_crud` PATCH with `{"expected_version": null}` over the API: expect `400` and the ticket unchanged. Run `make e2e-docker` at PR end.
- [ ] **Step 5:** Docs: in `openapi.yaml` add to `expected_version`: "Leave the key out to skip the check. `null` is a `400`." Same sentence in `rest-api.md:47`; `api-contract.md:210` "A value that is not a whole number of 1 or more, `null` included, returns `400`". Run `bash bin/openapi-sync.sh`; `git diff --stat` must show both JSON copies.
- [ ] **Step 6:** Commit: `fix(rest): an explicit null expected_version is a 400 (#599)`.

### Task 4: Reply attachment links that check access (#583, Q1 = A)

**Files:**
- Modify: `src/Rest/V1/Schemas/Reply.php` (`from_comment()`, `:166-181`), `src/Rest/V1/RepliesController.php` (new route and callback), `src/Rest/V1/Bootstrap` route registration where `RepliesController` registers (grep `register_routes`)
- Modify (docs): `docs/openapi.yaml` (`Reply.attachments[].url`, new path), `docs/rest-api.md`, `docs/internal/api-contract.md`, `docs/internal/security-model.md` (REST attack surface), `docs/internal/contract-file-uploads.md`, `docs/developer/webhooks.md:91`, `docs/hooks.md` if it repeats the `reply` shape
- Run: `bash bin/openapi-sync.sh`
- Test: `tests/Unit/Rest/V1/RepliesControllerTest.php`, `tests/Unit/Rest/V1/TicketSchemaTest.php` (or a new `ReplySchemaTest.php`), `tests/Unit/Webhooks/PayloadTest.php`, `tests/Unit/Webhooks/ReceiverGuideTest.php`, `testing/scripts/test_helpdesk_pw.py` (`test_78_rest_replies`)

**Interfaces:**
- Produces route `GET /swh/v1/tickets/(?P<id>\d+)/replies/(?P<reply_id>\d+)/attachments/(?P<index>\d+)`, permission: the same `read`-scope callback the reply GET uses, plus `swh_user_can_access_ticket()` for restricted technicians. Streams the file with `Content-Type` from `wp_check_filetype()`, `Content-Disposition: attachment`, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`.
- `Reply::from_comment( WP_Comment $comment ): array` returns `attachments[].url` = `rest_url( 'swh/v1/tickets/{ticket}/replies/{id}/attachments/{index}' )`. `index` is the zero-based position in `_attachments`. `id`, `mime`, `size`, `filename` unchanged.
- Consumes: `swh_ticket_has_file()` / `swh_resolve_file_request()` style checks in `includes/class-ticket.php`; `swh_file_is_inside()` from Task 8 (PR 3). If PR 1 merges first, add the separator check inline and let Task 8 swap it for the helper.

- [ ] **Step 1: Write failing tests**

```php
public function test_reply_attachment_url_is_the_rest_route_not_the_upload_url(): void
// from_comment() for 2 stored URLs -> urls end '/replies/7/attachments/0' and '/attachments/1'; no 'swh-helpdesk' in either.
public function test_attachment_route_streams_the_file_for_a_read_key(): void       // 200, no-store header, nosniff
public function test_attachment_route_refuses_an_internal_note_for_a_read_key(): void // 404, same as the reply GET
public function test_attachment_route_refuses_an_index_that_does_not_exist(): void   // 404
public function test_attachment_route_refuses_a_restricted_technician_on_an_unassigned_ticket(): void // 404
public function test_attachment_route_refuses_a_file_outside_the_plugin_folder(): void // 404, no read
public function test_webhook_reply_payload_carries_the_rest_url(): void            // PayloadTest
```

- [ ] **Step 2:** `vendor/bin/phpunit --filter "RepliesControllerTest|PayloadTest"`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement `RepliesController::get_attachment( WP_REST_Request $request )`: load the reply, `404` when it is not on the ticket or is an internal note for a `read` caller, resolve the `index`th URL with `swh_resolve_upload_url()`, require the result under `swh-helpdesk/` (so a Media Library item is not exposed through this route), then stream. Streaming from REST: return a `WP_REST_Response` and send the bytes from a `rest_pre_serve_request` filter registered for this request only, then return `true`. Log the access with the existing API access log (`ApiAccessLog`) as a `read`.
- [ ] **Step 4:** Update `Reply::from_comment()`. The ticket ID comes from `$comment->comment_post_ID`.
- [ ] **Step 5:** Docs. `openapi.yaml`: new path with `200` (binary), `401`, `403`, `404`; `Reply.attachments[].url` description "address of the download route; needs the same API key". `docs/developer/webhooks.md:91`: replace "The plugin does not add a way to download it" with the route and the API-key requirement; keep `tests/webhook-examples/` in step (`ReceiverGuideTest`). `security-model.md`: one row, route + checks. `rest-api.md` and `api-contract.md`: the route and the changed field. CHANGELOG (Unreleased, **Changed** and **Fixed**): "REST and webhook reply `attachments[].url` now points at a download route that checks the API key; it was the stored upload address." Run `bash bin/openapi-sync.sh`.
- [ ] **Step 6:** `test_78_rest_replies`: create a reply with a file, read it over the API, `GET` the `url` with the key (200, bytes equal), without a key (`401`), and with a key for another ticket's file index (`404`).
- [ ] **Step 7:** `make test-docker`, `make e2e-docker`. Expected: pass. Commit: `fix(rest): reply attachment links go through an access-checked route (#583)`.

---

## PR 2 — Scheduled jobs and upgrade steps

### Task 5: SLA check finds breaches on time and does not starve warnings (#581, #582, Q10 = A)

**Files:**
- Modify: `includes/class-cron.php` (`swh_process_sla_check()`, `:380-455`; new private helper `swh_sla_find_tickets()`), `admin/class-settings.php:~591-600` (notice)
- Modify (docs): `docs/internal/contract-cron.md` (SLA section, `:94-120`), `docs/internal/contract-settings.md`, `docs/internal/config-reference.md` (`swh_sla_warn_hours`), `docs/configuration.md:37-38, 64-70`, `docs/usage.md:105`, `docs/internal/contract-ticket-lifecycle.md` (SLA rows)
- Test: `tests/Unit/SlaCheckTest.php`, `tests/Unit/Settings/SettingsNoticesTest.php`, `testing/scripts/test_helpdesk_pw.py` (`test_44_sla_breach_detection`)

**Interfaces:**
- Produces `swh_sla_find_tickets( int $before_ts, bool $unlabelled_only, int $limit = 20 ): array` returning `WP_Post[]`: open tickets (status in `swh_sla_open_statuses`), `post_date_gmt` before `$before_ts`, oldest first. `$unlabelled_only = true` adds `_ticket_sla_status NOT EXISTS`; `false` excludes only `breach`.
- Behaviour: pass A (only when `breach_hours > 0`): `swh_sla_find_tickets( $breach_time, false )`, mark `breach`, fire `swh_sla_breached`, collect for the digest. Pass B (only when `warn_hours > 0` **and** (`breach_hours` is 0 or `warn_hours < breach_hours`)): `swh_sla_find_tickets( $warn_time, true )`, mark `warn`. A runs first, so a ticket that just breached is no longer unlabelled for B. Limit 20 per pass.

- [ ] **Step 1: Write failing tests** (the evaluator in `SlaCheckTest` must learn `NOT EXISTS` on `_ticket_sla_status` alone, which it already handles for the OR form)

```php
public function test_breach_is_found_at_the_breach_time_when_warn_hours_exceed_breach_hours(): void
// warn 8, breach 4; ticket aged 5 h -> 'breach' and one swh_sla_breached; no 'warn' ever written.
public function test_warned_tickets_do_not_hold_back_new_warnings(): void
// 25 tickets aged 5-6 h already 'warn' (breach 8, warn 4), plus ticket aged 4.5 h with no level
// -> the new one becomes 'warn' in one run.
public function test_breach_pass_is_not_filled_by_warned_tickets(): void
// 25 'warn' tickets aged 5 h and 3 unlabelled tickets aged 9 h -> the 3 reach 'breach'.
public function test_warning_is_skipped_when_warn_is_not_earlier_than_breach(): void // warn 4, breach 4 and warn 6, breach 4
public function test_warn_only_configuration_still_warns(): void                     // breach 0, warn 4
public function test_breach_only_configuration_still_breaches(): void                // warn 0, breach 8
```

Existing tests `test_oldest_tickets_are_checked_first...`, `test_warn_tickets_still_reach_breach_later`, `test_when_breach_is_off...` must keep passing unchanged.

- [ ] **Step 2:** `vendor/bin/phpunit --filter SlaCheckTest`. Expected: the first three new tests FAIL.
- [ ] **Step 3:** Implement the two passes and the helper; drop `$final_levels`. Update the docblock above `swh_process_sla_check()` (it describes the old single query).
- [ ] **Step 4: Settings notice test**

```php
public function test_sla_order_notice_shows_only_when_warn_is_not_earlier_than_breach(): void
// render_general_tab with (4,8) -> no '.swh-sla-order-notice'; (8,4) and (4,4) -> notice with role="status"; (0,4),(4,0) -> none.
```

- [ ] **Step 5:** Render `<p class="description swh-sla-order-notice" role="status">` under the two SLA fields when both are above 0 and warn >= breach. Text: "The warning time is not earlier than the breach time, so tickets get no SLA warning. Use fewer hours for the warning than for the breach."
- [ ] **Step 6:** `test_44_sla_breach_detection`: set warn 8, breach 4 on the settings page, assert the notice is visible, set 4/8, assert it is gone.
- [ ] **Step 7:** Docs as listed; `contract-cron.md` step 3 and "Batching" describe the two passes; CHANGELOG **Fixed**: two lines (late warnings on busy sites #581; breach waits for warn time #582, with the notice).
- [ ] **Step 8:** Commit: `fix(sla): breach and warning checks use their own queries (#581, #582)`.

### Task 6: An SLA breach that is not stored is not announced (#589)

**Files:**
- Modify: `includes/class-cron.php` (breach branch of `swh_process_sla_check()`, `:429-433`)
- Test: `tests/Unit/SlaCheckTest.php`
- Docs: `docs/internal/contract-cron.md` (SLA "Safety" line)

**Interfaces:** none new. Rule: `swh_sla_breached`, the digest entry and `$breach_count` happen only when `update_post_meta( $id, '_ticket_sla_status', 'breach' )` did not return `false`. On `false`: `error_log( sprintf( 'Simple WP Helpdesk: SLA level of ticket %d could not be stored.', $id ) )` and continue; the next run tries again.

- [ ] **Step 1: Write the failing test**

```php
public function test_a_breach_that_cannot_be_stored_sends_no_email_and_no_event_and_is_retried(): void
// OptionStore/MetaStore write for ('_ticket_sla_status') returns false once ->
// breached() === [], wp_mail/swh_send_email not called, level still null;
// second run with the write working -> breached() === [ticket], one email.
```

- [ ] **Step 2:** Run `--filter SlaCheckTest`; expected FAIL. Implement; expected PASS.
- [ ] **Step 3:** Commit: `fix(sla): announce a breach only after it is stored (#589)`.

### Task 7: Update steps run, and retry (#580, #589)

**Files:**
- Modify: `src/Settings/Migration.php` (`run()`, `:203, :251`; new `private const VERSION_OPTION = 'swh_settings_version'`), `includes/class-installer.php` (`swh_run_upgrade_routine()`, `swh_ensure_cron_events()`, `swh_repair_stored_ticket_labels()`, `swh_delete_all_settings()`)
- Modify (docs): `docs/internal/data-dictionary.md:165-168`, `docs/internal/config-reference.md:180-183`, `docs/internal/contract-settings.md` (migration paragraph), `docs/internal/contract-ticket-lifecycle.md:83`, `docs/internal/design-document.md` (upgrade routine row if present)
- Test: `tests/Unit/Settings/SettingsMigrationTest.php`, `tests/Unit/InstallerUpgradeTest.php`, `tests/Unit/LabelRepairTest.php`

**Interfaces:**
- `Migration` gate: reads `swh_settings_version`. When absent it is seeded from `swh_db_version` if that is already `>= '4.1.0'` (the migration must have run: it runs first, on `plugins_loaded` 5) and **not** re-run; otherwise the migration runs and stores `swh_settings_version = '4.1.0'`. `Migration::run()` no longer writes `swh_db_version`.
- `swh_ensure_cron_events(): bool` returns true when every hook is scheduled afterwards.
- One-time flag option `swh_assignee_merge_v1`: the 4.0.2 assignee step (the existing block, guarded by `_ticket_assigned_to` being empty) runs when the flag is unset **or** `db_version < 4.0.2`, then sets the flag. The `< 2.0.0` step stays gated on `swh_db_version`.
- `swh_delete_all_settings()` also deletes `swh_settings_version` and `swh_assignee_merge_v1`.

- [ ] **Step 1: Write failing tests**

```php
// SettingsMigrationTest
public function test_run_does_not_touch_swh_db_version(): void
public function test_site_already_at_db_version_4_1_0_is_marked_migrated_without_rerunning(): void
// flat option value differs from the bag; after run() the bag value is unchanged and swh_settings_version === '4.1.0'.
public function test_fresh_site_is_migrated_once(): void
// InstallerUpgradeTest
public function test_update_from_4_0_1_moves_the_old_assignee_key(): void
// db_version '4.0.1', _ticket_assigned=7 on ticket 5 -> _ticket_assigned_to=7, _ticket_assigned deleted.
public function test_assignee_step_runs_once_on_a_site_already_at_4_2_0(): void
// db_version '4.2.0', flag unset, orphan row present -> moved; flag set; second run does nothing.
public function test_assignee_step_never_overwrites_a_newer_assignee(): void  // _ticket_assigned_to already 9 -> stays 9
public function test_pre_2_0_email_texts_update_when_unchanged_and_only_then(): void // db_version '1.9.0'
public function test_db_version_is_not_advanced_when_a_cron_event_cannot_be_scheduled(): void
// wp_schedule_event returns false for swh_sla_check_event -> update_option('swh_db_version') not called; next call retries.
// LabelRepairTest
public function test_a_repair_that_fails_after_a_change_still_invalidates_cached_queries(): void
// first UPDATE succeeds ($changed), second fails -> wp_cache_set_posts_last_changed() called once, return false.
```

- [ ] **Step 2:** `vendor/bin/phpunit --filter "SettingsMigrationTest|InstallerUpgradeTest|LabelRepairTest"`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement `Migration` gate and installer changes. In `swh_run_upgrade_routine()`: call `swh_ensure_cron_events()` and only then `update_option( 'swh_db_version', SWH_VERSION )`. If it returns false, `return` before storing (the next admin request retries).
- [ ] **Step 4:** In `swh_repair_stored_ticket_labels()` call `wp_cache_set_posts_last_changed()` on every exit once `$changed` is true (use `try/finally`).
- [ ] **Step 5:** Extended runbook: add **Section 8.7 — Upgrade from an old version (v4.2.1+)** to `docs/internal/extended-test-plan.md` (restore a 4.0.1 database snapshot, activate 4.2.1, check an inbox-assigned ticket shows its assignee, `swh_db_version`, `swh_settings_version`, the four hourly events via `wp cron event list`, and that Reports/Settings load). Update the section count in "What this is" if it lists them.
- [ ] **Step 6:** `make test-docker`. Expected: pass. Commit: `fix(upgrade): separate settings version, run skipped assignee step once, retry cron scheduling (#580, #589)`.

---

## PR 3 — Failure handling for deletes, files and replies

### Task 8: File serving checks and headers (#599)

**Files:**
- Modify: `includes/class-ticket.php` (new `swh_file_is_inside()`, `swh_resolve_file_request()` `:297-301`, `swh_serve_file()` `:346-360`, `swh_file_fingerprint()` `:44-47` uses it too)
- Modify (docs): `docs/internal/security-model.md`, `docs/internal/contract-file-uploads.md` (serving section), CHANGELOG
- Test: `tests/Unit/FileAccessTest.php`, `testing/scripts/test_helpdesk_pw.py` (`test_23_file_attachments`)

**Interfaces:**
- Produces `swh_file_is_inside( string $real_path, string $real_dir ): bool`: true only when `$real_path` starts with `$real_dir . DIRECTORY_SEPARATOR` and `is_file( $real_path )`.
- `swh_serve_file()` sends `Cache-Control: no-store, private` and `X-Content-Type-Options: nosniff` before the `Content-Type` header on every 200.

- [ ] **Step 1: Write failing tests**

```php
public function test_a_sibling_folder_with_the_same_prefix_is_outside(): void
// uploads/swh-helpdesk and uploads/swh-helpdesk-old/a.txt -> swh_file_is_inside() false.
public function test_a_directory_is_not_a_file(): void
public function test_resolve_refuses_a_symlink_into_a_sibling_folder(): void   // 404
public function test_served_file_sends_no_store_headers(): void
// swh_serve_file() with a header recorder (headers_list via xdebug_get_headers is unavailable: wrap header() through the existing
// FileAccessTest recorder) -> 'Cache-Control: no-store, private' present before readfile.
```

- [ ] **Step 2:** Run `--filter FileAccessTest`; expected FAIL. Implement; expected PASS. Use the helper at both sites.
- [ ] **Step 3:** `test_23_file_attachments`: fetch an attachment through the proxy as staff; assert response header `cache-control` contains `no-store`.
- [ ] **Step 4:** Commit: `fix(files): check the folder boundary and send no-store on attachment responses (#599)`.

### Task 9: Deletes that fail say so (#588)

**Files:**
- Modify: `includes/class-ticket.php` (`swh_delete_ticket_file()` `:878-892`, `swh_delete_legacy_attachment()` `:895-917`, `swh_delete_ticket_and_files()` `:1039-1062`; new `swh_plan_ticket_file_deletion()`, `swh_plan_legacy_attachment_deletion()`), `includes/class-cron.php` (`swh_purge_ticket_attachments()` `:240-268`, `swh_purge_next_reply_attachments()` `:272-296`, `swh_process_retention_tickets()` `:340-352`), `includes/class-installer.php` (`swh_delete_all_settings()`, `swh_reset_settings()` `:349-379`), `admin/class-settings.php` (factory reset block `:238-262`)
- Modify (docs): `docs/internal/contract-cron.md` (retention "Safety" paragraphs and failure table, `:85-90, 140-150`), `docs/internal/contract-file-uploads.md` (deletion table `:117-129`), `docs/internal/data-dictionary.md`, `docs/faq.md` (deletion paragraph), `docs/configuration.md` (Danger Zone), `docs/troubleshooting.md` if it lists the "files left" notice
- Test: `tests/Unit/DataDeletionTest.php`

**Interfaces:**
- `swh_plan_ticket_file_deletion( string $url, array $except ): ?string`: the real path to delete, or `null` to keep. Reads only. `@throws RuntimeException` on a query failure.
- `swh_plan_legacy_attachment_deletion( int $attachment_id, int $ticket_id, array $except ): bool`: true when the item is to be deleted. Reads only. Throws on a query failure.
- `swh_delete_ticket_file( string $url, array $except ): bool`: plan then `wp_delete_file()`; returns false when the file still exists afterwards. (Kept for the cron jobs.)
- `swh_delete_ticket_and_files( $ticket_id, ?callable $proceed = null ): bool`: plans **every** file and legacy item first (any failure throws before anything is deleted), then calls `$proceed()` when given (false leaves everything as it was and returns true), then deletes files, then `wp_delete_post()`. Returns false when a list was damaged **or a file could not be deleted**; throws `RuntimeException` when `wp_delete_post()` does not return a `WP_Post`.
- `swh_delete_all_settings(): bool` and `swh_reset_settings(): bool`: false when the group names could not be read (`$wpdb->last_error !== ''`) or an option is still there afterwards.

- [ ] **Step 1: Write failing tests** (`TicketTablesWpdb::$fail_on` / `SqliteWpdb::$fails`)

```php
public function test_a_file_that_cannot_be_deleted_makes_ticket_delete_report_files_left(): void // returns false, ticket still deleted
public function test_cron_attachment_retention_keeps_the_reference_of_a_file_it_could_not_delete(): void
// next run finds the same URL and deletes it; no retention note after the first run.
public function test_an_in_use_check_that_fails_on_the_second_file_deletes_nothing(): void
// ticket with 2 files, query fails for file 2 -> RuntimeException, file 1 still on disk, ticket exists.
public function test_wp_delete_post_returning_null_is_a_failure(): void
public function test_ticket_retention_keeps_a_ticket_that_got_a_reply_while_it_was_being_checked(): void
// $proceed re-queries with no_reply_since; a reply inserted between plan and proceed -> nothing deleted.
public function test_factory_reset_stops_when_setting_names_cannot_be_read(): void
// get_col on options fails -> swh_delete_all_settings() false -> redirect with swh_notice=delete_failed, no 'reset' notice.
```

- [ ] **Step 2:** `vendor/bin/phpunit --filter DataDeletionTest`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement the interfaces above. In `swh_process_retention_tickets()` pass a `$proceed` that re-runs `swh_find_ticket_ids_in_any_status()` with the same two conditions plus a new `'id' => $ticket_id` argument (add it to that function's args and docblock) and returns whether the ticket is still listed.
- [ ] **Step 4:** Cron attachment jobs: when `swh_delete_ticket_file()` returns false, log `error_log( 'Simple WP Helpdesk: a file could not be deleted; retention will try again.' )` once per run and leave that ticket's or reply's meta keys in place (return before the clearing loop and the note).
- [ ] **Step 5:** Factory reset (`admin/class-settings.php:238-262`): `if ( ! swh_reset_settings() ) { swh_redirect_deletion_failed( new RuntimeException( 'Settings could not be reset.' ) ); }`. Uninstall already calls `swh_delete_all_settings()`: log and `wp_die()` with the existing "database error" message when it returns false (Task 12 adds the webhook calls to the same guard).
- [ ] **Step 6:** Docs as listed. State the new rules: files are checked before any is deleted; a file that stays is reported as "some files could not be removed" (the existing `swh_files_left` notice) and retention retries it; ticket retention re-checks for replies before deleting.
- [ ] **Step 7:** Commit: `fix(delete): plan every file first, report files left, re-check before retention deletes (#588)`.

### Task 10: Saves that fail leave nothing behind (#588, #599)

**Files:**
- Modify: `includes/insert-helpdesk-reply.php` (`:303-308`), `includes/class-ticket.php` (new `swh_discard_uploads( array $urls ): void`), `frontend/class-portal.php` (`swh_portal_discard_unsaved()` `:554-559`; classic branches `:293-301, 338-343`), `src/Rest/TicketController.php` (`create_reply()` `:394-397`), `admin/class-ticket-editor.php` (`:750-775`), `includes/helpers.php` (`swh_merge_tickets()` `:1005-1015`), `simple-wp-helpdesk.php:282-284` (message), `includes/class-cron.php` (`swh_add_retention_note()` `:293-312`)
- Modify (docs): `docs/internal/contract-portal.md` (failure table `:80-95`), `docs/internal/api-contract.md` (reply insert paragraph, drawer endpoint), `docs/internal/contract-file-uploads.md`, `docs/internal/contract-cron.md` (retention note), `docs/internal/contract-ticket-lifecycle.md` (merge), `docs/internal/design-document.md` (invariant #20 wording)
- Test: `tests/Unit/InsertHelpdeskReplyTest.php`, `tests/Unit/Frontend/PortalReplyPathsTest.php`, `tests/Unit/Rest/TicketControllerTest.php`, `tests/Unit/MergeTicketsTest.php`, `tests/Unit/DataDeletionTest.php`

**Interfaces:**
- `swh_discard_uploads( array $urls ): void`: `swh_delete_file_by_url()` for each. `swh_portal_discard_unsaved()` calls it.
- `swh_insert_helpdesk_reply()` returns `false` (and sets `_swh_insert_reply_last_error['attachments']`) after deleting the comment with `wp_delete_comment( $id, true )` when `update_comment_meta( $id, '_attachments', ... )` returns `false`. Nothing fires, no version bump.
- `swh_merge_tickets()` returns `false` before moving anything when the `_swh_merged_files` or `_swh_merged_into` write returns `false`.
- `swh_add_retention_note()` deletes the comment (`wp_delete_comment( $id, true )`), logs `error_log` with the comment ID only, and does not fire `swh_ticket_replied` when the `_swh_retention_note` write returns `false`.

- [ ] **Step 1: Write failing tests**

```php
// InsertHelpdeskReplyTest
public function test_a_reply_whose_attachment_link_is_not_stored_is_deleted_and_fails(): void
// update_comment_meta('_attachments') false -> returns false, wp_delete_comment called, swh_ticket_replied not fired, last_error has 'attachments'.
// PortalReplyPathsTest
public function test_a_file_only_reply_that_cannot_link_its_file_is_an_error_and_files_are_removed(): void // v2 handler: 500, file deleted
public function test_classic_unsaved_reply_emails_text_without_file_links_and_deletes_the_files(): void  // Q8 = A
public function test_classic_unsaved_reopen_message_deletes_the_files(): void
// TicketControllerTest
public function test_drawer_reply_that_fails_to_insert_deletes_this_requests_uploads_only(): void // 500; a Media Library id untouched
// MergeTicketsTest
public function test_merge_fails_and_moves_nothing_when_the_file_grants_cannot_be_saved(): void
public function test_merge_fails_and_moves_nothing_when_the_merge_link_cannot_be_saved(): void
// DataDeletionTest
public function test_retention_note_without_its_marker_is_deleted_and_not_announced(): void
```

- [ ] **Step 2:** `vendor/bin/phpunit --filter "InsertHelpdeskReplyTest|PortalReplyPathsTest|TicketControllerTest|MergeTicketsTest|DataDeletionTest"`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement. Classic branches: remove `$proxy_urls` from the unsaved `swh_send_email()` calls and always call `swh_portal_discard_unsaved( $rl_key, $attach_urls )`. Drawer controller and ticket editor: `swh_discard_uploads( $attach_urls )` on a falsy comment ID before returning. Update the docblock sentence "uploaded files stay on disk if the insert fails" (`TicketController.php:~351`) and the matching comment in the editor.
- [ ] **Step 4:** Merge AJAX message: "Merge failed. Nothing was moved. Check that both tickets exist, then try again."
- [ ] **Step 5:** Playwright: extend `test_23_file_attachments` (file-only portal reply still shows in the thread, one comment) and `test_43_ticket_merge` (old link of the merged ticket still opens a moved file). No new section.
- [ ] **Step 6:** Commit: `fix(replies): a reply, merge or note that cannot be fully saved is undone, and its uploads removed (#588, #599)`.

### Task 11: Portal v2 message page and the stale reopen (#599, Q6 = A)

**Files:**
- Modify: `frontend/class-portal.php` (`swh_portal_v2_message_page()` `:603-612`; `swh_handle_portal_v2_reply()` `:711-713`; classic reply branch `:311-314`)
- Modify (docs): `docs/internal/contract-portal.md` (reply flow), `docs/internal/contract-ticket-lifecycle.md` (reopen rules)
- Test: `tests/Unit/Frontend/PortalReplyPathsTest.php`, `tests/Unit/Frontend/PortalV2RenderTest.php`

**Interfaces:** new `swh_portal_status_is( int $ticket_id, string $status ): bool`: `wp_cache_delete( $ticket_id, 'post_meta' )` then compares `_ticket_status` to `$status`. A reply reopens a ticket only when this is true **after** the reply is saved; the old `$meta_status` is still used for the data array.

- [ ] **Step 1: Write failing tests**

```php
public function test_a_reply_does_not_reopen_a_ticket_that_was_closed_meanwhile(): void
// status meta 'Resolved' at the first read, 'Closed' at the re-read (MetaStore hook) -> swh_set_ticket_status not called.
public function test_a_reply_still_reopens_a_ticket_that_stays_resolved(): void
public function test_message_page_label_is_escaped(): void
// link_text passed to wp_die() equals esc_html( 'Back to <b>ticket</b>' ) when the translation contains markup.
```

- [ ] **Step 2:** Run `--filter "PortalReplyPathsTest|PortalV2RenderTest"`. Expected FAIL.
- [ ] **Step 3:** Implement; set `$args['link_text'] = esc_html( __( 'Back to your ticket', 'simple-wp-helpdesk' ) )` and correct the `phpcs:ignore` comment at `:611` (WordPress 6.0 escapes `link_url` only). Apply the same fresh check in the classic branch before its `swh_set_ticket_status()`.
- [ ] **Step 4:** `docs`: `contract-portal.md` states the status check is best-effort (two requests in the same instant can still cross); atomic compare-and-set is tracked with #587/#590.
- [ ] **Step 5:** `make test-docker`, `make e2e-docker` (sections 8, 10, 72 cover portal reply and close). Commit: `fix(portal): reply reopens only from a fresh status; escape the message-page link (#599)`.

---

## PR 4 — Webhook database errors

### Task 12: Deliveries report failures instead of hiding them (#586)

**Files:**
- Modify: `src/Webhooks/Deliveries.php` (`add_to_queue()` `:230-243`, `insert()` `:297-301`, `reschedule()`/`settle()` `:527-540, 759-776`, `for_subscription()` `:544-558`, `fail_queued()` `:567-576`, `delete_for_subscription()`/`delete_for_ticket()`/`delete_all()` `:626-657`, `ticket_exists()` `:703-706`, `remove()` `:808-819`), `src/Webhooks/Events.php` (`forget_ticket()` `:156-165`), `src/Webhooks/Dispatcher.php` (`process()` `:302-320`)
- Modify (docs): `docs/internal/contract-cron.md` (webhook sender section), `docs/internal/data-dictionary.md` (delivery post), `docs/internal/security-model.md` (personal data in deliveries), `docs/internal/api-contract.md` (hooks unchanged: note only), `docs/developer/webhooks.md` ("what happens when the site database fails", if the page has such a paragraph)
- Test: `tests/Unit/Webhooks/DeliveriesTest.php`, `tests/Unit/Webhooks/EventsTest.php`, `tests/Unit/Webhooks/DispatcherTest.php`

**Interfaces (all `Deliveries`):**
- `private static function remove( array $ids ): bool`: false as soon as a `DELETE` on `wp_posts` returns `false`; the matching `wp_postmeta` `DELETE` then does **not** run, so a row never loses its meta while keeping its ticket data.
- `public static function delete_for_subscription( string $id ): bool`, `delete_for_ticket( int $id ): bool`, `delete_all(): bool`, `fail_queued( string $id, string $reason ): bool`: false on any failed read (`$wpdb->last_error !== ''` after the ID query) or failed write. `delete_all()` also re-counts: true only when no post of the type and none of the eight meta keys is left.
- `private static function store_meta( int $id, array $meta ): bool`: writes each key with `update_post_meta()`; because that returns `false` for an unchanged value, a `false` is a failure only when a fresh read of the key differs from the value.
- `settle()` calls `store_meta()` and returns false before changing the status when it fails (the delivery stays `swh_sending` under the same claim and is reclaimed).
- `private static function ticket_exists( int $id ): bool` throws `\RuntimeException( 'ticket_unreadable' )` when the read fails. `insert()` removes its row and rethrows (`Events` logs it).
- `public static function for_subscription( string $id, int $limit = 100 ): array` throws `\RuntimeException( 'log_unreadable' )` on a failed query.
- `add_to_queue()`: when the `queue_full` `finish()` returns false, `remove( array( $id ) )` and throw `save_failed`.
- `Dispatcher::process()`: after the claim, if the delivery's ticket ID is above 0 and `Deliveries::ticket_gone( int ): bool` (new, public, `ticket_exists()` negated, catching `ticket_unreadable` as "not gone") is true, delete the delivery and return; if it cannot be read, leave it queued.

- [ ] **Step 1: Write failing tests** (`SqliteWpdb::$fails` on the SQL; `WebhookQueueHarness::$meta_write_fails`)

```php
// DeliveriesTest
public function test_remove_keeps_the_meta_when_the_row_could_not_be_deleted(): void
// DELETE FROM posts fails -> remove() false, the postmeta DELETE never ran, body still readable from the row.
public function test_delete_all_reports_false_when_a_row_is_left(): void
public function test_a_queue_full_refusal_that_cannot_be_stored_is_removed_not_left_sending(): void
// finish() fails -> row gone, RuntimeException save_failed, no swh_webhook_failed fired.
public function test_reschedule_does_not_queue_a_delivery_whose_next_attempt_was_not_stored(): void
// meta_write_fails for META_NEXT -> status stays swh_sending, not queued with an old due time.
public function test_the_log_throws_when_its_query_fails(): void                // 'log_unreadable'
public function test_an_unreadable_ticket_is_not_treated_as_deleted(): void
// ticket read fails -> insert() throws, no delivery kept, no silent return of 0.
public function test_fail_queued_reports_false_when_one_delivery_could_not_be_failed(): void
// EventsTest
public function test_forget_ticket_logs_when_the_cleanup_fails(): void
// DispatcherTest
public function test_a_queued_delivery_of_a_deleted_ticket_is_deleted_not_sent(): void
// both clean-up queries had failed earlier; at send time Transport::send is never called.
public function test_a_delivery_whose_ticket_cannot_be_read_stays_queued(): void
```

- [ ] **Step 2:** `vendor/bin/phpunit --filter "DeliveriesTest|EventsTest|DispatcherTest"`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement the interfaces. `Events::forget_ticket()` logs through `Events::log( 'ticket deletion', ... )` only for a `\Throwable`; for a `false` return it logs the fixed line `Simple WP Helpdesk: webhook deliveries of ticket %d could not be deleted.` (ID only).
- [ ] **Step 4:** Docs: `contract-cron.md` webhook section gains a "Database errors" table (one row per case above: what the user sees, what is retried). `docs/faq.md:111` keeps its warning that a failed delivery clean-up shows no error, and adds that deliveries of a deleted ticket are not sent even if they were left behind.
- [ ] **Step 5:** Commit: `fix(webhooks): the delivery store reports database errors and never sends a deleted ticket's data (#586)`.

### Task 13: Subscriptions, Dispatcher and the admin calls (#586, #599)

**Files:**
- Modify: `src/Webhooks/Subscriptions.php` (`purge_all()` `:338-350`), `src/Webhooks/Dispatcher.php` (`sync_schedule()` `:96-109`, `ping()` `:184-218`, `set_enabled()` `:262-280`, `may_send()` `:332-346`, `attempt()` `:381-384`), `src/Admin/WebhooksAjax.php` (`handle_delete()` `:149-162`, `handle_log()` `:237-250`, `update()` pause path `:409-426`), `admin/class-settings.php:248-249`, `includes/class-installer.php:436-438`, `assets/swh-webhooks.js` (warning display for Q4/Q5, see Task 14)
- Modify (docs): `docs/internal/contract-cron.md`, `docs/internal/contract-settings.md` (factory reset), `docs/faq.md` and `docs/configuration.md` (what Factory Reset reports), `docs/internal/api-contract.md` (AJAX error codes `swh_webhook_log_failed`, warning on delete and pause)
- Test: `tests/Unit/Webhooks/DispatcherTest.php`, `tests/Unit/Webhooks/SubscriptionsTest.php`, `tests/Unit/Admin/WebhooksAjaxTest.php`, `tests/Unit/Webhooks/FactoryResetTest.php`, `tests/Unit/Webhooks/UninstallTest.php`

**Interfaces:**
- `Subscriptions::purge_all(): bool`: true only when a final `SELECT COUNT(*)` over `wp_options` for `STATE_PREFIX`, `SLOW_PREFIX`, `OPTION` and `THRESHOLD_OPTION` returns 0, read straight from the database; false when the name query failed.
- `Dispatcher::sync_schedule(): bool`: true when the event exists or is not needed after the call; false when `wp_schedule_event()` returned `false`/`WP_Error` or the read failed.
- `ping()`: if the first `sync_schedule()` is false, settle the stored ping as failed (`save_failed`) without sending, and return `failure( 'save_failed' )`. The last `sync_schedule()` is wrapped in `try/catch \Throwable` and logged with `Events::log( Payload::PING, $e )`; the result of the attempt is still returned.
- `may_send()` and `attempt()`: use `Subscriptions::is_gone( $id )` instead of `null === find()`. `may_send()` returns `null` ("not now") when the subscription is neither gone nor readable; `attempt()` returns `retry( 'subscription_unreadable' )`.
- `Dispatcher::set_enabled( string $id, bool $enabled ): bool` is unchanged. Pause (Q5 = A): `fail_queued()` returning false does not roll the flag back; `WebhooksAjax::update()` adds `{ code: 'queue_cleanup_pending', message: 'Paused. A few queued deliveries will be marked failed by the next run (within a minute).' }` to `warnings`. Reading that outcome needs `Dispatcher::last_cleanup_complete(): bool` (static, set by `set_enabled()`).
- `handle_delete()` (Q4 = A): after `Subscriptions::delete()` succeeds, if `Deliveries::delete_for_subscription()` is false answer success with `warnings: [ { code: 'log_not_cleared', message: 'The webhook was deleted, but some of its delivery log could not be removed. The entries stay until a factory reset.' } ]`.
- `handle_log()`: catches `RuntimeException( 'log_unreadable' )` and answers `500` `swh_webhook_log_failed` ("The delivery log could not be read. Try again.") so the screen's own error state shows, never the empty state.
- Factory reset (`admin/class-settings.php`) and uninstall (`class-installer.php`): `if ( ! ( Subscriptions::purge_all() && Deliveries::delete_all() ) )` → factory reset redirects `swh_notice=delete_failed` through `swh_redirect_deletion_failed()`; uninstall logs and `wp_die()`s with the existing message from Task 9.

- [ ] **Step 1: Write failing tests**

```php
// DispatcherTest
public function test_a_failed_subscription_read_does_not_delete_the_queue_in_may_send(): void
public function test_a_failed_subscription_read_does_not_fail_the_delivery_as_deleted_in_attempt(): void // retry subscription_unreadable
public function test_ping_fails_without_sending_when_the_cleanup_event_cannot_be_scheduled(): void // Transport::send not called
public function test_ping_returns_its_result_when_the_final_schedule_sync_throws(): void
public function test_pause_succeeds_and_reports_pending_cleanup_when_a_queued_delivery_cannot_be_failed(): void
public function test_label_saved_but_enable_failed_still_reports_the_partial_save(): void // pins the "No change" item
// SubscriptionsTest
public function test_purge_all_returns_false_while_an_option_is_left(): void
// WebhooksAjaxTest
public function test_delete_warns_when_the_delivery_log_could_not_be_cleared(): void
public function test_log_answers_500_not_an_empty_list_when_its_query_fails(): void
// FactoryResetTest / UninstallTest
public function test_factory_reset_reports_failure_when_webhook_data_remains(): void
public function test_uninstall_keeps_the_plugin_when_webhook_data_remains(): void
```

- [ ] **Step 2:** `vendor/bin/phpunit --filter "DispatcherTest|SubscriptionsTest|WebhooksAjaxTest|FactoryResetTest|UninstallTest"`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement. `swh_webhook_log_failed` and the two warning codes are added to `WebhooksAjax` constants and the `docs/internal/api-contract.md` AJAX table.
- [ ] **Step 4:** Extended runbook: in **8.6** add a step "8.6.4 — Pause and delete report their clean-up" (pause a webhook with queued deliveries, delete it, confirm the log shows the failed rows then disappears); visual suite: add slug `07-webhooks-warning` (Integrations after a delete that returned a warning, captured by forcing `log_not_cleared` with a filter or a read-only DB user) to `docs/internal/visual-regression-suite.md`.
- [ ] **Step 5:** `make test-docker`. Commit: `fix(webhooks): clean-up results are checked, unreadable subscriptions are not treated as deleted (#586, #599)`.

### Task 14: Webhook screen script (#599, Q7 = A)

**Files:**
- Modify: `assets/swh-webhooks.js` (`onLogReload()` `:633-640`, `onResend()` `:642-690`, `onSave()` `:843-905`, `doCopy()` `:1103-1145`, a `warnings` display for Task 13), `admin/class-webhooks-ui.php` (new `i18n` strings: `resendUnknown`, `copyFailedLive`), `docs/internal/accessibility.md` (live-region rule for copy), `docs/internal/i18n.md` (only if it lists strings), CHANGELOG
- Test: `testing/scripts/test_helpdesk_pw.py` (`test_83_webhooks_crud`, `test_85_webhooks_retry`)

**Interfaces:**
- `onLogReload`: on rejection, `moveFocus` to `.swh-webhook-log-retry` in the redrawn panel (focus is queued until `run()` finishes), then rethrow.
- `onResend` error branch: treat as an unknown outcome. Reset the label, call `loadLog( id, true )` with its failure swallowed, `notifyError( i18n.resendUnknown )` ("No answer. The copy may already be queued. Check the delivery log before you resend."), never resend automatically.
- `onSave` edit: remember `formLabel`, `formUrl`, `formEvents` when the form opens (next to `formEnabled`, `:816`), and put `label`, `target_url`, `events` into the payload only when they differ. When nothing differs and `enabled` did not change, show the existing "nothing to save" text without a request. Create still sends everything.
- `doCopy` failure paths: set `refs.secretLive.textContent = i18n.copyFailedLive` ("Copy failed. Select the secret and copy it by hand.") in both `toast( i18n.copyFailed )` branches; the secret stays visible and selectable.

- [ ] **Step 1: Failing Playwright assertions** (extend the named sections; they fail on `dev` today)
  - `test_83`: open a webhook's log, intercept `swh_webhook_log` with a non-JSON `200`, click Refresh: assert focus is on the **Try again** button. Edit only the label while a second request changes the URL: assert the stored URL is the new one (`Subscriptions` read via the AJAX list). Stub `navigator.clipboard.writeText` to reject and `document.execCommand` to return false: assert `#swh-webhook-secret-live` has the failure text.
  - `test_85`: abort the `swh_webhook_redeliver` response after the request is sent: assert the message tells the admin to check the log and the log was reloaded.
- [ ] **Step 2:** Run `make e2e-docker`. Expected: the new assertions FAIL.
- [ ] **Step 3:** Implement. Keep ES5 style used in this file (`var`, `function`).
- [ ] **Step 4:** `make e2e-docker`. Expected: PASS. Commit: `fix(webhooks-ui): focus, unknown resend outcome, changed-fields edit, clipboard announcement (#599)`.

---

## PR 5 — Admin and portal scripts, and the release

### Task 15: Inbox drawer (#599, Q3 = A)

**Files:**
- Modify: `assets/src/admin-inbox/store/drawer.js` (reducer `SAVE_SUCCESS` `:194-200`; `sendReply` thunk `:120-169`), `src/Rest/TicketController.php` (`create_reply()` `:443-455`), `assets/src/admin-inbox/components/MetaRow.jsx` (`:21-40`), `admin/class-settings.php` (settings save validation for statuses and priorities), `assets/dist/*` (rebuilt)
- Modify (docs): `docs/internal/api-contract.md` (drawer endpoint partial-success shape), `docs/internal/js-architecture.md` (store error ownership), `docs/internal/config-reference.md` (label rule), `docs/configuration.md` (statuses and priorities), `docs/internal/contract-settings.md`
- Test: `tests/Unit/Rest/TicketControllerTest.php`, `tests/Unit/Settings/SettingsNoticesTest.php`, `testing/scripts/test_helpdesk_pw.py` (`test_66_drawer_opens_and_edits_status`, `test_67_drawer_concurrency_conflict_shows_banner`)

**Interfaces:**
- `create_reply()` when a reply was saved but `mark_resolved` failed: **HTTP 200** with the normal ticket body plus `resolve_error: { code: 'resolve_failed', message: string }` (was `500` with no ticket). When nothing was saved (no reply) it stays `500`.
- `sendReply` thunk: on a response with `resolve_error`, dispatch `SAVE_SUCCESS` (new ticket and version), `CLEAR_DRAFT`, then `SAVE_ERROR` with the message so the banner shows and the next send does not conflict.
- Reducer: `SAVE_SUCCESS` no longer sets `error: null`; `SAVE_START` still clears it.
- Settings save (Q3 = A): a statuses or priorities list in which two entries have the same `swh_normalize_label()` is refused with a notice naming the pair; the previous value stays. `MetaRow.jsx` drops the later duplicate option (defensive, for already-stored lists).

- [ ] **Step 1: Write failing tests**

```php
// TicketControllerTest
public function test_reply_saved_but_resolve_failed_answers_200_with_the_ticket_and_resolve_error(): void
public function test_resolve_only_failure_without_a_reply_still_answers_500(): void
// SettingsNoticesTest
public function test_statuses_that_normalize_alike_are_refused_on_save(): void   // 'In Progress,in_progress'
public function test_priorities_that_normalize_alike_are_refused_on_save(): void
```

  Playwright: `test_67` extended: two overlapping meta PATCHes where the first fails and the second succeeds keep the error banner; `test_66` extended: set the resolved status to a label not in the list, send a reply with "mark resolved": the draft clears, the banner shows the resolve message, and the next send does not return `409`.
- [ ] **Step 2:** Run the PHPUnit filter and `make e2e-docker`. Expected: new assertions FAIL.
- [ ] **Step 3:** Implement. Run `make js-build` and commit `assets/dist/`; check each entry is under 40 KB gzip (`gzip -c assets/dist/admin-inbox.js | wc -c`).
- [ ] **Step 4:** Commit: `fix(inbox): keep other saves' errors, reconcile a resolve failure, refuse labels that collide (#599)`.

### Task 16: Portal v2 composer (#599)

**Files:**
- Modify: `assets/src/portal-v2/index.js` (`renderAttachmentList()` `:120-153`, `setSending()` `:208-217`, submit handler `:229-243`), `frontend/class-portal.php` (form `data-error-timeout` attribute next to `data-error-failed`), `assets/dist/portal-v2.js` (rebuilt)
- Modify (docs): `docs/internal/contract-portal.md` (v2 composer behaviour), `docs/internal/accessibility.md` (error announcement), CHANGELOG
- Test: `testing/scripts/test_helpdesk_pw.py` (`test_72_portal_v2_renders_conversation`)

**Interfaces:**
- `setSending( true )` also sets `disabled` on every `.swh-portal-v2-attachment-remove` button and `setSending( false )` re-enables them.
- The `fetch()` uses an `AbortController`; the whole exchange including `response.json()` is cancelled after **120 000 ms** (`const SEND_DEADLINE_MS = 120000`). On abort: `setSending( false )`, keep the text and files, `showError( form.dataset.errorTimeout )`: "We did not get an answer. Your reply may already be sent. Check the conversation before you send it again."

- [ ] **Step 1: Failing Playwright assertions** in `test_72`: while a reply request is held open (`page.route` fulfilling late), the Remove buttons are `disabled`; after a fulfilled-with-stalled-body response and a clock advance past 120 s (`page.clock.fast_forward`), the composer is writable again, the text is still there, and the error text appears.
- [ ] **Step 2:** `make e2e-docker`; expected FAIL. Implement; `make js-build`; commit `assets/dist/`.
- [ ] **Step 3:** Visual suite: add slug `portal-send-timeout` (Portal frontend table) to `docs/internal/visual-regression-suite.md`.
- [ ] **Step 4:** Commit: `fix(portal): disable Remove while sending; give a stalled reply a way out (#599)`.

### Task 17: Release sweep, version bump and plan archive

**Files:**
- Modify: `simple-wp-helpdesk/simple-wp-helpdesk.php:5, 19` (`Version: 4.2.1`, `SWH_VERSION`), `simple-wp-helpdesk/readme.txt` (`Stable tag`, `= 4.2.1 =` changelog entry at `:77`, upgrade notice at `:411`), `docs/openapi.yaml` (`info.version`) then `bash bin/openapi-sync.sh`, `README.md:7`, `CLAUDE.md:9`, `docs/index.md:14`, `CHANGELOG.md` (`## [Unreleased]` becomes `## [4.2.1] — <date> — Correctness patch`), `docs/internal/README.md` (routing: current plan), `docs/internal/test-coverage-matrix.md` (rows for Tasks 3–16), `docs/internal/lessons-learned.md`, `docs/internal/roadmap.md` and `release_v4.x.x_roadmap.md` (4.2.1 shipped; 4.2.2 list unchanged), `docs/internal/testing-guide.md` and `CLAUDE.md` if the section count changed (it should not), `SECURITY.md` only if Task 8 or 4 is described as a fix there
- Move: `git mv docs/internal/plan_v4.2.0.md docs/internal/archive/plan_v4.2.0.md`; after the release ships, `git mv docs/internal/plan_v4.2.1.md docs/internal/archive/plan_v4.2.1.md` (and, if Q11 = yes, the v4.1.0 plan, discovery and snapshots, updating the comments in `tests/Unit/Rest/AuthTest.php`, `ErrorsTest.php` and `simple-wp-helpdesk/src/Rest/Auth.php` and `includes/helpers.php:1363`)
- Run: `wp i18n make-pot . languages/simple-wp-helpdesk.pot --domain=simple-wp-helpdesk --slug=simple-wp-helpdesk` (new strings from Tasks 5, 13, 14, 16)
- Test: `tests/Unit/InstallerUpgradeTest.php` (version constant), `make test-docker`, `make e2e-docker`

- [ ] **Step 1:** Do the edits above. The CHANGELOG entry groups by **Fixed** (every task), **Changed** (#583 attachment `url`, #582 notice, Q3 settings refusal), **Security** (Task 8 `no-store` and folder boundary). Each line cites its issue number.
- [ ] **Step 2:** Documentation review per `planning-and-release-process.md` Gate 2: end-user `docs/`, every internal doc touched in PRs 1–5, `CLAUDE.md`, `README.md`, `CHANGELOG.md`, `SECURITY.md`, `CONTRIBUTING.md`.
- [ ] **Step 3:** `grep -rn "4\.2\.0" README.md CLAUDE.md docs/index.md simple-wp-helpdesk/simple-wp-helpdesk.php simple-wp-helpdesk/readme.txt docs/openapi.yaml` shows no leftover current-version string (history lines in CHANGELOG and readme are expected).
- [ ] **Step 4:** Extended runbook sign-off: run sections 6, 8.5, 8.6 and the new 8.7 against the dev site; run the visual suite for the rows added in Tasks 13 and 16; paste both sign-off blocks into the release PR.
- [ ] **Step 5:** `make test-docker`, `make e2e-docker`. Expected: both pass.
- [ ] **Step 6:** Commit: `chore: 4.2.1 version bump, changelog and documentation sweep`. Stop for Sean's approval before the release branch goes to `dev`.

---

## Self-review

- **Coverage:** every row of the verification table names a task; "No change" items name the file and line that settle them. #599's 35 points: 13 docs already fixed, 4 docs open (`faq.md:111`, `contract-cron.md:83`: Task 1; `testing-guide.md:242`: Task 2; `openapi.yaml:634`: Task 3), 18 code points (Tasks 8, 10, 11, 13, 14, 15, 16). #586 has nine cases: eight open (Tasks 12, 13), one No change. #588 has eight cases plus the two #598 points (Tasks 9, 10; docs point No change).
- **Test coverage by suite:** PHPUnit in every task except 1, 2, 14, 16 (script and docs only; Playwright covers them); Playwright extends existing sections (44, 43, 23, 66, 67, 72, 77, 78, 83, 85) so the section count stays 87; extended runbook gains 8.7 (upgrade) and 8.6.4 (webhook clean-up); visual suite gains `07-webhooks-warning` and `portal-send-timeout`, and the SLA notice is covered by the existing `01-general` capture (re-capture it with warn above breach).
- **Interface consistency:** `swh_file_is_inside()` (Task 8) is used by Task 4; `swh_discard_uploads()` (Task 10) by Tasks 10 and the portal helper; `Deliveries::remove()`, `delete_*()`, `fail_queued()` return `bool` in Task 12 and are read in Task 13; `swh_delete_all_settings(): bool` (Task 9) is read by the uninstall guard in Task 13; the `swh_settings_version` and `swh_assignee_merge_v1` options are deleted by `swh_delete_all_settings()` (Task 7).
- **Proportion:** bodies are left to the implementer; each step names signatures, test names with their assertions, and exact values (120 000 ms, 20 per pass, the 13 security-marked tests).
- **Not in this plan:** anything from #587, #590, #593, #596, #597. Where a point needs one of them it is an open question (Q4, Q6, Q7).
