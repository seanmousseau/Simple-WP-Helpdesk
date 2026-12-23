# Testing Guide

**Audience:** plugin contributors.

The pre-push hook calls `make test-docker`. A push without a green gate is rejected.

## Test layers

| Layer | Location | What it covers | Runtime |
|---|---|---|---|
| PHP lint | `make lint` | Syntax errors only. Catches typos before any other tool runs. | sub-second |
| PHPCS (WPCS) | `make phpcs` | WordPress Coding Standards. Zero errors and zero warnings required. | seconds |
| PHPStan | `make phpstan` | Level 9 static analysis. WP stubs via `szepeviktor/phpstan-wordpress`. | tens of seconds |
| PHPUnit | `make phpunit` (`tests/Unit/`) | Pure-PHP logic in isolation. WordPress functions stubbed via `10up/wp_mock`. | seconds |
| Semgrep | `make semgrep` | SAST rules from the packs `p/php`, `p/owasp-top-ten` and `p/security-audit`, the same as CI. The Makefile sets them with `override`, so neither an environment variable nor `make SEMGREP_CONFIG=...` can change them. | tens of seconds |
| Coverage | `make coverage` → `coverage.xml` | PHPUnit Clover coverage. Requires pcov or xdebug. | tens of seconds |
| Integration (wp-phpunit) | `make test-integration` (`tests/Integration/`) | Real WordPress on a real MySQL/MariaDB: REST permission callbacks, real queries, and race tests on `DbTestCase` (`interleave()` for deterministic races, `run_pair()` for two concurrent processes). Not in the per-push gate. Setup and the race-test guide: `tests/Integration/README.md`. | seconds, plus the installer |
| Playwright E2E | `make e2e` / `make e2e-docker` | 99 sections in `testing/scripts/test_helpdesk_pw.py` against a real WP stack. | minutes |

`make test` chains lint → phpcs → phpstan → phpunit → phpunit-isolated → test-invariants → matrix-lint → semgrep on the host. `make test-docker` runs the same chain inside the `phptest` container — preferred because no host PHP / Semgrep install is needed.

**PHP unit fixtures (`tests/Support/`).** `SqliteWpdb` is the in-memory `$wpdb`. `TicketVersionFixtures` (trait) sits on it for tests of `TicketVersion`: `boot_version_db()` / `shut_down_version_db()` set up and restore the fake, and `delete_version_row()`, `set_version_raw()`, `add_version_row()`, `version_rows()` and `stored_version()` change and read the `_swh_version` rows, so a test does not write SQL against `$this->db->pdo`.

## When to add what

| Change | Required test |
|---|---|
| New user-facing feature | New numbered Playwright section. |
| Bug fix (regression) | New or extended section that covers the bug scenario. |
| Admin-only UI change | New or extended admin section. |
| Pure logic helper (no WP API surface) | PHPUnit case under `tests/Unit/`. |
| Concurrency: lost update, compare-and-set, deadlock | Integration test on `DbTestCase` (`tests/Integration/README.md`, "Writing race tests"). |
| Internal refactor with no UX change | None required — but existing sections must still pass. |
| Security fix | Extend or add a `security`-marked Playwright section. |

If a change touches both logic and UX, both layers get tests.

New Playwright sections continue from the next available number (currently 102, so the next is 103). Add the section to the taxonomy table below.

### Race recipe: ticket versions (v4.2.3)

`tests/Integration/Concurrency/TicketTransactionRaceTest.php` is the pattern for proving a claim-then-write path:

