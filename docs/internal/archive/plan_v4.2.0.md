# v4.2.0 — Outbound Webhooks & Signing Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Send signed, retried webhook requests for eight helpdesk events, on top of an event surface that fires correctly from every source.

**Architecture:** Lifecycle hooks feed `SWH\Webhooks\Events`, which stores one `swh_webhook_delivery` post per matching subscription and returns. A one-minute WP-Cron job claims due deliveries, checks the target address, signs the stored body and sends it. The same posts serve as queue, log and failed list.

**Tech Stack:** PHP 8.0+, WordPress 6.0+ HTTP API and WP-Cron, vanilla JS admin UI, PHPUnit 9 with WP_Mock, Playwright (pytest).

**Spec:** `docs/superpowers/specs/2026-12-16-v4.2.0-outbound-webhooks-design.md`
**Milestone:** [#20](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/20) (#371–#378, #563–#565)
**Baseline:** `main` at `7d48554`

## Global Constraints

- No custom database tables. No new runtime dependencies.
- PHP 8.0 syntax floor. PHPStan level 9 with `phpVersion: 80100`.
- New classes live in `simple-wp-helpdesk/src/Webhooks/`, namespace `SWH\Webhooks`, `final`, `declare(strict_types=1)`, and are `require_once`d from `simple-wp-helpdesk.php` outside `is_admin()`.
- Nothing may rely on the activation hook alone; it does not run on plugin update.
- Secrets are never logged, never returned after creation, and never sent to the browser again.
- Internal notes never leave the site.
- All strings use text domain `simple-wp-helpdesk`.
- Every PR updates `CHANGELOG.md` under `[Unreleased]`, adds or updates its row in `docs/internal/test-coverage-matrix.md`, and passes `make test-docker` and `make e2e-docker` before merge into `release/v4.2.0`.
- Scan new code with Semgrep (`make semgrep`, or MCP `semgrep_scan` if available).
- Each merge to `dev`, merge to `main`, and tag push needs its own approval from Sean.

## Review Focus

1. **HTML, quotes, backslashes and emoji in a ticket:** the receiver gets valid JSON and the signature verifies. (Task 7)
2. **A REST-created ticket later saved in wp-admin:** `swh_ticket_created` does not fire a second time. (Task 4)
3. **Storing a delivery throws:** the ticket save still succeeds. (Task 8)
4. **Unusual hosts** (`localhost.`, `2130706433`, `[::1]`, `[::ffff:10.0.0.1]`, uppercase): blocked like their plain forms. (Task 6)
5. **PHP dies mid-send on every attempt:** the delivery eventually fails instead of retrying forever. (Task 9)

## Task and PR map

| PR | Branch | Tasks | Issues | Depends on |
|---|---|---|---|---|
| 0 | `chore/v4.2-upkeep` | 1 | #563 | — |
| 1 | `fix/v4.2-reply-paths` | 2, 3 | #564 | 0 |
| 2 | `fix/v4.2-event-surface` | 4, 5 | #565 | 1 |
| 4 | `feat/v4.2-webhook-network` | 6 | #374 | 0 |
| 3 | `feat/v4.2-webhook-core` | 7 | #371 (storage), #372 | 2 |
| 5 | `feat/v4.2-webhook-queue` | 8, 9 | #373 | 3, 4 |
| 6 | `feat/v4.2-webhook-ui` | 10 | #371 (UI), #376 | 5 |
| 7 | `feat/v4.2-webhook-log` | 11 | #375 | 6 |
| 8 | `test/v4.2-webhook-e2e` | 12 | #378 | 7 |
| 9 | `docs/v4.2-final-sweep` | 13 | #377 | 8 |

PR 4 can run alongside PRs 1–3.

## New files

| File | Responsibility |
|---|---|
| `src/Webhooks/Subscriptions.php` | Store subscriptions and their running state |
| `src/Webhooks/Payload.php` | Build the JSON body for an event |
| `src/Webhooks/Signer.php` | Sign a body and build request headers |
| `src/Webhooks/UrlGuard.php` | Decide whether a URL may be contacted, and at which address |
| `src/Webhooks/Transport.php` | Send one request and classify the result |
| `src/Webhooks/Deliveries.php` | Post type, storage, claiming, trimming, cleanup |
| `src/Webhooks/Events.php` | Turn lifecycle hooks into queued deliveries |
| `src/Webhooks/Dispatcher.php` | Cron schedule, sending, retries, ping, redeliver |
| `src/Admin/WebhooksAjax.php` | Admin-AJAX endpoints |
| `admin/class-webhooks-ui.php` | Settings section markup and asset loading |
| `assets/swh-webhooks.js`, `assets/swh-webhooks.css` | UI behaviour and styles |
| `docs/developer/webhooks.md` | Receiver guide |

---

### Task 1: Upkeep and release branch

**Files:**
- Modify: `.gitignore`, `composer.json`, `.github/workflows/php-tests.yml`, and the six files PHPStan flags: `includes/theme-violet.php`, `includes/helpers.php`, `frontend/class-portal.php`, `admin/class-views-settings.php`, `admin/class-ticket-inbox.php`, `admin/class-reporting-ui.php`
- Create (commit): `composer.lock`
- Docs: `docs/internal/dependencies.md`, `docs/internal/lessons-learned.md`

**Interfaces:**
- Produces: `release/v4.2.0`, cut from an up-to-date `dev`, with reproducible CI.

- [ ] **Step 1:** Create a worktree with `superpowers:using-git-worktrees`. The main checkout has unrelated uncommitted work on `chore/dev-secrets-consolidation`; leave it alone.
- [ ] **Step 2:** Open a PR from `main` into `dev`. **Stop for Sean's merge approval.** Then cut and push `release/v4.2.0` from `dev`.
- [ ] **Step 3:** In `composer.json` set `config.platform.php` to `8.1.0`, so the lockfile installs on every CI version. Remove `composer.lock` from `.gitignore`. Run `composer update` and commit the lockfile.
- [ ] **Step 4:** Run `make phpstan`. Expected: FAIL with "No error to ignore is reported" at the flagged `include.fileNotFound` sites. Remove only the ignores PHPStan reports as unused. Check both with and without `assets/dist/` present, since those ignores cover built files.
- [ ] **Step 5:** In `php-tests.yml`, add `'release/**'` to `pull_request.branches`. Today, PRs into a release branch run no PHP checks.
- [ ] **Step 6:** Run `make test-docker`. Expected: "Docker gate passed."
- [ ] **Step 7:** Re-enable the scan with `gh workflow enable "Semgrep Security Scan"` and trigger a run. Expected: the run succeeds.
- [ ] **Step 8:** Record the lockfile rule in `dependencies.md` and the CI drift in `lessons-learned.md`. Commit and open PR 0 with the `dx` label.

### Task 2: Shared reply helper supports every caller

**Files:**
- Modify: `simple-wp-helpdesk/includes/insert-helpdesk-reply.php`
- Test: `tests/Unit/InsertHelpdeskReplyTest.php`

**Interfaces:**
- Produces: three optional `$data` keys on `swh_insert_helpdesk_reply( int $ticket_id, array $data, array $context = array() )`:
  - `is_system` (bool, default false): system note. No version bump, no unread flag, no activity update, empty author name allowed.
  - `is_status_marker` (bool, default false): stores comment meta `_swh_status_marker = '1'`. Webhooks skip these.
  - `mark_unread` (bool, default: current behaviour): overrides whether `_swh_unread` is set.
- Client replies (`author_user_id` 0, not internal, not system) now store `_is_user_reply = '1'`.
- Setting `_swh_unread` also deletes the `swh_unread_count` transient (invariant #17).

- [ ] **Step 1: Write failing tests**

```php
public function test_client_reply_sets_is_user_reply_meta(): void          // '_is_user_reply' => '1'
public function test_client_reply_clears_unread_count_transient(): void    // delete_transient( 'swh_unread_count' ) once
public function test_system_note_does_not_bump_version_unread_or_activity(): void
public function test_status_marker_meta_is_stored_before_replied_hook_fires(): void
public function test_attachments_meta_is_stored_before_replied_hook_fires(): void
public function test_mark_unread_false_suppresses_unread_flag(): void
```

The two ordering tests capture comment meta inside a `swh_ticket_replied` listener and assert it is already set.

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter InsertHelpdeskReplyTest`. Expected: the new tests FAIL, existing ones PASS.
- [ ] **Step 3:** Implement the three keys and document them in the function docblock.
- [ ] **Step 4:** Re-run. Expected: PASS.
- [ ] **Step 5:** Commit: `feat(replies): support portal, drawer and system callers in the reply helper (#564)`.

### Task 3: Move drawer, portal and merge replies onto the helper

**Files:**
- Modify: `src/Rest/TicketController.php` (`create_reply`), `frontend/class-portal.php` (six `wp_insert_comment` sites), `includes/helpers.php` (`swh_merge_tickets`)
- Create: `tests/Unit/Invariants/ReplyInsertInvariantTest.php`
- Test: `tests/Unit/Rest/TicketControllerTest.php`, `tests/Unit/MergeTicketsTest.php`, `testing/scripts/test_helpdesk_pw.py`
- Docs: `design-document.md` (invariant #20), `contract-portal.md`, `contract-ticket-lifecycle.md`

**Interfaces:**
- Consumes: Task 2 keys.

| Caller | Helper data |
|---|---|
| Drawer | `author_user_id`, `is_internal_note`, `attachment_urls`, `attachment_names`, `dispatch_email => false` (the drawer keeps sending its own reply and resolved emails) |
| Portal reply (classic and v2) | client name and email, attachments |
| Portal reopen with text or files | client name and email, attachments |
| Portal reopen, empty | `is_status_marker => true` |
| Portal close (classic and v2) | `is_status_marker => true`, `mark_unread => false` |
| Merge notes | `is_internal_note => true`, `is_system => true` |

Upload files before calling the helper. Remove the callers' own meta, unread, bump and `swh_fire_ticket_replied()` lines, which the helper now covers. Inbound email and cron notes are not part of this migration; they already store their metadata before firing.

- [ ] **Step 1: Write failing tests**

```php
// TicketControllerTest
public function test_drawer_reply_fires_ticket_replied_once(): void
public function test_drawer_resolve_stores_configured_label_and_resolved_timestamp(): void // 'Resolved', not 'resolved'
public function test_drawer_resolve_with_empty_body_resolves_without_inserting_reply(): void
public function test_drawer_empty_reply_without_resolve_returns_400(): void                 // error 'empty_reply'
public function test_drawer_internal_note_sends_no_email(): void
// MergeTicketsTest
public function test_merge_notes_are_internal_and_do_not_bump_version(): void
// ReplyInsertInvariantTest (extends SourceScanTestCase)
public function test_only_approved_files_insert_replies_directly(): void
// allowlist: includes/insert-helpdesk-reply.php, includes/class-email.php, includes/class-cron.php
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter 'TicketControllerTest|MergeTicketsTest|ReplyInsertInvariantTest'`. Expected: the new tests FAIL.
- [ ] **Step 3:** Migrate the call sites using the table above. For the drawer's resolve, call `swh_update_ticket_fields( $id, array( 'status' => $configured_resolved ), array( 'source' => 'rest_internal' ) )` with the `swh_resolved_status` option.
- [ ] **Step 4:** Re-run. Expected: PASS.
- [ ] **Step 5:** Extend existing Playwright sections to cover: drawer resolve followed by the auto-close cron closes the ticket; portal reply with an attachment shows it in the admin thread; portal close then immediate reopen works.
- [ ] **Step 6:** Run `make test-docker && make e2e-docker`. Expected: both pass, with email sections unchanged.
- [ ] **Step 7:** Update the docs, commit, and open PR 1.

### Task 4: `swh_ticket_created` fires once from every source

**Files:**
- Modify: `includes/helpers.php`, `frontend/class-shortcode.php`, `admin/class-ticket-editor.php`, `src/Rest/V1/TicketsController.php`
- Test: `tests/Unit/Hooks/LifecycleActionsTest.php`, `tests/Unit/Rest/V1/TicketsControllerTest.php`
- Docs: `docs/hooks.md`, `api-contract.md`, `contract-ticket-lifecycle.md`

**Interfaces:**
- Produces:
  - `swh_bootstrap_ticket_identity( int $ticket_id ): bool` writes `_ticket_uid`, `_ticket_token`, `_ticket_token_created` and, when a portal page is configured, `_ticket_url`. Returns false without writing if a UID already exists.
  - `swh_fire_ticket_created( int $ticket_id, array $data = array() ): void` fires the action with form-shaped data: `name`, `email`, `title`, `message`, `status`, `priority`, `ticket_id`, `ticket_url`, `admin_url`. Values in `$data` win.

REST-created tickets currently get no UID or portal token, so an admin save treats them as new. Two rules prevent a duplicate event:
- REST create bootstraps identity before firing.
- The admin path fires only if the ticket had **no UID and no status** before this save, which also covers tickets created through REST in v4.1.

- [ ] **Step 1: Write failing tests**

```php
public function test_form_create_fires_created_once(): void
public function test_rest_create_fires_created_once_with_uid_and_ticket_url(): void
public function test_rest_create_rolled_back_fires_nothing(): void
public function test_admin_create_fires_created_once(): void
public function test_admin_save_of_rest_ticket_without_uid_does_not_fire_created(): void
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter 'LifecycleActionsTest|TicketsControllerTest'`. Expected: the new tests FAIL.
- [ ] **Step 3:** Implement both helpers and use them in all three create paths. In REST, fire after defaults are seeded and before the response is built.
- [ ] **Step 4:** Re-run. Expected: PASS.
- [ ] **Step 5:** Note in `docs/hooks.md` and the changelog that listeners now receive REST and admin tickets. Commit.

### Task 5: REST ticket data and optional version check

**Files:**
- Modify: `src/Rest/V1/Schemas/Ticket.php`, `src/Rest/V1/TicketsController.php`, `src/Rest/Errors.php`, `docs/openapi.yaml` (then `bash bin/openapi-sync.sh`)
- Create: `tests/Unit/Rest/V1/TicketSchemaTest.php`
- Test: `tests/Unit/Rest/V1/TicketsControllerTest.php`
- Docs: `docs/rest-api.md`, `api-contract.md`

**Interfaces:**
- Consumes: `SWH\Concurrency\TicketVersion::current()`, `::check()`, `::bump()`.
- Produces: `Ticket::from_post()` gains `version` (int). `Errors::VERSION_CONFLICT = 'swh_rest_version_conflict'`.

- [ ] **Step 1: Write failing tests**

```php
// TicketSchemaTest
public function test_breached_reads_sla_status_meta(): void          // 'breach' => true; 'warn' and '' => false
public function test_due_at_is_created_plus_breach_hours(): void     // 8h: created_at + 28800
public function test_due_at_is_null_when_breach_tracking_off(): void // swh_sla_breach_hours = 0
public function test_version_is_exposed(): void
// TicketsControllerTest
public function test_stale_expected_version_returns_409_and_changes_nothing(): void // data.current_version present
public function test_omitted_expected_version_updates_as_before(): void
public function test_non_integer_expected_version_returns_400(): void
public function test_priority_only_patch_bumps_version(): void
public function test_status_patch_bumps_version_once(): void
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter 'TicketSchemaTest|TicketsControllerTest'`. Expected: the new tests FAIL.
- [ ] **Step 3:** Implement. Bump once after a successful patch unless the status actually changed, because `swh_set_ticket_status()` already bumps. Without this, the check would miss non-status edits.
- [ ] **Step 4:** Update `openapi.yaml` with `version`, `expected_version`, the 409 response and the new error code. Describe `csat.comment` as "Reserved. Always null." Run the sync script.
- [ ] **Step 5:** Run `make test-docker`. Expected: PASS, including `OpenApiSpecTest`.
- [ ] **Step 6:** Extend Playwright `test_77` (tickets CRUD) with the 409 case. Commit and open PR 2.

### Task 6: Network safety

**Files:**
- Create: `src/Webhooks/UrlGuard.php`, `src/Webhooks/Transport.php`, `tests/Unit/Webhooks/UrlGuardTest.php`, `tests/Unit/Webhooks/TransportTest.php`
- Docs: `security-model.md`, `docs/hooks.md` (`swh_webhook_allowed_hosts`)

**Interfaces:**
- Consumes: `swh_ip_in_list( string $ip, array $cidrs ): bool`.
- Produces:
  - `UrlGuard::check( string $url, ?callable $resolver = null ): array` returning `array{ok: bool, error: string, host: string, port: int, ip: string}`. The resolver maps a host to a list of IPs.
  - `UrlGuard` error codes: `invalid_url`, `https_required`, `blocked_address`, `dns_failure`.
  - `Transport::send( string $url, string $body, array $headers ): array` returning `array{outcome: string, code: int, duration_ms: int, error: string}`, with `outcome` one of `delivered`, `retry`, `failed`.

Rules:
- Normalise the host first: lowercase, strip one trailing dot, strip IPv6 brackets. Reject URLs with a username or password.
- Resolve with `gethostbynamel()` plus `dns_get_record( $host, DNS_AAAA )`. One blocked address rejects the URL. Use the first IPv4 address, otherwise the first IPv6.
- Blocked IPv4: `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10`, `127.0.0.0/8`, `169.254.0.0/16`, `172.16.0.0/12`, `192.0.0.0/24`, `192.0.2.0/24`, `192.168.0.0/16`, `198.18.0.0/15`, `198.51.100.0/24`, `203.0.113.0/24`, `224.0.0.0/4`, `240.0.0.0/4`.
- IPv6: allow only `2000::/3`, minus `2001::/32`, `2001:db8::/32` and `2002::/16`. This also blocks loopback, link-local, unique-local, multicast and IPv4-mapped addresses.
- Exempt from the address and HTTPS rules: hosts in `swh_webhook_allowed_hosts` (exact match, default empty), and `localhost` or `127.0.0.1` when `WP_DEBUG` is true.
- Send with `wp_remote_post()`: `timeout` 10, `redirection` 0, `limit_response_size` 1048576, `sslverify` true.
- Pin with a temporary `http_api_curl` action setting `CURLOPT_RESOLVE` to `host:port:ip`, removed in a `finally`. Without cURL and SSL support, return `failed` with `pin_unavailable`. Skip pinning only when `WP_HTTP_Proxy` applies to the URL.
- Outcomes: 2xx is `delivered`. 429, 5xx, `dns_failure` and transport errors are `retry`. Everything else, including 3xx, is `failed`.

- [ ] **Step 1: Write failing tests**

```php
// UrlGuardTest
/** @dataProvider blocked_addresses  one address per IPv4 range above, plus ::, ::1, fc00::1, fe80::1, ff02::1, 2001:db8::1, 2002:a00:1::1, ::ffff:10.0.0.1, 64:ff9b::a00:1 */
public function test_blocked_address_is_rejected( string $ip ): void                  // 'blocked_address'
/** @dataProvider unusual_hosts  https://localhost./, https://LOCALHOST/, https://2130706433/, https://[::1]/, https://[::ffff:10.0.0.1]/ */
public function test_unusual_hosts_are_rejected( string $url ): void
public function test_mixed_public_and_private_dns_is_rejected(): void                  // 93.184.216.34 + 10.0.0.1
public function test_http_is_rejected(): void                                          // 'https_required'
public function test_url_with_credentials_is_rejected(): void                          // 'invalid_url'
public function test_localhost_http_allowed_only_with_wp_debug(): void
public function test_allowed_hosts_filter_is_exact_match(): void                       // 'hook.test' does not allow 'a.hook.test'
public function test_public_address_returns_ip_and_port(): void                        // 443 by default
// TransportTest
public function test_blocked_url_never_calls_wp_remote_post(): void
public function test_request_disables_redirects_and_caps_response(): void
public function test_redirect_response_is_failed(): void                               // 302 => failed
/** @dataProvider outcomes  200 delivered, 204 delivered, 400 failed, 410 failed, 429 retry, 500 retry, WP_Error retry */
public function test_outcome_classification( $response, string $outcome ): void
public function test_pin_action_is_removed_after_exception(): void
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter 'UrlGuardTest|TransportTest'`. Expected: FAIL, classes not found.
- [ ] **Step 3:** Implement both classes and add their `require_once` lines.
- [ ] **Step 4:** Re-run, then `make semgrep`. Expected: PASS with no new findings.
- [ ] **Step 5:** Document the rules and the proxy limitation in `security-model.md`. Commit and open PR 4.

### Task 7: Subscriptions, payload and signing

**Files:**
- Create: `src/Webhooks/Subscriptions.php`, `src/Webhooks/Payload.php`, `src/Webhooks/Signer.php`, matching tests in `tests/Unit/Webhooks/`, and `tests/fixtures/webhook-signature.json`
- Modify: `tests/Unit/Rest/V1/PublicSettingsAllowlistTest.php`
- Docs: `data-dictionary.md`, `config-reference.md`, `security-model.md`

**Interfaces:**
- Consumes: `Ticket::from_post()`, `Reply::from_comment()`.
- Produces:

```php
Subscriptions::EVENTS            // the eight names from #371, in that order
Subscriptions::all(): array                                  // includes secrets; server-side only
Subscriptions::find( string $id ): ?array
Subscriptions::create( string $label, string $url, array $events, bool $enabled ): array // array{subscription, secret}
Subscriptions::update( string $id, array $changes ): bool    // label, target_url, events, enabled only
Subscriptions::regenerate_secret( string $id ): string
Subscriptions::delete( string $id ): bool
Subscriptions::state( string $id ): array                    // array{last_delivery_at:int, failures:int, auto_paused:bool, ever_delivered:bool}
Subscriptions::record_success( string $id, bool $is_ping ): void
Subscriptions::record_failure( string $id ): bool            // true when this failure auto-paused it
Payload::build( string $event, string $delivery_id, int $occurred_at, array $data, array $changes = array() ): string
Payload::ticket_data( int $ticket_id, int $comment_id = 0 ): array
Signer::signature( string $body, string $secret, int $timestamp ): string
Signer::headers( string $event, string $delivery_id, string $subscription_id, string $body, string $secret, int $timestamp ): array
```

Values:
- Options: `swh_webhook_subscriptions` and `swh_webhook_state_{id}`, both `autoload` false. Threshold: `swh_webhook_pause_threshold`, default 20, range 1–1000.
- Subscription ID is a UUID. Secret is `swhs_` plus 40 random letters and digits. Label is 1–60 characters. At least one event is required.
- `record_*` does nothing if the subscription no longer exists. Enabling a subscription resets `failures` and `auto_paused`. A ping success sets `ever_delivered` but leaves `failures` alone.
- Body keys in order: `version` (`"1"`), `event`, `delivery_id`, `timestamp`, `data`, `changes`. Encode with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR`. Omit `changes` when empty.
- `ticket_data()` returns the REST ticket, plus `reply` when `$comment_id` is given.
- Signature: `'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret )`.

- [ ] **Step 1: Write failing tests**

```php
public function test_secret_is_returned_only_by_create_and_regenerate(): void
public function test_update_ignores_secret_and_unknown_keys(): void
public function test_unknown_event_is_rejected(): void
public function test_twentieth_consecutive_failure_auto_pauses(): void   // 19th returns false, 20th true
public function test_success_resets_failures(): void
public function test_record_failure_after_delete_creates_no_option(): void
public function test_body_round_trips_html_quotes_backslashes_and_emoji(): void  // <b>"C:\\tmp"</b> 🎉
public function test_signature_matches_fixture(): void
public function test_headers_match_spec(): void                          // all seven headers from #372
public function test_webhook_options_are_not_in_public_settings(): void
```

The fixture holds `secret`, `timestamp`, `body` and `signature`. Generate its signature with `openssl dgst -sha256 -hmac`, not with the code under test.

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter 'Webhooks|PublicSettingsAllowlistTest'`. Expected: the new tests FAIL.
- [ ] **Step 3:** Implement the three classes and add their `require_once` lines.
- [ ] **Step 4:** Re-run. Expected: PASS.
- [ ] **Step 5:** Update the docs, commit, and open PR 3.

### Task 8: Delivery storage and event capture

**Files:**
- Create: `src/Webhooks/Deliveries.php`, `src/Webhooks/Events.php`, and tests
- Modify: `includes/class-installer.php` (`swh_uninstall`), `admin/class-settings.php` (factory reset)
- Docs: `data-dictionary.md`, new `docs/internal/adr/0007-webhook-deliveries-as-posts.md`, ADR index

**Interfaces:**
- Consumes: Task 7.
- Produces:

```php
Deliveries::POST_TYPE = 'swh_webhook_delivery'   // exactly 20 characters, WordPress's limit
Deliveries::QUEUED = 'swh_queued', SENDING = 'swh_sending', DELIVERED = 'swh_delivered', FAILED = 'swh_failed'
Deliveries::enqueue( array $subscription, string $event, int $ticket_id, int $occurred_at, array $data, array $changes = array() ): int
Deliveries::due( int $now, int $limit ): array        // post IDs, earliest first
Deliveries::claim( int $id ): bool
Deliveries::reclaim_stale( int $now ): int
Deliveries::get( int $id ): ?array                    // subscription_id, event, delivery_id, body, attempts, next_attempt_at, code, duration_ms, error, status, ticket_id, created_at
Deliveries::finish( int $id, string $status, array $result ): void
Deliveries::reschedule( int $id, int $next_attempt_at, array $result ): void
Deliveries::for_subscription( string $subscription_id, int $limit = 100 ): array
Deliveries::fail_queued( string $subscription_id, string $reason ): void
Deliveries::delete_for_subscription( string $subscription_id ): void
Deliveries::delete_for_ticket( int $ticket_id ): void
Deliveries::delete_all(): void
Events::boot(): void
```

Rules:
- Register the post type and statuses as non-public, no UI, `show_in_rest` false, `can_export` false, `exclude_from_search` true, `supports` false.
- Store the body **base64-encoded** in `post_content`. Plain JSON would lose backslashes and could have its HTML stripped by WordPress on save.
- `claim()` is a single `UPDATE … SET post_status = 'swh_sending' WHERE ID = %d AND post_status = 'swh_queued'`. It succeeds only if one row changed, then adds one to the attempt count and clears the post cache. Counting at claim time is what bounds crash loops.
- `reclaim_stale()` returns deliveries in `sending` for over 300 seconds to the queue, or fails them with `interrupted` if they have used all six attempts.
- At 1,000 queued site-wide, `enqueue()` stores the delivery as failed with `queue_full` and fires `swh_webhook_failed`.
- `finish()` keeps the newest 100 finished deliveries per subscription.
- `before_delete_post` on a `helpdesk_ticket` calls `delete_for_ticket()`.
- `Events` listens at priority 20 to the eight hooks in the spec's table. Skip replies whose comment has `_is_internal_note = '1'` or `_swh_status_marker = '1'`. `changes` is `{status: {from, to}}` or `{assignee: {from, to}}`.
- Each listener returns before building a payload if nothing subscribes to the event, and catches `\Throwable`, logging only the event name and exception class.
- Uninstall and factory reset delete all deliveries, subscriptions and state options. Uninstall also clears `swh_webhook_dispatch` and the currently missed `swh_sla_check_event`.

- [ ] **Step 1: Write failing tests**

```php
public function test_post_type_name_fits_wordpress_limit(): void          // strlen <= 20
public function test_stored_body_is_byte_identical_after_reload(): void
public function test_second_claim_of_same_delivery_fails(): void
public function test_stale_delivery_on_last_attempt_fails_as_interrupted(): void
public function test_queue_full_records_failure_and_fires_hook(): void
public function test_trim_never_removes_queued_deliveries(): void
public function test_deleting_ticket_deletes_its_deliveries(): void
public function test_internal_note_enqueues_nothing(): void
public function test_status_marker_enqueues_nothing(): void
public function test_disabled_or_unsubscribed_enqueues_nothing(): void
public function test_listener_exception_does_not_escape(): void
/** @dataProvider all_eight_events */
public function test_hook_enqueues_expected_event( string $hook, array $args, string $event ): void
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter Webhooks`. Expected: the new tests FAIL.
- [ ] **Step 3:** Implement both classes, wire `Events::boot()`, and update uninstall and factory reset.
- [ ] **Step 4:** Re-run. Expected: PASS.
- [ ] **Step 5:** Write the ADR, update the docs, and commit.

### Task 9: Sending and retries

**Files:**
- Create: `src/Webhooks/Dispatcher.php`, `tests/Unit/Webhooks/DispatcherTest.php`
- Modify: `includes/class-installer.php` (`swh_deactivate`)
- Docs: `contract-cron.md`, `docs/hooks.md` (`swh_webhook_failed`), `docs/troubleshooting.md`

**Interfaces:**
- Consumes: Tasks 6–8.
- Produces:

```php
Dispatcher::HOOK = 'swh_webhook_dispatch'
Dispatcher::RETRY_DELAYS = array( 60, 300, 1800, 7200, 21600 )
Dispatcher::boot(): void            // cron schedule 'swh_every_minute', handler, admin_init sync
Dispatcher::sync_schedule(): void   // scheduled only while a subscription is enabled
Dispatcher::run(): void
Dispatcher::ping( string $subscription_id ): array       // array{outcome, code, duration_ms, error}
Dispatcher::redeliver( int $delivery_id ): int           // new delivery ID, or 0
Dispatcher::set_enabled( string $subscription_id, bool $enabled ): void
do_action( 'swh_webhook_failed', int $delivery_id, string $subscription_id, string $event, string $reason );
```

Rules:
- `run()` calls `reclaim_stale()`, then processes up to 50 due deliveries, starting none after 30 seconds have passed. Read the clock through a replaceable method so tests can control it.
- Sign at send time with the current secret and current time.
- After attempt *n* returns `retry`, reschedule with `RETRY_DELAYS[n - 1]`. After attempt 6, mark it failed.
- A final failure calls `record_failure()` and fires `swh_webhook_failed`. If that auto-pauses the subscription, call `fail_queued( $id, 'subscription_paused' )`, which does not fire the hook. Pausing manually through `set_enabled()` does the same.
- `ping()` stores a delivery with no ticket, sends it once without retrying, and never calls `record_failure()`. Its data is `site_url`, `plugin_version` and `message` = `Test delivery from Simple WP Helpdesk`.
- `redeliver()` copies `data` and `changes` into a new body with a new delivery ID and the original `timestamp`. It returns 0 if the subscription is missing or disabled.

- [ ] **Step 1: Write failing tests**

```php
public function test_retry_schedule_then_final_failure(): void   // +60, +300, +1800, +7200, +21600, then failed
public function test_retries_send_same_body_and_delivery_id_with_new_timestamp(): void
public function test_permanent_failure_is_not_retried(): void
public function test_auto_pause_fails_remaining_queue(): void
public function test_ping_failure_does_not_count_toward_pause(): void
public function test_redelivery_changes_only_delivery_id(): void
public function test_run_stops_starting_work_after_thirty_seconds(): void
public function test_delivery_for_deleted_subscription_is_not_sent(): void
public function test_schedule_exists_only_with_enabled_subscription(): void
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter DispatcherTest`. Expected: FAIL, class not found.
- [ ] **Step 3:** Implement, and clear the cron event in `swh_deactivate()`.
- [ ] **Step 4:** Run `make test-docker`. Expected: PASS.
- [ ] **Step 5:** In `contract-cron.md`, add the job and reword invariant 1, since this event is scheduled on demand. In `troubleshooting.md`, explain setting up a system cron. Commit and open PR 5.

### Task 10: Management UI and test ping

Use `ui-ux-pro-max` for this task, as the release process requires.

**Files:**
- Create: `src/Admin/WebhooksAjax.php`, `admin/class-webhooks-ui.php`, `assets/swh-webhooks.js`, `assets/swh-webhooks.css`, `tests/Unit/Admin/WebhooksAjaxTest.php`
- Modify: `admin/class-settings.php` (render the section; remove the outbound webhooks "Coming soon" line and the outdated tab intro), `simple-wp-helpdesk.php`
- Docs: `contract-settings.md`, `component-inventory.md`, `accessibility.md`, `i18n.md`, `docs/configuration.md`

**Interfaces:**
- Consumes: `Subscriptions`, `Dispatcher::ping()`, `Dispatcher::set_enabled()`, `Dispatcher::sync_schedule()`, `Deliveries::delete_for_subscription()`.
- Produces: AJAX actions `swh_webhook_save`, `swh_webhook_delete`, `swh_webhook_regenerate`, `swh_webhook_ping` and `swh_webhook_threshold`. All require nonce action `swh_webhooks` in field `_nonce`, plus `manage_options`. Errors use the API Keys envelope `{ code, message[, field] }`.

Rules:
- Follow the API Keys section: inputs carry a separate `form` attribute so they cannot block the main settings form, and the secret uses the existing shown-once modal with focus returned on close.
- `swh_webhook_save` runs `UrlGuard::check()` and returns a field error on `target_url`, except that `dns_failure` only warns. It then pings and returns the result. A failed ping still saves.
- Row status shows one of: Enabled, Paused, Auto-paused, Never delivered. Never rely on colour alone.
- Delete and regenerate ask for confirmation in an in-page modal, not a browser dialog.

- [ ] **Step 1: Write failing tests**

```php
public function test_every_action_rejects_bad_nonce(): void
public function test_every_action_requires_manage_options(): void
public function test_save_rejects_private_address_with_field_error(): void   // field 'target_url'
public function test_failed_ping_still_saves(): void
public function test_secret_only_in_create_and_regenerate_responses(): void
public function test_rendered_section_contains_no_secret(): void
public function test_delete_removes_deliveries_and_syncs_schedule(): void
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter WebhooksAjaxTest`. Expected: FAIL.
- [ ] **Step 3:** Implement the endpoints, markup, script and styles.
- [ ] **Step 4:** Re-run. Expected: PASS.
- [ ] **Step 5:** Check in a browser: keyboard-only use, focus return, 200% zoom, dark mode, violet theme, and an empty list using `.swh-empty-state`.
- [ ] **Step 6:** Update the docs, commit, and open PR 6.

### Task 11: Delivery log and redeliver

**Files:**
- Modify: `src/Admin/WebhooksAjax.php`, `admin/class-webhooks-ui.php`, `assets/swh-webhooks.js`, `assets/swh-webhooks.css`, `tests/Unit/Admin/WebhooksAjaxTest.php`
- Docs: `contract-settings.md`, `performance-baseline.md`

**Interfaces:**
- Consumes: `Deliveries::for_subscription()`, `Dispatcher::redeliver()`, `SWH\Rest\RateLimiter::check( string $bucket_key, int $limit ): array`.
- Produces: AJAX actions `swh_webhook_log` and `swh_webhook_redeliver`, with the same gate as Task 10.

Columns: time, event, delivery ID, status, response code, attempts, duration, next retry. The response never includes the payload. The redeliver limit is 10 per 60 seconds, with bucket key `swh_rl_wh_redeliver_{user_id}`; reject when `allowed` is false.

- [ ] **Step 1: Write failing tests**

```php
public function test_log_response_omits_payload_body(): void
public function test_log_returns_at_most_100_rows_newest_first(): void
public function test_eleventh_redeliver_in_a_minute_is_rejected(): void   // HTTP 429
public function test_redeliver_to_paused_subscription_returns_error(): void
```

- [ ] **Step 2:** Run `vendor/bin/phpunit --filter WebhooksAjaxTest`. Expected: the new tests FAIL.
- [ ] **Step 3:** Implement. Prime post meta in one query. Load the log when its panel opens.
- [ ] **Step 4:** Re-run. Expected: PASS.
- [ ] **Step 5:** Measure the log endpoint with 100 rows in the Docker stack, with nothing else running. Target: under 200 ms. Record the result in `performance-baseline.md`.
- [ ] **Step 6:** Commit and open PR 7.

### Task 12: Playwright coverage

**Files:**
- Create: `docker/webhook-receiver/router.php`, `docker/webhook-allowed-hosts.php`, `testing/scripts/webhook_helpers.py`
- Modify: `docker-compose.test.yml`, `Makefile` (`e2e-docker` starts the new service), `.github/workflows/e2e.yml` (add the service to its `up -d` list), `testing/scripts/test_helpdesk_pw.py`
- Docs: `testing-guide.md`, `extended-test-plan.md`, `visual-regression-suite.md`

**Interfaces:**
- Receiver: service `webhook-receiver`, running `php -S 0.0.0.0:8090`. `POST /hook` records the raw body and headers and returns the next scripted code, default 200. `/control/script`, `/control/requests` and `/control/reset` manage it. Publish its port on `127.0.0.1` only.
- The mu-plugin adds only `webhook-receiver` to `swh_webhook_allowed_hosts`.
- Helpers: `reset_receiver()`, `script_responses(codes)`, `received()`, `make_due(wpcli)`, `run_dispatch(wpcli)`. `make_due` moves queued deliveries to now, so no test waits for a real delay.

| Section | Asserts |
|---|---|
| `test_83_webhooks_crud` | Create, edit, pause, delete; secret shown once; delete confirmation; ping appears in log; page works by keyboard |
| `test_84_webhooks_signing` | Signature verified independently in Python; headers; payload for form, REST and admin tickets; internal note not received |
| `test_85_webhooks_retry` | 500, 500, 200 is delivered on attempt 3 with the same delivery ID; six 500s end as failed; redeliver arrives with a new ID |
| `test_86_webhooks_ssrf` | `http://127.0.0.1/`, `http://169.254.169.254/` and `http://10.0.0.1/`, plus their `https` forms, show an explicit error; the receiver logs nothing; a 302 to the receiver is not followed |

- [ ] **Step 1:** Add the service, mu-plugin and helpers. Mark the sections to skip when the receiver is unavailable, such as SSH mode.
- [ ] **Step 2:** Write the four sections.
- [ ] **Step 3:** Run `make e2e-docker` three times, one after another. Expected: all sections pass each time.
- [ ] **Step 4:** Update the docs, commit, and open PR 8.

### Task 13: Receiver guide and release preparation

**Files:**
- Create: `docs/developer/webhooks.md`, `tests/webhook-examples/{verify.php,verify.mjs,verify.py}`, `releases/v4.2.0/`
- Modify: `.github/workflows/php-tests.yml` (run the three examples against `tests/fixtures/webhook-signature.json`), version strings, and the docs below

- [ ] **Step 1:** Write the guide with the eight sections in #377. State plainly that order is not guaranteed, that receivers should drop repeated delivery IDs, that regenerating a secret affects queued retries, and that quiet sites need a system cron.
- [ ] **Step 2:** Embed the three example files in the guide verbatim. Each reads a body, timestamp, secret and signature, applies a 5-minute tolerance with a replaceable clock, and exits 0 only when valid. CI also checks that each rejects a changed body.
- [ ] **Step 3:** Link the guide from the Webhooks section heading.
- [ ] **Step 4:** Bump 4.1.1 to 4.2.0 in `simple-wp-helpdesk.php` (header and `SWH_VERSION`), `readme.txt`, `docs/openapi.yaml` (then sync), `README.md` and `CLAUDE.md`.
- [ ] **Step 5:** Update `CHANGELOG.md`, `SECURITY.md`, `docs/index.md`, `docs/security.md`, `roadmap.md`, `release_v4.x.x_roadmap.md`, `glossary.md`, `design-document.md` (module map, and a new invariant: webhook deliveries go only through `Deliveries::enqueue()` and `Transport::send()`), and the docs index. Regenerate the `.pot` file.
- [ ] **Step 6:** Run `make test-docker && make e2e-docker`. Expected: both pass. Open PR 9.

## Release gates

1. **Release branch to `dev`:** all tasks merged, bundle built, docs and tests reviewed. **Sean approves.**
2. **`dev` to `main`:** deploy the candidate to the dev site, run the extended and visual regression suites, and send a real signed webhook to a public HTTPS endpoint. **Sean approves.**
3. **Tag `v4.2.0`:** **Sean approves.** Then close the milestone and move this plan to `docs/internal/archive/`.
