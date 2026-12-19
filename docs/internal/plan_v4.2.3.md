# v4.2.3 "Polish" Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Clear every open item in #593, #596, #597, #630 and #632 (plus PRs #603 and #544): user-visible fixes in Reports, dark mode, keyboard use and the portal; the missing admin pieces; the concurrency and webhook edges; and the tooling, tests and docs. Nothing 4.2.2 guarantees may regress.

**Architecture:** Ten themed PRs into `release/v4.2.3`, run one at a time. Tooling and the integration suite land first, because they change the gate and give PR 8/9 their real-database race harness. The riskiest change is PR 8's `TicketTransaction`: the version claim and the field write commit together on InnoDB, the lifecycle hooks fire after COMMIT, and MyISAM keeps the 4.2.2 behaviour.

**Tech stack:** PHP 8.0+ / WordPress 6.0+, `@wordpress/scripts` React admin bundles, PHPUnit + WP-Mock (unit), wp-phpunit (integration, new in CI), Playwright (Python), MySQL 8.0 / MariaDB 10.6 / 11.4.

**Spec:** `docs/superpowers/specs/2026-12-19-v4.2.3-polish-design.md` (approved 2026-12-19). Read it with this plan: its 13 decisions and "Calls I made" bind every task.

## Global constraints

- Hot invariants in `CLAUDE.md` and `design-document.md`. Especially #1 `swh_set_ticket_status()`, #2 `swh_send_email()`, #3 `hash_equals()`, #6 no custom tables, #18 version CAS, #19 `swh_update_ticket_fields()`, #20 `swh_insert_helpdesk_reply()` and #21 webhook storage and transport.
- WP 6.0+, PHP 8.0+. SQL must work on MySQL 8.0, MariaDB 10.6 and 11.4, and on MyISAM tables.
- No new runtime or dev dependency beyond the two approved: the Redoc packaging, only if Task 7.5's capture proves it is needed, and the pinned WordPress-core download. Anything else needs fresh approval (`dependencies.md`).
- No PHPStan baseline entries, and no `nosemgrep` where code can be fixed instead.
- No new third-party requests from the admin or the portal.
- Every user-facing string is translatable, and the `.pot` is regenerated at release. Admin JS strings go through the existing localised objects (there is no `wp_set_script_translations()`).
- WCAG 2.2 AA (`accessibility.md`): 4.5:1 for text, 3:1 for UI parts, visible focus, and keyboard reachability.
- Process (`planning-and-release-process.md`):
  - one PR at a time, each cut from `release/v4.2.3` after the previous one merges;
  - `make test-docker` and `make e2e-docker` before each merge;
  - Opus reviews PR 8 and PR 9, and Sonnet reviews the rest;
  - every approval covers one action only.
- Test data starts with `CLAUDE-TEST-`. Never print or commit a secret.

## Rulings made while planning

These are binding and override the findings:
1. **PR order changed from the spec.** The integration suite is now PR 2, so PR 8/9 race tests can live in it.
2. **No Redoc npm package yet.** Redoc is already self-hosted; only its logo is remote (Task 7.5).
3. **The composer is hidden on Closed tickets.** A reply there does not reopen the ticket. The partial that replaces it keeps what "Reopen ticket" needs.
4. **Portal close and reopen get status guards as well as anti-spam.** The contract already promises the guards.
5. **The first-seeding race is closed, not documented** (Task 8.4). Its backfill runs from WP-Cron.
6. **The four lifecycle hooks fire after COMMIT** (Task 8.6). A filter, `swh_ticket_write_transactions`, can turn the transaction off.
7. **CI runs the integration suite on three databases**, and `failOnRisky` is now permanent.
8. **Three items are already done** and only recorded:
   - redeliver "Try again" (bdc16b4);
   - internal-note names on the client path (`$include_internal`, FileAccessTest);
   - v2 link-expiry checks.
9. **Inbound email over 64 KB keeps a shortened message** with a note and a staff notice (Task 6.3). Confirmed by Sean at plan approval (2026-12-19).

## Review focus

Things no task's own tests would catch, ranked by how likely they are to bite a real user. Each now has a test in the task named.

1. **A site with a slow or large `wp_postmeta`:** the transaction's lock wait must not turn a normal save into a timeout. Task 8.8 test 5 bounds the loser at under 10 s with a 1 s winner.
2. **A theme or plugin that adds its own `.wrap` background in admin dark mode:** the dark canvas is scoped to plugin screens only. Task 4.2 adds `test_dark_canvas_is_limited_to_plugin_screens`, checking that the WP Dashboard is unchanged.
3. **A reply exactly at the 64 KB limit, or with multibyte characters around it:** the cut must not split a UTF-8 character. Task 6.1 and 6.3 include a 4-byte emoji at the boundary.
4. **A ticket merged after it was rated:** the rating must stay on the target ticket's history as the contract says, with no double count in Reports. Task 6.7 adds `test_a_merged_rated_ticket_is_counted_once`.
5. **A site that opens many admin tabs during the version backfill:** no request may run it (Task 8.4 asserts that no admin request calls `swh_seed_missing_versions()`).

## PR table