- **Pairs loop.** `run_pair()` with two public static sides and a `$reset` that puts the ticket back and stores the version to claim (here in the `swh_race_expected` option, because both sides get the same JSON args). 50 pairs, because 4.2.2's deadlock showed in about 29 % of pairs: a 50-pair run misses it with probability near 4 x 10^-8. Assert in every pair: exactly one `won`, no error entry (1213 and 1205 come back as one), and the stored field is the winner's.
- **Reader.** `connection( 'reader' )` reads version and field in one statement. `interleave()` fires it just before the field UPDATE, when the claim is open: it must see the old version and the old field. A listener on a deferred hook reads the same way after the COMMIT (in `Db/TicketTransactionTest`).
- **Prove the test tests something.** Run the in-process tests once with `add_filter( 'swh_ticket_write_transactions', '__return_false' )` (the 4.2.2 path). That proves only the tests of the transaction itself: the reader before COMMIT (2), a failing write rolled back (3), the loser waiting for the commit (5) and a rollback mid-write (8); they must fail. The others guard other things and pass on that path: 1 a deadlock returning (the 4.2.2 derived-table subquery in `TicketVersion::update()`, lock-order deadlocks), 6 the MyISAM no-transaction path, 7 the foreign-transaction probe, 9 two first seeds. Prove a guard by mutation (put the old code back, expect the failure, revert). The deferred-hook read from another session lives in `Db/TicketTransactionTest`.
- **DB matrix.** The `integration` CI job runs the suite on MySQL 8.0, MariaDB 10.6 and 11.4. A test that is true on only some servers checks `server_info()['vendor']` for that part of its assertions, never skips the whole test.
- **MyISAM.** `use_myisam( $wpdb->postmeta )` then `delete_transient( TicketTransaction::TRANSIENT )`: the engine answer is cached.
- **HTTP.** Playwright section 77 races 20 pairs over REST behind `threading.Barrier(2)` with a reader thread, and checks that closing the ticket stores exactly one `ticket.closed` delivery.

## Coverage matrix is the source of truth

The five-layer test strategy and the full feature × layer matrix live in
[`test-coverage-matrix.md`](test-coverage-matrix.md). Read it before adding,
moving, or removing a test. The short version:

- **L1 Invariants** — `tests/Unit/Invariants/` — pin load-bearing rules from
  `design-document.md` (status mutator, mail dispatcher, token comparison, file
  proxy guards, comment isolation). Source-pattern checks; no WP bootstrap.
- **L2 REST/AJAX contracts** — assert status + JSON envelope for every endpoint.
- **L3 Domain** — state transitions, side effects, normalization. No mocking
  the function under test.
- **L4 Behavior E2E** — `testing/scripts/test_helpdesk_pw.py`. Asserts
  user-visible outcomes via semantic selectors. See "E2E selector policy" below.
- **L5 Visual regression** — Playwright screenshot diffs for critical surfaces.

Run `make matrix-lint` to see current coverage totals.

## E2E selector policy

E2E tests must assert what the user sees, not what the markup is. The four
selector-coupled tests that broke during v4.0.0 (test_59, test_69, test_70,
test_71) and the three flaky tests from issue #421 all failed because their
selectors targeted CSS class names that became unstable as React re-renders or
class names changed.

**Rules:**

1. Prefer `get_by_role`, `get_by_label`, `get_by_text` — they survive markup
   churn and double as accessibility assertions.
2. When a class selector is unavoidable, target `data-*` attributes
   (`data-ticket-id`, `data-testid`), never visual or layout classes.
3. After any state-changing action that triggers a fetch, wait on the **REST
   response**, not on a DOM class. Use `page.expect_response()`.
4. After clicking into a list view, wait for **either the row to appear OR an
   empty-state marker** before asserting on a specific row. Cold renders take
   longer than warm ones.
5. WP admin row-action links (Trash, Edit) may hit an intermediate "Are you
   sure?" interstitial. For cleanup, prefer `wpcli("post delete <id> --force")`
   over UI clicks.
6. Tests are named after a user-visible behavior, not a feature area:
   `test_drawer_shows_ticket_subject_when_row_clicked`, not
   `test_drawer_dom`.

**Use the helper library.** `testing/scripts/_selectors.py` provides
documented primitives for every major surface (inbox, drawer, palette,
settings, portal). Importing from there gives you consistent, semantic
locators across the suite — and makes the next markup change a one-file
update instead of a sweep through 70 tests:

```python
from _selectors import inbox_root, ticket_row, drawer, settings_form_field

inbox_root(page).wait_for(timeout=10_000)
ticket_row(page, ticket_id=42).get_by_role("checkbox").check()
drawer(page).get_by_role("heading", level=2)  # ticket title
settings_form_field(page, "swh_use_violet_theme").check()
```

The helper's docstring ranks selector types from best (ARIA role + name) to
last-resort (`data-testid`). Read it before writing a new selector.

Reference fixes in code:

- **test_69** (`test_helpdesk_pw.py:4285`) — uses
  `page.wait_for_function(...) > 0` for inbox rows before clicking specific
  rows by `data-ticket-id`.
- **test_70** (`test_helpdesk_pw.py:4388`) — asserts the
  v4.1-deferred `.swh-inbox-view-add` is hidden (positive assertion about a
  deliberate state), with the full CRUD path retained but unreachable until
  the feature ships.
- **test_28** (`test_helpdesk_pw.py:4627`) — accepts either the
  legacy "moved to Trash" notice or a clean redirect back to the admin list as
  success, because the React inbox replaces the classic WP notice.

## How to run

### Local gate

```bash
make test-docker         # Required before push. Full PHP gate in Docker.
make e2e-docker          # Self-contained E2E: spin up + setup + test + teardown.
make test-all            # test + e2e (host PHP path; requires WP_MODE=docker or SSH env).
```

### Individual tools

```bash
make lint                # PHP syntax check on all plugin files
make phpcs               # WordPress Coding Standards
vendor/bin/phpcbf && make phpcs   # auto-fix then re-check
make phpstan             # Level 9
make phpunit             # Unit tests
make phpunit-isolated    # Each unit test file in its own process (slow; part of `make test`, and CI runs it on the PHP 8.2 leg only)
make semgrep             # SAST
make coverage            # → coverage.xml
make bench               # Performance baseline against Docker stack (COUNT=N to override)
make test-integration    # wp-phpunit suite; needs bin/install-wp-tests.sh <db>_test <user> <pass> <host[:port]> first
```

### Self-contained Docker E2E

```bash
make e2e-docker
```

Or manually:

```bash
docker compose -f docker-compose.test.yml up -d db wordpress wpcli mailhog webhook-receiver
bash docker/setup-test-wp.sh
WP_MODE=docker MAILHOG_URL=http://localhost:8025 make e2e
docker compose -f docker-compose.test.yml down -v
```

**MailHog:** when `MAILHOG_URL` is set and `WP_MODE=docker`, `expect_email()` asserts delivery via the MailHog API (`http://localhost:8025`). In SSH mode it falls back to the `EMAIL_CHECKS` summary printed at the end of the run for manual verification.

### CodeRabbit

After opening a PR, run `/review`. Address every actionable finding before merge.

## Playwright test taxonomy

99 sections, the entries in `SECTIONS` in `testing/scripts/test_helpdesk_pw.py`. Marks: `smoke`, `security`, `slow`.