| PR | Theme | Tasks | Reviewer | Size |
|---|---|---|---|---|
| 1 | Tooling & test hygiene | 1.1–1.10 | Sonnet | L |
| 2 | Integration suite (#597) | 2.1–2.5 | Sonnet | L |
| 3 | Reports | 3.1–3.4 | Sonnet | M |
| 4 | Dark mode & contrast | 4.1–4.9 | Sonnet | L |
| 5 | Keyboard & accessibility | 5.1–5.3 | Sonnet | M |
| 6 | Portal, tickets & files | 6.1–6.15 | Sonnet (6.1–6.3 and 6.8 checked by Opus in the final review) | L |
| 7 | Admin features | 7.1–7.6 | Sonnet | L |
| 8 | Ticket versions | 8.1–8.10 | **Opus** | L |
| 9 | Webhooks | 9.1–9.9 | **Opus** | L |
| 10 | Docs & runbooks | 10.1–10.7 | Sonnet | M |

After PR 10: an Opus whole-release review, then the Gate 2 release PR into `dev`, then Gate 3, with the extended suite and the visual sweep against the kept 4.2.2 baseline where one exists.

---

## PR 1 — Tooling & test hygiene

Branch: fix/v4.2.3-tooling · Reviewer: Sonnet · Size: L

Lands first: the stubs bump and the Semgrep/redocly pins change what every later PR is gated by. Inside the PR, order is 1.1 → 1.10 as numbered; `failOnRisky` (Task 1.6) comes after every other test edit. Paths under `simple-wp-helpdesk/` unless they start with `tests/`, `docs/`, `bin/`, `docker/`, `testing/`, `.github/`. No new Playwright section; section 86 is amended (Task 1.7).

**Covers** (source: #632 / PR #603, #593, #630, PR #544):

| Source line | Task |
|---|---|
| #632 / #603 apply wordpress-stubs 7.2, fix the 28 PHPStan errors in code, no baseline | 1.1, 1.2 |
| #593 Semgrep Python deps not pinned in the gate image; `@redocly/cli@latest`; `SEMGREP_CONFIG`/`SEMGREP_TARGET` `?=` | 1.3 |
| #593 `bin/openapi-sync.sh` unquoted heredoc | 1.4 |
| #593 `BootstrapTest`, `FactoryResetTest`, `TicketsControllerTest` fail alone; tests not restoring `$GLOBALS['wpdb']`, `error_log`, webhook statics (`InternalNoteFlagTest`, `WebhookQueueHarness`) | 1.5 |
| #593 5 risky PHPUnit tests, two end in `assertTrue(true)`; unused harness recorders; `test_a_deleted_name_is_not_issued_again` name (also #630) | 1.6 |
| #593 section 86 accepts any `https://`; Python sample receiver single-threaded | 1.7 |
| #593 / #630 `capture_screenshots.py` login + theme tab | 1.8 |
| #630 give each npm override its advisory id, parent, drop condition; consider scoping | 1.9 |
| PR #544 dev-secrets loader (reworked for OpenBao) | 1.10 |

### Task 1.1: Narrow ids, deps and types so they pass on stubs 6.9 and 7.2

**Files:**
- Modify: `admin/class-ticket-editor.php:157,629`, `admin/class-ticket-list.php:418`, `frontend/class-portal.php:44,192,246,321`, `includes/class-cron.php:197,249,254,307,390,398,445`, `includes/helpers.php:203,239,1046,1056,1167,1360`, `includes/deprecations.php:59`, `includes/class-installer.php:529`, `src/Rest/TicketController.php:366`, `src/Rest/TechniciansController.php:82-83`, `admin/class-reporting-ui.php:99`, `admin/class-ticket-inbox.php:103`, `admin/class-views-settings.php:50`
- Test: `tests/Unit/Deprecations/` (existing), `tests/Unit/ScriptDepsTest.php` (new), `tests/Unit/Rest/TechniciansControllerTest.php`

**Interfaces:**
- Changes: `swh_filter_known_script_deps( array $deps ): array` now returns `list<non-empty-string>` (docblock `@return list<non-empty-string>`); the four other `$deps` builders route through it.
- No behaviour change for valid input. Invariants #1 and #8 are not touched (the `delete_*_meta` keys here are retention and read-state keys).

- [ ] **Step 1: Failing tests**
  - `ScriptDepsTest::test_empty_and_non_string_handles_are_dropped`: input `array( 'a', '', 7, 'b' )` returns `array( 'a', 'b' )` with keys `0,1`.
  - `DeprecatedActionTest::test_an_associative_args_array_reaches_the_hook_as_a_list` (extend the existing deprecations test): `swh_do_deprecated_action( 'x', array( 'k' => 1 ), '4.2.3', 'y' )` calls `do_action_deprecated` with `array( 1 )`.
  - `TechniciansControllerTest::test_a_row_that_is_not_a_wp_user_is_skipped`: `get_users` returns one `WP_User` and one `stdClass`; the response holds one entry.
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter 'ScriptDepsTest|DeprecatedActionTest|TechniciansControllerTest'`. Expected: fail.
- [ ] **Step 3: Implement.** Ids: a real `< 1` guard before the first `delete_post_meta` / `delete_comment_meta` in each function (return early; `swh_purge_ticket_attachments()` and `swh_keep_only_failed_files()` return `false` for an id below 1); in `class-ticket-editor.php:157` add `$post->ID > 0 &&`. Portal handlers: replace the `0 === $ticket_id` bail-out with `$ticket_id < 1` before the first delete. Deps: as in Interfaces. `$args = array_values( $args )` before `do_action_deprecated`. `count()` site: `is_array( $posts ) ? count( $posts ) : 0`. `set_role`: `is_string( $role ) && '' !== $role ? $role : 'subscriber'`. TechniciansController: `if ( ! $u instanceof \WP_User ) { continue; }`. No ignores, baselines, `assert()` or inline `@var`.
- [ ] **Step 4: Run** the filtered tests (pass), then `make test-docker` (passes on stubs 6.9).
- [ ] **Step 5: Commit** `fix: narrow ids and script deps so they type-check on wordpress-stubs 7.2`.

### Task 1.2: Bump `php-stubs/wordpress-stubs` to ^7.2
`includes/helpers.php:239` (script deps) is fixed in Task 1.1; here only re-run PHPStan and fix whatever 1.1 did not cover.


**Files:**
- Modify: `composer.json:17` (`"php-stubs/wordpress-stubs": "^7.2"`), `composer.lock` (regenerated), `includes/helpers.php:239`, `docs/internal/dependencies.md:56`
- Docs: `docs/internal/dependencies.md` (add a "How to bump the stubs" note under Composer lockfile rule)

- [ ] **Step 1: Regenerate the lock in the container only:** `docker compose -f docker-compose.test.yml run --rm phptest "composer update php-stubs/wordpress-stubs --no-interaction --no-scripts"`. Check `git diff composer.lock` touches only the stubs package (and `content-hash`).
- [ ] **Step 2: Run** `make phpstan`. Expected: only the `wp_register_script` error at `helpers.php:239` remains.
- [ ] **Step 3: Fix it:** the virtual handle is registered with `false` as `$src`, not `''`. `wp_add_inline_script` on that handle keeps working (WP's documented virtual handle).
- [ ] **Step 4: Verify** `make phpstan` reports 0 errors (level 9, no baseline entries added), `make test-docker` passes.
- [ ] **Step 5: Playwright smoke:** `make e2e-docker`, watching the sections that load the inbox, Reports, portal v2 and Inbox-views settings (the five `$deps` sites); each page's JS must still load.
- [ ] **Step 6: Docs and commit.** `dependencies.md:56` says `^7.2`; commit `build: wordpress-stubs ^7.2`. After merge, close #603 with a link to this PR.

### Task 1.3: Pin the gate's tools and stop env overrides of the Semgrep rule set

**Files:**
- Create: `docker/phptest/semgrep-requirements.txt`, `bin/requirements-openapi.txt`
- Modify: `docker/phptest/Dockerfile:7`, `.github/workflows/semgrep.yml:32`, `.github/workflows/php-tests.yml:65,92`, `Makefile:93-94`
- Test: `tests/Unit/Invariants/GateConfigInvariantTest.php` (new, source scan)
- Docs: `docs/internal/dependencies.md:36,145`, `docs/internal/api-contract.md:106`, `docs/internal/testing-guide.md` (one sentence under `make semgrep`)

**Interfaces:**
- `semgrep-requirements.txt` holds `semgrep==1.157.0` plus every transitive with `--hash=sha256:` lines for `linux/aarch64` and `linux/x86_64` wheels (build the file inside `python:3.12-alpine` with `pip-compile --generate-hashes`, once per platform, and merge). Header comment: how to regenerate. The compose build context is `docker/phptest`, so the Dockerfile `COPY`s `semgrep-requirements.txt` (relative to that context) and runs `pip3 install --no-cache-dir --break-system-packages --require-hashes -r`.
- `bin/requirements-openapi.txt`: `pyyaml==<current 6.x>` with hashes; the `openapi` job installs it with `--require-hashes`.
- Makefile: `override SEMGREP_CONFIG := p/php p/owasp-top-ten p/security-audit` and `override SEMGREP_TARGET := simple-wp-helpdesk/`, the same packs `semgrep.yml` uses, so local and CI agree. `override` also beats a `make SEMGREP_CONFIG=...` command line.
- `php-tests.yml:92`: `npx --yes @redocly/cli@<exact version from npm view @redocly/cli version> lint docs/openapi.yaml`.

- [ ] **Step 1: Failing test** `GateConfigInvariantTest`: `test_semgrep_variables_cannot_be_overridden` (Makefile contains `override SEMGREP_CONFIG` and `override SEMGREP_TARGET`, no `?=`); `test_redocly_is_pinned` (`php-tests.yml` has no `@redocly/cli@latest` and matches `@redocly/cli@\d+\.\d+\.\d+`); `test_semgrep_installs_require_hashes` (Dockerfile and `semgrep.yml` both contain `--require-hashes`).
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter GateConfigInvariantTest`. Expected: fail.
- [ ] **Step 3: Implement** the files above. Run `npx @redocly/cli@<pin> lint docs/openapi.yaml` locally and fix any new warning in this PR.
- [ ] **Step 4: Verify.** `SEMGREP_CONFIG=bogus make -n semgrep | grep -q -- 'p/php'` exits 0; `docker compose -f docker-compose.test.yml build phptest && make test-docker` passes; the CI `openapi` and `semgrep` jobs pass.
- [ ] **Step 5: Docs.** `dependencies.md:145` Pinned-gate-image bullet adds "transitive Python deps are hash-pinned in `docker/phptest/semgrep-requirements.txt`; regenerate deliberately"; name the redocly pin at `:36`; `api-contract.md:106` uses the pinned command. Commit.

### Task 1.4: `bin/openapi-sync.sh` passes paths as arguments

**Files:**
- Modify: `bin/openapi-sync.sh:30-45`
- Test: `tests/Unit/OpenApiSpecTest.php`

- [ ] **Step 1: Failing test** `test_the_sync_script_quotes_its_heredoc`: the script contains `<<'PY'` and no `<<PY`.
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter OpenApiSpecTest`. Expected: fail.
- [ ] **Step 3: Implement:** `python3 - "$YAML" "$JSON" "$PLUGIN_JSON" <<'PY'` with `yaml_path, json_path, plugin_path = sys.argv[1:4]`. Keep the PyYAML-missing `exit 2` message and byte-identical output.
- [ ] **Step 4: Verify** `bash bin/openapi-sync.sh && git diff --exit-code docs/openapi.json simple-wp-helpdesk/openapi.json` (no diff); `OpenApiSpecTest` passes. Commit.

### Task 1.5: Tests load what they use; harnesses restore global state

**Files:**
- Modify: `tests/Unit/Rest/BootstrapTest.php` (`setUp`), `tests/Unit/Webhooks/FactoryResetTest.php` (`setUp`), `tests/Unit/Rest/V1/TicketsControllerTest.php:233,281`, `tests/Unit/InternalNoteFlagTest.php:51-55,121`, `tests/Support/WebhookQueueHarness.php:75-139`, `tests/Support/HookBus.php:33`, `tests/Support/ReplyPathHarness.php:~391`, `Makefile`, `.github/workflows/php-tests.yml`
- Test: `tests/Unit/HarnessRestoreTest.php` (new)
- Docs: `docs/internal/testing-guide.md`

**Interfaces:**
- Produces: `WebhookQueueHarness::reset_webhook_statics(): void` (clears `Events::$records`, `Events::$active`, `Deliveries::$claims`), called from `boot_queue()` and `shut_down_queue()`; `shut_down_queue()` tolerates a half-booted harness (`isset( $this->log_file )`). PR 8 and PR 9 build on this.
- Makefile target `phpunit-isolated`: runs `vendor/bin/phpunit <file>` for every `tests/Unit/**/*Test.php`, stopping at the first failure. CI runs it as a step of the PHP 8.2 leg only; it is not part of `make test-docker`.

- [ ] **Step 1: Failing tests.** Run each file alone: `vendor/bin/phpunit tests/Unit/Rest/BootstrapTest.php` (2 errors, `swh_get_client_ip()` undefined), `.../FactoryResetTest.php` (1, `swh_apply_deprecated_filter()`), `.../TicketsControllerTest.php` (2, `wp_generate_password()`). New `HarnessRestoreTest::test_a_dirty_run_leaves_wpdb_error_log_and_statics_as_found`: boot the queue harness, dirty `$GLOBALS['wpdb']`, `ini_set( 'error_log', ... )`, `Events::$records`; call `shut_down_queue()`; assert all three equal their pre-boot values.
- [ ] **Step 2: Run** the three files alone and `HarnessRestoreTest`. Expected: fail.
- [ ] **Step 3: Implement.** `require_once SWH_PLUGIN_DIR . 'includes/helpers.php'` (BootstrapTest) and `'includes/deprecations.php'` (FactoryResetTest) in `setUp()`; `WP_Mock::userFunction( 'wp_generate_password', array( 'return' => 'tok-test' ) )` in the TicketsController tests (pattern: `tests/Unit/Admin/ApiKeysAjaxTest.php:89`). `InternalNoteFlagTest`: save and restore `error_log` and `$GLOBALS['wpdb']` in `setUp()`/`tearDown()`. Harness as in Interfaces. Remove every `ReflectionProperty::setAccessible( true )` (no-op since PHP 8.1).
- [ ] **Step 4: Verify.** The three files pass alone; `make phpunit-isolated` passes locally; `make test-docker` passes. Fix any further order dependence the sweep finds, in this task.
- [ ] **Step 5: Docs and commit.** `testing-guide.md`: "a test file must load every function it uses" and "harness state is restored in `tearDown`, not inline". Commit.

### Task 1.6: No risky tests, unused recorders removed, `failOnRisky` on

**Files:**
- Modify: `tests/Unit/Rest/Contracts/TicketControllerContractTest.php:303`, `tests/Unit/Rest/TicketControllerTest.php:24`, `tests/Unit/Rest/ViewsControllerTest.php:18`, `tests/Unit/Theme/VioletThemeTest.php:25,35`, `tests/Unit/InsertHelpdeskReplyTest.php:336,354`, `tests/Support/ReplyPathHarness.php:202,317`, `tests/Unit/FileAccessTest.php:602`, `phpunit.xml`
- Docs: `docs/internal/testing-guide.md`

- [ ] **Step 1: Reproduce.** `vendor/bin/phpunit --fail-on-risky` reports exactly the five named tests as risky.
- [ ] **Step 2: Fix each with a real assertion where cheap:** route tests capture the `register_rest_route` calls and `assertCount( 3, $calls )` / `assertCount( 5, $calls )`; Violet tests assert the `wp_enqueue_style` call args from the `userFunction` capture (and that none was made when the setting is off); `test_update_item_mark_read_deletes_unread_meta` asserts the recorded `delete_post_meta` call. Replace both `assertTrue( true )` with an assertion on the recorded `update_comment_meta` call count.
- [ ] **Step 3: Recorders.** Re-run `grep -rn "events_of\|->events" tests` for `'comment_meta'` and `'insert_post'`; if no test reads them, delete the two `$this->events[] = ...` lines and any stub that only feeds them. Keep `WebhookQueueHarness::$inserts`.
- [ ] **Step 4: Rename** `test_a_deleted_name_is_not_issued_again` to `test_a_random_suffix_keeps_an_old_link_from_opening_a_newer_file`; the docblock says the guard is probabilistic (2^-64), not absolute.
- [ ] **Step 5: Gate.** Add `failOnRisky="true"` and `beStrictAboutTestsThatDoNotTestAnything="true"` to `phpunit.xml`. `make test-docker` passes (PHP 8.2); add one line to `testing-guide.md`: "WP_Mock `times` expectations are not assertions; end such a test with a real assertion or `addToAssertionCount()`". Commit.

### Task 1.7: Section 86 asserts the real message; the sample receiver cannot be stalled

**Files:**
- Modify: `testing/scripts/test_helpdesk_pw.py:6882-6897` (`test_86_webhooks_ssrf`), `tests/webhook-examples/receive.py:29,90`, `docs/developer/webhooks.md` (the embedded copy after `<!-- example:receive.py -->`, ~line 526, and its intro paragraph ~522)
- Test: `tests/Unit/Webhooks/ReceiverGuideTest.php` (existing equality check), `tests/webhook-examples/test_receive_threading.py` (new)

- [ ] **Step 1: Failing tests.** Section 86: the three `http://` cases (`127.0.0.1`, `169.254.169.254`, `10.0.0.1`) use needle `"The URL must start with https://"` (the string at `src/Admin/WebhooksAjax.php:545,707`); the https cases keep `"not allowed"`. `test_receive_threading.py::test_a_stalled_client_does_not_block_another`: start `receive.py` on a free port in a subprocess, open a socket that sends headers with `Content-Length: 100` and stops, then a normal signed POST must be answered within 3 s.
- [ ] **Step 2: Run** the threading test. Expected: fail (single-threaded).
- [ ] **Step 3: Implement.** `ThreadingHTTPServer` and class attribute `timeout = 10` on `Receiver`; catch the read timeout and close without answering. One SQLite connection per request stays. Mirror the file byte-for-byte into `webhooks.md`; the intro says "threaded; reads time out after 10 seconds".
- [ ] **Step 4: Verify.** `vendor/bin/phpunit --filter ReceiverGuideTest`; `python3 -m pytest tests/webhook-examples/test_receive_threading.py`; add that file to the CI `webhook-examples` step; `make e2e-docker` section 86 passes. Commit.

### Task 1.8: `capture_screenshots.py` logs in on one host and drives the real theme settings

**Files:**
- Modify: `testing/extended/capture_screenshots.py:50-176`, `docs/internal/extended-test-plan.md` §7.4, `testing/extended/README.md`

**Interfaces:**
- Behaviour pinned: after `login()` the base is `scheme://netloc` of the post-login `page.url`, used for every `goto`; a post-login URL containing `wp-login.php` exits 1. The theme radios `swh_admin_theme` and `swh_portal_theme` live on **Settings → Portal → Theme**: click `#swh-tab-portal` first. Save with `form:has(input[name="swh_admin_theme"]) input[name="swh_save_settings"]`, reload, and verify the radio is checked. `auto` is captured twice: admin with the user's `admin_color` set to `midnight` (Profile `#color-picker`), portal with `page.emulate_media( color_scheme="dark" )` and again `light`. A portal lookup-page shot is added (`WP_PORTAL_PAGE`). A `finally` restores the original theme settings and admin colour. A switch that times out counts as a failure (no `except PWTimeout: pass`).
- `--self-check`: after each switch assert the DOM hook (read the real hook from `assets/swh-shared.css` and `swh_admin_color_is_dark()` in `includes/helpers.php:1302` before coding) and exit 1 when it is missing.

- [ ] **Step 1: Failing run.** Against the dev stack, run `python3 testing/extended/capture_screenshots.py --self-check`; it must fail today (login screen captured, radios not found).
- [ ] **Step 2: Implement** the pinned behaviour.
- [ ] **Step 3: Verify.** The same command exits 0 and writes the expected files; the dev site's theme settings equal their start values afterwards. (PR 4 re-runs it after the dark-mode work.)
- [ ] **Step 4: Docs.** `extended-test-plan.md` §7.4: path is **Settings → Portal → Theme**; state the `auto` method and the file count; README script block updated. Commit.

### Task 1.9: Each npm override records advisory, parent and drop condition; scope where it works

**Files:**
- Modify: `package.json:17-22`, `package-lock.json`, `docs/internal/dependencies.md:139-144`

- [ ] **Step 1: Gather facts** (implementer, network): `gh api repos/seanmousseau/Simple-WP-Helpdesk/dependabot/alerts --paginate` (state `fixed`) for GHSA ids and alert numbers; `npm ls markdownlint-cli katex css-what glob` for parents. Known parents: `markdownlint-cli` ← `@wordpress/scripts`; `katex` ← `micromark-extension-math`; `css-what` ← `css-select`, `svgo`; `glob` ← many (keep global).
- [ ] **Step 2: Docs.** Per override: GHSA id, alert numbers, parent, drop condition (for example "drop when `@wordpress/scripts` ships `markdownlint-cli >= 0.50.1`").
- [ ] **Step 3: Scope** `markdownlint-cli`, `katex` and `css-what` under their parents in `overrides`. Verify: `npm install`; `npm audit` reports 0; `npm ls css-what` shows exactly one patched version; `make js-build`; `git diff --stat simple-wp-helpdesk/assets/dist` is empty. If a scoped override leaves a vulnerable second copy, keep that one global and say why in the doc. Commit with `package-lock.json`.

### Task 1.10: One OpenBao-aware env loader for the test scripts (replaces PR #544)

**Files:**
- Create: `testing/scripts/env_loader.py`, `testing/scripts/test_env_loader.py`
- Modify: `testing/scripts/conftest.py:19`, `testing/scripts/test_helpdesk_pw.py:~69`, `testing/scripts/test_helpdesk.py:~33`, `testing/extended/_wpcli.py:28`, `testing/extended/email_delivery_check.py:77`, `testing/extended/webhook_roundtrip.py`, `testing/extended/webhook_direct_post.py`, `testing/extended/verify_env.py:78`, `testing/visual/visual_regression.py:66`, `testing/.env.example`, `Makefile` (hint text of `e2e`, `test-extended`)
- Docs: `docs/internal/testing-guide.md`, `testing-overview.md`, `testing/extended/README.md`, `extended-test-plan.md` Environment section

**Interfaces:**
- Produces: `load_env() -> list[str]` (names of aliases applied; never values). Precedence, highest first: real environment (including what `bao-env` injected) > `testing/.env` > `.env` > `~/.claude/dev-secrets.env`. A key already set is never overwritten. Lines whose key is not a valid identifier (`NPM-1-*`) and `# → OpenBao` breadcrumbs are skipped.
- `ALIASES: dict[str, tuple[str, ...]]` maps each wanted name (`WP_TESTING_URL`, `WP_TESTING_USER`, `WP_TESTING_PASS`, ...) to OpenBao field names; the generic rule also fills any unset `WP_TESTING_<X>` from `WPT_<X>`. The implementer fills the table from a **keys-only** listing (`bao kv get -format=json secret/dev/wordpress-testing | jq -r '.data.data|keys[]'`), never values. `MAIL_*` need no alias.
- Output: `Loaded env from: <path>` and `alias <FROM> -> <TO>`; values never printed.

- [ ] **Step 1: Failing tests** in `test_env_loader.py` (no browser; `monkeypatch` + `tmp_path`): `test_real_environment_beats_every_file`; `test_project_file_beats_home_file`; `test_an_alias_fills_an_unset_name_and_never_overrides_a_set_one`; `test_dash_keys_and_breadcrumb_lines_are_skipped`; `test_no_value_appears_in_captured_output` (use a sentinel value and `capsys`).
- [ ] **Step 2: Run** `python3 -m pytest testing/scripts/test_env_loader.py`. Expected: fail (module missing).
- [ ] **Step 3: Implement** `env_loader.py`; replace the three `_load_dotenv()` copies and the per-script `env()` readers with imports of it (extended and visual scripts add `testing/scripts` to `sys.path`, as `_wpcli.py` does for its siblings). `verify_env.py` uses the alias table so it stops reporting aliased secrets as missing.
- [ ] **Step 4: Verify.** The new test passes; `bao-env secret/dev/wordpress-testing -- bao-env secret/dev/mail -- python3 testing/extended/verify_env.py` reports no missing names; `make e2e-docker` unaffected (CI self-provides creds). Do not touch `openbao/` scripts.
- [ ] **Step 5: Docs and commit.** `testing/.env.example` header documents precedence and the `bao-env` wrapper; the docs above say how to run `test_env_loader.py`. After merge, close PR #544 unmerged with a link to this PR.

**PR gate:** `make test-docker` + `make e2e-docker` pass; `make phpunit-isolated` passes in CI. CHANGELOG `[Unreleased]`, under `### Internal`:

- Developer tooling: PHPStan now runs against `php-stubs/wordpress-stubs` 7.2, with the type errors fixed in code (#632). The gate's Semgrep Python dependencies are hash-pinned and `SEMGREP_CONFIG` / `SEMGREP_TARGET` cannot be overridden from the environment. `@redocly/cli` is pinned and `bin/openapi-sync.sh` no longer expands paths into Python source (#593).
- Tests: tests that only passed in a full run now pass alone, harnesses restore global state after a failure, risky tests were given assertions and `failOnRisky` is on. Section 86 checks the real `https://` message, the Python sample receiver is threaded with a 10-second read timeout, `capture_screenshots.py` signs in on one host and switches the real theme settings, each npm override names its advisory and parent, and one OpenBao-aware loader reads the test secrets (#593, #630, #544).

---

---

## PR 2 — Integration suite (#597)

Branch: fix/v4.2.3-integration-suite · Reviewer: Sonnet · Size: L

Moved up from the spec's PR 9: PR 8 (ticket versions) and PR 9 (webhooks) write their real-database race tests in this suite. No new package: `wp-phpunit` 6.9.12 and `yoast/phpunit-polyfills` are already in `require-dev`. No new Playwright section.

**Covers** (#597, decision 12):

| Source line | Task |
|---|---|
| #597 bootstrap paths one level too shallow | 2.1 |
| #597 `WP_TESTS_CONFIG_FILE_PATH` is a constant, not an env var | 2.1 |
| #597 installer `ABSPATH` points at a missing directory; WordPress core as a pinned download | 2.2 |
| #597 database is created only when the `mysql` client exists | 2.2 |
| #597 never executed: `PermissionCallbackTest` | 2.4 |
| #597 run it in CI with a MySQL service (matrix MySQL 8.0, MariaDB 10.6, 11.4); run locally | 2.5 |
| Decision 13 / #630 real-DB race tests need a harness (consumed by PR 8 and PR 9) | 2.3 |

### Interfaces: Produces (consumed by PR 8 and PR 9)

All in `tests/Integration/Support/DbTestCase.php`, namespace `SWH\Tests\Integration\Support`, `abstract class DbTestCase extends \WP_UnitTestCase`, groups `integration` and `db`.

| Member | Contract |
|---|---|
| `start_transaction(): void` (override) | No-op. The stock test case wraps each test in a rolled-back transaction, which a second connection cannot see. Writes commit for real. |
| `tear_down(): void` | Restores engines, deletes posts registered with `track_post()`, restores the `swh\_%` options to their pre-test snapshot (deletes options the test added, restores changed or deleted ones), closes the second connection, then calls `parent::tear_down()`. Fails the test if an `interleave()` never fired. |
| `track_post( int $id ): int` | Registers a post for cleanup; returns the id. |
| `second_wpdb(): \wpdb` | A second `wpdb` (own socket, autocommit on, same database, prefix and table names). |
| `on_second_connection( callable $fn ): mixed` | Swaps `$GLOBALS['wpdb']` to `second_wpdb()` and flushes the object cache, runs `$fn`, restores both in `finally`. Plugin code under test (`TicketVersion::claim()`, `Subscriptions`, ...) runs unchanged as "process B". |
| `interleave( string $sql_regex, callable $other ): void` | Registers a one-shot `query` filter: just before the next `$wpdb` query matching `$sql_regex`, runs `$other` through `on_second_connection()`. This is the deterministic race: no threads, no sleeps. |
| `use_myisam( string ...$tables ): void` | `ALTER TABLE ... ENGINE=MyISAM` for each table (`$wpdb->postmeta`, `$wpdb->options`, ...); `tear_down()` alters them back to InnoDB. Used to prove the no-transaction path (decision 13, ruling V5). |
| `table_engine( string $table ): string` | `SELECT ENGINE FROM information_schema.TABLES` for the current database. |
| `server_info(): array{vendor: 'mysql'|'mariadb', version: string}` | From `SELECT VERSION()`. |
| `unfired(): list<string>` | The `interleave()` patterns registered in this test that have not fired yet (used by `tear_down()` and its self-test). |
| `skip_unless_innodb( string $table ): void` | `markTestSkipped` with the engine named when the table is not InnoDB. |
| `run_pair( callable $a, callable $b, int $iterations, ?callable $reset = null, array $args = array() ): list<array{0:mixed,1:mixed}>` | True concurrency for deadlock and lost-update races: `$a` and `$b` run in two child PHP processes (`proc_open` of `tests/Integration/Support/race-child.php`, which loads the same WordPress test install), each with its own connection and `$wpdb`, released together by a barrier (both children `SELECT GET_LOCK('swh_race_<n>', 10)` after the parent holds it, then the parent releases). `$reset` runs alone in the parent before each iteration. Callables are passed as a static `Class::method` string plus JSON args (closures cannot cross processes); `$args` (optional, default `array()`) are the JSON args passed to both sides; return values are JSON. Each pair is bounded by `$race_timeout` (60 s): past it both children are killed and the test fails. A child's uncaught `\Throwable` comes back as `array( 'error' => class, 'message' => …, 'db_errno' => int )`. |
| `connection( string $name ): \mysqli` | An extra raw connection (autocommit on), cached by name, closed in `tear_down()`, for reading or holding locks while plugin code runs. |

### Task 2.1: Bootstrap finds wp-phpunit and the config

**Files:**
- Modify: `tests/Integration/bootstrap.php:25-66`
- Docs: `tests/Integration/README.md`

- [ ] **Step 1: Failing run.** `make test-integration` fails today with "wp-phpunit framework not found at .../tests/vendor/...".
- [ ] **Step 2: Implement.** `$swh_root = dirname( __DIR__, 2 );` used for the wp-phpunit path, the plugin file in the `muplugins_loaded` closure and the final `vendor/autoload.php`. Replace `putenv( 'WP_TESTS_CONFIG_FILE_PATH=...' )` with `if ( ! defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) { define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' ); }` before wp-phpunit's `includes/bootstrap.php` loads.
- [ ] **Step 3: Verify** (after Task 2.2 supplies a config) `make test-integration` boots WordPress and reaches the tests. Commit with 2.2 if they cannot be tested apart.

### Task 2.2: Installer downloads a verified core and provisions the database safely

**Files:**
- Modify: `bin/install-wp-tests.sh`, `.gitignore` (add `.cache/`)
- Test: `tests/Unit/InstallWpTestsScriptTest.php` (new)
- Docs: `docs/internal/dependencies.md` (new row "Test fixtures downloaded, not packaged": WordPress core 6.9.12 tarball, SHA-256, used only by the integration suite, never shipped), `tests/Integration/README.md`

**Interfaces:**
- Constants at the top of the script: `WP_CORE_VERSION=6.9.12` (equal to the locked `wp-phpunit/wp-phpunit` version) and `WP_CORE_SHA256=<64 hex>`. Download `https://wordpress.org/wordpress-${WP_CORE_VERSION}.tar.gz` with `curl --fail --silent --show-error --location --proto '=https' --tlsv1.2` into a fresh temp dir; verify with `shasum -a 256 -c` (or `sha256sum -c` where `shasum` is missing). **Mismatch: delete the file, print both hashes, exit 1; never extract.** Extract into a new empty directory, then `mv` it atomically to `.cache/wp-core/6.9.12/`. A `.sha256-ok` marker with the same hash skips the download. `WP_CORE_DIR` overrides (no download).
- The SHA-256 is computed once by the implementer after checking the archive against wordpress.org's published `.sha1`; a comment in the script says so.
- Generated config: `ABSPATH` is `<core dir>/`; each value is written with `var_export()` from a `php -r` call (a `'`, `$` or `\` in the password cannot break it), file created under `umask 077`, `WP_HTTP_BLOCK_EXTERNAL` defined true, `DB_CHARSET` `utf8mb4`, `$table_prefix` stays a top-level variable.
- Database: created with `mysqli` (`DROP DATABASE IF EXISTS`, `CREATE DATABASE ... CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`), name checked against `^[A-Za-z0-9_]+$` and required to end in `_test`; `host`, `host:port` and `[::1]:port` parse correctly. A failure exits non-zero (no WARN-and-continue).

- [ ] **Step 1: Failing tests** `InstallWpTestsScriptTest`: `test_the_core_pin_is_a_sha256_and_matches_the_locked_framework` (script has a 64-hex `WP_CORE_SHA256`; `WP_CORE_VERSION` equals the `wp-phpunit/wp-phpunit` version in `composer.lock`, which is the reminder to bump the pin with Dependabot); `test_the_script_refuses_a_database_name_that_is_not_a_test_name` (run it with `DB_NAME=wordpress`, expect exit non-zero before any network call).
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter InstallWpTestsScriptTest`. Expected: fail.
- [ ] **Step 3: Implement** as pinned above. Run it against a throwaway database; with a corrupted tarball (flip one byte of the cached download) it must exit 1 without extracting.
- [ ] **Step 4: Verify** `bash bin/install-wp-tests.sh swh_phpunit_test root root 127.0.0.1:3306` then `make test-integration` boots. Commit.

### Task 2.3: `DbTestCase` and its proof tests

**Files:**
- Create: `tests/Integration/Support/DbTestCase.php`, `tests/Integration/Support/race-child.php` (the `run_pair()` child: loads the test WordPress install, waits on the barrier, runs the named static callable with its JSON args, prints a JSON result), `tests/Integration/Db/DbTestCaseTest.php`
- Docs: `tests/Integration/README.md` ("Writing race tests"), `docs/internal/testing-guide.md`, `testing-overview.md`

- [ ] **Step 1: Failing tests** in `DbTestCaseTest` (extends `DbTestCase`; the class does not exist yet):
  - `test_a_write_is_visible_to_the_second_connection`: `update_option( 'swh_probe', 'a' )`; `on_second_connection( fn() => get_option( 'swh_probe' ) )` returns `'a'`.
  - `test_interleave_runs_once_before_the_matching_query`: register `interleave( '/UPDATE .*postmeta/', ... )` that records the value connection B sees; run a postmeta `UPDATE` on A; B saw the old value and the callback ran exactly once.
  - `test_an_interleave_that_never_fires_fails_the_test`: an inner anonymous test case with an unmatched pattern fails in `tear_down()` with a message naming the pattern (run through a nested `PHPUnit\Framework\TestResult`, or assert the helper's `unfired()` list is non-empty before `tear_down`).
  - `test_use_myisam_switches_and_restores`: `use_myisam( $wpdb->postmeta )`; `table_engine()` is `MyISAM`; a second test in the same class (`test_the_engine_is_innodb_again`, run after it) asserts `InnoDB`.
  - `test_run_pair_runs_both_sides_concurrently`: each side records `SELECT CONNECTION_ID()` and the time it got past the barrier; 10 iterations give two different connection ids per iteration and start times within 250 ms of each other; a side that throws comes back as an `error` entry with its `db_errno`.
  - `test_connection_is_independent`: a row written and committed by `connection('reader')` is visible to `$wpdb`, and `connection('reader')` is the same object on a second call.
  - `test_server_info_reports_the_matrix_leg`: vendor is `mysql` or `mariadb` and equals the `DB_MATRIX_VENDOR` env var when it is set (CI sets it).
- [ ] **Step 2: Run** `make test-integration`. Expected: fail.
- [ ] **Step 3: Implement** `DbTestCase` to the Interfaces table. `on_second_connection()` must restore the global in `finally` even when `$fn` throws.
- [ ] **Step 4: Verify.** `make test-integration` passes on MySQL 8.0 and MariaDB 10.6 (local or the Task 2.5 matrix). Docs: the README section shows one worked example, a compare-and-set raced through `interleave()`. Commit.

### Task 2.4: `PermissionCallbackTest` runs and its expectations are observed

**Files:**
- Modify: `tests/Integration/bootstrap.php` (activate once), `tests/Integration/Rest/PermissionCallbackTest.php`

- [ ] **Step 1: Run it.** `make test-integration --filter PermissionCallbackTest`. Record what fails.
- [ ] **Step 2: Make the fixtures real.** After wp-phpunit's bootstrap, call `swh_activate()` once (creates the `technician` role, options and upload protection; before any test starts). Set the routing option with `swh_set_option( 'routing', 'restrict_to_assigned', 'yes' )`, not a raw `update_option`. Add `set_up()` calling `swh_test_clear_rate_limits()` (`tests/Support/RateLimitTestHelpers.php`) and `tear_down()` that removes the routing option (not at the end of the last test). Confirm `swh-admin/v1` is registered.
- [ ] **Step 3: Fix expectations that were guessed.** Each of the five tests asserts what the real server returns: anonymous 401, forged auth-cache params 401/403 as observed, admin 200, subscriber 403, restricted technician 404 with the same error `code` for an unreachable and a missing ticket and 403 on `swh-admin/v1`. If one exposes a real permission bug, stop: record it under `security-model.md` and raise it with Sean before fixing.
- [ ] **Step 4: Verify** all five pass on every matrix leg. Commit.

### Task 2.5: CI job, local runner, docs

**Files:**
- Modify: `.github/workflows/php-tests.yml` (new job `integration`), `Makefile` (`test-integration` reads `WP_TESTS_SKIP_INSTALL`; new `test-integration-docker`), `docker/phptest/Dockerfile` (`docker-php-ext-install mysqli` before `apk del $PHPIZE_DEPS`), `docker-compose.test.yml` (phptest `depends_on: db` healthy)
- Docs: `tests/Integration/README.md` (replace "Not yet" in CI integration), `testing-overview.md` (suite map row), `test-coverage-matrix.md` (L2 integration rows, "Wire into CI" done), `planning-and-release-process.md` (integration job is a required check), `CLAUDE.md` (Dev commands: `make test-integration`, `make test-integration-docker`)

**Interfaces:**
- CI job `integration`, matrix `service: mysql:8.0 | mariadb:10.6 | mariadb:11.4` (images pinned by exact tag; MariaDB health command `healthcheck.sh --connect --innodb_initialized`), `DB_MATRIX_VENDOR` set per leg. Steps: checkout, `setup-php` 8.2 with `mysqli`, `composer install`, `actions/cache` on `.cache/wp-core` keyed `wp-core-<version>-<sha256>`, `bash bin/install-wp-tests.sh swh_phpunit_test root root 127.0.0.1:3306`, `make test-integration`. Reuse the action SHAs already pinned in `php-tests.yml`.
- `make test-integration-docker`: runs the installer then the suite inside `phptest` against the compose `db` service (`root`/`root`, host `db:3306`).

- [ ] **Step 1: Implement** the job, image change and target. Confirm no outbound request in CI (`WP_HTTP_BLOCK_EXTERNAL` from Task 2.2).
- [ ] **Step 2: Verify.** `make test-integration-docker` passes locally; the three CI legs pass on the PR. `make test-docker` unchanged.
- [ ] **Step 3: Docs and commit.** Add the three `integration` checks to the branch-protection list in the PR description (manual repo setting, done at release).

**PR gate:** `make test-docker` + `make e2e-docker` pass; the `integration` job passes on all three legs. CHANGELOG `[Unreleased]`, under `### Internal`:

- The wp-phpunit integration suite now runs: the bootstrap finds its framework, `bin/install-wp-tests.sh` downloads a pinned, SHA-256-checked WordPress 6.9.12 and creates the database itself, and CI runs it on MySQL 8.0 and MariaDB 10.6 and 11.4. `make test-integration-docker` runs it locally. A shared `DbTestCase` gives real-database race tests a second connection, a deterministic interleave, a two-process race runner and a MyISAM switch (#597).

---

---

## PR 3 — Reports

Branch: `fix/v4.2.3-reports` · Reviewer: Sonnet · Size: M

**Covers (#596):**
- "Both charts are blank; legend reads data / range / prior / prior_range" → Task 3.1
- "KPI tiles do not change between 7, 30 and 90 days" → Task 3.1 (client fix) and Task 3.2 (labels, docs)
- "No Compare toggle; chips always grey, on chart cards" → Task 3.4 (decision 2: no toggle; chips stay on the chart cards; runbook 7.3 reworded)
- "No CSAT figure in Reports (runbook 4.4)" → Task 3.3

**Rulings applied:** R1 CSAT counts by ticket created date. R2 tile shows whenever ratings exist in range. R3 only open backlog, resolution time and first-response time are lower-is-better; total and weekly volume stay neutral.

**Architecture.** Two scripts run on the page. `assets/swh-reports.js` (plain JS, handle `swh-reports`) fetches with no range and reads the old shape. `assets/src/reports-v2/index.js` (built, handle `swh-reports-v2`) owns the range bar and already fetches per range, then dispatches `swh:report-refresh`, which nothing listens to. Fix: v2 is the only fetcher; the legacy file becomes a renderer that listens to that event and reads `e.detail.payload.data`. All new JS strings go through `swhReports.i18n` (already localised in `admin/class-reporting-ui.php`), because no `wp_set_script_translations()` exists in the plugin and v2 loads after `swh-reports`.

### Task 3.1: Reports render from the range fetch (charts, KPI tiles, averages)

**Files:**
- Modify: `simple-wp-helpdesk/assets/swh-reports.js`, `simple-wp-helpdesk/assets/src/reports-v2/index.js` (`refreshAll()`), `simple-wp-helpdesk/admin/class-reporting-ui.php` (`$rv2_deps` gains `'swh-reports'`), rebuilt `simple-wp-helpdesk/assets/dist/reports-v2.*` and `*.asset.php`
- Test: `tests/Unit/ReportingTest.php`; Playwright `test_73_reports_range_and_drilldown`
- Docs: `docs/internal/contract-reporting.md` (envelope for every type plus the `swh:report-refresh` contract), `docs/internal/extended-test-plan.md` 7.1/7.2 unchanged, `docs/internal/visual-regression-suite.md` `reports` row ("both charts painted")

**Interfaces:**
- `swh:report-refresh` is dispatched on `document` with `detail = { type: string, payload: { data, range, prior, prior_range } | { __error: string } }`. v2 dispatches it for `kpi` as well as each `.swh-report-card[data-report-type]`.
- Legacy renderer: `render( type, payload )` switches on `type` (`kpi`, `status_breakdown`, `weekly_trend`, `avg_resolution_time`, `first_response_time`) and reads `payload.data` only. The old `payload.data && typeof ... : payload` fallback is deleted. The doughnut and bar charts keep their `Chart` instance and call `.update()`, so a range click never stacks canvases. `{__error}` goes through `showError`.

- [ ] **Step 1: Failing PHPUnit** `test_report_envelope_has_data_range_prior_prior_range_keys` in `ReportingTest.php`, data-provided over `swh_report_status_breakdown`, `swh_report_weekly_trend`, `swh_report_avg_resolution_time`, `swh_report_first_response_time`, `swh_report_kpi_data`; assert exactly those four keys. Run `vendor/bin/phpunit --filter test_report_envelope`. It passes today (the server is right); it pins the contract the JS now relies on.
- [ ] **Step 2: Failing Playwright** in `test_73`, with two tickets seeded through `wpcli` (one created 60 days ago and closed with `_resolved_timestamp`, one today):
  - `Chart.getChart(#swh-chart-status canvas).data.labels` contains none of `data`, `range`, `prior`, `prior_range`, and `#swh-chart-status-empty` is hidden.
  - `#swh-avg-resolution` text is not `N/A`.
  - Click `7d`, record `#swh-kpi-total`, click `90d`: `page.expect_request` sees `type=kpi` with `range_start=`, and `#swh-kpi-total` differs from the 7d value.
  - `#swh-kpi-total-skeleton` visible and the KPI group `aria-busy="true"` while the request is pending (use `page.route` to delay it); `test_58` stays unchanged and must still pass.
  Run the section; the first three fail.
- [ ] **Step 3: Implement** as in Interfaces. `refreshAll()` iterates `['kpi', ...card types]`, sets `aria-busy="true"` and shows the KPI skeleton before each fetch. Remove the five `fetchReport()` calls from the legacy file.
- [ ] **Step 4:** `make js-build`; commit `assets/dist`. Run `make e2e-docker -k test_73` (or the full gate in Task 3.4's final step); expected pass.
- [ ] **Step 5: Docs** as listed, then commit.

### Task 3.2: KPI labels no longer claim "30d"

**Files:**
- Modify: `simple-wp-helpdesk/admin/class-reporting-ui.php:169,175,191,200,207` (labels become `Avg. Resolution`, `Avg. First Response`, `Status Breakdown`, `Avg. Resolution Time`, `First Response Time`; the "8 Weeks" trend label becomes `Weekly Trend`), `.pot`
- Test: Playwright `test_73` (label text contains neither `30d` nor `30 Days` after `90d` is clicked)
- Docs: `docs/usage.md:121-130` and `docs/faq.md:95-100` ("data is cached for one hour" now applies only to a page load without a range), `docs/internal/contract-reporting.md` (note: Total and Open filter on created date, resolution on modified date; unchanged here), `docs/internal/i18n.md` checklist

- [ ] **Step 1: Failing assertion** in `test_73` as above; run, fails.
- [ ] **Step 2: Change the strings, regenerate `.pot`** (`make pot` if present, else the command in `i18n.md`). Run the section; passes. Docs. Commit.

### Task 3.3: CSAT tile

**Files:**
- Modify: `simple-wp-helpdesk/admin/class-reporting.php` (new `swh_report_csat_query`; extend `swh_report_kpi_data_query()` :572 and the `swh_report_kpi_data()` docblock/array shape :529), `simple-wp-helpdesk/admin/class-reporting-ui.php` (fifth `.swh-kpi-card`), `simple-wp-helpdesk/assets/swh-reports.js` (`kpiIds` gains `'csat'`), `simple-wp-helpdesk/assets/swh-admin.css:314` (`.swh-kpi-grid` becomes `repeat( auto-fit, minmax( 180px, 1fr ) )`; the 2-column and 1-column breakpoints at :381/:385 stay)
- Test: `tests/Unit/ReportingTest.php`; Playwright new section 90
- Docs: `contract-reporting.md` (new KPI, created-date basis, a reopened ticket counts as unrated until it is rated again (Task 6.7 clears the rating on reopen), limitation: no rating timestamp exists), `data-dictionary.md:53` (reader added), `api-contract.md` (admin-ajax `kpi` payload gains `csat_avg`, `csat_count`; not a `swh/v1` route, so no openapi sync), `accessibility.md` (tile is a polite live region), `docs/usage.md` table, `docs/faq.md:95`, `extended-test-plan.md` 4.4 (Verify: "Reports shows a Satisfaction (CSAT) tile with the average and the number of ratings"), `visual-regression-suite.md` `reports` row, `i18n.md`

**Interfaces:**
- `swh_report_csat_query( string $start, string $end ): array{avg_rating: float, count: int}`. One prepared `$wpdb->get_row` over `posts` joined to `postmeta` (`_ticket_csat`), `post_type = helpdesk_ticket`, `post_status = 'publish'`, `CAST(meta_value AS UNSIGNED) BETWEEN 1 AND 5`, `post_date` between `"$start 00:00:00"` and `"$end 23:59:59"`. `avg_rating` rounded to 1 decimal; `0.0` and `0` when none. Valid on MySQL 8, MariaDB 10.6 and 11.4 and on MyISAM. Same `phpcs:ignore WordPress.DB.DirectDatabaseQuery` form as its neighbours.
- `swh_report_kpi_data_query()` adds `csat_avg` (float) and `csat_count` (int); the prior window comes free from the existing second call.
- Tile markup: `div.swh-kpi-card` (not a link), skeleton `#swh-kpi-csat-skeleton`, `div[data-metric="csat"][aria-live="polite"][aria-atomic="true"]`, `p#swh-kpi-csat`, `p#swh-kpi-csat-count`. Label `Satisfaction (CSAT)`. Values read `4.3 / 5` and `12 ratings` (singular `1 rating`), `No ratings yet` when count is 0. Strings come from `swhReports.i18n` (`csat_value`, `csat_count_one`, `csat_count_other`, `csat_none`). The tile is rendered hidden when `swh_get_option( 'portal', 'csat_enabled', true )` is false, and the JS un-hides it only when `csat_count > 0` (R2).

- [ ] **Step 1: Failing PHPUnit** in `ReportingTest.php`: `test_csat_query_averages_and_counts_in_range` (mock `get_row` returning `avg_rating` `4.25`, `cnt` `4`; assert `array( 'avg_rating' => 4.3, 'count' => 4 )`), `test_csat_query_empty_returns_zero` (`get_row` null gives `0.0` / `0`), `test_kpi_query_includes_csat_keys`. Run `vendor/bin/phpunit --filter csat`; fails.
- [ ] **Step 2: Failing Playwright section 90 `test_90_reports_csat_tile`:** seed three tickets with `_ticket_csat` 5, 4, 3, one with `7` and one unrated, all created today. Tile text `4.0 / 5` and `3 ratings`; switch to `7d` and back, same values; with `portal.csat_enabled` off and ratings present the tile is still visible (R2); with it off and no ratings it is hidden. Run; fails.
- [ ] **Step 3: Implement** the PHP, markup, JS and CSS above.
- [ ] **Step 4:** `vendor/bin/phpunit --filter csat` passes; `make js-build` not needed (legacy file); run section 90, passes. Regenerate `.pot`. Docs. Commit.

### Task 3.4: Change chips carry direction (colour, arrow and text)

**Files:**
- Modify: `simple-wp-helpdesk/assets/src/reports-v2/index.js` (`DIRECTION` :22-31, `directionClass()` :73-90, `renderDeltaChip()` :130-213), `simple-wp-helpdesk/assets/src/reports-v2/style.scss` (`.swh-report-delta.is-good/.is-bad/.is-neutral`), rebuilt `assets/dist/reports-v2.*`
- Test: Playwright `test_73`
- Docs: `contract-reporting.md` (direction table), `accessibility.md` (colour is not the only cue), `component-inventory.md` (add a `.swh-report-delta` entry), `extended-test-plan.md` 7.3, `docs/usage.md`, `i18n.md`

**Interfaces:**
- `LOWER_IS_BETTER = ['avg_resolution_time', 'first_response_time', 'status_breakdown']` replaces `DIRECTION`. For `status_breakdown` the chip compares the count of exactly the statuses the Open KPI counts (read the set from the Open KPI's query) (the Open KPI's definition) and reads `Open ↑ 12.3%`. `weekly_trend` is an array of `{week, opened, closed}`: add an `Array.isArray(data)` branch that sums `opened` for current and prior and reads `Opened ↑ x%`, always neutral. Total volume stays neutral (R3).
- `directionClass( key, pct )` returns `is-neutral` when `|pct| < 0.05`, else `is-good` for a decrease and `is-bad` for an increase on lower-is-better keys.
- Chip text is built with `textContent` (no `innerHTML`): arrow, percentage, and a visually hidden suffix `<span class="screen-reader-text">`. Exact copy: ` — better`, ` — worse`, ` — no change`, from `swhReports.i18n` keys `delta_better`, `delta_worse`, `delta_same`.
- Colours reuse `--swh-color-success*` / `--swh-color-danger*` tokens; each pair must be at least 4.5:1 on light, dark and midnight. Add a token only if a pair fails; record the measured ratios in `accessibility.md`.

- [ ] **Step 1: Failing Playwright** in `test_73`: seed a prior-window closed ticket resolved in 1 hour and a current-window one resolved in 5 hours. Assert `.swh-report-delta[data-delta-for="avg_resolution_time"]` has `is-bad`, contains a `.screen-reader-text` with `worse`, and its computed colour differs from `.is-neutral`'s. Assert the `weekly_trend` chip is `is-neutral`, not "no prior data", and shows `Opened`. Assert the `status_breakdown` chip text starts `Open`. There is no JS unit runner for `assets/src`, so the pure functions are exported on `window.swhReportsV2` for `page.evaluate` (`directionClass('avg_resolution_time', 12) === 'is-bad'`; `directionClass('weekly_trend', 12) === 'is-neutral'`; `directionClass('avg_resolution_time', 0.01) === 'is-neutral'`). Run; fails.
- [ ] **Step 2: Implement.** `make js-build`; commit `assets/dist`.
- [ ] **Step 3: Docs.** Rewrite runbook 7.3 to: "The four report cards each show a change chip with an arrow, a percentage and green or red; lower resolution time, first-response time and open backlog are green. Total and weekly volume stay grey." Remove the "Compare to prior period" step.
- [ ] **Step 4: `make test-docker`, `make e2e-docker`; commit.**

**PR gate:** `make test-docker` + `make e2e-docker` pass. CHANGELOG `[Unreleased]`:
- `Fixed: Reports charts and averages painted blank because the page read the old data shape; the KPI tiles now follow the 7, 30 and 90 day buttons.`
- `Added: A Satisfaction (CSAT) tile in Reports (average rating and number of ratings for tickets created in the range).`
- `Changed: Report change chips now show green or red (with an arrow and hidden text) for open backlog, resolution time and first-response time; "(30d)" labels removed.`

---

---

## PR 4 — Dark mode & contrast

Branch: `fix/v4.2.3-dark-contrast` · Reviewer: Sonnet · Size: L

**Mechanism (one canvas rule, ruling D1).** Dark only flips `--swh-color-*` tokens today and never darkens the WordPress canvas, so text goes light on `#f0f0f1`. Fix it once, scoped to `body.swh-helpdesk-admin.swh-admin-theme-dark` (plugin screens only), then patch the leftovers. No new colours: reuse the existing dark values (`#0f172a`, `#1e293b`, `#334155`, `#f1f5f9`) and violet tokens. Paths are under `simple-wp-helpdesk/` unless they start with `docs/`, `testing/` or `tests/`.

**How contrast is verified (applies to every task).** A Playwright computed-style check, not a visual judgement: for each named element, take the computed `color`, walk up ancestors to the first non-transparent `background-color` (compositing alpha over the ancestor), and assert WCAG ratio >= 4.5:1 for text (>= 3:1 for large text of 24px, or 18.66px bold, and for UI borders, icons and focus indicators). Each Playwright section below lists the named elements and runs them in the stated theme combinations. A failing assertion names the selector, the two colours and the measured ratio.

**Covers**
- #596 admin Dark/Midnight inbox rows alternate white/dark → 4.4
- #596 settings heading and tab labels unreadable → 4.2
- #596 / #593 every settings dark view, classic and violet → 4.2, 4.3
- #596 classic-dark secret dialog title dark on dark → 4.3
- #596 classic ticket editor dark (metabox titles, "Edit Ticket", client message) → 4.5
- #593 "Existing keys" heading invisible in dark → 4.3
- #596 / #593 portal submit form Dark → 4.6
- #596 portal ticket view Dark → 4.7
- #596 portal theme Auto stays light on a dark device → 4.6
- #596 portal "My tickets" View buttons → 4.8
- #593 settings page scrolls sideways 71 px at 375 px → 4.9

### Task 4.1: Contrast helper and the failing sweep

**Files:** create `testing/scripts/contrast_helpers.py`; modify `testing/scripts/test_helpdesk_pw.py` (new `test_93_admin_dark_contrast`, `test_94_portal_dark_contrast` skeletons).

**Interfaces:** `contrast_ratio(page, selector: str, *, nth: int = 0, large: bool = False) -> tuple[float, str, str]` returns (ratio, fg, effective bg). `assert_contrast(page, label: str, selector: str, *, min_ratio: float = 4.5, nth: int = 0)` calls `check()` with the selector and measured values in the failure message. The JS runs in the page (`page.evaluate`): parse `rgb()/rgba()`, composite each translucent ancestor background over the next, relative luminance per WCAG 2.2.

- [ ] Write `test_93` (admin) and `test_94` (portal) as empty sections using the helper, with the named-element lists from Tasks 4.2 to 4.8 filled in; each uses `swh_admin_theme=dark` or `swh_portal_theme` plus `page.emulate_media(color_scheme=...)`.
- [ ] Run `bao-env secret/dev/claude-workspace -- python3 testing/scripts/test_helpdesk_pw.py` for sections 93, 94: they FAIL on the named elements (this is the red baseline; paste the measured ratios in the PR).
- [ ] Helper self-test: `tests/` has no Python runner, so add a `test_93` pre-check on a known pair (white on `#767676` = 4.54, passes; white on `#777777` = 4.48, fails) injected via `page.set_content`.
- [ ] Docs: `docs/internal/testing-guide.md` (section 93/94 rows and the helper), `testing-overview.md`, `accessibility.md` (contrast check method row). Commit.

### Task 4.2: Dark canvas, settings heading and tab labels

**Files:** modify `assets/swh-admin.css` (new dark block after line 577), `assets/swh-webhooks.css:18-24` (remove the "inherit" workaround comment once verified), `includes/helpers.php:1306` (`swh_admin_color_is_dark()` docblock: drop "incomplete, opt-in until v4.1").

**Interfaces:** one block under `body.swh-helpdesk-admin.swh-admin-theme-dark`: `#wpcontent, #wpbody-content { background: var(--swh-color-bg) }`; `.wrap { color: var(--swh-color-text) }`; `.wrap h1, .wrap h2, .wrap h3, .wrap legend, .form-table th, .wrap label { color: inherit }`; `.nav-tab` inactive, hover, active and border via tokens; `p.description` and `.description` use `--swh-color-text-secondary`; `.notice` text kept. Violet: `body.swh-theme-violet.swh-admin-theme-dark #wpcontent { background: var(--swh-surface-page) }`.

- [ ] Extend `test_93` assertions: `.wrap h1` and the active and an inactive `#swh-tabs [role="tab"]` against the canvas, in classic-dark (`swh_admin_theme=dark`), Midnight (`admin_color=midnight`, theme `auto`), and violet-dark. Run: FAILS.
- [ ] Implement the block. Re-run: `test_93` passes; run `test_59_admin_dark_mode` and `test_71_violet_theme_toggle`: still pass.
- [ ] Confirm the light theme is unchanged: `test_93` also asserts `#wpcontent` computed background is `rgb(240, 240, 241)` with theme `light`.
- [ ] `test_dark_canvas_is_limited_to_plugin_screens` (in `test_93`, Review focus 2): with admin theme Dark, `/wp-admin/index.php` keeps `#wpcontent` background `rgb(240, 240, 241)` and the plugin screens get the dark canvas.
- [ ] Docs: `design-guide.md` (dark canvas rule), `accessibility.md`. Commit.

### Task 4.3: Settings dark leftovers, dialogs, "Existing keys"

**Files:** modify `assets/swh-admin.css`, `assets/swh-api-keys.css` (:21-26 subheading, :267-290 dialog), `assets/swh-webhooks.css` (:506-655 literal hex review).

**Interfaces:** in the dark scope: `.widefat, .striped` rows, `.swh-settings-group` form controls get `color-scheme: dark` plus token background, border and text; `.swh-api-keys-subheading` and `.swh-api-keys-section legend` `color: inherit`; `.swh-apikey-modal-dialog :is(h1,h2,h3,h4,label,strong,p) { color: inherit }`; `.swh-apikey-modal-warning` token text colour.

- [ ] In `test_93` add, for each of the ten tabs (General, Routing, Portal, Emails, Messages, Spam, Integrations, Canned, Templates, Tools) in classic-dark and violet-dark: every visible text node (`label`, `legend`, `h2`, `h3`, `h4`, `th`, `td`, `.description`, `button`) against its effective background >= 4.5:1; form-control borders >= 3:1. Add `Existing keys` heading, the API-key generate and revoke dialog `h2`, both webhook modals' headings. Run: FAILS.
- [ ] Implement. Run `test_93`, `test_75_integrations_tab`, webhook sections: pass.
- [ ] Docs: `component-inventory.md` (dark form-control tokens), `visual-regression-suite.md` (per-tab dark captures, classic and violet). Commit.

### Task 4.4: Inbox dark rows

**Files:** modify `assets/src/admin-inbox/style.scss` (:183-250), `assets/src/theme-violet/components.scss` (:15-55); rebuild `assets/dist/`.

**Interfaces:** a `body.swh-admin-theme-dark &` branch for `.swh-inbox`, `-list`, `-row` (even, hover, `.is-selected`, border), `-id`, `-email`, `-age`, `-empty`, `-loading`, `-error`, chips and left rail; violet adds `.swh-theme-violet .swh-inbox-list { background: var(--swh-surface-card) }`.

- [ ] Extend `test_65_inbox_renders_and_switches_views` and `test_71`: with theme dark (classic and violet), for the first two `.swh-inbox-row` (odd and even) assert background is not `rgb(255, 255, 255)`, title and email text >= 4.5:1, selected row text >= 4.5:1, and the two rows differ in background. Run: FAILS.
- [ ] Implement; `make js-build`; re-run: passes. Light-theme rows keep `#fff`/`#f6f7f7`.
- [ ] Docs: `design-guide.md`, `component-inventory.md`, `visual-regression-suite.md` (violet-dark inbox capture). Commit.

### Task 4.5: Classic ticket editor dark

**Files:** modify `assets/swh-admin.css` (:60-120, dark scope).

**Interfaces:** `.postbox` background `--swh-color-bg-subtle`; `.postbox .hndle, .postbox-header h2` `--swh-color-text`; `.swh-bubble { color: var(--swh-color-text) }`; `.swh-bubble-meta`, `.swh-bubble-timestamp` `--swh-color-text-secondary`; `.swh-bubble-note` and `-tech` keep dark text from `--swh-color-warning-text` / `--swh-color-info-text` (their backgrounds stay light in dark).

- [ ] `test_93`: open a ticket with a client reply, an internal note and a technician reply; assert `h1.wp-heading-inline`, each `.postbox .hndle`, and every `.swh-bubble` (each of the four types) text >= 4.5:1. Run: FAILS, then implement and pass.
- [ ] Docs: `design-guide.md`, `visual-regression-suite.md` (`admin/editor-open-dark`). Commit.

### Task 4.6: Portal wrapper surface and Auto theme

**Files:** modify `assets/swh-shared.css` (:132-163), `assets/src/theme-violet/components.scss` (:125), `assets/swh-frontend.css`; rebuild `assets/dist/`.

**Interfaces:** the media-query dark rule and `[data-swh-theme="dark"]` give `.swh-helpdesk-wrapper` `background: var(--swh-color-bg)`, padding and radius (not the light escape hatch). Violet: `.swh-theme-violet .swh-helpdesk-wrapper[data-swh-theme="dark"]` and the media-query form map `--swh-surface-page/-card/-elev`, `--swh-text-*`, `--swh-border` to the violet dark values.

- [ ] Extend `test_56_dark_mode` and `test_94`: `emulate_media(color_scheme="dark")` with `swh_portal_theme=auto` → wrapper background `rgb(15, 23, 42)`; `color_scheme="light"` → light; `swh_portal_theme=light` on a dark device stays light; `dark` on a light device is dark. In each, `.swh-form-group label`, input text and the submit button text >= 4.5:1; input border >= 3:1. Repeat with `use_violet_theme` on. Run: FAILS, implement, passes.
- [ ] Docs: `contract-portal.md` (theme behaviour), `design-guide.md`, `accessibility.md`, `docs/configuration.md` Portal theme row. Commit.

### Task 4.7: Portal v2 ticket view dark

**Files:** modify `frontend/class-portal.php:368` (emit `$theme_attr` on `#swh-portal-app`, same computation as :134), `assets/src/portal-v2/style.scss`; rebuild `assets/dist/`; test `tests/Unit/Frontend/PortalV2ThemeAttributeTest.php`.

**Interfaces:** inside `.swh-portal-v2` (wrapped in `:where()` so violet still wins), define `--swh-surface-card`, `--swh-surface-elev`, `--swh-text-body`, `--swh-text-strong`, `--swh-text-muted`, `--swh-border`, `--swh-primary` from the `--swh-color-*` set, with `--swh-primary-fg: #0f172a` in dark. Replace raw priority-pill and banner colours (`#fef3c7/#92400e`, `#fff4e5/#663c00`) with token pairs.

- [ ] PHPUnit `testPortalV2WrapperCarriesThemeAttribute`: option `dark` → wrapper has `data-swh-theme="dark"`; `light` → `light`; `auto` → no attribute. Run `vendor/bin/phpunit --filter PortalV2ThemeAttribute`: FAILS, implement, passes.
- [ ] Extend `test_72_portal_v2_renders_conversation`/`test_94` in dark: customer and staff `.swh-msg-bubble`, header, composer, priority pill, banner, CSAT widget text >= 4.5:1, bubble borders >= 3:1; the legacy inline-render branch too. Run: FAILS, implement, `make js-build`, passes.
- [ ] Docs: `contract-portal.md`, `component-inventory.md`, `visual-regression-suite.md` (`portal/ticket-dark`). Commit.

### Task 4.8: "My tickets" View button contrast

**Files:** modify `assets/src/theme-violet/components.scss:129`; rebuild `assets/dist/`.

**Interfaces:** `.swh-theme-violet .swh-helpdesk-wrapper a:not(.swh-btn)`; add `.swh-theme-violet .swh-helpdesk-wrapper .swh-btn { background: var(--swh-primary); color: var(--swh-primary-fg) }` and a violet `:hover`. Grep `swh-btn` and `swh-portal-cta` anchors in `frontend/` before editing.

- [ ] `test_71`/`test_94`: on My tickets, `a.swh-btn` text vs its background >= 4.5:1, light and dark, violet and non-violet. Run: FAILS (violet text on blue), implement, passes.
- [ ] Docs: `component-inventory.md`. Commit.

### Task 4.9: Settings page reflow at 375 px

**Files:** modify `assets/swh-api-keys.css`, `assets/swh-admin.css`; `admin/class-settings.php` (scroll wrapper markup at `#swh-api-keys-table`, `#swh-rules-table` if they are the cause).

- [ ] Step 1, measure (ruling D3): in `test_95_settings_reflow_375` set viewport 375x800, click each of the ten tabs, and print every `#wpbody-content *` whose `getBoundingClientRect().right` exceeds `document.documentElement.clientWidth`, with tag, id, class and overflow in px. Record the widest per tab in the PR. Expected culprit: `#swh-api-keys-table` (7 columns, no `@media` in `swh-api-keys.css`).
- [ ] Assert `document.documentElement.scrollWidth <= clientWidth` on every tab. Run: FAILS on the measured tab(s).
- [ ] Fix only the measured elements: wrap the table in `<div class="swh-table-scroll" role="region" tabindex="0" aria-label="API keys">` with `overflow-x: auto`, or collapse columns under `max-width: 600px` like the ticket list (`swh-admin.css:216-222`); `.swh-settings-group input.regular-text { max-width: 100% }` if measured. Re-run: passes; add the region label as a translatable string.
- [ ] Docs: `accessibility.md` (reflow row, WCAG 1.4.10), `visual-regression-suite.md` (375 px capture). Commit.

**Extended and visual rows.** `docs/internal/extended-test-plan.md`: add "dark sweep: ten settings tabs, inbox, editor, portal form and ticket view, classic and violet". `visual-regression-suite.md` gets the captures named above.

**PR gate:** `make test-docker` + `make e2e-docker` pass (sections 56, 59, 65, 71, 72, 75 extended; 93, 94, 95 new). CHANGELOG [Unreleased], verbatim:
- `Fixed: Dark mode now darkens the whole plugin admin area, so settings headings, tabs, dialogs, the ticket editor and the inbox rows are readable; the portal form and ticket view follow the Dark and Auto theme, and "My tickets" View buttons are legible. The settings page no longer scrolls sideways on narrow screens.`

---

---

## PR 5 — Keyboard & accessibility

Branch: `fix/v4.2.3-keyboard-a11y` · Reviewer: Sonnet · Size: M

**Covers (#596):**
- "Command palette: Enter does nothing, only Tab then Enter" → Task 5.1 (also arrow keys, which the footer promises)
- "Ticket rows show no visible focus ring" → Task 5.2
- "Opening the drawer does not move or keep focus" → Task 5.3

**Ruling R4 applied.** `wp-compose` is a WP-core script handle; `wp-components` (already a dependency of the inbox bundle) depends on it, so it is loaded on the page and importing `@wordpress/compose` adds one handle to `admin-inbox.asset.php`, no npm package. `swh_filter_known_script_deps()` keeps it when registered. Task 5.3 uses `useFocusReturn` and `useConstrainedTabbing`.

**Merge order.** Task 5.2 edits `assets/src/admin-inbox/style.scss`, which PR 4 also edits (dark rows); land PR 4 first or rebase. Tasks 5.1 and 5.3 interact (palette to drawer hand-off); develop 5.3 after 5.1 and run both sections together.

### Task 5.1: Command palette is a combobox with arrow keys and Enter

**Files:**
- Modify: `simple-wp-helpdesk/assets/src/admin-inbox/components/CommandPalette.jsx`, `simple-wp-helpdesk/assets/src/admin-inbox/palette.scss`, `testing/scripts/_selectors.py:152,156`, rebuilt `assets/dist/admin-inbox.*`
- Test: Playwright new section 91
- Docs: `accessibility.md` (new "Command palette" checklist: combobox/listbox pattern and keys), `component-inventory.md` (replace the stale "Not yet built" `.swh-command-bar` entry with the real component), `extended-test-plan.md` 5.5

**Interfaces:**
- One ordered `items` array (`{ id: string, run: () => void }`: bulk close, bulk status entries, tickets, views, in visual order); each button's current `onClick` body becomes its `run`.
- `active` state (index), reset to 0 when `query` or the ticket list changes, clamped to `items.length - 1`.
- `TextControl` `onKeyDown`: `ArrowDown`/`ArrowUp` (`preventDefault`, wrap), `Home`/`End`, `Enter` (`preventDefault`, runs `items[active]?.run()`, ignored while `bulkRunning` or when `items` is empty). Esc stays with `Modal`.
- ARIA: input `role="combobox"`, `aria-expanded="true"`, `aria-controls="swh-palette-listbox"`, `aria-autocomplete="list"`, `aria-activedescendant="swh-palette-opt-<id>"`; results container `role="listbox"` `id="swh-palette-listbox"`; each result `role="option"`, `id="swh-palette-opt-<id>"`, `aria-selected`, `tabIndex={-1}`. The active option scrolls into view with `scrollIntoView({ block: 'nearest' })`.
- `palette.scss`: `.swh-palette-item[aria-selected="true"]` gets the hover background plus a 2px inset outline (a non-colour cue).
- `_selectors.py`: `palette_input` becomes `get_by_role("combobox")` inside `dialog "Command palette"`; `palette_result` stays `option`.

- [ ] **Step 1: Failing Playwright section 91 `test_91_palette_keyboard`:**
  - open with the shortcut, type `high`, press Enter with no Tab; the palette closes and `.swh-inbox-view-link.is-active` reads `High priority`;
  - open, type a seeded ticket subject, `ArrowDown` changes `aria-activedescendant` (assert before and after differ and the target has `aria-selected="true"`), `ArrowUp` wraps to the last item, Enter shows the drawer;
  - with no match, Enter closes nothing and throws no console error;
  - `Tab` from the input leaves the palette's results (options are not tab stops).
  Run; fails.
- [ ] **Step 2: Implement** as above. `make js-build`; section 91 passes; `test_68` still passes.
- [ ] **Step 3: Docs, commit.**

### Task 5.2: Visible focus ring on inbox rows

**Files:**
- Modify: `simple-wp-helpdesk/assets/src/admin-inbox/style.scss:187-` (`.swh-inbox-row`), rebuilt `assets/dist/admin-inbox.css`
- Test: Playwright `test_62_focus_visible_rings` (extend)
- Docs: `accessibility.md` checklist row "Inbox rows", `design-guide.md` if the focus tokens are listed there

**Interfaces:**
- `.swh-inbox-row:focus-visible, .swh-inbox-row-check:focus-visible { outline: 2px solid var( --swh-color-focus, #005fcc ); outline-offset: -2px; }`. The negative offset stops the list's `overflow` clipping it. The ring needs 3:1 against the row backgrounds in light, dark and midnight; step 1 measures before choosing the token, and the rule uses the dark-theme token override if the light one fails.

- [ ] **Step 1: Failing Playwright** in `test_62`: reach a row with `Tab` (so `:focus-visible` matches), assert computed `outlineStyle != 'none'` and `outlineWidth >= 2px`; repeat under the light and one dark scheme; repeat for `.swh-inbox-row-check`. Run; fails.
- [ ] **Step 2: Implement**, `make js-build`, section passes. Docs, commit.

### Task 5.3: Drawer takes focus, traps Tab and returns focus

**Files:**
- Modify: `simple-wp-helpdesk/assets/src/admin-inbox/components/TicketDrawer.jsx`, rebuilt `assets/dist/admin-inbox.*` (`admin-inbox.asset.php` gains `wp-compose`)
- Test: Playwright new section 92
- Docs: `accessibility.md` ("Inbox drawer" checklist: initial focus, trap, return, Esc order), `component-inventory.md` (real `.swh-drawer` entry replaces "Not yet built"), `js-architecture.md` (externals list gains `wp-compose`), `dependencies.md` (one line: `@wordpress/compose` is a WP-core script handle, no new package), `extended-test-plan.md` 5.5 and 8.1 (drawer keyboard step)

**Interfaces:**
- The `<aside role="dialog">` gets `tabIndex={-1}` and a ref. On open, the opener is `document.activeElement`; the aside is focused once (while "Loading ticket…" shows) and focus is not moved again when the ticket finishes loading.
- `useConstrainedTabbing()` and `useFocusReturn()` from `@wordpress/compose`, merged with `useMergeRefs`.
- Close paths (Esc, backdrop, the x button, store `CLOSE`) restore focus to the opener if still attached, else to `[data-ticket-id="<id>"]` looked up at close time, else the first `.swh-inbox-row`, else `#swh-inbox-root`. When opened from the palette (opener gone), the row lookup applies.
- Esc on `window` must not close the drawer while the palette is open: the drawer's Esc handler returns when `.swh-palette-modal` is in the DOM. After a cancelled `window.confirm` discard prompt, the drawer is refocused.
- `inert` on the page behind is not used (older Safari lacks it); the trap is the mechanism.

- [ ] **Step 1: Failing Playwright section 92 `test_92_drawer_focus`:**
  - after opening, `wait_for_function` that the drawer contains `document.activeElement`;
  - 30 presses of `Tab` keep the active element inside the dialog; `Shift+Tab` from the first control lands on the last;
  - Esc returns focus to `ticket_row(page, id)` (`evaluate("el => el === document.activeElement")`); same for the x button;
  - palette-opened path: Enter on a ticket in the palette leaves focus in the drawer (not on the body), and Esc then lands on that ticket's row;
  - Esc with the palette open closes only the palette.
  Run; fails.
- [ ] **Step 2: Implement.** `make js-build`; confirm `admin-inbox.asset.php` lists `wp-compose` and gzip size stays under 40 KB. Section 92 and `test_66`, `test_67`, `test_68` pass.
- [ ] **Step 3: Docs. `make test-docker`, `make e2e-docker`; commit.**

**PR gate:** `make test-docker` + `make e2e-docker` pass. CHANGELOG `[Unreleased]`:
- `Fixed: In the command palette, Enter opens the highlighted result and the arrow keys move through the list.`
- `Fixed: Inbox ticket rows show a visible focus ring.`
- `Fixed: The ticket drawer takes keyboard focus when it opens, keeps Tab inside it and returns focus to the row when it closes.`

---

### Resolved questions (controller)
- The section-count bump in CLAUDE.md / `testing-overview.md` belongs to Task 10.7.
- Task 3.2: "Weekly Trend" is accepted.
- Task 3.4: the status-breakdown chip uses exactly the status set the Open KPI counts (read it from the Open KPI's query, not "first non-closed status").
- Task 3.3: verify the `auto-fit` grid at 375 px, 782 px and 1280 px in section 90 (no tile narrower than 160 px, no horizontal scroll).

---

## PR 6 — Portal, tickets & files

Branch: fix/v4.2.3-portal-files · Reviewer: Sonnet (Task 6.9 and 6.10 touch file access: review those two against `security-model.md` explicitly) · Size: L

Paths are under `simple-wp-helpdesk/` unless they start with `docs/`, `tests/`, `testing/` or `bin/`. Line numbers are at `bc1dee8`. Playwright: new sections **97** (portal v2: chips, closed notice, rating, guards), **98** (ticket files lifecycle: permanent delete, uploads-folder fallback, merge names), **99** (reply length limit and Site Health). Extended sections: 10, 23, 33, 43, 72, 78.

**Order inside the PR:** 6.1 → 6.2 → 6.3 (reply limit) · 6.4, 6.5, 6.6, 6.7 (portal; one `make js-build` at the end of 6.7) · 6.8 → 6.9 → 6.10 → 6.11 (file resolver, deletion, damaged lists, uninstall) · 6.12, 6.13, 6.14 (independent). Task 6.7 edits `swh_set_ticket_status()`; keep the one added line inside the existing `$was_closed && ! $is_closed` branch so the Ticket versions PR merges cleanly.

### Covers

| Source checklist line | Task |
|---|---|
| #596 Portal v2 thread shows no attachments (decision 5 chips) | 6.4 |
| Decision 9: reply box on Closed tickets | 6.5 |
| #593 Replies over 64 KB cannot be saved | 6.1, 6.2 (slash gap), 6.3 (inbound email, retention note) |
| #593 Rating the same closed ticket more than once | 6.7 |
| #593 Portal v2 close/reopen skip link expiry and spam checks | 6.6 (expiry: already done, pinned by a test) |
| #593 Emptying the trash leaves ticket files on disk | 6.9 |
| #593 Uploads folder renamed / multisite: old files not found | 6.8 |
| #593 Damaged attachment list only logged | 6.10 |
| #593 Uninstall leaves personal views and categories | 6.11 |
| #593 Merge uses `wp_update_comment()` and may strip note HTML | 6.12 |
| #630 Merged-file names (source link falls back to the stored name) | 6.13 |
| #630 `swh_original_file_name()` skips internal-note maps on the client path | Already done: `$include_internal` at `includes/class-ticket.php:120-140`, covered by `FileAccessTest::test_a_client_never_gets_the_label_of_an_internal_note_with_the_same_base_name` (4.2.2) |
| #593 Greek capital label ending in sigma | 6.14 |
| #630 Retention sweep: duplicate log lines on a failed trim; no test for the comment side or the cursor separation | 6.15 |

Already done: link expiry on portal v2 close and reopen — `swh_is_token_expired()` refuses with 403 at `frontend/class-portal.php:663, 800, 889`; Task 6.6 only adds the pinning test and the doc line.

### Task 6.1: Replies over 64 KB are refused with a reason

**Files:**
- Modify: `simple-wp-helpdesk.php` (constant), `includes/helpers.php` (helper), `includes/insert-helpdesk-reply.php:122` (after `$comment_content` is final, before any upload or insert), `admin/class-ticket-editor.php:733, 782` (notices), `frontend/class-portal.php:640` and the classic reply branch (`swh_user_reply_submit`), `src/Rest/TicketController.php:430` (`send_reply`)
- Test: `tests/Unit/InsertHelpdeskReplyTest.php`, `tests/Unit/Frontend/PortalReplyPathsTest.php`, `tests/Unit/Rest/` (drawer reply test file that holds the `send_reply` tests), `tests/Integration/` (one real-DB test, if PR 2 has merged; otherwise Unit only)
- Docs: `contract-ticket-lifecycle.md` (reply limit), `contract-portal.md` (new 400 row, v2 response table), `api-contract.md` + `docs/openapi.yaml` (400 `errors.body`; run `bash bin/openapi-sync.sh` for both JSON copies), `data-dictionary.md` (limit note on comment content), `i18n.md`, `docs/usage.md`

**Interfaces:**
- Produces: `define( 'SWH_REPLY_MAX_BYTES', 65535 )` (not filterable: it is the size of a `TEXT` column). `swh_reply_too_long( string $content ): bool` is `strlen( $content ) > SWH_REPLY_MAX_BYTES` (bytes, not `mb_strlen`).
- Helper error: `$GLOBALS['_swh_insert_reply_last_error'] = array( 'body' => __( 'This reply is too long. The limit is 64 KB (65,535 bytes), and non-Latin text uses more than one byte per character.', 'simple-wp-helpdesk' ) )`, then `return false`. REST v1 already reports `last_error` keys as `data.errors.<field>`, so `RepliesController` needs no change.

- [ ] **Step 1: Failing tests**
  - `InsertHelpdeskReplyTest`: `test_a_body_of_65536_bytes_is_refused_with_a_body_error_and_no_insert` (asserts `wp_insert_comment` never called, no upload handled); `test_a_body_of_exactly_65535_bytes_is_accepted`; `test_the_limit_counts_bytes_not_characters` (22 000 x `€`, 66 000 bytes, refused).
  - `PortalReplyPathsTest::test_v2_reply_over_the_limit_is_400_and_emails_nothing`: status 400, message `Your reply is too long. The limit is 64 KB.`, rate-limit key released, no upload, no staff email.
  - Drawer: `test_send_reply_over_the_limit_is_400_reply_too_long_and_does_not_claim_a_version` (body `{error:'reply_too_long', message:…}`, version unchanged — invariant #18).
  - `test_a_multibyte_body_is_measured_in_bytes` (Review focus 3): 16 384 four-byte emoji (65 536 bytes) is refused, 16 383 plus three ASCII bytes (65 535) is saved.
  - Admin: `test_an_over_long_reply_redirects_with_swh_reply_failed_too_long` (same for `swh_note_failed=too_long`); notices read `The reply is too long (limit 64 KB). Shorten it and send it again.` and `The note is too long (limit 64 KB). Shorten it and save it again.`
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter 'InsertHelpdeskReplyTest|PortalReplyPathsTest'`; they fail.
- [ ] **Step 3: Implement** the constant, `swh_reply_too_long()`, and the helper check. The portal v2 and classic handlers and the drawer pre-check before uploading, before `claim_version()` and before the staff "unsaved" email; the portal returns 400 through `swh_portal_v2_refuse()`. The admin passes `too_long` as the value of the existing redirect argument.
- [ ] **Step 4: Run** the same filter; passes.
- [ ] **Step 5: Docs** as listed; then `make test-docker`.
- [ ] **Step 6: Playwright** is Section 99 (Task 6.10 completes it): REST v1 `POST` of a 70 000-byte reply to `/swh/v1/tickets/{id}/replies` answers 400 with `data.errors.body`; the admin editor shows the "too long" notice and keeps the ticket unchanged; the portal composer shows the message. Add the REST assertion next to `test_78_rest_replies` via a call from Section 99.
- [ ] **Step 7: Commit.**

### Task 6.2: A backslash in a reply is stored unchanged

**Files:**
- Modify (only if the test fails): `includes/insert-helpdesk-reply.php:278` (`wp_slash( $comment_args )` before `wp_insert_comment()`, as core callers do)
- Test: `tests/Unit/InsertHelpdeskReplyTest.php`, real-DB test in `tests/Integration/` if available

- [ ] **Step 1: Write the test** `test_a_reply_with_backslashes_is_stored_unchanged`: body `C:\temp\new <b>x\y</b>`; assert the content passed to `wp_insert_comment` (unit) or read back (integration) equals the input. Run it. Ruling P6: if it passes, record "no bug" in the PR description and keep the test; if it fails, continue.
- [ ] **Step 2: Fix** with `wp_slash()` on the args array only. Re-check Task 6.1's byte check still measures the unslashed `$comment_content`.
- [ ] **Step 3: Run** `vendor/bin/phpunit --filter InsertHelpdeskReplyTest`; passes. Commit.

### Task 6.3: Inbound email over 64 KB keeps the message (confirmed by Sean 2026-12-19)

Default (ruling P7): the message is kept. Change this task if the maintainer answers differently.

**Files:**
- Modify: `includes/class-email.php:343` (inbound reply insert, after `wp_kses_post( $clean_body )`), `includes/class-cron.php:563` (`swh_add_retention_note()`)
- Test: `tests/Unit/InboundEmailTest.php`, `tests/Unit/CronTest.php`
- Docs: `contract-inbound-webhook.md` (and one sentence: inbound email reopens a Closed or Resolved ticket, unlike the portal), `docs/inbound-webhook.md`, `i18n.md`

**Interfaces:**
- Uses `swh_utf8_cut( string $text, int $bytes ): string` (`includes/class-ticket.php:655`) so no multi-byte character is split.
- Appended note, exact copy: `[Message shortened: the original was %s bytes, and only the first part is shown.]`

- [ ] **Step 1: Failing tests**
  - `test_a_body_over_the_limit_is_saved_cut_with_a_shortened_note_and_staff_are_notified`: stored content is at most 65 535 bytes, ends with the note naming the original size (e.g. `70001`), the staff notification fires once, the ticket reopens as for a normal reply.
  - `test_a_body_at_the_limit_is_saved_whole`.
  - `CronTest::test_retention_note_is_cut_to_the_limit`: a note longer than the limit is cut and still written.
  - `test_the_cut_never_splits_a_utf8_character` (Review focus 3): a body whose limit byte falls inside a 4-byte emoji is cut before the emoji; `mb_check_encoding( $stored, 'UTF-8' )` is true.
- [ ] **Step 2: Run** `--filter 'InboundEmailTest|CronTest'`; fail.
- [ ] **Step 3: Implement.** Cut the body to `SWH_REPLY_MAX_BYTES` minus the note's byte length, append the note, insert as today, and send the normal staff notification. `swh_add_retention_note()` cuts with `swh_utf8_cut()` before inserting. Log the ticket ID only.
- [ ] **Step 4: Run** the filter; passes. `make test-docker`. Commit.

### Task 6.4: Portal v2 thread lists attachments

**Files:**
- Modify: `frontend/class-portal.php:62` (`swh_portal_render_thread`; add `files` to each message array), `frontend/templates/portal-v2/_message.php`, `assets/src/portal-v2/index.js` (`createBubble`), `assets/src/portal-v2/style.scss`, `swh_handle_portal_v2_reply()` (success JSON `files`)
- Test: `tests/Unit/Frontend/PortalV2RenderTest.php`, `tests/Unit/Frontend/PortalReplyPathsTest.php`
- Docs: `contract-portal.md` (thread rendering rule), `contract-file-uploads.md` (chips use the same gate), `accessibility.md` (link name, focus ring), `component-inventory.md` (chip primitive), `i18n.md`, `docs/usage.md`, `visual-regression-suite.md`, `extended-test-plan.md` (portal v2 runbook step: verify line)

**Interfaces:**
- Produces: `swh_portal_message_files( int $ticket_id, array $urls, $names ): array` returning `array<int,array{name:string,url:string}>`. Keeps only URLs where `swh_plugin_file_name( $url ) !== ''`; `url` is `swh_get_file_proxy_url( $url, $ticket_id )`; `name` is `$names[$url]` when a non-empty string, else the stored name.
- Sources: reply files are comment meta `_attachments` + `_attachment_url` with names in `_swh_reply_orignames`; message id 0 uses post meta `_ticket_attachments` + `_ticket_attachment_url` with `_swh_attachment_orignames`. Never call `swh_original_file_name()` per file (a `get_comments()` per call).
- Markup: `<ul class="swh-msg-files"><li><a class="swh-msg-file" href="…" aria-label="Download %s">name</a></li></ul>`. aria-label copy: `Download %s`.
- A message shows chips only if the file gate would serve it: skip replies whose `_is_internal_note` is anything but `''` or `'0'` (the gate's `swh_client_visible_reply_sql()` rule, stricter than the thread's `'1' ===` check), skip replies carrying `_swh_retention_retry_after`, and show no chips when the ticket carries it.

- [ ] **Step 1: Failing tests** (`PortalV2RenderTest`)
  - `test_render_thread_lists_reply_attachments_with_original_names`: chip `href` contains `swh_file=` and `token=`; label equals the map name.
  - `test_render_thread_chip_falls_back_to_stored_name`.
  - `test_render_thread_never_lists_files_of_internal_or_parked_replies`: `_is_internal_note` of `'1'` and of `'true'`, and a parked reply, all show no chip; a parked ticket shows none.
  - `test_render_thread_lists_ticket_level_files_on_the_first_message`.
  - `PortalReplyPathsTest::test_v2_reply_success_json_includes_the_saved_files`.
- [ ] **Step 2: Run** `--filter 'PortalV2RenderTest|PortalReplyPathsTest'`; fail.
- [ ] **Step 3: Implement** the helper, the template, the JSON `files`, `createBubble` chips (so a sent file does not vanish until reload), and the SCSS beside `.swh-portal-v2-attachment-chip` using existing tokens (light and dark). Do not run `make js-build` yet; Task 6.7 runs it once.
- [ ] **Step 4: Run** the filter; passes.
- [ ] **Step 5: Playwright** in `test_72_portal_v2_renders_conversation`: upload through the composer, assert the chip appears at once and after reload; click it and expect 200 and a `Content-Disposition` carrying the original name. Section 23 already covers the proxy. Section 97 repeats the check at 375 px.
- [ ] **Step 6: Commit.**

### Task 6.5: Closed ticket shows a Reopen notice instead of the reply box

Decision 9, ruling P1. Evidence: the v2 reply handler reopens only a Resolved ticket (`:696`), and `contract-portal.md:67, 180` says a reply form is replaced by the reopen UI on a Closed ticket. So a reply does not reopen: the box is hidden.

**Files:**
- Create: `frontend/templates/portal-v2/closed.php`
- Modify: `frontend/class-portal.php:339-396` (include `closed.php` instead of `composer.php` when `$is_closed`), `swh_handle_portal_v2_reply()` and the classic reply branch (refuse a closed ticket), `assets/src/portal-v2/index.js:63` (`runMenuAction()` reads from `.swh-portal-v2-composer, .swh-portal-v2-closed`), `style.scss`
- Test: `tests/Unit/Frontend/PortalReplyPathsTest.php`, `tests/Unit/Frontend/PortalV2RenderTest.php`
- Docs: `contract-portal.md` (record decision 9 in "Permitted actions" and the failure-mode row; correct the nonce names: v2 uses `swh_portal_reply` for reply, close and reopen), `contract-ticket-lifecycle.md`, `accessibility.md`, `i18n.md`, `docs/usage.md`, `visual-regression-suite.md` (closed ticket view)

**Interfaces:**
- `closed.php` has class `swh-portal-v2-closed`, the text `This ticket is closed.`, a visible `Reopen ticket` button, and a form carrying `ticket_id`, `token`, `swh_portal_reply_nonce` (`wp_nonce_field( 'swh_portal_reply', … )`) and `action=swh_portal_reopen`.
- Refusal: HTTP 409, `This ticket is closed. Reopen it to send a reply.`, through `swh_portal_v2_refuse()`; compare with `0 === strcasecmp()` as the portal does.

- [ ] **Step 1: Failing tests**
  - `test_v2_reply_to_a_closed_ticket_is_refused_with_409_and_saves_nothing` (no comment, no upload, no email, key released).
  - `test_v2_reply_to_a_resolved_ticket_still_reopens`.
  - `test_closed_ticket_renders_reopen_notice_not_composer`: output has `swh-portal-v2-closed` and the nonce field, not `swh-portal-v2-composer`.
  - Same refusal for the classic branch: `test_classic_reply_to_a_closed_ticket_is_refused`.
- [ ] **Step 2: Run** `--filter 'PortalReplyPathsTest|PortalV2RenderTest'`; fail.
- [ ] **Step 3: Implement.** The header menu's Reopen action must keep working without the composer (the early `return` in `runMenuAction()` fires if no source is found).
- [ ] **Step 4: Run** the filter; passes.
- [ ] **Step 5: Playwright** `test_10_portal_close_reopen`: after Close, `.swh-portal-v2-composer` is absent and `.swh-portal-v2-closed` present; Reopen works from the notice button and from the header menu; the composer returns. Section 97 holds the 409 assertion (POST a reply to a closed ticket through `page.request`).
- [ ] **Step 6: Commit.**

### Task 6.6: Portal v2 close and reopen run anti-spam and status guards

Ruling P2: the contract (`contract-portal.md:182`) already promises the 403 for wrong-state requests, so this is a bug fix.

**Files:**
- Modify: `frontend/class-portal.php:782` (`swh_handle_portal_v2_close`), `:868` (`swh_handle_portal_v2_reopen`)
- Test: `tests/Unit/Frontend/PortalReplyPathsTest.php`
- Docs: `contract-portal.md` (Close and Reopen: "Runs `swh_check_antispam( false )`"; failure-mode table; link expiry stated), `contract-anti-spam.md` (which handlers run the check; the menu form has no honeypot field, so only a bot that fills `swh_website_url_hp` is refused), `security-model.md` (attack surface table)

**Interfaces:**
- After `swh_is_rate_limited( 'portal_close_' . $id, 30 )` (and the reopen twin) call `swh_check_antispam( false )`. On true: `swh_release_rate_limit( <same key> )` then `swh_portal_v2_refuse( swh_get_string_option( 'swh_msg_err_spam', … ), 403, $portal_url )`.
- Status guards: close on an already-closed ticket and reopen on a ticket that is not closed are refused with 403 through `swh_portal_v2_refuse()`. The existing double-click shortcut (redirect when already in the target state) stays. Per-action keys unchanged (invariant #5).

- [ ] **Step 1: Failing tests:** `test_v2_close_with_the_honeypot_filled_is_refused_and_releases_the_lock`, the same for reopen, `test_v2_close_on_a_closed_ticket_is_refused`, `test_v2_reopen_on_an_open_ticket_is_refused`, and `test_v2_close_and_reopen_with_an_expired_link_are_refused` (passes today; pins behaviour).
- [ ] **Step 2: Run** `--filter PortalReplyPathsTest`; the first four fail.
- [ ] **Step 3: Implement** as above. **Step 4: Run;** passes.
- [ ] **Step 5: Playwright** `test_10_portal_close_reopen`: POST close with `swh_website_url_hp=x` via the request API gives 403 and the status is unchanged; a token whose `_ticket_token_created` was set back with wp-cli gives 403.
- [ ] **Step 6: Commit.**

### Task 6.7: A closed ticket can be rated once per closure

Ruling P3: first rating is final; leaving Closed releases the lock; the next close may be rated again, overwriting `_ticket_csat`. No history meta.

**Files:**
- Modify: `includes/class-ticket.php:1465` (`swh_submit_csat_ajax`; `add_post_meta( $ticket_id, '_ticket_csat', $rating, true )` replaces `update_post_meta` at `:1486`), `includes/helpers.php:326` (inside the `$was_closed && ! $is_closed` branch: `delete_post_meta( $ticket_id, '_ticket_csat' )` before `do_action( 'swh_ticket_reopened' )`), `frontend/class-portal.php:374-376` (show the stored rating), `assets/swh-frontend.js` (~`:347`, `swhSubmitCsat`), then run `make js-build` once for 6.4–6.7
- Test: `tests/Unit/CsatAjaxTest.php`, `tests/Unit/HelpersTest.php`
- Docs: `data-dictionary.md` (`_ticket_csat`: written once, removed on reopen), `contract-ticket-lifecycle.md` (CSAT row, reopen hook list), `contract-portal.md` (CSAT rule 5, `:148`), `contract-reporting.md` (a reopened, not yet re-closed ticket has no rating), `docs/hooks.md` (`swh_csat_submitted` fires once per closure), `docs/usage.md`, `accessibility.md`, `i18n.md`, `extended-test-plan.md` (runbook 4.4 Verify step)

**Interfaces:**
- Second attempt: `wp_send_json_error( array( 'message' => __( 'This ticket has already been rated.', 'simple-wp-helpdesk' ), 'rating' => <stored int> ), 409 )`; `swh_csat_submitted` does not fire.
- Portal display when closed and rated: text `Your rating: %d of 5` (stars carry text, not colour alone).

- [ ] **Step 1: Failing tests**
  - `CsatAjaxTest`: switch `test_valid_submission_records_meta_and_fires_hook` to stub `add_post_meta`; add `test_a_second_rating_is_refused_with_409_and_does_not_fire_the_hook` and `test_the_stored_rating_is_not_overwritten`.
  - `HelpersTest`: `test_reopening_a_closed_ticket_clears_the_csat_rating`, `test_closing_again_allows_a_new_rating`.
  - `MergeTest::test_a_merged_rated_ticket_is_counted_once` (Review focus 4): source A rated 4, merged into B (rated 5); the CSAT tile query over both returns count 1 and average 5, and A's rating is not copied to B.
- [ ] **Step 2: Run** `--filter 'CsatAjaxTest|HelpersTest'`; fail. **Step 3: Implement.** The JS shows the 409 message and the stored rating instead of the thanks text.
- [ ] **Step 4: Run** the filter; passes. `make js-build` (output: `assets/dist/` rebuilt, no errors); commit the dist files.
- [ ] **Step 5: Playwright** `test_33_csat_prompt`: rate, reload (stored rating shown, no widget), POST again via `page.request` gives 409, reopen and close shows the widget again. Section 97 adds a 375 px check of the closed ticket with rating and chips.
- [ ] **Step 6: Commit.**

### Task 6.8: Old files are found after the uploads folder moved or the site became multisite

Ruling P5.

**Files:**
- Modify: `includes/class-ticket.php` (`swh_resolve_file_request` `:462-466`, `swh_serve_file` `:514`, `swh_file_fingerprint` `:186-187`, `swh_resolve_upload_url` `:918`), `includes/class-installer.php:478` (uninstall guard-file cleanup over the same folder list)
- Test: `tests/Unit/FileAccessTest.php`, `tests/Unit/DataDeletionTest.php`
- Docs: `contract-file-uploads.md` (new "Where files are looked up"), `security-model.md` (several folders searched; same containment rule; fallbacks consulted only when the primary path does not exist), `docs/hooks.md` + `api-contract.md` (new filter `swh_file_search_dirs`), `docs/faq.md`, `docs/troubleshooting.md` ("moved the uploads folder or went multisite")

**Interfaces:**
- `swh_file_search_dirs(): string[]`: (1) `wp_get_upload_dir()['basedir']` first; (2) multisite only: main-site uploads base (computed once per request) and `WP_CONTENT_DIR . '/blogs.dir/' . get_current_blog_id() . '/files'`; (3) `WP_CONTENT_DIR . '/uploads'`; (4) entries from `apply_filters( 'swh_file_search_dirs', $dirs )`. De-duplicated by `realpath()`.
- `swh_locate_plugin_file( string $name ): string`: for each candidate, `realpath( $dir . '/swh-helpdesk/' . $name )` checked with `swh_file_is_inside()` against `realpath( $dir . '/swh-helpdesk' )`; returns the first real path or `''`. Access decision (`swh_ticket_has_file()` by name, token, expiry) is unchanged.

- [ ] **Step 1: Failing tests** (`FileAccessTest`): `test_a_file_left_in_the_default_uploads_folder_is_found_after_the_uploads_folder_was_renamed`, `test_a_file_in_the_main_site_folder_is_found_for_a_subsite`, `test_the_current_folder_wins_when_the_name_exists_in_both`, `test_a_candidate_folder_that_is_a_symlink_out_of_the_tree_is_refused`, `test_the_filter_can_add_a_folder`. `DataDeletionTest::test_retention_deletes_a_file_that_lives_in_a_fallback_folder`.
- [ ] **Step 2: Run** `--filter 'FileAccessTest|DataDeletionTest'`; fail. **Step 3: Implement** both functions and switch the four call sites.
- [ ] **Step 4: Run;** passes; `make test-docker`.
- [ ] **Step 5: Playwright** Section 98: move `uploads/swh-helpdesk` to a second folder, register it through an `mu-plugin` snippet on `swh_file_search_dirs` (via the existing `wpcli`/docker exec helper), and assert the client link downloads the file; restore afterwards. Multisite is PHPUnit only (the Docker stack is single-site).
- [ ] **Step 6: Commit.**

### Task 6.9: Permanently deleting a ticket deletes its files

**Files:**
- Modify: `includes/class-ticket.php:1362` (`swh_delete_ticket_and_files`: split out `swh_delete_ticket_files( int $ticket_id ): bool`, everything before `wp_delete_post()`), add the `before_delete_post` hook there
- Test: `tests/Unit/DataDeletionTest.php`
- Docs: `contract-file-uploads.md` (deletion table near `:122`: add "Delete permanently / empty trash"), `contract-ticket-lifecycle.md`, `security-model.md` (data remanence), `docs/faq.md`, `docs/usage.md`

**Interfaces:**
- `swh_delete_files_before_ticket_delete( int $post_id, WP_Post $post ): void` on `add_action( 'before_delete_post', …, 9, 2 )`. Acts only when `$post->post_type === 'helpdesk_ticket'` and the re-entry flag set by `swh_delete_ticket_and_files()` is not set. Wraps the call in `try/catch ( RuntimeException )`: on a database error log the ticket ID only and let core's delete continue. Shared files stay (`swh_is_ticket_file_in_use()`); Media Library items stay. Trashing must not delete files (hook `before_delete_post`, not `wp_trash_post`). `swh_delete_ticket_and_files()` stays the explicit entry for Tools and cron.

- [ ] **Step 1: Failing tests:** `test_wp_delete_post_on_a_ticket_deletes_its_files`, `test_a_file_shared_with_another_ticket_stays_when_one_ticket_is_deleted`, `test_trashing_a_ticket_keeps_its_files`, `test_the_hook_does_not_run_twice_for_swh_delete_ticket_and_files`, `test_a_database_error_in_the_hook_does_not_stop_the_delete`.
- [ ] **Step 2: Run** `--filter DataDeletionTest`; fail. **Step 3: Implement.** **Step 4: Run;** passes.
- [ ] **Step 5: Playwright** Section 98: upload a file through a client ticket, `wp post delete <id> --force`, assert the file is gone from `uploads/swh-helpdesk` and a second ticket's file is untouched; trash and restore keeps the file.
- [ ] **Step 6: Commit.**

### Task 6.10: A damaged attachment list shows in Site Health

Ruling P4. Uninstall stays log-only: after the plugin is deleted no code remains to show anything.

**Files:**
- Create: `admin/class-site-health.php`, `tests/Unit/Admin/SiteHealthTest.php`
- Modify: `includes/class-cron.php:262, 406` (record), `includes/class-ticket.php` (`swh_delete_ticket_files()`, the shared helper from Task 6.9, records with `deleted:true` when `$damaged`, so the trash-empty path records it too; add `test_emptying_the_trash_records_a_damaged_list`), `includes/class-installer.php:384` (`swh_delete_all_settings()` list) and `swh_uninstall()` (delete the option), plugin bootstrap (load the class, admin only)
- Test: `tests/Unit/CronTest.php`, `tests/Unit/DataDeletionTest.php`
- Docs: `contract-cron.md`, `contract-file-uploads.md` (damaged lists), `data-dictionary.md` + `config-reference.md` (new option), `docs/troubleshooting.md`, `extended-test-plan.md` (one Site Health row), `i18n.md`

**Interfaces:**
- Option `swh_damaged_attachment_lists` (autoload `no`): array of `{ticket_id:int, at:int, deleted:bool}`, capped at 50, newest kept. Written only from the two retention branches and the deletion helper, never from read paths (`swh_query_file_urls()` also runs on every download).
- `swh_site_health_damaged_lists(): array` registered on `site_status_tests` (`direct` test). It re-reads each listed ticket that still exists and drops entries that are readable again; entries with `deleted:true` expire after 90 days. Status `recommended` with the ticket edit links and the text `Check the uploads/swh-helpdesk folder for files that belong to these tickets.`; `good` when empty. Test label: `Helpdesk attachment lists`.

- [ ] **Step 1: Failing tests:** `CronTest::test_a_damaged_attachment_list_is_recorded_for_site_health`, `test_the_record_is_capped_at_50`; `SiteHealthTest::test_reports_recommended_with_ticket_links`, `test_drops_entries_that_are_readable_again`, `test_good_when_empty`; `DataDeletionTest::test_uninstall_still_logs_and_keeps_guards_for_a_damaged_list`, `test_factory_reset_and_uninstall_remove_the_option`.
- [ ] **Step 2: Run** `--filter 'CronTest|SiteHealthTest|DataDeletionTest'`; fail. **Step 3: Implement.** **Step 4: Run;** passes.
- [ ] **Step 5: Playwright** Section 99: seed a damaged `_ticket_attachments` value with wp-cli, run the retention event, load `/wp-admin/site-health.php`, assert the entry names the ticket.
- [ ] **Step 6: Commit.**

### Task 6.11: Uninstall removes personal views and ticket categories

**Files:**
- Modify: `includes/class-installer.php:443` (`swh_uninstall()`, after the ticket loop, before the webhook purge and the final settings delete so a retry keeps the opt-in flag)
- Test: `tests/Unit/DataDeletionTest.php` (next to `test_uninstall_leaves_no_ticket_file_or_option`, `:493`)
- Docs: `data-dictionary.md` (list the user meta keys, "removed at uninstall"), `config-reference.md` (`swh_delete_on_uninstall`, `:96`), `contract-settings.md` (Tools), `docs/configuration.md` + `docs/installation.md` (mention the new scope; the Docs PR owns the wording of the label, coordinate), `docs/categories.md`

**Interfaces:**
- For each of `swh_personal_views`, `swh_hidden_global_views`, `swh_default_view` (use the `ViewsRepository::META_*` constants): `delete_metadata( 'user', 0, $key, '', true )`.
- If `! taxonomy_exists( 'helpdesk_category' )`, call `swh_register_ticket_taxonomy()`; then `wp_delete_term()` for every term id from `get_terms( array( 'taxonomy' => 'helpdesk_category', 'hide_empty' => false, 'fields' => 'ids' ) )`. A `WP_Error` or false is logged (ID only) and does not stop the uninstall. Factory reset keeps categories and user views (user data); say so in the docs.

- [ ] **Step 1: Failing tests:** `test_uninstall_removes_personal_view_user_meta_for_every_user`, `test_uninstall_removes_helpdesk_category_terms`, `test_uninstall_registers_the_taxonomy_when_it_is_not_registered`, `test_a_failed_term_delete_does_not_stop_the_uninstall`.
- [ ] **Step 2: Run** `--filter DataDeletionTest`; fail. **Step 3: Implement.** **Step 4: Run;** passes. No Playwright: uninstall cannot run in the e2e stack. **Step 5: Commit.**

### Task 6.12: Merging tickets keeps the HTML of replies and notes

**Files:**
- Modify: `includes/helpers.php:1029` (`swh_merge_tickets()`)
- Test: `tests/Unit/MergeTicketsTest.php`
- Docs: `contract-ticket-lifecycle.md` (merge paragraph `:82`: replies keep their stored HTML; pending replies are not moved), `coding-guide.md` (do not use `wp_update_comment()` for a one-field change on helpdesk comments)

**Interfaces:**
- Around the move loop add `wp_update_comment_data` at priority 10 (`$data, $comment, $commentarr`), returning `$data` with `comment_content` set to the stored `$comment['comment_content']`; remove it in a `finally`. Check the return of `wp_update_comment()`: on `false` or `WP_Error`, stop and return `false` before notes and before the source is closed. Fallback only if the filter proves fragile in the test: `$wpdb->update()` of `comment_post_ID` plus `clean_comment_cache()` and `wp_update_comment_count()` for both posts.

- [ ] **Step 1: Failing tests:** `test_merge_keeps_the_html_of_notes_and_replies_for_a_user_without_unfiltered_html` (register `wp_filter_kses` on `pre_comment_content`, merge, stored content equals the original), `test_the_content_filter_is_removed_after_the_merge`, `test_a_failed_comment_move_stops_the_merge_before_the_source_is_closed`.
- [ ] **Step 2: Run** `--filter MergeTicketsTest`; fail. **Step 3: Implement.** **Step 4: Run;** passes.
- [ ] **Step 5: Playwright** `test_43_ticket_merge`: as the technician user (no `unfiltered_html`) merge a ticket whose note contains `<h3>` and a `<table>`; the HTML survives in the target thread.
- [ ] **Step 6: Commit.**

### Task 6.13: A merged source link keeps the original file name

**Files:**
- Modify: `includes/class-ticket.php:120` (`swh_original_file_name`)
- Test: `tests/Unit/FileAccessTest.php` (fixture `merged_pair()` at `:405`)
- Docs: `contract-file-uploads.md` (names are found through the grant chain), `contract-ticket-lifecycle.md` (`:82`: the source's old link opens files with their original names)

**Interfaces:**
- Extract the current body into `swh_original_file_name_in( int $id, string $stored, bool $include_internal ): string`. When the lookup finds nothing and the ticket's `_swh_merged_files` list holds an entry with `name === $stored`, loop `swh_merge_chain( $ticket_id )` (at most 25) with the same helper. No grant, no chain lookup. Read only the grant list, not the full `swh_merged_grant_holds()` (access is decided earlier in `swh_serve_file()`). For a client the internal-note skip applies on the target too.

- [ ] **Step 1: Failing tests:** `test_a_merged_source_link_offers_the_original_name_from_the_target_ticket_map`, `test_a_merged_source_link_offers_the_original_name_of_a_moved_reply_file`, `test_a_merged_source_link_never_offers_the_label_of_an_internal_note_of_the_target`, `test_a_ticket_without_a_grant_does_not_search_the_chain`.
- [ ] **Step 2: Run** `--filter FileAccessTest`; fail. **Step 3: Implement.** **Step 4: Run;** passes.
- [ ] **Step 5: Playwright** `test_43_ticket_merge`: upload `Ünique report.txt` to the source, merge, request the source's old proxy link, assert `Content-Disposition` carries the original name.
- [ ] **Step 6: Commit.**

### Task 6.14: Greek labels ending in sigma match whatever the case or PHP version

**Files:**
- Modify: `includes/helpers.php:421` (`swh_normalize_label`), `assets/src/admin-inbox/components/MetaRow.jsx:27`, then `make js-build`
- Test: `tests/Unit/LabelNormalizeTest.php`, `tests/Unit/LabelRepairTest.php`
- Docs: `api-contract.md` (inbox key normalisation; keys for labels containing `ς` change to `σ`), `docs/rest-api.md` (status and priority tokens accepted), `CHANGELOG.md` note, `glossary.md` if "label key" is defined

**Interfaces:**
- After lower-casing: `str_replace( 'ς', 'σ', $lower )`. Do not use `MB_CASE_FOLD` (it maps `ß` to `ss` and would change existing keys). JS mirrors it with `.replace( /ς/g, 'σ' )` before the separator replace. The no-mbstring fallback is unchanged.

- [ ] **Step 1: Failing tests:** a data-provider row `'greek capitals ending in sigma' => array( 'ΚΛΕΙΣΤΟΣ', 'κλειστοσ' )`; `test_final_sigma_forms_normalise_alike` (`ΚΛΕΙΣΤΟΣ`, `κλειστος`, `κλειστοσ` all equal); `LabelRepairTest::test_a_stored_capital_greek_label_is_repaired_to_the_configured_lower_case_one`.
- [ ] **Step 2: Run** `--filter 'LabelNormalizeTest|LabelRepairTest'`; fail. **Step 3: Implement** PHP and JS. **Step 4: Run;** passes; `make js-build`.
- [ ] **Step 5: Playwright:** in `test_78_rest_replies`' neighbouring ticket PATCH section, PATCH a status given in the capital Greek form on a site with the lower-case label configured and assert 200 and the stored label. (No JS unit runner covers `MetaRow`; PHPUnit and this assertion are the cover.)
- [ ] **Step 6: Commit.**

### Task 6.15: Retention logs a failed trim once; the reply side and the cursor are tested

**Files:** Modify `includes/class-cron.php` (`swh_keep_only_failed_files()` ~:429 logs the failed trim; `swh_defer_retention_row()` ~:512 logs it again when `$trimmed` is false). Test: `tests/Unit/CronTest.php`.

- [ ] **Step 1: Failing tests** in `CronTest`:
  - `test_a_failed_trim_is_logged_once`: a ticket whose file list cannot be cut (the `update_post_meta` stub returns false) and whose file delete fails produces exactly one `could not be cut down` line in the captured `error_log` output (today there are two: the trim line and the defer line).
  - `test_a_reply_whose_file_cannot_be_deleted_is_parked_and_keeps_its_marker`: the comment-side path of `swh_process_retention_attachments()` parks the reply (`_swh_retention_retry_after` about a day ahead, through `update_comment_meta`) and logs the reply and ticket ids.
  - `test_the_orphan_cursor_keeps_ticket_and_reply_positions_apart`: `swh_clear_orphan_retention_markers()` with a stored cursor `array( 'post' => 40, 'comment' => 7 )` queries posts after 40 and comments after 7, and writes back each type's own last id.
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter CronTest`; the first test fails, and the other two pass or fail on what they find.
- [ ] **Step 3: Implement.** `swh_defer_retention_row()` stops logging the trim failure, because `swh_keep_only_failed_files()` already logged it; it still logs a failed retry-time write. Keep the `$trimmed` parameter (the marker rule depends on it).
- [ ] **Step 4: Verify** the filter passes and `make test-docker` passes. Docs: `contract-cron.md` (one log line per failed trim). Commit.

### PR gate

`make test-docker` and `make e2e-docker` pass (Sections 10, 23, 33, 43, 72, 78, 97, 98, 99 green). Add rows for Sections 97–99 to `testing-overview.md` and `testing-guide.md`; update `test-coverage-matrix.md`.

CHANGELOG `[Unreleased]` lines, verbatim:

```
### Added
- Portal v2 lists each reply's attachments, with their original file names.
- A closed ticket in the portal shows a "Reopen ticket" notice in place of the reply box.
- Site Health reports tickets whose attachment list was damaged.
- New filter `swh_file_search_dirs` adds folders to search for old ticket files.

### Fixed
- Replies longer than 64 KB (65,535 bytes) are refused with a clear message in the admin, the portal, the inbox drawer and REST; an over-long inbound email is saved shortened with a note.
- A closed ticket can be rated once; reopening it allows a new rating after the next close.
- Portal v2 close and reopen now run the anti-spam check and refuse a ticket that is already in the target state.
- Permanently deleting or emptying the trash of tickets now deletes their uploaded files.
- Files of old tickets are found again after the uploads folder was renamed or the site became multisite.
- Uninstall removes personal inbox views and ticket categories.
- Merging tickets keeps the HTML of replies and notes, and a merged ticket's old file link keeps the original file name.
- Greek labels ending in a capital sigma now match their lower-case form.
```

#### Resolved questions (controller)
- Task 6.3: "keep, shortened" confirmed by Sean (2026-12-19).
- Task 6.7: reopening clears `_ticket_csat` (the tests above), so a reopened ticket counts as unrated in the CSAT tile until it is closed and rated again. Say so in `contract-reporting.md` in this task. This supersedes ruling P3's "lock released, overwrite later" wording.

---

## PR 7 — Admin features

Branch: `fix/v4.2.3-admin-features` · Reviewer: Sonnet · Size: L

Lands after PR 4: the inbox badges in Task 7.1 sit on the dark rows from Task 4.4, so use tokens only. Paths under `simple-wp-helpdesk/` unless they start with `docs/`, `testing/` or `tests/`. New strings are translatable; regenerate the `.pot`.

**Covers**
- #596 new inbox shows no unread or SLA indicator (decision 3) → 7.1
- Legacy list unread and SLA indicators (decision 3) → 7.2
- #593/#596 revoked API keys pile up (decision 6) → 7.3
- #596 "Send Test Email" sends only New Ticket (decision 8) → 7.4
- #596 API reference loads from `cdn.redoc.ly` and Google Fonts (decision 4, ruling D2) → 7.5
- #593/#596 Routing "No rules configured" beside an unsaved rule → 7.6

### Task 7.1: Unread and SLA in the new inbox

**Files:** modify `src/Rest/InboxController.php` (`prepare_row()` :323-340), `assets/src/admin-inbox/components/TicketRow.jsx`, `assets/src/admin-inbox/store/inbox.js`, `assets/src/admin-inbox/style.scss`; test `tests/Unit/Rest/InboxControllerTest.php` (exists); rebuild `assets/dist/`.

**Interfaces:** row gains `unread: bool` (`'1' === swh_get_string_meta( $id, '_swh_unread' )`) and `sla: '' | 'warn' | 'breach'` (from `_ticket_sla_status`; any other value becomes `''`). Read-only: `_swh_unread` stays owned by `swh_insert_helpdesk_reply()` and the editor. The row renders an unread dot with visually hidden text "Unread" before the title, a bold title (`is-unread`), and a pill `swh-badge swh-badge-sla-warn|breach` with the text "SLA warning" or "SLA breach" (shape plus words, not colour alone). `store/inbox.js` clears `unread` on the cached row when `mark_read` succeeds, so the dot disappears without a refetch.

- [ ] PHPUnit in `InboxControllerTest`: `test_prepare_row_exposes_unread_and_sla` (`'1'` and `'breach'` give `true`, `'breach'`; missing meta gives `false`, `''`; `'bogus'` gives `''`) and `test_prepare_row_adds_no_extra_queries` (meta read from the primed cache). Run `vendor/bin/phpunit --filter InboxController`: FAILS, implement, passes.
- [ ] Playwright `test_96_inbox_indicators`: create a ticket, set `_swh_unread=1` and `_ticket_sla_status=breach` via `wpcli`; the row shows text "SLA breach" and the unread dot; open the drawer: the dot is gone from the row; set `warn`: "SLA warning". Contrast (>= 4.5:1 text, >= 3:1 dot) of the pill and row text in light, classic-dark and violet-dark using the Task 4.1 helper. Also extend `test_65`.
- [ ] `make js-build`. Docs: `contract-ticket-lifecycle.md` (the unread row), `data-dictionary.md` ("read by the inbox row"), `api-contract.md` (`swh-admin/v1` inbox row fields), `component-inventory.md`, `accessibility.md`, `docs/usage.md`, `visual-regression-suite.md` (`admin/inbox-unread-sla`). Commit.

### Task 7.2: Unread and SLA in the legacy list

**Files:** modify `admin/class-ticket-list.php` (`swh_ticket_column_content()` `ticket_status` case :140), `assets/swh-admin.css` (:48-55; add the missing `.swh-sla-warn` and `.swh-sla-breach` row styles), `assets/swh-rtl.css`; tests `tests/Unit/TicketListColumnsTest.php`.

**Interfaces:** in the status cell, add `<span class="swh-badge swh-badge-sla-warn|breach">` with "SLA warning" or "SLA breach" when the SLA meta is set, and `<span class="swh-unread-dot"></span><span class="screen-reader-text">Unread</span>` before the title when `_swh_unread` is `'1'`. Rows `swh-sla-warn` and `swh-sla-breach` get a token left border. Output is escaped.

- [ ] PHPUnit: `testStatusCellShowsSlaBadgeAndUnreadMarker` (breach, warn, none, unread) and `testStatusCellEscapesOutput`. Run: FAILS, implement, passes.
- [ ] Extend `test_50_unread_badge`, `test_51_unread_row_highlight`, `test_44_sla_breach_detection`: legacy list (`?legacy=1`) shows the badge text and the "Unread" text; contrast >= 4.5:1 in light and classic-dark.
- [ ] Docs: `accessibility.md`, `component-inventory.md`, `visual-regression-suite.md` (legacy capture). Commit.

### Task 7.3: Delete revoked API keys

**Files:** modify `src/Rest/ApiKeys.php` (new `delete()` beside `revoke()` :179), `src/Admin/ApiKeysAjax.php` (`boot()` :66, new `handle_delete()`), `admin/class-settings.php` (`swh_render_api_key_row()` :1648-1715, delete modal beside the revoke modal :1604-1626, localised strings :1754), `assets/swh-api-keys.js`; tests `tests/Unit/Rest/ApiKeysTest.php`, `tests/Unit/Admin/ApiKeysAjaxTest.php`; `testing/scripts/rest_helpers.py:171`.

**Interfaces:** `ApiKeys::delete( string $id ): bool` returns false when the id is unknown or the entry's `revoked_at` is empty (active keys refused), else removes the entry via `persist()`. `ApiKeysAjax::handle_delete(): void` on `wp_ajax_swh_api_key_delete`: same `assert_request()` (nonce `swh_api_keys`, `manage_options`) and `ID_PATTERN`; failure code `swh_apikey_delete_failed`, HTTP 400, message "Only revoked keys can be deleted."; success `{ deleted: true }`. Revoked rows get `<button class="button button-link-delete swh-api-key-delete-btn" data-swh-apikey-id data-swh-apikey-label aria-label="Delete revoked key %s">Delete</button>`. Modal copy: heading "Delete key permanently?", body "This removes the record. It cannot be undone.", buttons "Delete" and "Cancel". When the table empties, JS re-inserts the "No API keys yet" row (mirror `class-settings.php:1527-1537`); focus returns like `closeRevokeModal` (`swh-api-keys.js:403-410`). The read-modify-write is unlocked, as for revoke: say so in the docs, do not widen it.

- [ ] PHPUnit `ApiKeysTest`: `testDeleteRemovesRevokedKey`, `testDeleteRefusesActiveKey`, `testDeleteUnknownIdReturnsFalse`. `ApiKeysAjaxTest`: `test_delete_rejects_missing_nonce`, `test_delete_rejects_user_without_manage_options`, `test_delete_validates_id_format`, `test_delete_refuses_active_key_with_400`, `test_delete_happy_path_returns_deleted_true`. Run `vendor/bin/phpunit --filter 'ApiKeys'`: FAILS, implement, passes.
- [ ] Check what `ApiAccessLog` does with a deleted key's id (log rows keep the id and label, no lookup that errors) and add `testAccessLogSurvivesDeletedKey` if it looks the key up.
- [ ] Extend `test_75_integrations_tab`: generate, revoke, the Delete button appears only on the revoked row; confirm in the modal; the row is gone and the empty row returns; a direct AJAX delete of an active key returns 400. Update `revoke_all_test_keys` to delete test keys after revoking.
- [ ] Docs: `contract-settings.md`, `api-contract.md` (AJAX actions), `security-model.md` (nonce and capability), `data-dictionary.md` (api_keys: revoke then delete), `docs/api-keys.md`, `visual-regression-suite.md` (table with a revoked row). Commit.

### Task 7.4: Send Test Email template picker

**Files:** modify `includes/helpers.php` (registry beside the defaults, :59-116), `admin/class-settings.php` (:922-924 UI, handler `swh_ajax_send_test_email()` :1367-1405, localised object :77-96), `assets/swh-admin.js:331-364`; test `tests/Unit/Admin/TestEmailTemplatesTest.php`.

**Interfaces:** `swh_get_email_template_registry(): array<string,array{label:string,subject:string,body:string}>`, slug => option-key pair, for the 16 templates `user_new, user_reply, user_status, user_reply_status, user_resolved, user_reopen, user_autoclose, user_closed, user_lookup, user_merged, admin_new, admin_reply, admin_reopen, admin_closed, admin_sla_breach, assigned` (`swh_em_<slug>_sub` / `_body`). `swh_get_email_test_data( string $slug ): array<string,string>` returns the existing sample data plus `ticket_links` (two sample URLs on separate lines), `sla_count` `2`, `sla_list` (two sample lines), `target_ticket_id` `TKT-0002`, `target_ticket_url`. The handler reads `$_POST['template']`, `sanitize_key()`, whitelists against the registry (unknown: `wp_send_json_error`, 400), keeps the nonce and `manage_options`, and sends only to the current user's address through `swh_send_email()` (invariant #2). UI: `<label for="swh-test-email-template">Template</label>` and `<select id="swh-test-email-template">` defaulting to `admin_new`, help text "Sends a sample of the selected email to your account email address. Save your changes first: the sample uses the saved text." JS appends `template`.

- [ ] PHPUnit: `testRegistryCoversEveryDefaultTemplate` (every `swh_em_*_sub` in `swh_get_defaults()` is in the registry), `testHandlerRejectsUnknownTemplate`, `testHandlerSendsSelectedTemplate` (asserts the option keys passed to `swh_send_email`), `testSampleDataFillsEveryPlaceholder` (render each default body with its sample data: no `{...}` left). Run `vendor/bin/phpunit --filter TestEmailTemplates`: FAILS, implement, passes.
- [ ] Extend `test_52_email_test_button`: select `user_lookup`, click, success message; select an option and assert the request carries `template`.
- [ ] Docs: `contract-email-templates.md` (registry, test send), `contract-settings.md`, `api-contract.md` (AJAX `template` param), `docs/email-setup.md`, `docs/configuration.md`, `visual-regression-suite.md` (capture each email through the picker), `testing/extended/email_delivery_check.py` note. Commit.

### Task 7.5: Redoc without third-party requests

**Files:** modify `assets/vendor/redoc/redoc.standalone.js` and its copy `docs/assets/redoc.standalone.js`, `src/Admin/ApiReferencePage.php` (Redoc `theme` option in the inline `Redoc.init`), `docs/internal/dependencies.md:36`; tests `tests/Unit/Admin/ApiReferencePageTest.php`.

**Interfaces:** ruling D2: Redoc is already vendored, so add no npm package. Replace the one hard-coded `https://cdn.redoc.ly/redoc/logo-mini.svg` with an inline `data:image/svg+xml,` URI of an empty SVG in both copies (keeps the text credit "API docs by Redocly"); set `theme.typography.fontFamily` and `headings.fontFamily` to `-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif` and `code.fontFamily` to `ui-monospace, SFMono-Regular, Menlo, monospace` so no web font is requested.

- [ ] First, capture: add `page.on("request")` to `test_82_rest_openapi` while loading `tools_page_swh-api-reference`, record every host, assert each equals the site host. Run: FAILS on `cdn.redoc.ly` (note any `fonts.googleapis.com` or `fonts.gstatic.com`).
- [ ] PHPUnit `testVendoredRedocBundleHasNoThirdPartyUrls` (bundle contains none of `cdn.redoc.ly`, `fonts.googleapis.com`, `fonts.gstatic.com`; both copies identical) and `testSha256MatchesDependenciesDoc` (hash parsed from `dependencies.md`). Run: FAILS.
- [ ] Patch both bundles with a scripted exact-string replacement that fails if the string is missing; record the new SHA256 and the patch in `dependencies.md`. Run `vendor/bin/phpunit --filter ApiReferencePage` and `test_82`: pass.
- [ ] STOP condition: if the capture still shows a third-party request after the logo fix, do not add the npm Redoc dependency; stop and report which request and what issues it.
- [ ] Docs: `dependencies.md` (new hash, patch, "No CDN"), `security-model.md` ("no third-party runtime fetches"), `js-architecture.md` (vendored libs sit outside the entrypoint budget), `docs/api-reference.md` if it mentions fonts or a CDN. Commit.

### Task 7.6: Routing empty state

**Files:** modify `admin/class-settings.php` (:728-742 markup, :795-860 inline script).

**Interfaces:** always render `<tr id="swh-rules-empty"` with `hidden` when rules exist. `#swh-add-rule` click hides it before appending the new `tr.swh-rule-item`; the remove handler shows it again when no `tr.swh-rule-item` remains. The `tr` itself has no `display` rule (check `swh-admin.css`).

- [ ] Extend `test_45_assignment_rules`: with no rules, click `#swh-add-rule`: `#swh-rules-empty` is not visible and one `tr.swh-rule-item` exists; click Remove: it is visible again; with a saved rule, it is hidden on load. Run: FAILS, implement, passes.
- [ ] Docs: `contract-settings.md` only if it names the empty state; `visual-regression-suite.md` (Routing, empty and with a new row). Commit.

**Extended and visual rows.** `extended-test-plan.md`: inbox indicators, key delete, template picker (all 16 slugs), API reference network capture. `visual-regression-suite.md` rows named per task.

**PR gate:** `make test-docker` + `make e2e-docker` pass (sections 45, 50, 51, 44, 52, 65, 75, 82 extended; 96 new). CHANGELOG [Unreleased], verbatim:
- `Added: The inbox and the legacy ticket list show unread and SLA warning or breach indicators. Revoked API keys can be deleted. "Send Test Email" has a template picker for all 16 emails.`
- `Fixed: The API reference page makes no third-party requests. Routing no longer shows "No rules configured" beside a newly added rule.`

### Resolved questions (controller)
- Unread dot: section 96 measures it against light and dark rows; below 3:1 on either, add one dark-variant token in the dark scope (allowed by the spec: a new colour only where contrast needs it) and record it in `component-inventory.md`.
- Task 7.5: if the capture still finds a third-party request after the logo fix, the implementer stops and reports; the controller asks the maintainer before adding any dependency.

---

## PR 8 — Ticket versions (#630)

Branch: `fix/v4.2.3-ticket-versions` · Reviewer: Opus · Size: L

**Covers**
| Source line | Task |
|---|---|
| #630 Claim-before-write window (invariant #18), decision 13 | 8.5, 8.6, 8.7, 8.8 |
| #630 An unversioned writer racing a claimed writer skips its own bump | 8.3 |
| #630 Corrupt `_swh_version` ('0' / non-numeric) can never be claimed | 8.2 |
| #630 Concurrent first-seeding of a pre-4.0 ticket lets both claims win once | 8.4 |
| #630 "Bulk": a database error reading the version answers 409 on the read-only paths (empty patch, mark-read). These are the V1 empty patch and the drawer no-change patch; bulk always claims | 8.2 |
| #630 Bulk `server_error` falls back to the generic "not changed" message | 8.9 |
| #630 `release()` tested only on the V1 PATCH: one test per call site | 8.7 |
| #630 Validator parity: category, requester_email, assignee > 0 | 8.10 |
| #630 `ensure_row()` costs one `SELECT COUNT` per claim and bump | 8.2 |
| #630 Move `TicketVersionTest`'s direct SQL fixtures into a harness helper | 8.1 |

Order: 8.1 → 8.2 → 8.3 → 8.4 → 8.5 → 8.6 → 8.7 → 8.8; 8.9 and 8.10 are independent. Depends on PR 2 (`DbTestCase`, CI DB matrix).

**Interfaces — Consumes (from PR 2, `SWH\Tests\Integration\Support\DbTestCase`; tests in PR 8 and PR 9 extend it):**
- `run_pair( callable $a, callable $b, int $iterations, ?callable $reset = null ): list<array{0:mixed,1:mixed}>` — two child processes, each with its own connection and `$wpdb`, released together by a barrier; `$reset` runs alone before each iteration; callables are static `Class::method` strings with JSON args; a child's uncaught `\Throwable` comes back as `array( 'error' => class, 'message' => …, 'db_errno' => int )`.
- `connection( string $name ): \mysqli` — an extra raw connection (autocommit on).
- `interleave( string $sql_regex, callable $other ): void` — runs `$other` on the second connection once, just before the next matching `$wpdb` query; the test fails if it never fires.
- `second_wpdb(): \wpdb` / `on_second_connection( callable $fn ): mixed` — run plugin code as "process B" in-process.
- `use_myisam( string ...$tables ): void` — restored to InnoDB in `tear_down()`.
- `server_info(): array{vendor:'mysql'|'mariadb', version:string}`; `skip_unless_innodb( string $table ): void`; `track_post( int $id ): int`.

### Task 8.1: `TicketVersionFixtures` test helper

**Files:** Create `tests/Support/TicketVersionFixtures.php` (trait). Modify `tests/Unit/Concurrency/TicketVersionTest.php`, plus any `pdo->exec` that touches `_swh_version` in `tests/Unit/Rest/BulkControllerStateTest.php` and `tests/Unit/Rest/V1/TicketsControllerTest.php`. Docs: `docs/internal/testing-guide.md` (list it next to `SqliteWpdb`).

**Interfaces — Produces:** `boot_version_db(): void` (`SqliteWpdb` + `OptionStore`, sets `$this->db`), `delete_version_row( int $id = 42 ): void`, `set_version_raw( int $id, string $value ): void`, `add_version_row( int $id, string $value ): int` (returns `meta_id`), `version_rows( int $id ): list<string>` (by `meta_id`), `stored_version( int $id ): ?string`.

- [ ] Replace every `$this->db->pdo->exec(` in `TicketVersionTest` and the private `stored()` with the helpers; the class stops using `WebhookQueueHarness`.
- [ ] `vendor/bin/phpunit --filter TicketVersionTest`: same test count as before, all pass. Commit.

### Task 8.2: One row read per claim; corrupt versions repaired; read paths answer 500 on a database error

**Files:** Modify `src/Concurrency/TicketVersion.php`, `src/Rest/V1/TicketsController.php` (empty-patch `check()`), `src/Rest/TicketController.php` (no-change `check()`). Test: `tests/Unit/Concurrency/TicketVersionTest.php`, `TicketsControllerTest.php`, `DrawerPatchVersionTest.php`. Docs: `design-document.md` #18, `data-dictionary.md` (`_swh_version`), `api-contract.md` (§ ticket version: "a database error there is `500`, never `409`"), `performance-baseline.md` if it lists query counts.

**Interfaces — Produces:**
- private `locate( int $id ): array{id:int, value:string, more:bool}|null` — `SELECT meta_id, meta_value FROM {postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 2` (`get_results`); `more` = a second row exists. Throws `\RuntimeException` on `last_error`. Replaces `canonical_row_id()` and the `add_post_meta()` COUNT on the hot path; the seed insert runs only when it returns null.
- Repair: a value not matching `/\A[1-9][0-9]*\z/` → `UPDATE … SET meta_value = '1' WHERE meta_id = %d AND meta_value = %s` (the raw value read), then re-locate; logged as operation `repair`, ID only. 0 rows changed = another process wrote first; use what it wrote.
- `TicketVersion::read( int $id ): int` — fresh, uncached, seeds a missing row, **throws** on a database error. `check()` uses it and throws. `current()` stays non-throwing (display, 409 bodies).

- [ ] Failing tests: `test_a_claim_on_an_existing_row_runs_one_select_and_one_update` (`queries_like('SELECT')` on postmeta = 1, `UPDATE` = 1); `test_a_missing_row_is_seeded_once_then_claimed`; `test_a_zero_version_is_repaired_and_can_be_claimed_with_1`; `test_a_non_numeric_version_is_repaired_and_can_be_claimed_with_1` (`'abc'`); `test_a_repair_that_fails_is_a_database_error_not_a_conflict`; `test_a_concurrent_repair_by_another_process_is_not_overwritten` (`before_query` sets `'5'`; `'5'` survives and `claim(42, 5)` wins); `test_check_throws_on_a_database_error_and_never_reports_a_mismatch`; `test_check_ignores_a_cached_empty_meta_array`; `TicketsControllerTest::test_an_empty_patch_with_a_database_error_reading_the_version_is_a_500_not_a_409` (`server_error`); `DrawerPatchVersionTest::test_a_mark_read_only_patch_with_a_database_error_reading_the_version_is_a_500` (`version_unavailable`).
- [ ] Run, fail. Implement. `test_the_update_goes_by_primary_key_with_no_subquery` stays green (no read of postmeta inside the UPDATE: `lessons-learned.md` 4.2.2 deadlock).
- [ ] `vendor/bin/phpunit --filter 'TicketVersionTest|TicketsControllerTest|DrawerPatchVersionTest'` passes. Docs. Commit.

### Task 8.3: An unversioned writer counts its own bumps

**Files:** Modify `src/Concurrency/TicketVersion.php`, `includes/ticket-update-fields.php` (`swh_bump_version_if_fields_changed`), callers `TicketsController::patch_ticket`, `TicketController::write_patch`, `admin/class-ticket-editor.php:511,538`. Test: `UpdateTicketFieldsTest.php`, `TicketEditorVersionTest.php`. Docs: `design-document.md` #18 (one clause), `contract-ticket-lifecycle.md`.

**Interfaces — Produces:** `TicketVersion::bumps_so_far( int $id ): int` (a per-request counter raised by a `bump()` whose UPDATE changed a row; `forget_claims()` clears it). `swh_bump_version_if_fields_changed( int $ticket_id, array $before, int $bumps_before ): bool` skips when `claimed()` or `bumps_so_far() > $bumps_before`, never on "the version moved". The editor state key `'version'` becomes `'bumps'`.

- [ ] Failing tests: `test_an_unversioned_save_still_bumps_when_another_process_raised_the_version_meanwhile` (`before_query` on the snapshot read bumps from "another process"; 2 increments in total); `test_a_status_change_bumps_once_not_twice_for_an_unversioned_save`. Update the existing callers' tests for the new third argument.
- [ ] Run, fail; implement; `vendor/bin/phpunit --filter 'UpdateTicketFieldsTest|TicketEditorVersionTest'` passes. Commit.

### Task 8.4: Convergent first seeding (V4)

**Files:** Modify `src/Concurrency/TicketVersion.php`, `includes/class-installer.php` (`swh_run_upgrade_routine`), `simple-wp-helpdesk.php` or the bootstrap that registers hooks. Test: `TicketVersionTest.php`, `tests/Unit/UpgradeRoutineTest.php` (or the existing installer test). Docs: `design-document.md` #18 (replace "accepted" with the three rules below), `data-dictionary.md` (`_swh_version`; new option `swh_version_seeded_v1`).
- Also: `swh_delete_all_settings()` and `swh_uninstall()` delete `swh_version_seeded_v1` and `wp_clear_scheduled_hook( 'swh_seed_missing_versions' )`; add both to the uninstall invariant test (`UninstallTest`) and `data-dictionary.md`.

**Interfaces — Produces:**
- `TicketVersion::seed_new_ticket( int $post_id, \WP_Post $post, bool $update ): void` on `wp_insert_post` (priority 10): seeds `1` for a new `helpdesk_ticket` whatever created it (`meta_input` rows already exist then, and are kept).
- `swh_seed_missing_versions( int $batch = 1000 ): int|false` — one `INSERT INTO {postmeta} (post_id, meta_key, meta_value) SELECT p.ID, '_swh_version', '1' FROM {posts} p WHERE p.post_type = 'helpdesk_ticket' AND NOT EXISTS ( … ) ORDER BY p.ID LIMIT %d`; a WP-Cron event `swh_seed_missing_versions` (scheduled by the upgrade routine when the flag is unset, single event re-scheduled 60 s later while a batch returned a full 1000) calls it one batch per run, and sets `swh_version_seeded_v1` = `'1'` when a batch returns fewer than 1000; `false` leaves the flag unset and re-schedules. No admin request runs the backfill. Until the flag is set, `prepare_row()` still seeds on demand. Document the event in `contract-cron.md`.
- `TicketVersion::prepare_row( int $id ): int` — locate, seed if missing, and when `more` is true delete the others (`DELETE … WHERE post_id = %d AND meta_key = %s AND meta_id > %d`, autocommit, outside any transaction); returns the canonical `meta_id`. `claim( int $id, int $expected, ?int $meta_id = null )` uses a given id instead of locating.
- After a won claim, the claimant re-locates: a canonical id different from the claimed one means its claim landed on a duplicate → its row is deleted and the claim returns false (409). (In Task 8.5 this is the verify read.)

- [ ] Failing tests: `test_a_new_ticket_gets_version_1_from_any_creator`; `test_the_backfill_seeds_only_tickets_without_a_row_in_batches` (2 501 tickets → 3 cron runs, then flag set; the event is unscheduled afterwards); `test_no_admin_request_runs_the_backfill` (Review focus 5: `admin_init` with the flag unset only schedules the event, never calls `swh_seed_missing_versions()`); `test_a_failed_backfill_leaves_the_flag_unset`; `test_duplicate_rows_are_reduced_to_the_lowest_before_a_claim`; `test_a_claim_on_a_row_that_is_no_longer_canonical_loses_and_removes_it` (`before_query` on the claim UPDATE adds a lower row via `add_version_row`: claim returns false, one row left). Docblock: SQLite cannot show autoinc commit order; the real race is Task 8.8 test 9.
- [ ] Run, fail; implement; filtered run passes. Commit.

### Task 8.5: `TicketTransaction` — the claim and the field write commit together (decision 13, V1, V2)
Cleanup: `swh_delete_all_settings()` and `swh_uninstall()` delete the `swh_tx_innodb` transient; assert it in `UninstallTest`; list it in `data-dictionary.md` (transients).


**Files:** Create `src/Concurrency/TicketTransaction.php`. Modify `tests/Support/SqliteWpdb.php` (accept `SET autocommit = 0` → `BEGIN`, `COMMIT`, `ROLLBACK`, `SET autocommit = 1` → no-op; record all in `$queries`). Test: `tests/Unit/Concurrency/TicketTransactionTest.php`. Docs: `design-document.md` #18 (replace "Known limitation"), `data-dictionary.md` (transient), `api-contract.md` + `docs/hooks.md` (filter), `config-reference.md` (filter under host tuning), `security-model.md` (no change in trust; note only).

**Interfaces — Produces:**
- `TicketTransaction::run( int $ticket_id, int $expected, callable $write ): array{won: bool, result: mixed}` — `@throws \RuntimeException` on any database failure or a failed verify.
- `TicketTransaction::deferring( int $ticket_id ): bool`; `TicketTransaction::defer( string $tag, array $args ): void` (Task 8.6 uses them).
- Filter `swh_ticket_write_transactions` ( bool `$use` = true, int `$ticket_id` ). False = the 4.2.2 path exactly (claim, then autocommitted writes).
- Test seam `TicketTransaction::use_probe( ?\Closure $probe )` (like `Dispatcher::use_clock`).

**Sequence (pin every step; the body follows from it):**
1. `TicketVersion::prepare_row( $id )` — autocommit, **before** the transaction, so a new seed row is committed and visible to other claimers at once.
2. Decide `$tx`: filter true **and** engines InnoDB **and** session free. Engines: one query `SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ( postmeta, posts, term_relationships, term_taxonomy )`, true only when 4 rows and all `InnoDB` (case-insensitive). Also `SELECT VERSION()` → MariaDB when it contains `MariaDB`. Cached in a static for the request and in transient `swh_tx_innodb` (per site, `array( 'innodb' => bool, 'mariadb' => bool )`, `DAY_IN_SECONDS`). A query error, fewer rows or a NULL engine → no transaction for this request and **nothing cached**. Session check, every run, never cached: MySQL `SELECT @@autocommit`; MariaDB `SELECT @@autocommit, @@in_transaction`. Skip when autocommit is 0, `@@in_transaction` is 1, `wp_installing()`, or `WP_IMPORTING` is defined.
3. `$tx`: `SET autocommit = 0` (not `START TRANSACTION`: after a server-side rollback such as deadlock 1213, later statements stay in a new uncommitted transaction that step 6 discards, instead of autocommitting). A private depth counter: a nested `run()` for a ticket inside an open one runs `$write` directly.
4. `TicketVersion::claim( $id, $expected, $meta_id )`. Lost → `ROLLBACK`, return `won=false`, `$write` never runs.
5. `$result = $write()`; then the verify read (one `SELECT meta_id, meta_value … ORDER BY meta_id LIMIT 1`): id ≠ claimed → lost (Task 8.4); value ≠ `$expected + 1` → failure. Then one `last_error` check.
6. Success: `COMMIT`, `SET autocommit = 1`, replay deferred hooks (Task 8.6), return. Any `\Throwable` or failed verify: `ROLLBACK`, `SET autocommit = 1`, discard deferred hooks, `wp_cache_delete( $id, 'post_meta' )`, `clean_post_cache( $id )`, `clean_object_term_cache( $id, 'helpdesk_ticket' )`, log `transaction` with the ID only, rethrow as `\RuntimeException`.
7. `finally`: `TicketVersion::release( $id )` after the replay (listeners still see `claimed()`, as today), depth decrement.
8. No `$tx` (MyISAM, filter off, foreign transaction): steps 4–7 without SQL transaction statements and without the verify; hooks still deferred and replayed after `$write` returns **or throws** (writes that happened cannot be undone, so their hooks run), then the exception propagates.

Lock note for the reviewer: the claim UPDATE is by primary key; a loser blocks on that one row and holds nothing, so two claimers cannot form a cycle. The winner holds the row until COMMIT; with hooks deferred, that is the time of the field writes only. Core's `updated_post_meta`, `save_post`, `set_object_terms` still run inside the transaction (documented). `create_reply()` stays outside (V1; its window stays documented in #18).

- [ ] Failing unit tests: `test_a_won_claim_runs_the_write_inside_one_transaction_and_commits` (`$queries` order: `SET autocommit = 0`, `UPDATE` claim, writes, verify `SELECT`, `COMMIT`, `SET autocommit = 1`); `test_a_lost_claim_rolls_back_and_runs_no_write`; `test_an_exception_in_the_write_rolls_back_and_releases_the_claim`; `test_the_seed_runs_before_the_transaction_starts`; `test_no_transaction_when_a_table_is_not_innodb`; `test_no_transaction_when_the_probe_fails_and_the_failure_is_not_cached`; `test_the_engine_probe_is_cached_in_the_transient`; `test_no_transaction_when_autocommit_is_off`; `test_no_transaction_inside_a_mariadb_transaction` (probe `in_transaction = 1`); `test_the_filter_false_restores_the_4_2_2_path` (no transaction statements, claim still first); `test_a_nested_run_opens_no_second_transaction`; `test_a_verify_mismatch_rolls_back_and_throws`; `test_a_verify_on_another_row_is_a_lost_claim`.
- [ ] Run, fail; implement; `vendor/bin/phpunit --filter TicketTransactionTest` passes. Semgrep clean. Commit.

### Task 8.6: Lifecycle hooks fire after COMMIT (V3)
Keep Task 6.7's `delete_post_meta( $id, '_ticket_csat' )` in `swh_set_ticket_status()` where it is: before the deferred `swh_do_ticket_action( 'swh_ticket_reopened', … )`, so it is part of the transaction.


**Files:** Modify `includes/helpers.php` (`swh_set_ticket_status` :307, :325, :334), `includes/ticket-update-fields.php` (:156). Test: `TicketTransactionTest.php`, `UpdateTicketFieldsTest.php`, `EventsTest.php`. Docs: `api-contract.md` + `docs/hooks.md` (for `swh_ticket_status_changed`, `swh_ticket_closed`, `swh_ticket_reopened`, `swh_ticket_assigned`: "In a versioned write these fire after the whole change is stored, and see every field of it"), `contract-ticket-lifecycle.md` (hook timing).

**Interfaces — Produces:** `swh_do_ticket_action( string $tag, int $ticket_id, mixed ...$args ): void` — `do_action( $tag, $ticket_id, ...$args )` at once unless `TicketTransaction::deferring( $ticket_id )`, then queued. Replay is in order; a listener that throws stops the replay and the exception propagates (the data is committed). Unversioned writes are unchanged.

- [ ] Failing tests: `test_deferred_hooks_run_after_commit_in_order` (`HookBus` records each call's index in `$queries`; all after `COMMIT`); `test_status_hooks_see_the_priority_written_later_in_the_same_patch`; `test_a_rolled_back_write_fires_no_hook`; `test_hooks_are_not_deferred_without_a_claim`; `test_a_myisam_write_that_throws_still_fires_the_hooks_of_what_it_stored`.
- [ ] Run, fail; replace the four `do_action` calls; filtered run passes. Commit.

### Task 8.7: The three versioned writers use `run()`; `release()` per call site
Pinned: each caller takes `$bumps_before = TicketVersion::bumps_so_far( $id )` inside the `run()` callback, immediately before its field write (after the claim), and passes it to `swh_bump_version_if_fields_changed()` (Task 8.3). `swh_merge_tickets()` is not a versioned writer (it takes no expected version); check that it is still true before relying on it, and if it is not, add it here.


**Files:** Modify `src/Rest/V1/TicketsController.php` (`update_item`/`patch_ticket`), `src/Rest/TicketController.php` (`update_item`/`write_patch`: `get_item()` moves after `run()` returns), `src/Rest/BulkController.php` (`bulk_action` per ticket, `apply`). Test: `TicketsControllerTest.php`, `DrawerPatchVersionTest.php`, `BulkControllerStateTest.php`. Docs: `api-contract.md` (drop the "known limitation" sentence), `docs/rest-api.md` (409/500 unchanged; a loser may wait for the winner's write).

- [ ] Failing tests: `DrawerPatchVersionTest::test_the_claim_is_released_after_a_drawer_patch_even_when_the_write_throws`; `DrawerPatchVersionTest::test_the_claim_is_released_after_a_drawer_reply`; `BulkControllerStateTest::test_the_claim_is_released_after_each_ticket_even_when_the_write_throws` (first ticket's `wp_set_post_terms` throws: the exception propagates, `claimed()` false for both); each also asserts a later `swh_set_ticket_status()` raises the version again. `TicketsControllerTest::test_a_patch_write_runs_inside_the_transaction` (`$queries` order).
- [ ] Run, fail; implement (the callers' own `finally { release() }` go, `run()` owns it; reply path keeps its own); `make test-docker` passes. Commit.

### Task 8.8: Real-database race proof (V5) and section 77

**Files:** Create `tests/Integration/Concurrency/TicketTransactionRaceTest.php`. Modify `testing/scripts/test_helpdesk_pw.py` (`test_77_rest_tickets_crud`, race block ~5740–5790). Docs: `testing-guide.md` (race recipe: pairs loop, reader, DB matrix), `extended-test-plan.md` (row: "ticket version race on MySQL 8.0 / MariaDB 10.6 / 11.4 — integration CI job"), `lessons-learned.md` (entry at release).

All tests run on the three CI databases; 6 also runs with `use_myisam( 'wp_postmeta' )`. Each uses a ticket with priority `low`, version 1.
1. `test_two_patches_with_one_expected_version_give_exactly_one_winner` — `run_pair`, **50 iterations** (4.2.2's deadlock showed in ~29 % of pairs; a 50-pair run misses it with p ≈ 4·10⁻⁸): each iteration exactly one `won=true` and one `won=false`, no error entries (no 1213/1205), version = 51 at the end, priority = the winner's value every time.
2. `test_a_reader_never_sees_the_new_version_with_old_fields` — `interleave( '/^UPDATE \S*postmeta SET meta_value = .high./', $read )`, where `$read` reads version and priority together in one statement on `connection('reader')`; expect `(1, 'low')` (the reader never sees the claimed version before COMMIT); after `run()` `(2, 'high')`.
3. `test_a_failing_write_rolls_back_the_claim_and_every_field` — write sets priority then throws: reader sees `(1, 'low')`; `did_action( 'swh_ticket_status_changed' )` unchanged.
4. `test_deferred_hooks_see_committed_state_from_another_session` — a `swh_ticket_status_changed` listener reads priority via `connection('reader')`: `'high'`.
5. `test_a_loser_waits_for_the_winner_and_gets_a_conflict` — winner sleeps 1 s inside `$write`; loser's `run()` returns `won=false` after ≥ 0.9 s and < 10 s, no error.
6. `test_myisam_postmeta_uses_no_transaction_and_still_has_one_winner` — query log has no `autocommit`; 20 pairs, exactly one winner each.
7. `test_mariadb_skips_the_transaction_inside_a_foreign_transaction` (skipped on MySQL) — `START TRANSACTION` first; `run()` issues no `SET autocommit`; `@@in_transaction` still 1 after; test rolls back.
8. `test_a_server_side_rollback_mid_write_is_detected_and_later_writes_are_discarded` — `$write` runs `ROLLBACK`, then sets priority: `RuntimeException`; reader sees `'low'`.
9. `test_two_first_seeds_converge_on_one_row_and_one_winner` — `$reset` deletes the version row; 30 iterations, both claim `expected 1`: one winner, one row left.

- [ ] Write the tests. Prove they test something: run 2, 3, 4 and 8 once with `swh_ticket_write_transactions` set to false (the 4.2.2 path). They must fail. Then run with the default: everything passes under `make test-integration-docker`, and in CI on all three DBs.
- [ ] Section 77: replace the single race with **20 pairs** on one ticket behind `Barrier(2)`; each pair's statuses sorted = `[200, 409]`, never 500; a reader thread polls `GET /tickets/{id}` during each pair and fails if a body shows version `v+1` with the old priority; after a PATCH to `Closed`, exactly one `ticket.closed` delivery row exists for the test webhook. Sections 67 and 69 unchanged and green.
- [ ] `make e2e-docker` passes. Commit.

### Task 8.9: Bulk `server_error` carries a message

**Files:** Modify `src/Rest/BulkController.php` (server_error entry), `assets/src/admin-inbox/util/bulk-action.js` (`describeRefused`); `make js-build`. Test: `BulkControllerStateTest.php`, `Contracts/BulkControllerContractTest.php`; Playwright `test_69_bulk_bar_closes_selected_tickets`. Docs: `api-contract.md` (bulk conflict shapes: `server_error` has `message`), `i18n.md` checklist, `.pot`.

Copy (exact): `__( 'The ticket could not be updated because of a database error. Try again.', 'simple-wp-helpdesk' )` — server entry and the JS `conflict.error === 'server_error'` branch (fallback for older responses).

- [ ] Failing: `test_a_database_error_while_claiming_is_reported_per_ticket_and_writes_nothing` also asserts `message` is that string; contract test locks `server_error` with `message`. Section 69: `page.route` the bulk response with one `server_error` entry; the notice contains "database error".
- [ ] Run, fail; implement; `make js-build`; `make test-docker`. Commit.

### Task 8.10: Validator parity covers category, requester email, positive assignee

**Files:** Test only: `tests/Unit/UpdateTicketFieldsTest.php` (`test_validator_and_helper_reject_the_same_fields` gains a data provider).

- [ ] Cases: `category` −1, 99 (`get_term` → `false`), 99 (`WP_Error`), 5 (valid); `requester_email` `''`, `'not-an-email'`, `'ok@example.com'`; `assignee` 7 as `subscriber` (rejected), `administrator` (accepted), `get_userdata` → `false` (rejected). Each: `array_keys( update()['errors'] ) === array_keys( validate() )`. Docblock: `body`, `requester_name`, `cc_emails` are not validated (bad CC entries are dropped), and a `wp_update_post` failure cannot be predicted.
- [ ] `vendor/bin/phpunit --filter UpdateTicketFieldsTest` passes. Commit.

**PR gate:** `make test-docker`, `make test-integration-docker` (CI: MySQL 8.0, MariaDB 10.6, MariaDB 11.4) and `make e2e-docker` pass. CHANGELOG `[Unreleased]`:
- `Fixed: A ticket change made with a version number is now stored all at once on InnoDB databases: other readers never see the new version before the new fields, and a failed save leaves nothing half-written (#630).`
- `Changed: The ticket status, closed, reopened and assigned hooks now fire after a versioned change is fully stored, so listeners see all of it. New filter swh_ticket_write_transactions turns the transaction off (#630).`
- `Fixed: A damaged ticket version, a version read error on a no-change save, two first saves of an old ticket at once, and a save racing another writer no longer give a permanent 409, a wrong 409, two winners or a missing version bump (#630).`
- `Fixed: A bulk action that hits a database error now says so for each ticket (#630).`

---

---

## PR 9 — Webhooks (#630, #593, #596)

Branch: `fix/v4.2.3-webhooks` · Reviewer: Opus · Size: L

**Covers**
| Source line | Task |
|---|---|
| #630 Webhook list cache: delete-then-repopulate can re-cache a stale list | 9.7 (doc) |
| #630 `BINARY option_value` raises warning 1287 on MySQL 8.0.27+ | 9.1 |
| #630 Read replicas (HyperDB / LudicrousDB) | 9.7 (doc) |
| #630 `record_failure()` reads `enabled` and the threshold before its CAS loop | 9.7 |
| #630 Duplicate-id guard in `load()` | 9.7 |
| #630 `predates_resume()` treats a read error as 0, plus its three tests; Dispatcher cannot tell an unreadable resume time from "never resumed" | 9.4 |
| #630 A pause landing just before a terminal settle | 9.5 |
| #630 `fail_paused()` / `fail_queued()` on a delivery missing its error row | 9.2 |
| #630 `store_meta()` missing-row fallback overwrites a pause mark | 9.2 |
| #630 `add_to_queue()`: a failed `finish_paused` move returns the id silently | 9.3 |
| #630 Webhook URL check outside the state UPDATE | 9.6 |
| #630 Webhook tests: pause test lacks failure-count/hook asserts; reschedule test lost `assertCount 2` | 9.5 |
| #630 `hooks.md`: `swh_webhook_failed` reports the delivery, not endpoint health | 9.5 |
| #630 Resend success text wrong when the copy already failed | 9.8 |
| #593 `redeliver_failed` says "Try again" | Already done |
| #593 429 `retry_after` outside the error envelope | 9.8 |
| #593 Open log not refreshed after Pause/Resume | 9.8 |
| #593 Empty event shows an empty `<code>` | 9.8 |
| #596 (4.2.2 visual sweep comment) Webhook delete warning (`log_not_cleared`): red error toast, overlaps the footer | 9.9 |

Already done: #593 `redeliver_failed` "Try again" — `bdc16b4` changed it to "Could not confirm that the delivery was queued again. Check the delivery log first: a copy may already be queued." (`src/Admin/WebhooksAjax.php:324`, `.pot`). Task 9.8 adds a guard test.

Order: 9.1 → 9.2 → 9.3 → 9.4 → 9.5 → 9.6 → 9.7 → 9.8 → 9.9. After each of 9.3–9.6 run all of `tests/Unit/Webhooks` and Playwright 83–86: they touch the pause/resume interlock 4.2.2 guarantees (`test_a_pause_mark_written_during_settle_…`, `test_a_pause_and_resume_after_the_claim_is_not_sent` stay green). PR 8 merges first: the four ticket hooks fire after COMMIT, so `Deliveries::enqueue` never runs inside a ticket transaction (it already runs at `shutdown` via `Events::flush`).

**Interfaces — Consumes (PR 2):** `run_pair()`, `connection()`, `server_info()` as listed in PR 8.

### Task 9.1: `CAST( … AS BINARY )` instead of the `BINARY` operator

**Files:** Modify `src/Webhooks/Subscriptions.php:732` (`compare_and_set`), `includes/class-installer.php:84,98,106` (label repair). Test support: `tests/Support/FakeWpdb.php:131,166`, `TicketTablesWpdb.php:122-123`, `SqliteWpdb.php` (normalise `CAST( x AS BINARY )` → `x`, strip ` FROM DUAL` for Task 9.2). Tests: `SubscriptionsTest.php`, `LabelRepairTest.php:102`, new `tests/Integration/Webhooks/BinaryCompareTest.php`. Docs: `Subscriptions.php` docblock (L39), `data-dictionary.md:192`.

**Pinned SQL:** `… WHERE option_name = %s AND CAST( option_value AS BINARY ) = CAST( %s AS BINARY )`; installer `SELECT DISTINCT CAST( m.meta_value AS BINARY ) …`.

- [ ] Failing: `SubscriptionsTest::test_the_compare_and_set_update_uses_cast_as_binary_not_the_binary_operator` (recorded UPDATE contains `CAST( option_value AS BINARY )`, not `BINARY option_value`); integration `test_the_compare_is_byte_exact_and_raises_no_warning` (a value differing only in case, `Closed` vs `closed`, does not match; `SHOW WARNINGS` is empty after the UPDATE on all three DBs).
- [ ] Run, fail; implement; existing CAS and label-repair tests pass. Commit.

### Task 9.2: A missing `_swh_webhook_error` row is added only if absent, and only to a queued row

**Files:** Modify `src/Webhooks/Deliveries.php` (`fail_paused` :277, `fail_queued` :695 fallback loop, `store_meta` :1041 fallback). Test: `DeliveriesTest.php`, new `tests/Integration/Webhooks/InsertIfAbsentTest.php`. Docs: `contract-cron.md` (damaged delivery rows), `data-dictionary.md` (`_swh_webhook_error`: "every delivery gets the row at insert; failing code re-creates a missing one only while the delivery is queued, and never over a pause mark").

**Interfaces — Produces:** private `insert_meta_if_absent( int $id, string $key, string $value, ?string $only_status = null ): int|false` — one statement `INSERT INTO {postmeta} (post_id, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL WHERE NOT EXISTS ( SELECT 1 FROM {postmeta} WHERE post_id = %d AND meta_key = %s )` plus, with `$only_status`, `AND EXISTS ( SELECT 1 FROM {posts} WHERE ID = %d AND post_status = %s )`; then `forget( $id )`. Rows inserted, or false on a database error.
- `fail_paused()`: `$written === 0` → insert-if-absent with `QUEUED`, re-run the conditional UPDATE once, then `move()`. `false` → status left alone.
- `fail_queued()`: the `store_meta()` fallback becomes insert-if-absent with `QUEUED` per missing id.
- `store_meta()` keep-pause fallback: `update_post_meta()` becomes insert-if-absent (no status), re-run the conditional UPDATE once, re-read; accept stored = `$value` or `PAUSED`.

- [ ] Failing: `test_fail_paused_adds_the_reason_when_the_error_row_is_missing`; `test_fail_paused_leaves_a_row_that_is_no_longer_queued_alone` (`swh_sending`, no row → nothing written, returns false); `test_fail_queued_adds_the_missing_reason_only_to_rows_still_queued` (3 rows: missing+queued gets `subscription_paused`; missing+sending gets nothing; present is updated); `test_fail_queued_leaves_status_alone_when_the_reason_insert_fails`; `test_store_meta_adds_a_missing_error_row_without_overwriting_a_pause_mark_that_appears_first` (`before_query` on the INSERT inserts `subscription_paused`; it survives, returns true); `test_store_meta_adds_the_row_when_it_is_missing`. Integration: `test_two_concurrent_inserts_if_absent_leave_one_row_and_no_deadlock` (`run_pair`, 30 iterations, `$reset` deletes the row: one row, no 1213, on all three DBs).
- [ ] Run, fail; implement; `vendor/bin/phpunit --filter DeliveriesTest`, `make test-integration-docker` pass. Commit.

### Task 9.3: `add_to_queue()` never keeps a delivery it could not fail as paused (V7)

**Files:** Modify `src/Webhooks/Deliveries.php` (`finish_paused` :314 returns `bool`; `add_to_queue` :257). Test: `DeliveriesTest.php`. Docs: `contract-cron.md:178` table row ("The paused failure cannot be stored → the row is deleted, `save_failed`, no hook"), `add_to_queue` `@throws`.

- [ ] Failing: `test_a_delivery_stored_across_a_pause_whose_failing_move_is_lost_is_removed_and_reported` (`$db->fails` on the `UPDATE wp_posts … swh_failed`, both tries: `RuntimeException('save_failed')`, no row); `test_a_delivery_stored_across_a_pause_is_failed_as_paused_normally` (id returned, `swh_failed`/`subscription_paused`).
- [ ] Implement: false → retry `move()` once → still false → `remove( array( $id ) )`, throw `save_failed`. Filtered run passes. Commit.

### Task 9.4: An unreadable resume time means "not now", never "send"

**Files:** Modify `src/Webhooks/Subscriptions.php:814` (`resumed_at(): ?int`, null when `read_failed()` after a fresh read with the error cleared first), `src/Webhooks/Deliveries.php:301` (`predates_resume(): ?bool`), callers `Deliveries::add_to_queue` :262 (null → leave queued) and `Dispatcher::process` :370 (null → `return $subscription_id;`). Test: `DeliveriesTest.php`, `DispatcherTest.php`. Docs: `contract-cron.md` (pause/resume table), `api-contract.md` "Webhook storage" (internal signatures).

- [ ] Failing (the three named in #630, then the read-error ones): `test_settle_fails_when_the_conditional_pause_aware_meta_update_fails` (`reschedule()` false, row stays `swh_sending`, nothing queued); `test_a_pause_between_the_error_write_and_the_final_move_fails_the_row_as_paused` (`before_query` on the final `UPDATE wp_posts` runs `abandon()`: `swh_failed`/`subscription_paused`, `reschedule()` true); `test_abandon_during_finish_keeps_the_pause_reason`; `DeliveriesTest::test_predates_resume_is_null_when_the_state_cannot_be_read`; `DispatcherTest::test_an_unreadable_resume_time_leaves_the_delivery_queued_and_sends_nothing`; `DispatcherTest::test_a_never_resumed_webhook_sends_normally`.
- [ ] Run, fail; implement; PHPStan L9 clean for the `?bool`. Commit.

### Task 9.5: A pause just before a terminal failure is neither counted nor announced; test gaps; hook wording

**Files:** Modify `src/Webhooks/Deliveries.php:989` (`settle`: `store_meta( $id, $meta, self::DELIVERED !== $status )`), `src/Webhooks/Dispatcher.php:501` (after `finish( FAILED )` is true: `Deliveries::is_abandoned( $id )` → return before `record_failure`/`announce_failure`), `Deliveries::announce_failure` docblock :866. Test: `DispatcherTest.php`, `DeliveriesTest.php`. Docs: `contract-cron.md:154`, `docs/hooks.md` (`swh_webhook_failed`), `docs/developer/webhooks.md` ("Failure"); run `ReceiverGuideTest`.

Copy for `hooks.md`, the docblock and `contract-cron.md` (exact): "It reports one delivery that failed for good. It does not mean the endpoint is down or the webhook is paused: a later delivery to the same webhook can succeed, and a webhook is auto-paused separately, after the failure threshold. It does not fire for a delivery failed because its webhook was paused, including one paused while the request was in flight."

- [ ] Failing: `DispatcherTest::test_a_pause_just_before_a_terminal_failure_is_not_counted_and_not_announced` (`after_claim` + transport HTTP 500 at max attempts: `failures() === 0`, `bus->calls_to('swh_webhook_failed') === array()`, stored error `subscription_paused`); `DeliveriesTest::test_finish_keeps_a_pause_mark_written_during_the_settle`; `test_finish_delivered_still_clears_the_error`.
- [ ] Test gaps (V8): in `DispatcherTest::test_a_pause_and_resume_after_the_claim_is_not_sent` add `assertSame( array( 0, array() ), array( $this->failures(), $this->bus->calls_to( 'swh_webhook_failed' ) ) )`; in `DeliveriesTest::test_reschedule_requeues_for_later` add `assertCount( 2, $seen )` (claim retake, then move to queued; confirm the count against the code first).
- [ ] Implement; `tests/Unit/Webhooks` passes. Commit.

### Task 9.6: A URL edit invalidates in-flight results (V6)

**Files:** Modify `src/Webhooks/Subscriptions.php` (`normalise_state` keeps `url_epoch`, int ≥ 0, absent = 0; `State` PHPStan type; `update()` :248). Test: `SubscriptionsTest.php` (update default-state assertions near :362, :633, :724), `DispatcherTest.php`. Docs: `data-dictionary.md:193` (state shape; `url_epoch` absent = 0 is the migration), `Subscriptions` docblock (drop "can still let one old result count"), `contract-cron.md`, `contract-settings.md` + `docs/configuration.md` ("Saving a new URL resets the failure count. An auto-pause stays until you resume."), `docs/developer/webhooks.md`.

**Rule (failure-count reset approved by Sean 2026-12-19):** when `apply()` stored a `target_url` different from the old one, `update()` then calls `write_state()` with `failures = 0`, `++url_epoch`. List first, state second. Because `compare_and_set()` compares the whole stored state, an in-flight `record_success/failure` whose raw read predates the bump fails its UPDATE, retries, and `still_sent_to()` then refuses it. A result landing between the two writes is counted and then zeroed by the bump. `auto_paused` is not touched.

- [ ] Failing: `test_a_url_edit_between_the_url_check_and_the_state_write_does_not_let_the_old_result_count` (`OptionStore::before_get` on the state read inside `record_failure` runs `update( …, array( 'target_url' => $new ) )`: `failures` 0); `test_a_url_edit_resets_the_failure_count_but_not_auto_pause`; `test_a_save_without_a_url_change_keeps_the_failure_count`; `test_url_epoch_survives_a_state_write`; `DispatcherTest::test_a_failure_from_the_old_url_after_an_edit_is_not_counted`.
- [ ] Implement; filtered runs pass. Commit.

### Task 9.7: `record_failure()` decides inside its CAS; duplicate ids; cache and replica notes

**Files:** Modify `src/Webhooks/Subscriptions.php` (`record_failure` :470: `locate( $id, true )` and `pause_threshold()` move inside the callback, early null return kept; `load()` :103 keeps a `$seen` map, first entry wins, lower-cased id; `delete()` :318 removes every entry with the id). Test: `SubscriptionsTest.php`, `WebhooksAjaxTest.php`. Docs: `Subscriptions` docblock ("Damaged data"; cache note), `data-dictionary.md:192-193` ("duplicate ids: the first entry wins"; "with a persistent object cache, a list read without `$fresh` can be stale until the next write; every decision reads fresh"), `contract-settings.md` (same cache sentence), `docs/developer/webhooks.md` "Hosting notes" + `contract-cron.md` + `docs/troubleshooting.md` (replica copy below).

Replica copy (exact): "With a read-replica plugin (HyperDB, LudicrousDB), a save right after another save can answer “Could not save the webhook”; saving again works. Send reads of `swh_webhook_*` options to the primary database to avoid it."

- [ ] Failing: `test_a_failure_recorded_just_after_an_admin_pause_does_not_auto_pause` (`before_get` flips `enabled` false: `auto_paused` false, `failures` counted, returns false); `test_a_stored_list_with_one_id_twice_loads_one_entry_the_first`; `test_the_same_id_in_different_case_counts_as_the_same`; `test_delete_removes_every_entry_with_the_id`; `WebhooksAjaxTest::test_the_list_shows_a_duplicate_id_once`.
- [ ] Implement (the callback stays free of side effects except the `&$pause` capture: it re-runs). Commit.

### Task 9.8: Delivery-log and resend fixes in the admin

**Files:** Modify `src/Admin/WebhooksAjax.php` (`handle_redeliver` :309–339; `error()` :975), `assets/swh-webhooks.js` (`onToggle` :1030, event cell :440; plain asset, no build). Test: `WebhooksAjaxTest.php`; Playwright `test_83_webhooks_crud`, `test_85_webhooks_retry`. Docs: `contract-settings.md` (resend `message` varies; AJAX error shape `{ code, message, field?, subscription?, retry_after? }`, extras are flat keys of `data`, 429 also sends `Retry-After`; log reloads after pause/resume), `api-contract.md` envelope cross-reference, `docs/configuration.md:252` (add "If the copy has already failed, the message says so."), `accessibility.md` (focus returns to the toggled control after the reload), `i18n.md`, `.pot`.

Resend message by `$copy['status']` (exact copy, HTTP 200, `outcome` unchanged):
- `queued`: existing text.
- `sending`: `__( 'The copy is being sent now.', 'simple-wp-helpdesk' )`
- `delivered`: `__( 'The copy was delivered.', 'simple-wp-helpdesk' )`
- other `failed`: `sprintf( /* translators: %s: reason the delivery failed. */ __( 'The copy was queued but has already failed: %s. See the delivery log.', 'simple-wp-helpdesk' ), $reason )`, `$reason` from the same mapper `present_delivery()` uses.

- [ ] Failing PHPUnit: `test_a_resend_whose_copy_has_already_failed_does_not_say_the_next_run_delivers_it`; `test_a_resend_whose_copy_was_delivered_says_so`; `test_a_rate_limited_resend_sends_a_retry_after_header` (header seam in the test double; `Retry-After` = the wait, `headers_sent()` guarded); `test_redeliver_failed_does_not_tell_the_admin_to_try_again` (message lacks "Try again", contains "delivery log"); `test_a_delivery_with_an_empty_event_is_presented_with_an_empty_event_string`.
- [ ] JS: `onToggle` success reloads an open log like `onTest` (`loadLog( id, true )`, failure swallowed), then `focusRowControl`; the event cell renders `<code>` only for a non-empty, non-`ping` event, else `dash()`.
- [ ] Playwright 85: with a queued delivery and its log open, Pause → the row shows Failed with the paused reason without Refresh; Resume → focus is on Pause. Playwright 83: `wp post meta update <id> _swh_webhook_event ''` → the cell has no `<code>` and shows the dash.
- [ ] `make test-docker`, `make e2e-docker`. Commit.

### Task 9.9: Warnings are warning toasts, clear of the footer (V9)

**Files:** Modify `assets/src/toast/index.js` (`allowed` gains `warning`; default duration 8000 for `warning`), `assets/swh-admin.css` (~493–525: `.swh-toast--warning { border-left: 3px solid var( --swh-color-warning ); }`, dark/Midnight variants where toast borders are themed; `body.swh-helpdesk-admin .swh-toast { bottom: calc( var( --swh-space-lg ) + 40px ); }` — the builder measures `#wpfooter` and adjusts 40px), `assets/swh-webhooks.js` (`notifyWarning( message )`; `notifyWithWarnings()` :233 uses it); `make js-build` (bundle budget, `js-architecture.md`). Test: Playwright `test_83_webhooks_crud`. Docs: `component-inventory.md` (toast `--warning` variant, token `--swh-color-warning`), `design-guide.md` (toast types), `accessibility.md` (announced once via the live region; contrast checked light/dark/Midnight), `contract-settings.md` (warnings shown as warnings), `visual-regression-suite.md` (row: Webhooks tab, delete with `log_not_cleared`, light + dark, 375 px and 1280 px).

- [ ] Playwright 83: `page.route` the delete response to carry `log_not_cleared`; the toast has `swh-toast--warning`, not `--error`; it is still visible after 5 s; its bounding box does not intersect `#wpfooter` at 375 px and 1280 px.
- [ ] Run, fail; implement; `make js-build`; screenshots for the visual row; `make e2e-docker`. Commit.

**PR gate:** `make test-docker`, `make test-integration-docker` (three DBs in CI) and `make e2e-docker` pass. CHANGELOG `[Unreleased]`:
- `Fixed: Webhook saves no longer raise MySQL warning 1287; the stored-value compare uses CAST( … AS BINARY ) (#630).`
- `Fixed: A webhook paused or edited while a delivery is in flight no longer counts that delivery's failure, announces it, or sends it after the resume; damaged delivery rows are repaired without overwriting a pause (#630).`
- `Changed: Saving a webhook with a new URL resets its failure count (#630).`
- `Fixed: The resend message says when the copy has already failed or been delivered; a rate-limited resend sends Retry-After; the delivery log refreshes after Pause or Resume and shows a dash for a missing event (#593).`
- `Fixed: A warning after deleting a webhook is shown as a warning, long enough to read, and no longer covers the admin footer (#596).`

---

### Resolved questions (controller)
1. Task 9.6: a URL edit leaves `auto_paused` alone; an auto-paused webhook stays paused until the operator resumes it. The `url_epoch` compare in the state UPDATE stops an old-URL failure from setting `auto_paused` after the edit; add `test_an_old_url_failure_cannot_auto_pause_after_an_edit`.
2. Task 8.5: document the silent-reconnect residual in invariant #18 and in `security-model.md`; no code beyond the verify read.
3. Task 8.4: the backfill runs from WP-Cron in batches (above), never on an admin request.

---

## PR 10 — Docs & runbooks

Branch: fix/v4.2.3-docs-runbooks · Reviewer: Sonnet · Size: M

Last PR: runbook wording depends on what PRs 3 to 7 name their controls. Docs and one small script fix; no new Playwright section. ADR 0004 is a locked record and is **not** edited.

**Covers:**

| Source line | Task |
|---|---|
| #593 configuration.md / installation.md use old labels | 10.1 |
| #593 `swh_ticket_created` docblock vs `hooks.md` | 10.2 |
| #630 say `swh_webhook_failed` reports the delivery, not endpoint health | 9.5 (10.2 only checks the published text) |
| #593 extended README `no_ticket_id` example | 10.3 |
| Decision 1 / runbook 4.4 (CSAT in Reports) | 10.4 |
| Decision 7 / runbook 5.3 (saved views CRUD deferred) | 10.4 |
| Decision 11 / runbook 8.6 (private-host receiver) | 10.4 |
| Decision 10 / runbook 8.7.1 (install the v4.0.1 release ZIP) | 10.4 |
| #630 CHANGELOG compare-link footer ends at v4.0.6 | 10.5 |
| Visual-baseline rule | 10.6 |
| Gate 2 documentation review | 10.7 |

### Task 10.1: Living docs use the labels the UI shows

**Files:**
- Modify: `docs/configuration.md:19,288,289,297,301`, `docs/faq.md:115`, `docs/internal/contract-settings.md:120,207`, `docs/internal/component-inventory.md:328`
- Test: `tests/Unit/DocLabelsTest.php` (new)

- [ ] **Step 1: Failing test** `DocLabelsTest::test_each_ui_label_appears_in_the_settings_source_and_the_user_guide`: for `Purge Old Attachments`, `Purge Old Tickets`, `Delete all Plugin Data when uninstalled`, `Uninstallation Behavior`, `Danger Zone (Manual Cleanup)`, `GDPR / Client Data Purge`, `Delete Client Data`, assert the string occurs in `admin/class-settings.php` and in `docs/configuration.md`. A second test asserts `docs/` (outside `docs/internal/adr/` and `docs/internal/archive/`) contains none of `Attachment Retention Days`, `Ticket Retention Days`, `GDPR Email Purge`, `Delete all data on uninstall`.
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter DocLabelsTest`. Expected: fail.
- [ ] **Step 3: Replace** each stale label with the UI string (`Attachment Retention Days` to `Purge Old Attachments`, `Ticket Retention Days` to `Purge Old Tickets`, the "Uninstallation" and "Danger Zone" headings to the UI row labels, "GDPR purge" to `GDPR / Client Data Purge`, `GDPR Email Purge` to `GDPR / Client Data Purge` / `Delete Client Data`, the component-inventory `<h3>` to `Delete all Plugin Data when uninstalled`). Docs change, not the UI.
- [ ] **Step 4: Verify** the test passes; `make test-docker`. Commit.

### Task 10.2: Hook docs say what the code does

**Files:**
- Modify: `includes/helpers.php:1456-1466` (docblock above `do_action( 'swh_ticket_created' )`), `docs/hooks.md:350-362`, `docs/developer/webhooks.md:~1147` (only if that section discusses health)

- [ ] **Step 1: Check first.** Read `src/Rest/V1/TicketsController.php:~400-413` to see whether REST create sends emails before firing; the docblock's last clause depends on it. Check `docs/internal/contract-cron.md:154` for the pause wording.
- [ ] Do not rewrite the `swh_webhook_failed` paragraph of `docs/hooks.md`: Task 9.5 owns that copy. Only check that it is there and matches `announce_failure()`'s docblock.
- [ ] **Step 2: Write.** Docblock: "Fires once for each new ticket, whatever its source, after the ticket's identity (UID, portal token) and default status and priority are saved. From the public form it also fires after attachments are stored, assignment rules are applied and the confirmation emails are sent; tickets created in wp-admin or through REST have no such guarantee (see docs/hooks.md)." Keep `@since` lines; adjust the last clause to what Step 1 found. `hooks.md` `swh_webhook_failed` gains: "The action reports one delivery that failed for good. It does not describe the health of the endpoint: a receiver can be fine for most events and fail one. An auto-pause fails the other queued deliveries as `subscription_paused` without firing this action. To watch an endpoint, count failures over time or read the delivery log."
- [ ] **Step 3: Verify** `make test-docker` (PHPCS on the docblock; `PublicHookContractInvariantTest` unchanged). Commit.

### Task 10.3: `webhook_roundtrip.py --expect-rejection no_ticket_id` works as documented

**Files:**
- Modify: `testing/extended/webhook_roundtrip.py:111-120,179-186`, `docs/internal/extended-test-plan.md:151`
- Test: `testing/extended/test_webhook_roundtrip_args.py` (new, pure Python)

- [ ] **Step 1: Failing test** `test_no_ticket_id_rejection_builds_a_subject_without_a_tag`: the subject the script computes for `--expect-rejection no_ticket_id` (no `--subject-override`) contains no `[TKT-`.
- [ ] **Step 2: Run** `python3 -m pytest testing/extended/test_webhook_roundtrip_args.py`. Expected: fail.
- [ ] **Step 3: Implement** the same auto-subject block as for `ticket_not_found`: `Plain subject, no tag <marker>`. `--subject-override` stays accepted. Update both flags' help text and the module docstring; `extended-test-plan.md:151` stops saying the override is required.
- [ ] **Step 4: Verify** the test passes; the README example at `testing/extended/README.md:114` is unchanged and now correct. Commit.

### Task 10.4: Runbooks 4.4, 5.3, 8.6 and 8.7.1

**Files:**
- Modify: `docs/internal/extended-test-plan.md:228-232` (4.4), `:271-275` (5.3), `:448-465` (8.6.1), `:480-484` (8.7.1), and the sign-off block (`:503-540`) where it names these

- [ ] **Step 1: 4.4 (CSAT).** Verify becomes: "In Reports, with a range that covers the ticket's created date, the Satisfaction tile shows the average rating and the number of ratings (one rated ticket: `4.0`, 1 rating). A second rated ticket updates both. A second rating on the same closed ticket is refused." Use the tile label PR 3 ships (check `admin/class-reporting-ui.php` and `docs/reports.md` on the release branch before writing).
  Task 10.4 is the only editor of runbook 4.4: Tasks 3.3 and 6.7 leave `extended-test-plan.md` 4.4 alone. Include in Verify: "Reopen the ticket: the tile drops the rating until the ticket is closed and rated again."
- [ ] **Step 2: 5.3.** Retitle "Saved views (read-only in 4.2.x)". Do: open the views dropdown. Expect: the built-in views and any admin-defined views (Settings → Inbox views) are listed and selecting one filters the list. Say plainly that creating, editing and deleting personal views has no inbox UI yet (the REST routes exist) and that part is N/A in the sign-off. Check `assets/src/admin-inbox/` for "Add view" before writing; align the sign-off block.
- [ ] **Step 3: 8.6.** Under 8.6.1 add "No public receiver? (private-network site)": webhooks refuse plain HTTP and private or loopback addresses, so add the receiver's exact host name through `swh_webhook_allowed_hosts` in a small mu-plugin (`add_filter( 'swh_webhook_allowed_hosts', fn( $h ) => array_merge( $h, array( 'receiver.internal' ) ) );`; exact host, any port, no wildcard or CIDR; link `docs/hooks.md#swh_webhook_allowed_hosts`), remove it after the test, and say the HTTPS and public-address checks are skipped for that host. Name `docker/webhook-allowed-hosts.php` as the example. Warn that the filter lets anyone who manages webhooks make the server request that host.
- [ ] **Step 4: 8.7.1.** Do: on a **disposable site or a restored snapshot** (never the shared dev site): (1) install the v4.0.1 release ZIP from `https://github.com/seanmousseau/Simple-WP-Helpdesk/releases/tag/v4.0.1` (confirm the asset with `gh release view v4.0.1 --json assets` first); (2) create a ticket and assign it in the inbox; (3) upload the current version's ZIP over it (Plugins, Add New, Upload, Replace current); (4) open any admin page. No hard-coded version number. The three `wp option get` checks stay.
- [ ] **Step 5: Commit** `docs: runbooks 4.4, 5.3, 8.6 and 8.7.1 match 4.2.3`.

### Task 10.5: CHANGELOG compare links and a guard

**Files:**
- Modify: `CHANGELOG.md:1034-1035`, `docs/internal/planning-and-release-process.md` (Gate 2 item 7)
- Test: `tests/Unit/ChangelogFooterTest.php` (new)

- [ ] **Step 1: Failing test** `test_every_release_heading_has_a_compare_link`: each `## [x.y.z]` heading has a `[x.y.z]:` definition, and `[Unreleased]:` compares against the newest heading's tag.
- [ ] **Step 2: Run** `vendor/bin/phpunit --filter ChangelogFooterTest`. Expected: fail.
- [ ] **Step 3: Edit the footer.** `[Unreleased]` compares `v4.2.2...HEAD`; insert above `[4.0.6]`: `[4.2.2]` (`v4.2.1...v4.2.2`), `[4.2.1]` (`v4.2.0...v4.2.1`), `[4.2.0]` (`v4.1.1...v4.2.0`), `[4.1.1]` (`v4.1.0...v4.1.1`), `[4.1.0]` (`v4.0.7...v4.1.0`), `[4.0.7]` (`v4.0.6...v4.0.7`), all under `https://github.com/seanmousseau/Simple-WP-Helpdesk/compare/`. The 4.2.3 link is added at release time. Gate 2 item 7 gains "CHANGELOG footer has a compare link for the new version and `[Unreleased]` points at it".
- [ ] **Step 4: Verify** the test passes; the CI `changelog-check` job passes. Commit.

### Task 10.6: Visual-baseline rule

**Files:**
- Modify: `docs/internal/visual-regression-suite.md:30` (Output dir row), new subsection "Baseline rule" after the Prerequisites table; `git rm` the 15 tracked files under `releases/v4.1.1/visual/`; `testing-overview.md` only if it describes baselines (grep first)

- [ ] **Step 1: Write the rule.** Each release's `releases/vX.Y.Z/visual/` stays local and git-ignored (`.gitignore:54-55`). Only the previous release's set is kept, because the next sweep diffs against it (Sign-off step 1). When a new sweep starts, delete every older set; the sign-off block in the PR description is the record. A fresh clone has no baseline: rebuild it by running the sweep on the previous release tag, or skip the diff and say so in the sign-off. Say that `testing/visual/baselines/` (automated, committed) is a different thing. The Output dir row drops "folders already committed stay tracked".
- [ ] **Step 2: Remove the contradiction.** `git rm -r releases/v4.1.1/visual` (history keeps the files). Verify `git ls-files releases | grep visual` is empty.
- [ ] **Step 3: Commit.**

### Task 10.7: Release-time doc sweep (runs at Gate 2; no version bump in this PR)

**Files:** none new; this is the checklist the release PR works through before `release/v4.2.3` to `dev`.

- [ ] **Step 1: Sweep, one line of evidence per item in the release PR:** end-user `docs/` (every page for a feature this release touched: reports, configuration, portal, hooks, webhooks, FAQ), every internal doc touched by a PR-time gate, `CLAUDE.md` (version line, Dev commands incl. `make test-integration`, `phpunit-isolated`), `README.md`, `CHANGELOG.md` (`[Unreleased]` renamed `[4.2.3]`, footer link added), `SECURITY.md`, `CONTRIBUTING.md`, `docs/internal/roadmap.md`, `docs/internal/release_v4.x.x_roadmap.md`.
- [ ] **Step 2: Mechanical checks:** `bash bin/openapi-sync.sh` leaves no diff; `make matrix-lint`; the `.pot` is regenerated; `grep -rn "4\.2\.2" docs CLAUDE.md README.md` shows no stale "current version".
- [ ] **Step 3: Version bump** (plugin header, `SWH_VERSION`, readme, `CLAUDE.md`) happens in the release PR, after Sean's Gate 2 approval, not here.

**PR gate:** `make test-docker` + `make e2e-docker` pass. CHANGELOG `[Unreleased]`, under `### Documentation`:

- Docs: the user guide and settings contract use the labels the Tools tab shows (`Purge Old Attachments`, `Purge Old Tickets`, `Delete Client Data`). The `swh_ticket_created` docblock matches `docs/hooks.md`, and `swh_webhook_failed` is described as reporting one delivery, not endpoint health. `webhook_roundtrip.py --expect-rejection no_ticket_id` builds its own untagged subject. Runbooks 4.4, 5.3, 8.6 and 8.7.1 describe what 4.2.3 ships, the CHANGELOG compare links are complete, and the visual-baseline rule is written down (#593, #630).

---

### Resolved questions (controller)
- Covers tables are reconciled against the live issue checklists in the plan's coverage table.
- Task 1.3: exact `@redocly/cli` / PyYAML versions are chosen at implementation (latest stable, pinned exactly).
- Task 1.10: field names come from a keys-only listing at implementation (ruling T1).
- Task 2.2: SHA-256 computed once after verifying wordpress.org's `.sha1`, then committed — accepted as decision 12's verification.
- Task 2.3: `DbTestCase` is the single harness; PR 8/9 use its names (`run_pair`, `connection` added here).
- Task 10.4: copy the Satisfaction tile label from the merged PR 3.
- Task 10.6: the `git rm` of `releases/v4.1.1/visual/` lands in PR 10 (ruling T8).
- Task 10.7 also bumps the Playwright section count (87 → 97: sections 90–99 are new; 88 and 89 stay unused) in CLAUDE.md and `testing-overview.md`.

---