| # | Name | Marks |
|---|------|-------|
| 01 | admin_auth | smoke |
| 02 | plugin_verification | smoke |
| 03 | ticket_submission | smoke |
| 04 | admin_locate_ticket | smoke |
| 05 | portal_url | |
| 06 | admin_update_ticket | |
| 07 | technician_workflow | |
| 08 | client_portal | |
| 09 | admin_verify_reply | |
| 10 | portal_close_reopen | |
| 11 | access_control | |
| 12 | ticket_list_filters | |
| 13 | ticket_lookup | |
| 14 | accessibility | |
| 15 | plugin_icons | slow |
| 16 | honeypot_spam | security |
| 17 | form_validation | security |
| 18 | settings_persistence | |
| 19 | canned_responses | |
| 20 | bulk_status_change | |
| 21 | tech2_workflow | |
| 22 | admin_search_and_filters | |
| 23 | file_attachments | slow |
| 24 | portal_token_security | security |
| 25 | xss_escaping | security |
| 26 | subscriber_access_control | security |
| 27 | rate_limiting | security |
| 28 | cleanup | |
| 29 | humanized_timestamps | |
| 30 | resolved_cta_layout | |
| 33 | csat_prompt | |
| 34 | my_tickets_dashboard | |
| 35 | portal_guest_lookup | |
| 36 | shortcode_attrs | |
| 37 | admin_list_filtering | |
| 38 | admin_list_sorting | |
| 39 | ticket_templates | |
| 40 | first_response_time | |
| 41 | cc_watchers | |
| 42 | categories_taxonomy | |
| 43 | ticket_merge | |
| 44 | sla_breach_detection | |
| 45 | assignment_rules | |
| 46 | reporting_dashboard | |
| 47 | inbound_email_webhook | |
| 48 | timestamp_locale | |
| 49 | dedicated_reply_buttons | |
| 50 | unread_badge | |
| 51 | unread_row_highlight | |
| 52 | email_test_button | |
| 53 | ux_a11y | |
| 54 | responsive | |
| 55 | email_branding | |
| 56 | dark_mode | |
| 57 | toast_notifications | |
| 58 | reports_loading_states | |
| 59 | admin_dark_mode | |
| 60 | email_color_scheme | |
| 61 | skip_to_content | |
| 62 | focus_visible_rings | |
| 63 | csat_focus_management | |
| 64 | aria_live_announcements | |
| 65 | inbox_renders_and_switches_views | |
| 66 | drawer_opens_and_edits_status | |
| 67 | drawer_concurrency_conflict_shows_banner | |
| 68 | palette_opens_with_shortcut_and_switches_view | |
| 69 | bulk_bar_closes_selected_tickets | |
| 70 | create_personal_view_and_switch | |
| 71 | violet_theme_toggle | |
| 72 | portal_v2_renders_conversation | |
| 73 | reports_range_and_drilldown | |
| 74 | portal_tab_csat_settings | |
| 75 | integrations_tab | |
| 76 | rest_auth | security |
| 77 | rest_tickets_crud | |
| 78 | rest_replies | |
| 79 | rest_ancillary | security |
| 80 | rest_rate_limit | security |
| 81 | rest_capability | security |
| 82 | rest_openapi | |
| 83 | webhooks_crud | |
| 84 | webhooks_signing | security |
| 85 | webhooks_retry | |
| 86 | webhooks_ssrf | security |
| 87 | restrict_assigned_everywhere | security |
| 90 | reports_csat_tile | slow |
| 91 | palette_keyboard | |
| 91 | palette_suggestions_appear_within_200ms | |
| 92 | drawer_focus | |
| 93 | admin_dark_contrast | slow |
| 94 | portal_dark_contrast | slow |
| 95 | settings_reflow_375 | slow |
| 96 | inbox_indicators | slow |
| 97 | portal_v2_guards | slow |
| 98 | ticket_files_lifecycle | |
| 99 | reply_length_limit | slow |
| 100 | inbound_email_attachments | |
| 101 | toast_timing | slow |
| 102 | portal_title | |

(Numbers 31, 32, 88 and 89 are unused, and two tests share number 91.)

### v4.2.3 sections 93–94 — computed contrast sweeps

Sections 93 (admin) and 94 (portal) measure WCAG contrast from computed styles with `testing/scripts/contrast_helpers.py`: `contrast_ratio(page, selector, nth=, large=)` returns `(ratio, fg, effective_bg)` (walks ancestors to the first opaque `background-color`, compositing translucent layers; background images are ignored), `assert_contrast(...)` reports a named element with its measured values, and `sweep_contrast(...)` checks every visible text element in a scope. Text needs 4.5:1 (3:1 for large text, and for borders, icons and focus rings). The helper self-test on known pairs (white on `#767676` = 4.54 passes, `#777777` = 4.48 fails) runs unconditionally at the start of 93.

Every named-element assertion is a hard check: a failure names the selector, both colours and the measured ratio. There is no known-failure gate. Run `pytest scripts/test_helpdesk_pw.py -k "test_93 or test_94"` to run just these sections.

### v4.2.3 section 96 — inbox indicators

Section 96 checks the unread dot (with its hidden "Unread" text) and the SLA warning and breach pills on inbox rows. Run `pytest scripts/test_helpdesk_pw.py -k test_96` to run it alone.

### v4.2.3 sections 97–99 — portal, ticket files, reply limit

- **97 portal v2 guards:** a reply to a Closed ticket is refused (409); at 375 px the attachment chip fits, downloads under its original name and the closed notice and stored rating do not scroll sideways; portal v2 close and reopen refuse a wrong-state request, a filled honeypot and an expired link with 403 and change nothing.
- **98 ticket files lifecycle:** a link still downloads after the uploads folder moves when a `swh_file_search_dirs` folder holds it (a wrong token stays 403, a foreign name 404); trashing keeps a ticket's files, deleting it for good deletes its own and its replies' files and keeps a file another ticket still lists; a merged source's old link keeps the original name.
- **99 reply length and Site Health:** a 70,000-byte reply is refused on REST v1 (400, `data.errors.body`), in the admin editor, the portal and the classic reopen, and exactly 65,535 bytes is stored with backslashes intact; a damaged attachment list shows in Site Health with the ticket's edit link.

Run `pytest scripts/test_helpdesk_pw.py -k "test_97 or test_98 or test_99"` to run just these sections.

### v4.3.0 section 100 — inbound email attachments

Files sent to the inbound handler (our format and Postmark's) show as links in the admin editor and the portal and download unchanged; a script named `.jpg` and an oversize file are named in a note on the reply; a text-only email is saved as before. The handler is called directly, as in section 47, but with `php` in the `wordpress` container as `www-data`: the WP-CLI user cannot write to the uploads folder. Docker only; skipped over SSH. The adapter's own tests run with `python3 -I -m unittest discover -s testing/scripts -p test_webhook_notify.py`.

### v4.1.0 sections 76–82 — REST surface

All seven sections drive the `swh/v1` REST API via Playwright's request context. Helpers in `testing/scripts/rest_helpers.py`:

- `create_api_key(page, scope, label, rate_limit=None)` — drives the Settings → Integrations → API Keys UI; captures the AJAX response so `{id, plaintext, prefix}` comes from the wire (not DOM scraping); exercises the shown-once modal Copy → Close path so the visual contract is validated alongside the data state. **Labels must start with `test_`** so `revoke_all_test_keys()` can find them.
- `api_request(page, method, path, key=None, body=None, headers=None)` — thin wrapper around `page.context.request` for `/wp-json/swh/v1{path}` calls with optional Bearer auth and JSON body encoding.
- `revoke_all_test_keys(page)` — drives the UI to revoke every `test_*` key. CLI fallback (via `wp_cli_helpers.revoke_api_keys_with_label_prefix`) ensures we never leak keys between runs.
- `clear_rate_limits(page)` — invokes the WP-CLI shim that deletes every `swh_rl_*` and `_swh_rl_*` row (transients + the v4.1 RateLimiter option floor) and flushes the object cache.

Teardown — `revoke_all_test_keys()` + `clear_rate_limits()` — is wired into the session-scoped finalizer in `conftest.py` and runs unconditionally, even on `KeyboardInterrupt`. Sections 80 and 81 additionally call `clear_rate_limits()` in setup so prior rate-limit state can't poison the run.

Cookie-auth note: WP's REST API requires `X-WP-Nonce` header alongside the `auth_logged_in` cookies. Sections 76 (admin cookie path) and 81 (subscriber capability path) mint a fresh `wp_rest` nonce via `admin-ajax.php?action=rest-nonce` before issuing the cookie-auth call.

### v4.2.0 sections 83–86 — outbound webhooks

The four sections need the **mock receiver**, a container of the Docker stack (`docker/webhook-receiver/router.php`, service `webhook-receiver`, `php -S 0.0.0.0:8090`). It records the raw body and headers of every request and answers with a scripted status code (default 200). Tests control it on `http://127.0.0.1:8090` (override with `WEBHOOK_RECEIVER_URL`). The published port is bound to `127.0.0.1` only.

WordPress reaches it as `http://webhook-receiver:8090/hook`. The test-only mu-plugin `docker/webhook-allowed-hosts.php` adds that one host name to `swh_webhook_allowed_hosts`. Nothing is added to the plugin, and `127.0.0.1` and private addresses stay blocked, so section 86 tests the real guard.

Helpers are in `testing/scripts/webhook_helpers.py`:

- `reset_receiver()`, `script_responses(codes)`, `received(path=None)` — control and read the receiver. `script_responses` takes status codes, or `{"code": 302, "location": "/x"}`.
- `make_due(wpcli)` — moves every queued delivery to now, so no test waits for a retry delay.
- `run_dispatch(wpcli)` — runs the cron handler once, through WP-CLI.
- `dispatch_until(wpcli, condition)` — repeats both until a condition on the receiver holds. Waits are on conditions, never fixed times.
- `signature_ok(request, secret)` — recomputes `sha256=` plus HMAC-SHA256 of `<X-SWH-Timestamp>.<raw body>` in Python. It never calls plugin code.
- `create_subscription()`, `delete_subscriptions()`, `deliveries()` and similar — read and clean up state.

Rules for these sections:

- **Skip and fail.** In SSH mode the sections skip with a reason. In Docker mode an unreachable receiver is a **failure** (after waiting up to 20 s for it to start), so CI cannot silently lose the coverage.
- **Cron.** The test-only mu-plugin defines `DISABLE_WP_CRON`, so a page load never runs the delivery job in the background and exact-count assertions cannot race with it. Each section checks that the constant is set and fails if not. The helpers send through WP-CLI (`wp cron event run` and `Dispatcher::run()` ignore the constant). No other section relies on page-load cron. A delivery is claimed with one conditional update, and tests assert on what the receiver recorded.
- **Clean up.** Each section deletes its webhooks (labels start with `e2e-8x`), tickets and API keys in a `finally` block and resets the receiver. No section depends on another.
- **Secrets.** Print lengths or match results, never the secret.

## Test architecture

- **Session-scoped browser.** A single Chromium instance is shared across all tests so login cookies persist. Defined in `testing/scripts/conftest.py`.
- **`check()`.** Soft-fail helper. Failures accumulate and surface after each test via an autouse fixture in `conftest.py`. Prefer `check()` over `assert` for non-blocking expectations.
- **`skip()`.** Records a skip without aborting the section.
- **`as_user(page, user, pass)`.** Context manager — logout, then login, then yield, then logout again.
- **`wpcli(cmd)`.** Runs WP-CLI via SSH+docker exec (default), or `docker compose exec` when `WP_MODE=docker`. Returns the stdout string. **Exits non-zero for absent data** — `wp option get`, `wp post meta get`, `wp comment meta get` all exit 1 when the key is absent. This is a normal result; `wpcli()` returns an empty string and callers handle it.
- **`_clear_rate_limits()`.** Deletes `swh_rl_*` rows from `wp_options` and flushes the object cache. The rate limiter uses `get_option()` which reads cache first, so both must be cleared.
- **`_navigate_settings(page)`.** Navigates to settings and removes `.wp-pointer` elements. Security Ninja and other admin pointers intercept Playwright clicks otherwise.
- **`state` dict.** Carries `ticket_id`, `ticket2_id`, `portal_url`, etc. across sections. Never hardcode an ID.
- **`EMAIL_CHECKS` list.** Printed at end of run for manual verification in SSH mode. In Docker mode MailHog asserts automatically.

## Key gotchas

- **Meta key is `_ticket_status`** (underscore prefix). `wp post meta get` returns empty unless you include the underscore. Use `wp eval 'echo get_post_meta(ID, "_ticket_status", true);'` if the CLI behaves oddly.
- **`required` attributes** must be stripped before JS form submit in validation tests, or HTML5 browser validation intercepts the submit and the POST never reaches the server.
- **WordPress word-level search.** `LIKE '%Ticket%'` matches "Ticket" and "Ticket2" both. Avoid negative assertions based on title substrings.
- **WP admin pointers.** Security Ninja and similar plugins inject `.wp-pointer` overlays that intercept Playwright clicks. Always call `_navigate_settings()` on settings page visits.
- **Bulk action key format.** `sanitize_title('In Progress')` → `in-progress` → action value `swh_status_in-progress`.
- **`expect_navigation()`.** Wrap JS-triggered form submits in `with page.expect_navigation():` to avoid a race between `evaluate` and `page.content()`.
- **Canned response persistence check.** Read `el.value` via `page.evaluate()`. Input values are not in `inner_text()`.
- **File upload form POST + caching plugins.** A page-caching plugin can fire an immediate GET after the file POST, overwriting the success HTML in the DOM. Use `expect_navigation()` + `wait_for_load_state("load")` to let it settle, then verify success via WP-CLI meta rather than `page.content()`.
- **Authorization header stripped in Docker.** Apache strips the `Authorization` header before PHP receives it, regardless of `.htaccess` rules. For section 47 (inbound webhook), bypass HTTP entirely: construct a `WP_REST_Request` and call `swh_handle_inbound_email()` directly via `wp eval`.

## Environment variables

Every Python test script loads its environment through `testing/scripts/env_loader.py`. Precedence, highest first (a name already set is never overwritten): the real environment (including what `bao-env` injects) > `testing/.env` > `.env` > `~/.claude/dev-secrets.env`. `testing/.env` is gitignored: copy `testing/.env.example` and fill values, or run under `~/bin/bao-env secret/dev/wordpress-testing -- ...`. OpenBao field names (`USER`, `PASS`, `TECH1_USER`, ...) are aliased onto the `WP_TESTING_*` names (the `ALIASES` table in the loader), and an unset `WP_TESTING_<X>` is filled from `WPT_<X>`. Values are never printed. Run the loader's own tests with `testing/.venv/bin/python -m pytest testing/scripts/test_env_loader.py` (no browser or WordPress target needed). Required keys:

| Variable | Purpose |
|---|---|
| `WP_URL`, `WP_LOGIN_URL`, `WP_ADMIN_URL`, `WP_SUBMIT_PAGE`, `WP_PORTAL_PAGE` | Test target URLs. |
| `WP_ADMIN_USER`, `WP_ADMIN_PASS` | Admin login. |
| `WP_TECH1_EMAIL`, `WP_TECH1_USER`, `WP_TECH1_PASS` | Technician 1. |
| `WP_TECH2_USER`, `WP_TECH2_PASS` | Technician 2. |
| `CLIENT1_NAME`, `CLIENT1_EMAIL` | Client 1 fixtures. |
| `CLIENT2_NAME`, `CLIENT2_EMAIL` | Client 2 fixtures. |
| `WP_MODE` | `ssh` (default) or `docker`. |
| `SSH_HOST`, `WP_CONTAINER`, `WP_PATH` | Required when `WP_MODE=ssh`. |
| `MAILHOG_URL` | MailHog API base, e.g. `http://localhost:8025`. Enables automated email assertions when `WP_MODE=docker`. |

## Anti-patterns

- Skipping the pre-push gate with `--no-verify`.
- Asserting `inner_text()` for form input values (use `el.value` via `evaluate()`).
- Adding network-dependent tests without a fallback path.
- Hardcoding ticket IDs across sections — use the shared `state` dict.
- Raising on non-zero `wpcli()` return — it is a normal result for absent meta.
- A unit test that uses a plugin function without loading its file. A test file must load every function it uses (`require_once` in `setUp()`, or stub it with `WP_Mock::userFunction()`); it must not depend on another file having run first. `make phpunit-isolated` runs each file alone to catch this.
- WP_Mock `times` expectations are not assertions; end such a test with a real assertion or `addToAssertionCount()`. `phpunit.xml` sets `failOnRisky`, so a test with no assertion fails.
- Restoring global state inline at the end of a test. Harness state (`$GLOBALS['wpdb']`, `error_log`, static caches such as `Events::$records`) is restored in `tearDown()`, not inline, so a failing assertion cannot leak it into the next test. `WebhookQueueHarness::reset_webhook_statics()` clears the webhook statics.

## CI configuration

`.github/workflows/`:

| File | Purpose |
|---|---|
| `php-tests.yml` | Lint, PHPCS, PHPStan, PHPUnit (plus `make phpunit-isolated` on the PHP 8.2 leg), Semgrep gate on push and PR. |
| `e2e.yml` | Playwright E2E against the Docker stack on PR. |
| `semgrep.yml` | Standalone Semgrep scan. |
| `coverage.yml` | PHPUnit coverage report. |
| `release.yml` | Builds `simple-wp-helpdesk.zip` and creates a GitHub Release on `v*.*.*` tag push. |
| `claude.yml` | Claude Code automation hooks. |

## Update protocol

Update this doc when:
- A new test layer is added (e.g. visual regression, performance gate).
- A new Playwright section lands — bump the taxonomy table.
- A new helper appears in `conftest.py`.
- A new gotcha bites someone — add it to "Key gotchas" with reproduction.
- An environment variable is added or renamed.
- The CI workflow set changes.
