# Test Coverage Matrix

**Audience:** plugin contributors. **Status:** living document — update in every PR that adds, changes, or removes covered surface.

This matrix is the **definition of done** for testing. Every functional surface in the plugin appears on one axis; every test layer appears on the other. A cell is `✓` (test exists), `R` (red — gap), `N/A` (not applicable with reason), or `P` (partial — exists but inadequate).

It replaces the implicit "we have some tests" answer with an auditable one. A PR that adds or modifies a feature must leave its row all-green (or explicitly N/A with rationale).

## Why this exists

v4.0.0 shipped with 23+ bugs that the existing suite missed across portal, inbox, drawer, REST, email, settings, and reports. The post-mortem (`archive/v3.7.0-discovery.md` and session notes) found three root causes:

1. **Selector-coupled E2E** — tests asserted DOM shape, so UI changes "fixed" the test instead of failing it (test_59, test_69, test_70, test_71 all updated reactively during v4.0.0).
2. **No invariant guards** — the hot invariants in `design-document.md` (status mutator, mail dispatcher, `hash_equals` token compare, portal URL ordering, rate-limit key shape, comment isolation) had zero tests.
3. **Happy-path-only assertions** — error shapes (the 409 envelope), case sensitivity (`Closed` vs `closed`), and stubs (CSAT) escaped because the suite never asserted them.

This matrix prevents that pattern from recurring by making every gap explicit and every "done" claim verifiable.

## The five layers

| Layer | Purpose | Tooling | Location |
|---|---|---|---|
| **L1 — Invariants** | Pin every load-bearing rule from `design-document.md` as an executable assertion. Catches "someone bypassed the contract" bugs. | PHPUnit + grep/AST helpers | `tests/Unit/Invariants/` (new) |
| **L2 — REST/AJAX contracts** | Assert status code AND JSON envelope for every endpoint × every error/success path. **Two sub-layers:** (a) PR 2 ships envelope-shape assertions at the mocked-WP layer (fast feedback, catches v4.0.0-class response-shape regressions); (b) PR 7 adds the `wp-phpunit` integration harness for route dispatch, `permission_callback` enforcement, real auth, and concurrent-write paths that mocks can't model. | PHPUnit + WP-Mock (mocked); PHPUnit + `wp-phpunit` (integration) | `tests/Unit/Rest/Contracts/` (PR 2); `tests/Integration/Rest/`, `tests/Integration/Ajax/` (PR 7) |
| **L3 — Domain** | State transitions, side effects, guard conditions, normalization. Table-driven where possible. No mocking the function under test. | PHPUnit + WP-Mock (or wp-phpunit for DB-touching tests) | `tests/Unit/` (expand) |
| **L4 — Behavior E2E** | User-visible outcomes asserted via semantic selectors (`getByRole`, `getByLabel`, `getByText`). Banned: CSS-class selectors except where genuinely non-semantic. | Playwright | `testing/scripts/` (rewrite by feature) |
| **L5 — Visual regression** | Pixel-diff baselines for critical surfaces × theme variants. Auto-runs on PR, human-approves baseline updates. | Playwright `toHaveScreenshot()` | `testing/visual/` (new) |

## How to read a cell

- **`✓`** — Test exists, covers happy + at least one failure mode, asserts both observable side effect and (where applicable) the documented contract shape.
- **`P`** — Partial: a test touches this surface but does not meet the bar above (e.g. asserts only happy path, only DOM existence, or mocks the unit under test).
- **`R`** — Red: no test. Backlog candidate.
- **`N/A — <reason>`** — Genuinely not applicable. Reason is required (e.g. "cron job, no UI" → N/A for L5).

---

## The matrix

Numbers in parentheses link to detailed gap notes in the next section. Existing test references use class names from `tests/Unit/` or test-IDs from `testing/scripts/test_helpdesk_pw.py`.

### Tier 1 — data loss, security, money

| Feature | L1 Invariant | L2 REST/AJAX | L3 Domain | L4 E2E | L5 Visual |
|---|---|---|---|---|---|
| Status lifecycle (`swh_set_ticket_status`, status mutator invariant) | ✓ `StatusMutatorInvariantTest` | ✓ `TicketControllerTest`, `BulkControllerTest` (happy only — P for error envelope) | P `HelpersTest` (basic) | P test_06, test_10, test_08 (selector-coupled) | N/A — covered by drawer L5 |
| Direct `_ticket_status` writes (allow-list) | ✓ `StatusMutatorInvariantTest` | N/A | N/A | N/A | N/A |
| Portal token comparison (`hash_equals` invariant) | ✓ `TokenComparisonInvariantTest` | ✓ inbound-email path covered indirectly | P test_24 (token expiration) | P test_24 | N/A |
| Inbound-email bearer auth (`hash_equals`) | ✓ `TokenComparisonInvariantTest` | ✓ `InboundEmailTest` | ✓ `InboundEmailTest` | R (4) | N/A |
| File proxy auth (token OR cap, expiration check, path traversal guard) | ✓ `FileProxyInvariantTest` | R (6) | ✓ `FileAccessTest` (own, reply, another ticket's, internal note, trashed/spam/pending reply, expired, wrong token, merged and chained, name reuse, a merged reply file refused to a token when its chain ticket is marked by retention (#619), damaged data, sibling folder with the same prefix, symlink out of the folder, no-store headers); `FileAccessTest::test_a_client_never_gets_the_label_of_an_internal_note_with_the_same_base_name`, `test_a_label_belongs_to_the_file_in_the_plugin_folder_not_to_the_same_base_name_elsewhere` | ✓ test_23 (own file opens, another ticket's file is 404, response sends no-store), test_43 (merged ticket's old link opens the moved file) | N/A |
| File upload validation (mime, size, count, double-extension, SVG) | R | N/A | P `TicketTest` (size+count only — R for mime exhaustion, SVG, double-extension), `UploadNamingTest` (random suffix, distinct names, original name kept, 255-byte limit), `FileAccessTest` (a deleted name is not issued again) | P test_23 (stored name has the suffix) | N/A |
| Anti-spam — honeypot | R | N/A | ✓ `AntispamTest` (3 cases: legit + bot-fills + lookup-forms) | P test_16 | N/A |
| Anti-spam — reCAPTCHA v2 + Enterprise | R | N/A | ✓ `AntispamTest` (8 cases: v2 happy/fail/non-JSON/skipped, Enterprise missing-creds/below-threshold/above-threshold/invalid-token), `SubmissionFormCaptchaTest` (new ticket form), `PortalReplyPathsTest` (portal replies need none) | R | N/A |
| Anti-spam — Turnstile | R | N/A | ✓ `AntispamTest` (3 cases: success/fail/non-JSON fail-closed), `SubmissionFormCaptchaTest` (new ticket form), `PortalReplyPathsTest` (portal replies need none) | R | N/A |
| Capabilities — administrator | N/A — WP built-in | ✓ implicit via REST tests | N/A | P test_11 | N/A |
| Capabilities — technician (default) | R (8) | P REST tests assume tech | ✓ `CapabilityMatrixTest` (REST permissions_check: missing edit_posts → false, admin pass, list endpoints skip per-ticket check) | P test_07 | N/A |
| Capabilities — technician (restricted to assigned) | R (8) | ✓ `CapabilityMatrixTest` (per-ticket edit_post rejection — load-bearing) | ✓ `CapabilityMatrixTest` (5 cases: setting off, non-tech, tech-assigned, tech-not-assigned 403, wrong post type) | P test_21 | N/A |
| Capabilities — subscriber blocked | N/A | ✓ permission_callback | N/A | ✓ test_26 | N/A |
| Outbound webhook SSRF guard (`UrlGuard`: URL forms, address ranges, exemptions) | N/A | N/A — no endpoint yet | ✓ `UrlGuardTest` (both edges of every blocked range, as DNS result and as literal) | ✓ section 86 (`http` and `https` forms of 127.0.0.1, 169.254.169.254 and 10.0.0.1 each show an error on the URL field, nothing is stored, the receiver logs nothing) | N/A |
| Outbound webhook transport (`Transport`: pin, limits, outcomes) | N/A | N/A — no endpoint yet | ✓ `TransportTest` (through `WebhookHttpHarness`, no network) | P — sections 84–86 send real requests (seven headers, retries on 500, a 302 answer fails the delivery and is not followed); the address pin, response size cap and timeout have no browser test | N/A |
| Rate limiting — per-action keys (`portal_close_`, `portal_reopen_`, `portal_reply_` + id) | ✓ `RateLimitKeyInvariantTest` | R (boundary test 0/N/N+1) | ✓ `RateLimitTest` (1st-call/2nd-call/different-action/different-ticket/expired-lock/release), `PortalReplyPathsTest` (lock after success, refusal and failed save) | P test_27, test_72 (second reply within 30 s) | N/A |
| Comment isolation — `comment_type='helpdesk_reply'` & `_is_internal_note` filtered from frontend | ✓ `CommentIsolationInvariantTest` | N/A | R | R (11) | R (drawer L5 should snapshot with note hidden) |
| Migration v3→v4 settings schema | N/A | N/A | ✓ `SettingsMigrationTest` (own `swh_settings_version`; a site already at db 4.1.0 is marked, not re-run), `SwhGetOptionTest` | R (12) | N/A |
| Migration: comment_type_v2, tech_caps_v2 | N/A | N/A | ✓ `InstallerUpgradeTest` (flags are flat options, run once; missing hourly events scheduled by the upgrade routine; assignee step runs once for a site past 4.0.2; db version held back when scheduling fails), ✓ `LabelRepairTest` (one-time repair of stored status and priority labels), P `LifecycleActionsTest` (activation only) | R | N/A |
| Ticket merge | R (13) | R (no REST yet — AJAX `swh_merge_ticket`) | ✓ `MergeTicketsTest` (grants for moved files, 7 base cases: invalid source, wrong type, happy path with comment move + attachment merge + cross-ref notes + source close, notes internal with no version bump and the target version raised once, failed attachment move, empty source preserves target, missing target) | P test_43 | R |
| Optimistic locking (`TicketVersion::check`, 409 envelope) | R (14) | ✓ `TicketControllerContractTest` (409 envelope + `current.version` shape) | ✓ `TicketVersionTest` (`claim()` compare-and-set since v4.2.2; `check()` only for an empty PATCH), ✓ the two-writer tests in `TicketsControllerTest`, `DrawerPatchVersionTest`, `TicketControllerTest` (reply) and `BulkControllerStateTest` | ✓ section 77 (two parallel PATCHes, one `expected_version`: one 200, one 409) | N/A |

### Tier 2 — user-facing breakage

| Feature | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Ticket create — admin | N/A | R (no admin-create REST) | ✓ `LifecycleActionsTest` (event once, email only with the checkbox, REST ticket without UID, no nonce, auto-draft) | P test_06 | R (drawer) |
| Ticket create — frontend shortcode | N/A | N/A | ✓ `LifecycleActionsTest` (event once with the form's data, form page URL kept) | ✓ test_03 | R |
| Ticket create — email-to-ticket | N/A | ✓ `InboundEmailTest` (REST) | ✓ `InboundEmailTest` | R (14) | N/A |
| Ticket create — REST | N/A | ✓ `TicketsControllerTest` (201, defaults, event once with UID and portal link, rollback fires nothing and leaves no meta) | N/A | N/A | N/A |
| Reply — admin via drawer | ✓ `ReplyInsertInvariantTest` | ✓ `TicketControllerTest` (200, `empty_reply` 400, `comment_insert_failed` 500, `resolve_failed` 200 with `resolve_error` when the reply was saved and 500 when it was not), `SettingsNoticesTest` (label collision refused), `TicketControllerContractTest` (404/409) | ✓ `TicketControllerTest` (event, files, resolve, internal note, emails) | ✓ test_66 (reply + resolve → auto-close, error cleared after a resend, resolve failure reconciles), test_67 (overlapping saves keep an earlier error) | R |
| Reply — portal | ✓ `ReplyInsertInvariantTest` | N/A (portal posts to admin-post.php) | ✓ `PortalReplyPathsTest` (classic + v2: refusals, failed save, resend, email limit) | P test_08, test_72 (attachment in admin thread, unsaved reply shows an error, stalled reply gives a way out) | R |
| Reply — inbound email | R (15) | ✓ `InboundEmailTest` | ✓ `InboundEmailTest` | R | N/A |
| Internal note | R (10) | P `TicketControllerTest` | ✓ `TicketControllerTest` (no email, marked before the event) | P test_06 | R (drawer must hide for portal screenshot) |
| Assign / reassign / unassign | R (16) | P `TicketControllerTest` | R | P test_06, test_21 | R |
| Bulk actions — status change | N/A | ✓ `BulkControllerContractTest` (400/200 envelopes, conflict shape) | ✓ `BulkControllerTest`, ✓ `BulkControllerStateTest` (stored value is the configured label; close uses the closed status; invalid value is reported) | ✓ test_20, ✓ test_69 (Close stores the configured closed status; a database error is named in the notice) | R |
| Bulk actions — assign, delete | N/A | P `BulkControllerTest`, ✓ `BulkControllerStateTest` (assign, priority) | P | R | R |
| Delete / trash / restore | N/A | N/A (WP default REST) | R | R | N/A |
| Auto-close (cron `swh_autoclose_event`) | R | N/A | ✓ `CronTest` (3 cases: days=0 kill switch, lock-held short-circuit, lock acquire+release) | P test_66 (drawer-resolved ticket closes) | N/A — cron |
| SLA tracking + breach digest (cron `swh_sla_check_event`, `swh_sla_breached` hook) | R | N/A | ✓ `CronTest` (3 cases: both-thresholds-disabled kill, lock-held, warn-only proceeds), ✓ `SlaCheckTest` (UTC column, oldest first, separate breach and warning queries, warn >= breach skips warnings, unstored breach is not announced and is retried, breached ticket is skipped), ✓ `SettingsNoticesTest` (SLA order notice) | R | N/A |
| Retention — tickets (cron) | R | N/A | ✓ `CronTest` (3 cases: days=0 kill, lock-held, lock-key distinctness), `DataDeletionTest` (every status, recent replies, UTC age, database errors, a reply that arrives during the delete) | R | N/A |
| Retention — attachments (cron) | R | N/A | ✓ `CronTest` (2 cases: days=0 kill, lock-held), `DataDeletionTest` (every status, reply files and their age, shared and Media Library files, reply text unchanged, a file that cannot be deleted keeps its reference, a parked row lists only the files still on disk so a freed name is not reachable by the old token) | R | N/A |
| Portal — token link entry (valid/expired/revoked/mismatched) | ✓ (via L1 token invariant) | N/A | P | P test_05, test_24 | R |
| Portal — logged-in entry (`my-tickets`) | N/A | N/A | R | P test_34 | R |
| Portal — close | ✓ `ReplyInsertInvariantTest` | N/A | ✓ `PortalReplyPathsTest` | P test_10 | R |
| Portal — reopen | ✓ `ReplyInsertInvariantTest` | N/A | ✓ `PortalReplyPathsTest` | P test_10 | R |
| Portal — attachment upload | R | N/A | P `TicketTest`, `PortalReplyPathsTest` (refused files, clean-up) | P test_23, test_72 (file without text) | R |
| Portal — CSAT submission | R | ✓ AJAX `swh_submit_csat` covered? confirm | ✓ `CsatAjaxTest` (7 cases: nonce, rating bounds, ticket existence, post type, non-closed guard, valid path + hook fires) | P test_33 | R |
| Portal — guest lookup | N/A | N/A | R | ✓ test_35 | R |
| Email — `swh_send_email` template parser, `{if}` blocks, HTML wrapper | ✓ `MailDispatcherInvariantTest` (dispatcher pinning) | N/A | ✓ `EmailTest`, `EmailWrapperTest`, `MailerTest` | R | N/A |
| Email — each of 16 transactional templates renders & dispatches | ✓ `EmailTriggerInvariantTest` (4 cases: subject/body pair shape per call site, every used stem documented, every documented stem has a call site, no dynamic keys) | N/A | P `EmailTest` (template parser only — per-trigger dispatch covered by invariant above) | R (20) | N/A |
| Email — inbound parsing (reply detection, attachment extraction, signature stripping) | R | ✓ `InboundEmailTest` (REST) | ✓ `InboundEmailTest` | R | N/A |
| Inbox — default view per role | R (21) | ✓ `InboxControllerTest` | P | P test_12 | ✓ (light + dark snapshot needed) |
| Inbox — filters (status/assignee/tag/priority/date) | N/A | P `InboxControllerTest` | R | P test_12, test_22, test_37 | R |
| Inbox — search (free-text, ID, requester) | N/A | P `InboxControllerTest` | R | P test_22 | R |
| Inbox — saved/personal views (CRUD + scope) | N/A | ✓ `ViewsControllerContractTest` (403/404/201/200/deleted envelopes) | ✓ `ViewsRepositoryTest` | P test_70 (selector) | R |
| Inbox — pagination | N/A | P `InboxControllerTest` | R | R | R |
| Inbox — Cmd+K palette (nav, ID lookup, action invocation) | N/A | P `PaletteControllerTest` (suggest only) | R | R (22) | R |
| Inbox — deep-link hash routing | N/A | N/A | R | R | N/A |
| Drawer — open from row click / keyboard / deep link | N/A | N/A | N/A | P test_69 (selector-coupled, **rewrite first**) | R |
| Drawer — field edits, status, assign, reply | R (15, 16) | P `TicketControllerTest` | R | P test_06, test_69 | R (each status state) |
| Drawer — attachments view/download | N/A | R | R | P test_23 | R |
| Drawer — history/audit trail | N/A | R | R | R | R |
| Drawer — merge UI | R (13) | R | R | P test_43 | R |

### Tier 3 — quality of life

| Feature | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Settings — read/write each setting (62 keys × 7 groups) | N/A | N/A | P `SwhGetOptionTest` (option reading) | P test_18 (persistence smoke) | P (each tab snapshot) |
| Settings — validation on bad input | R (23) | N/A | R | R | R |
| Settings — defaults on fresh install | N/A | N/A | ✓ `LifecycleActionsTest` (option seeding) | R | N/A |
| Scripts and styles come from the plugin, except CAPTCHA widgets | ✓ `ScriptOriginInvariantTest` | N/A | N/A | P test_46 (status chart with other hosts blocked) | N/A |
| Reports — Status Breakdown | N/A | N/A | ✓ `ReportingTest` | R | R |
| Reports — Avg Resolution Time | N/A | N/A | ✓ `ReportingTest` | R | R |
| Reports — Weekly Trend | N/A | N/A | ✓ `ReportingTest` | R | R |
| Reports — First Response Time | N/A | N/A | P | ✓ test_40 | R |
| Reports — KPI cards | N/A | N/A | P | R | R |
| Reports — prior comparison (shift / YTD) | N/A | N/A | ✓ `PeriodComparisonTest` | R | R |
| Reports — date-range picker + drill-down | N/A | N/A | R | R | R |
| Dark mode — light/dark/auto across every screen | N/A | N/A | ✓ `VioletThemeTest` (toggle) | P test_59 (selector-coupled) | R (per-screen baselines × 3 themes) |
| Shortcodes — `[submit_ticket]` attrs (`category`, `priority`, `status`, `lookup`) | N/A | N/A | R | ✓ test_36, test_39 | R |
| Shortcodes — `[helpdesk_portal]` | N/A | N/A | R | P test_05 | R |
| Tags / categories / priorities — CRUD + filter | N/A | N/A | R | P test_42, test_37 | R |
| Canned responses | N/A | N/A | R | P test_19 | R |
| Ticket templates (pre-fill) | N/A | N/A | R | ✓ test_39 | R |
| Watchers / CCs | N/A | N/A | R | P test_41 | N/A |
| Humanized timestamps | N/A | N/A | R | ✓ test_29 | N/A |
| Test-email button (AJAX `swh_send_test_email`) | N/A | ✓ AJAX covered? confirm — likely R | R | R | N/A |
| XSS escaping (tickets, replies, settings) | R (24) | R | R | P test_25 | N/A |
| Accessibility — keyboard nav, landmarks, focus, contrast | N/A | N/A | N/A | P test_14 (single sweep — should be per-screen) | N/A |

### Tier 4 — rarely exercised

| Feature | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Multisite activation | N/A | N/A | R | R | N/A |
| Auto-updater (plugin-update-checker) | N/A | N/A | R | R | N/A |
| Outbound webhooks — subscriptions, secrets, auto-pause, state | N/A | N/A | ✓ `SubscriptionsTest` (secret shown once, validation, corrupt options, autoload off, no recreate after delete, auto-pause at the threshold, delivery results never write the subscriptions option, stale-cache races, compare-and-set writes: a secret regenerated during a label save survives, two creates at once keep both, two failures at once count two, a ping success keeps a pause stored meanwhile, a resume and a failure at once, 5 lost tries and a database error report failure without a retry; a coercible entry with string `enabled`/`created_at` or an upper-case ID is listed and repaired on save, one that cannot be coerced is kept untouched), `DispatcherTest` (a result for a URL the webhook no longer has is not counted), `UninstallTest`, `FactoryResetTest` (webhook options removed; a factory reset reports `reset_incomplete` and an uninstall stops when webhook data is left), `purge_all()` returns false for a left option, a failed name query or a failed count; `SubscriptionsTest::test_create_succeeds_when_the_option_row_holds_an_empty_string` | P — section 83 (create, edit, pause, resume, delete; secret shown once and absent from the page after; an edit sends only changed fields so a URL changed meanwhile survives; focus lands on Try again after an unusable log answer; a failed copy is announced); auto-pause after repeated failures has no browser test | N/A |
| Outbound webhooks — event body, ticket data, signing | N/A | N/A | ✓ `PayloadTest` (round trip, determinism, internal notes never returned, ping), `SignerTest` (openssl fixture, seven headers) | ✓ section 84 (signature recomputed in Python from the raw body, seven headers, payload from form, REST and admin tickets, no internal note in any body) | N/A |
| Outbound webhooks — delivery storage, claims, limits, cleanup | N/A | N/A | ✓ `DeliveriesTest` (real SQL on SQLite: byte-identical body, one claim per delivery, stale reclaim, late results, trim, queue limit, deletion, database errors on every read and write, a deleted ticket's delivery is never sent), `UninstallTest`, `FactoryResetTest`; `DeliveriesTest::test_fail_queued_leaves_the_status_alone_when_the_missing_reason_row_could_not_be_added`, `test_a_failed_orphan_sweep_is_logged_by_code_and_retried` | P — section 85 (a resend whose answer is lost says to check the log; delivered after 3 attempts, failed after 6, deleting a webhook removes its deliveries in 83); claims, the 1,000 queue limit, trimming and stale reclaim have no browser test | N/A |
| Outbound webhooks — event capture at the end of the request | ✓ `PublicHookContractInvariantTest` (`swh_webhook_failed`) | N/A | ✓ `EventsTest` (all eight events, internal notes, status lines, order, rollback, pausing, exceptions, ticket deletion) | P — section 84 (`ticket.created` from form, REST and admin; `ticket.replied` from REST and admin; internal notes never sent); the other six events are not asserted in a browser | N/A |
| Outbound webhooks — sending, retries, auto-pause, ping, redelivery, cron event | N/A | N/A | ✓ `DispatcherTest` (retry times with a replaced clock, same body and ID on retries, time budget, overlapping runs, changes during a run, slow receivers last, redelivery into a full queue, nothing sent from before a pause, database errors, ping sent once, byte-identical redelivery, schedule) | P — sections 83 and 85 (ping, 500 500 200, six 500s, resend with a new ID; cron driven through WP-CLI helpers); auto-pause and the schedule of the cron event have no browser test | N/A |
| Outbound webhooks — management screen and test ping | N/A | ✓ `WebhooksAjaxTest` (bad nonce and missing capability on every action with nothing written or sent, field errors, `{ code, message, field }` envelope, 403/404/500 paths) | ✓ `WebhooksAjaxTest` (private and non-HTTPS URL refused, DNS failure only warns, failed test still saves, secret only in create and regenerate responses and never in the page or the log, enable and pause only through `set_enabled()`, auto-paused webhook not resumed by a form save, delete removes the log and syncs the cron event, save/enable/delete/regenerate/threshold write failures, delete warns `log_not_cleared` when the log cannot be cleared, a pause warns `queue_cleanup_pending`, an unreadable log is a 500 `swh_webhook_log_failed`, the four statuses, every ping error as a sentence) | ✓ section 83 (create by keyboard, edit, pause, resume, delete with confirmation, secret dialog, ping in the log), section 86 (URL errors) | N/A |
| Outbound webhooks — delivery log and resend | N/A | ✓ `WebhooksAjaxTest` (bad nonce and missing capability on both new actions with nothing stored or sent, `{ code, message }` envelope, 400/404/409/429/500/503 paths, a field sent as an array) | ✓ `WebhooksAjaxTest` (log has the listed fields only and no body, header, secret or URL; newest 100 first; site time zone; next retry only when queued; every error code as a sentence and an unknown one as it is; resend stores a copy with a new delivery ID and sends nothing; refuses ping, queued, sending, paused and another webhook's delivery with nothing stored; the 11th resend in a minute is a 429; refused resends use no allowance; a full queue is reported as such) | ✓ section 85 (log of delivered and failed, Resend with a new ID, Resend result kept when the log reload fails) and 83 (ping in the log); the resend rate limit has no browser test | N/A |
| Outbound webhooks — receiver guide and signature examples | N/A | N/A | ✓ `ReceiverGuideTest` (guide embeds `tests/webhook-examples/*` word for word; every sample payload is what `Payload` builds; no sample holds an internal note) | N/A — runs outside a browser; CI runs `verify.php`, `verify.mjs` and `verify.py` against `tests/fixtures/webhook-signature.json` (valid, changed body, changed timestamp, old and future timestamp, wrong secret, missing and malformed signatures) | N/A |
| Webhook secrets never in public settings | ✓ `PublicSettingsAllowlistTest::test_webhook_options_are_not_in_public_settings` | N/A | N/A | N/A | N/A |
| Uninstall — option cleanup honors `swh_delete_on_uninstall` | N/A | N/A | ✓ `DataDeletionTest` (folder guards follow what is left on disk; grouped switch outlives the flat one) | R | N/A |
| Danger zone — client delete, purge, factory reset | N/A | N/A — no REST route | ✓ `DataDeletionTest` (every status, exact address, other post types kept, defaults restored, database errors, files left, unreadable settings) | P test_28 (client delete of a trashed ticket) | N/A — no visual change |
| Public hooks (`swh_ticket_*`, `swh_csat_submitted`, `swh_sla_breached`) fire with documented payloads | ✓ `PublicHookContractInvariantTest` (presence + typo guards) | N/A | P `LifecycleActionsTest` (lifecycle subset only) | R | N/A |
| Public filters (`swh_ticket_priorities`, `swh_ticket_statuses`, `swh_sla_open_statuses`) honor return values | R (25) | N/A | R | R | N/A |
| i18n — string extraction, RTL render | N/A | N/A | R | R | R (RTL snapshot of inbox + drawer + portal) |
| Deprecated v3 filters still emit notice | N/A | N/A | ✓ `DeprecationHelpersTest`, `Pre30FiltersDeprecatedTest` | R | N/A |

---

## Gap notes

Numbered to match parenthesised refs above. Each is a concrete test to write.

1. **Status mutator invariant.** Static/grep test: assert no file outside `includes/helpers.php` and `frontend/class-shortcode.php:239` (initial-create allow-list) contains `update_post_meta(...,\s*['"]_ticket_status['"]`. Implementation: PHPUnit case that scans `simple-wp-helpdesk/` source files with a regex and asserts the match set equals the allow-list.

2. **Status-write allow-list.** Single test that pins the allow-list explicitly: `class-shortcode.php:239` (and any future entry must be added here, forcing PR-time discussion).

3. **Token comparison invariant.** Assert every comparison of `_ticket_token`, `_inbound_webhook_secret`, or `swh_inbound_secret` in source uses `hash_equals(`, never `==` or `===`. Add second test that pinpoints the known call sites (`class-portal.php:65,96,215,309`, `class-ticket.php:52`, `class-email.php:247`) and fails if any are removed without replacement.

4. **Inbound-email E2E.** Drive POST to `/swh/v1/inbound-email` with crafted payloads (new ticket, reply to existing, attachment-bearing, signature-stripped) and assert ticket/comment state. Currently only unit-tested.

5. **File-proxy invariants.** Three separate assertions: (a) `swh_serve_file` calls `hash_equals` on the token; (b) path traversal is blocked via `realpath()` + `strpos` against the upload dir; (c) non-admin requests fail when the token-creation timestamp is older than `swh_token_expiration_days`.

6. **File-proxy REST/integration tests.** Hit the proxy URL with: valid token, expired token, missing token + admin cookie, missing token + technician cookie, traversal path (`../../wp-config.php`). Assert HTTP status, headers, and (for traversal) absence of the file content in the response.

7. **Anti-spam domain tests.** Table-driven. Inputs: each method (honeypot/reCAPTCHA v2/reCAPTCHA Enterprise/Turnstile) × each branch (configured/unconfigured, missing token, invalid token, valid token, network failure). Mock the HTTP layer (reCAPTCHA/Turnstile verify endpoints), never the function under test. Assert `swh_check_antispam` return value plus log line.

8. **Technician capability matrix.** Table-driven on `(role, restrict_to_assigned, assigned_user, action)` → expected permission. Cover: list-own-only when restricted, list-all when not, edit-own-only when restricted, REST `edit_post` failure for unassigned tickets in restricted mode.

9. **Rate-limit invariants + boundary tests.** Invariant: every portal action calls `swh_rate_limit_check( 'portal_<action>_' . $ticket_id, ... )` — keys are per-action and per-ticket. Boundary test: N requests succeed, N+1 returns the documented 429 envelope, requests under a different action key succeed (so close→reopen isn't blocked).

10. **Comment isolation invariant.** Two parts: (a) every `WP_Comment_Query`/`get_comments` call on `helpdesk_ticket` filters `comment_type='helpdesk_reply'`; (b) every frontend render path excludes `_is_internal_note=1`. Pair with E2E that creates an internal note as admin and asserts it does not appear in the portal HTML.

11. **Internal note frontend filter — E2E.** Currently no test asserts the negative case (internal note absent from portal). Required.

12. **Migration end-to-end.** Boot a fixture with flat `swh_*` options, fire `plugins_loaded`, assert grouped options exist and contain migrated values, assert old options preserved (rollback path), assert `swh_db_version` bumped, assert idempotency on second boot.

13. **Merge invariants + tests.** Invariants: source ticket gets `_swh_merged_into`, attachments and `_swh_attachment_orignames` copy via the merge helper at `helpers.php:773-776`, target ticket gets a merge-marker comment, `swh_user_merged` email fires to source requester. Pair with L3 unit test and L4 behavior E2E (test_43 needs upgrading from happy-path to assert all four side effects).

14. **409 envelope contract.** REST integration test: PATCH `/tickets/{id}` with stale `expected_version`, assert HTTP 409, assert JSON body matches the documented shape `{ code, message, data: { current_version, ... } }`. This is the exact bug that escaped v4.0.0.

15. **Reply lifecycle hooks.** Domain test: every reply path (`admin`, `portal`, `inbound`) creates a comment with the correct `comment_type`, `_is_user_reply`, `_attachments`, `_swh_reply_orignames`, fires `swh_ticket_replied($ticket_id, $comment_id, $is_staff_reply)` with correct args, updates `_swh_last_activity_at`, and toggles `_swh_unread` per audience rules.

16. **Assignment side effects.** Domain test: assignment change updates `_ticket_assigned_to`, fires `swh_ticket_assigned($ticket_id, $old, $new)`, sends `em_assigned` email to new assignee, and respects `restrict_to_assigned` for subsequent reads. Cover unassign (old → empty) explicitly.

17. **Cron tests.** For each of the 4 cron jobs: fixture data → trigger hook directly → assert side effects (tickets closed, attachments deleted, SLA emails queued) and locks honored (`swh_*_lock` transients prevent overlap). Mock `wp_mail` to capture emails. No real cron scheduling needed.

18. **CSAT real path.** Replace the stub. Test the AJAX handler with a valid token+rating, assert `_ticket_csat` meta set, `swh_csat_submitted($ticket_id, $rating)` hook fires, and reporting picks it up. Invalid token, out-of-range rating, double-submission all covered.

19. **Email template engine.** Pin behavior: every placeholder (`{ticket_id}`, `{ticket_status}`, `{user_name}`, `{secure_link}`, …) resolves correctly; `{if}` block honored; missing data falls back gracefully; HTML wrapper applied when `swh_email_format=html`; plain when `plain`. Plus an invariant: no source file calls `wp_mail(` directly outside `class-email.php`.

20. **Each transactional email fires once with right template.** Closed by `EmailTriggerInvariantTest` via a source-scan approach (cheaper than 15 fixture-heavy tests, catches the same regression class): every `swh_send_email()` call site uses a matched subject/body pair where the stems are identical, every used stem is on the documented allow-list, and every documented stem has at least one call site (catches both phantom templates and forgotten triggers). The invariant immediately caught a phantom `admin_status` template that was historically in the docs but never had a call site — removed in PR 3.5.

21. **Default-inbox-view invariant.** v4.0.0 shipped with the inbox defaulting to wrong view (later flipped from "Unassigned" to "All"). Pin the default per role with a test that boots a fresh install and asserts the initial REST response shape.

22. **Cmd+K palette E2E.** Behavior test that asserts navigation, ID-search (palette ID-search fix from PR #427), and action invocation, all via keyboard. No DOM selectors.

23. **Settings validation.** Per-field validation tests for: `swh_max_upload_size` rejects non-numeric, `swh_max_upload_count` clamps to 1..50, `swh_sla_warn_hours` < `swh_sla_breach_hours` enforced, email fields validate as email, color/theme enums reject unknown values.

24. **XSS escaping invariants.** Grep test that every echo of user-provided ticket data uses `esc_html`, `esc_attr`, `wp_kses_post`, or equivalent; flag bare `echo $variable` against an allow-list of safe sources. Pair with E2E (test_25) extended to cover ticket title, body, reply body, requester name, custom field values, and SVG filename.

25. **Public-API hook contract tests.** For each documented action/filter in `api-contract.md`: assert it fires with the documented argument count and types (use `add_action` to capture). Filter tests assert the filtered value is honored downstream. Locks the public extension API.

---

## Tooling additions

| Tool | Why | Where |
|---|---|---|
| `wp-phpunit` (WP test framework) | Real DB + WP bootstrap for L2 and DB-touching L3 tests. WP-Mock can't model the things that broke (REST request lifecycle, comment query filters, capability checks). | `tests/Integration/bootstrap.php`, `phpunit-integration.xml` |
| Playwright `toHaveScreenshot()` | Built-in, no SaaS dependency. Baselines committed under `testing/visual/__screenshots__/`. | `testing/visual/` |
| `make test-feature FEATURE=portal-v2` | Filters L1–L5 to one feature row. Forces "done = matrix row green". | `Makefile` |
| `make matrix-lint` | **Today:** parses this document, validates the markdown table structure (6 columns per row, recognised `✓` / `P` / `R` / `N/A` markers), and reports coverage totals by layer and tier. Fails non-zero only on structural problems or unrecognised cell markers. **Not yet diff-aware** — does not (yet) inspect git diff or block PRs based on changed features. Diff-aware enforcement is scoped for PR 6. | `bin/matrix-lint.php`, CI |
| `make visual-update` | Regenerates baselines and prompts for review. Required after intentional UI change. | `Makefile` |
| `wp-browser` (optional) | Alternative L2 stack if `wp-phpunit` integration proves slow. Evaluate during Phase 1. | n/a |

## Migration plan

Six PRs, each independently mergeable. Each PR turns red cells into green for one slice; none rewrites the world.

### PR 1 — Foundation (1 week)

- Add `tests/Integration/` with `wp-phpunit` bootstrap. `make test-integration` target. Wired into `make test-docker`.
- Add `tests/Unit/Invariants/` with gap #1, #2, #3, #5(a), #10(a), #19(invariant), #24(invariant) — seven invariant tests.
- Add `bin/matrix-lint.php` (parses this document) and CI step.
- Update `docs/internal/testing-guide.md` to reference this matrix as the source of truth.

**Exit criteria:** all seven invariants green; matrix linter runs on PR; one merge has flipped at least one cell in this file.

### PR 2 — REST contracts (1 week)

- Move existing REST controller tests into `tests/Integration/Rest/` using `wp-phpunit`.
- Add error-envelope assertions to every endpoint: 401/403/404/409/422/429 each with documented JSON shape.
- Gap #14 (409 envelope) lands here.
- Gap #6 (file-proxy integration tests) lands here.

**Exit criteria:** every row in the matrix L2 column for endpoints is `✓`, not `P`.

### PR 3 — Domain backfill, Tier 1 (1–2 weeks)

- Gaps #7 (anti-spam — three methods), #8 (capability matrix), #9 (rate-limit boundaries), #13 (merge), #15 (reply lifecycle), #16 (assignment), #17 (cron), #18 (CSAT real path), #20 (each email template fires), #25 (public-API hook contracts).
- Replace any test that mocks the function under test.

**Exit criteria:** Tier 1 L3 column is all `✓` or explicit `N/A`.

### PR 4 — Behavior E2E rewrite (foundation shipped; sweeps queued)

**Foundation shipped (this PR):**
- `testing/scripts/_selectors.py` — documented helper library with semantic-selector primitives for every major surface (inbox, drawer, palette, settings, portal). Ranks selector types from best (ARIA role + name) to last-resort (`data-testid`). Bans CSS-class selectors except where documented in `component-inventory.md`.
- Selector policy expanded in `testing-guide.md` with a "use the helper library" section and concrete code examples.
- Existing tests are NOT touched in this PR — that's intentional. Conversions need live-stack verification and converting all ~70 sections is multi-week. The helper makes each subsequent conversion mechanical.

**Sweeps queued as follow-ups (PR 4.1, 4.2, …):**
- 4.1 ✅ shipped — proof-of-pattern conversion of `test_28_cleanup`, `test_69_bulk_bar_closes_selected_tickets`, `test_70_create_personal_view_and_switch` (the three tests called out in #421). `BulkBar` JSX gained `role="toolbar" aria-label="Bulk actions"`; selector helpers `inbox_root`, `ticket_row`, `bulk_bar`, plus a regex-friendly `drawer()` matcher now have real users; `test_28` swapped the row-actions click for `wp post delete` to bypass WP's "Are you sure?" confirmation page (#421 root cause).
- 4.2 ✅ shipped — portal-v2 conversions: `test_08_client_portal` and `test_10_portal_close_reopen`. Portal wrapper gained `id="swh-portal-app"`; message template added `data-message-author` hook. New helpers `portal_thread()`, `portal_message(author)`, `portal_menu_trigger()`; existing `portal_send_button()` realigned to the actual aria-label "Send reply". Zero new class selectors; only `.swh-msg-sent` (optimistic-send-confirmed UI state) remains as a documented exception with no a11y equivalent.
- 4.3 ✅ shipped — portal-v2 sweep: converts `test_29_humanized_timestamps`, `test_30_resolved_cta_layout`, `test_33_csat_prompt`, `test_63_csat_focus_management`, `test_72_portal_v2_renders_conversation`. New helper `portal_title()`; tests now reach the menu/close/reopen flows through `portal_menu_trigger()` + `portal_close_button()` + `portal_reopen_button()`. Only `.swh-portal-v2-menu` (visibility-via-hidden assertion in test_72) remains as a documented exception.
- 4.4 ✅ shipped — inbox shell + drawer: converts `test_65_inbox_renders_and_switches_views` and `test_66_drawer_opens_and_edits_status`. JSX: LeftRail view buttons gained `aria-current="page"`; DrawerHeader title promoted from `<div>` to `<h2>` (a11y wins, both unlock semantic selectors). New helpers `inbox_title()`, `inbox_view_link(name)`, `inbox_active_view()`. Drawer status edit now uses the labelled SelectControl via `drawer_status_select()`.
- 4.5 ✅ shipped — toast: converts `test_57_toast_notifications` (role="status" + aria-labelled dismiss). Zero JSX changes — the toast component already had the right ARIA. Remaining class-coupled tests (settings tabs, canned responses, ticket templates, dark-mode wrapper, skip-link, SLA badge, alert banners) are queued for follow-up; most are pre-React PHP surfaces that need their own a11y companion patches and are lower-traffic than the inbox/drawer/portal flows already covered.
**Paused at PR 4.5 — diminishing returns reached.** The high-value brittle pattern (interactive elements located by class) is eliminated across the React/interactive surfaces (inbox, drawer, portal v2, bulk bar, toast). What remains is the legacy PHP-rendered settings/admin pages, where tests already use the load-bearing semantic selectors (form-field `[name]` attrs, stable `#id` anchors) and only fall back to `.swh-{x}-item` parent classes as **structural scoping wrappers** for `.last` / iteration — exactly the safe pattern the matrix allows.

**Remaining work (deferred, see follow-up issue):**
- `test_18` settings persistence — `.swh-settings-group` count assertion
- `test_19` canned responses — `.swh-canned-item` parent for `.last` / iter
- `test_23` file attachments — `.swh-alert-success` post-upload banner
- `test_39` ticket templates — `.swh-tmpl-item` parent for `.last` / iter
- `test_55` assignment rules — `.swh-rule-item` parent for `.last` / iter
- `test_56` dark-mode toggle — `.swh-helpdesk-wrapper` body-class check
- `test_58` reports loading — `.swh-kpi-grid` skeleton shape
- `test_61` skip-link — `.swh-skip-link` keyboard focus contract (PHP-side a11y patch would help)
- `test_62` focus-visible rings — `.swh-tab-button` (could swap to `role="tab"` if settings UI gets the a11y bump)
- `test_64` SLA badge — `.swh-sla-badge-wrap` content presence

**Net deferred surface:** ~10 tests, all in legacy PHP admin/settings code, all using class selectors only as parent scoping (not for locating interactive elements). Conversion gains are modest and each one wants its own small a11y patch to the surrounding PHP. Not blocking the v4.0.x patch series.

- 4.5 — Add gap #4 (inbound-email E2E), #11 (internal-note isolation E2E), #12 (migration E2E), #22 (Cmd+K palette E2E) — **still queued, not yet started.**

**Exit criteria for the full PR 4 series (not yet met):** zero CSS-class selectors locating interactive elements (✅ met as of 4.5); every E2E test name is a user-visible behavior sentence (mostly met).

### PR 5 — Visual regression ✅ shipped (with caveats)

- `testing/visual/visual_regression.py` — Playwright + Pillow pixel-diff with explicit `PIXEL_TOLERANCE` and `MISMATCH_RATIO` knobs.
- `make visual` runs the diff; `make visual-update` regenerates baselines.
- Initial surface coverage: **inbox, settings, reports × light/dark/auto = 9 baselines** when populated.
- `testing/visual/README.md` documents the operator workflow (capture, review, commit, update on intentional UI changes).
- Diff PNGs land under `testing/visual/diffs/<timestamp>/` (gitignored) for review.

**Caveats / follow-ups:**
- **Baselines NOT committed in this PR.** The operator captures them against their known-good dev environment (`make visual-update`), reviews, and commits in a follow-up. Until then the relevant L5 matrix cells stay `R` honestly.
- **Drawer, portal, per-status snapshots NOT covered yet.** Requires test-data fixtures with predictable content. Section 7.4 of the RC runbook still covers these visually with `capture_screenshots.py`.
- **CI integration deferred.** Visual regression runs locally only — wiring into per-push CI needs a deterministic Docker-stack initial state so baselines are reproducible across machines.

**Exit criteria met:** infrastructure shipped; operator workflow documented; review process clear.

### PR 6 — Gates & enforcement ✅ shipped

- `make matrix-lint-diff` runs against PR base on every PR via the new "Test Coverage Matrix — no regression" CI job. Fails the PR if any feature row regressed (cell went non-red → red) without explicit rationale.
- `bin/matrix-lint.php --diff[=<path>]` and `--diff-base=<path>` modes added. Diff base file is conventionally `/tmp/swh-matrix-base.md`; the `make matrix-lint-diff` target prepares it from the configured base ref (default `origin/main`).
- PR template gains the five-checkbox L1–L5 block under "Test coverage matrix" — every PR touching a feature surface confirms each layer is green or explicitly N/A.
- Workflow file validates `$BASE_REF` against a strict allowlist regex before passing to shell (defense-in-depth against workflow-injection patterns).

**Exit criteria met:** a PR that adds a feature without filling its matrix row fails CI.

**Still queued for follow-up:** `make test-feature FEATURE=<slug>` (filter by feature row) and the pre-push hook integration — both are convenience layers, not enforcement gaps.

### PR 7 — `wp-phpunit` integration harness (foundation shipped; sweeps queued)

**Foundation shipped (this PR):**
- `composer.json` adds `wp-phpunit/wp-phpunit ^6.0` + `yoast/phpunit-polyfills ^2.0` dev deps.
- `bin/install-wp-tests.sh` — installer that provisions a throwaway test DB and writes the generated `wp-tests-config.php` (gitignored).
- `tests/Integration/bootstrap.php` — wp-phpunit framework loader; activates the plugin via `tests_add_filter('muplugins_loaded', ...)`.
- `phpunit-integration.xml` — config; only runs files under `tests/Integration/` and the `integration` group.
- `tests/Integration/Rest/PermissionCallbackTest.php` — proof-of-pattern: 4 tests exercising the real WP REST server + real auth state. Covers anonymous-rejection, admin-pass, subscriber-rejection, and the load-bearing restricted-to-assigned per-ticket gate that the mocked Contract tests structurally can't reach.
- `make test-integration` target with clear pre-flight diagnostics when DB or config missing, and `make test-integration-docker` to run it against the compose `db` service.
- `tests/Integration/README.md` — full operator setup + writing-tests guide.

**Sweeps queued (PR 7.1+):**
- 7.1 — Lift the existing `tests/Unit/Rest/Contracts/` tests into `tests/Integration/Rest/`. KEEP the mocked versions for fast-feedback; integration versions add real `permission_callback`, real auth, real DB joins.
- 7.2 — Add the 5 remaining gap categories from the mocked layer:
    - Route registration & dispatch (404 / wrong-method)
    - Cookie + nonce + application-password auth flows
    - `rest_*` filters wrapping responses
    - Concurrent writes against `TicketVersion::claim` (real 409 race against MySQL)
    - Meta_query joins for the inbox filter (v4.0.0 default-view regression class)
- 7.3 — Wire `make test-integration` into a new CI job with a MySQL service container. **Done (v4.2.3):** job `integration` in `.github/workflows/php-tests.yml` runs on MySQL 8.0, MariaDB 10.6 and MariaDB 11.4 (exact-tag service images); `make test-integration-docker` runs it locally.

**What the mocked layer cannot test (the trigger for this PR):**

1. **Route registration & dispatch.** We count `register_rest_route()` calls but never dispatch a real request through `WP_REST_Server`. A wrong path regex, wrong HTTP method binding, or missing route passes today.
2. **`permission_callback` enforcement.** Contract tests bypass the callback by calling the controller method directly. If a permission_callback is changed to `__return_true` or wired to the wrong capability, every test still passes — the API would be wide open in production.
3. **Cookie / nonce / capability stack.** We mock `current_user_can` to return a fixed value. The real auth flow (cookie auth, application passwords, REST nonce header, role inheritance, multisite super-admin) isn't exercised.
4. **`rest_*` filters wrapping responses.** `rest_pre_dispatch`, `rest_request_after_callbacks`, `rest_post_dispatch`, and any plugin or future feature that mutates responses globally don't run.
5. **DB-level invariants.** Real concurrent writes against `TicketVersion::claim`, `WP_Query` meta_query joins for the inbox filter, transactional behavior on `wp_insert_comment` failure, capability inheritance through actual roles.
6. **Full request lifecycle.** JSON serialization, response headers (CORS, cache-control), HTTP status propagation. We assert what the controller returns; we don't assert what the HTTP client receives.

**Scope:**

- Add `wp-phpunit` (and `yoast/phpunit-polyfills` for PHPUnit 9 ↔ WP compatibility) to `composer.json` dev deps.
- Add `tests/Integration/bootstrap.php` that loads the WordPress test framework, activates the plugin, and sets up a clean DB per test.
- Add `phpunit-integration.xml` config pointing at `tests/Integration/`.
- Add a Docker service to `docker-compose.test.yml` for the integration DB, or reuse the existing test DB with a separate prefix.
- Add `bin/install-wp-tests.sh` (the standard WP CLI tool, adapted for our paths).
- Lift the existing `tests/Unit/Rest/Contracts/` tests into `tests/Integration/Rest/` as the first consumers, rewriting them to use `WP_UnitTestCase` and `rest_do_request()` instead of WP-Mock. Keep the WP-Mock tests for fast-feedback unit coverage; integration tests run on PR and pre-push.
- Add the six categories of test the mocked layer can't do:
  - `RouteRegistrationTest` — assert every documented endpoint resolves, returns expected status for unauth requests.
  - `PermissionCallbackTest` — assert each endpoint's permission_callback rejects an unauthorized user with the documented envelope.
  - `AuthIntegrationTest` — cookie + nonce flow, application password flow, technician role with and without `restrict_to_assigned`.
  - `ConcurrentVersionTest` — two simultaneous PATCH requests against the same ticket; assert one wins, one gets 409.
  - `MetaQueryTest` — inbox filter with mixed missing/present `_swh_last_activity_at` (the v4.0.0 inbox-default-view regression).
  - `ResponseHeadersTest` — Content-Type, status code, CORS where applicable.
- Add `make test-integration` Makefile target; wire into `make test` and the pre-push hook.
- Add a `Test Integration` CI job alongside the existing PHP gate.

**Exit criteria:** all six L2 categories above are green; the existing PR 2 contract tests run in both `tests/Unit/Rest/Contracts/` (mocked, fast) AND `tests/Integration/Rest/` (real WP, slower); CI completes integration suite in under 3 minutes on the standard runner.

**Trigger to bump priority:** any of the following moves PR 7 ahead of PRs 3–6 in the queue —
- a permission_callback or capability bug ships to production
- a REST routing bug (404 / wrong method) ships to production
- a contract test starts needing more than ~5 lines of `WP_Mock::userFunction` setup just to exercise one method (the mock surface exceeding the real surface)
- a new endpoint genuinely depends on real DB semantics that WP-Mock can't model

## Day-zero policy after migration completes

1. Every PR that adds or modifies a feature must turn its row green, or annotate the cell with `N/A — <reason>`. CI enforces.
2. Every bug fix adds at least one new test that would have caught it. Cell must move from `P`/`R` → `✓`.
3. Every refactor leaves cell states unchanged or improved. Never `✓` → `P`.
4. New feature areas add new rows to this matrix in the same PR that adds the code.

## Open questions to resolve during PR 1

- Confirm `wp-phpunit` over `wp-browser` (speed vs. ergonomics; benchmark on CI runner).
- Confirm in-tree visual baselines vs. external storage (size budget — initial estimate ~30 PNGs × 200KB = 6MB acceptable).
- Decide where `bin/matrix-lint.php` lives in the repo (currently in `bin/` per other internal scripts, but `tools/` is also used).
- Confirm whether `AJAX swh_submit_csat` and `swh_send_test_email` already have tests (inventory says "confirm" — verify in PR 1 and update this doc).

---

**This document is load-bearing.** It is the answer to "did we test the thing?" Keep it honest.

---

## Appendix — v4.1.0 REST surface (L4 coverage)

Phase 10 of v4.1.0 adds seven Playwright sections (`testing/scripts/test_helpdesk_pw.py` sections 76–82) covering the public `swh/v1` REST API end-to-end. Helpers in `testing/scripts/rest_helpers.py`; teardown in `testing/scripts/conftest.py`.

| REST surface | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Bearer auth (parse + 401 missing/invalid) | N/A | ✓ `AuthTest` | ✓ `AuthTest` | **✓ test_76_rest_auth** | N/A |
| WP App Password / cookie + X-WP-Nonce | N/A | ✓ `AuthTest` | N/A | **✓ test_76_rest_auth** | N/A |
| Tickets GET list (filters, pagination, X-WP-Total) | N/A | ✓ `TicketsControllerTest` | ✓ `TicketsControllerTest` | **✓ test_77_rest_tickets_crud** | N/A |
| Tickets GET single + 404 | N/A | ✓ `TicketsControllerTest` | ✓ | **✓ test_77_rest_tickets_crud** | N/A |
| Tickets POST create (201, allowlist, validation) | N/A | ✓ `TicketsControllerTest` | ✓ | **✓ test_77_rest_tickets_crud** | N/A |
| Tickets PATCH update + status enum reject | invariant #19 helper | ✓ `TicketsControllerTest` | ✓ `swh_update_ticket_fields` | **✓ test_77_rest_tickets_crud** | N/A |
| Tickets PATCH `expected_version` (409 + `current_version`, 400 on malformed or explicit null, bump rules incl. partial patch) | N/A | ✓ `TicketsControllerTest` | ✓ | **✓ test_77_rest_tickets_crud** | N/A |
| Ticket payload: `version` | N/A | ✓ `TicketSchemaTest` | ✓ | **✓ test_77_rest_tickets_crud** | N/A |
| Ticket payload: `sla.breached`, `sla.due_at` | N/A | ✓ `TicketSchemaTest` | ✓ | N/A (no L4 coverage; test_77 does not read them) | N/A |
| Replies GET list + internal-note scope visibility | N/A | ✓ `RepliesControllerTest` | ✓ | **✓ test_78_rest_replies** | N/A |
| Replies POST create + attachment validation | N/A | ✓ `RepliesControllerTest` | ✓ | **✓ test_78_rest_replies** | N/A |
| Reply attachment download route (access checks, 404 cases, `attachments[].url`) | N/A | ✓ `RepliesAttachmentRouteTest`, `PayloadTest` | ✓ | **✓ test_78_rest_replies** (404 / 401 only; a real file is covered by unit tests) | N/A |
| Technicians / Categories / Settings/public | N/A | ✓ `UsersControllerTest`, `CategoriesControllerTest`, `SettingsControllerTest` | ✓ `PublicSettingsAllowlistTest` | **✓ test_79_rest_ancillary** | N/A |
| Public settings allowlist drift | N/A | ✓ `PublicSettingsAllowlistTest` | ✓ | **✓ test_79_rest_ancillary** | N/A |
| Rate limit (per-key override, 429 + headers) | N/A | ✓ `RateLimiterTest`, `BootstrapTest`, `ResponseDecoratorTest` | ✓ `RateLimiterTest` | **✓ test_80_rest_rate_limit** | N/A |
| Capability rejection (scope_insufficient, capability_required) | N/A | ✓ `AuthTest` | ✓ | **✓ test_81_rest_capability** | N/A |
| OpenAPI JSON (200, valid, semver version) | N/A | ✓ `OpenApiControllerTest` | ✓ | **✓ test_82_rest_openapi** | N/A |
| Admin Redoc viewer (no-CDN invariant — issue #368 AC #3) | N/A | N/A | ✓ `OpenApiControllerTest` indirect | **✓ test_82_rest_openapi** | manual visual-regression |

"Every E2E test uses semantic selectors" exit criterion preserved — sections 76–82 talk to the REST API directly via Playwright's request context; the only DOM-coupled selectors are admin settings UI for API-key creation (driven via `create_api_key()` helper) and the Redoc render check (`#swh-redoc [data-section-id]`).

## Appendix — v4.2.1 correctness patch

Each 4.2.1 fix has a PHPUnit test next to its code, and the browser-visible ones extend an existing Playwright section (the section count stays 87). The release-level checks:

| Surface | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Upgrade from an old version (skipped steps, `swh_settings_version`, cron retry) | N/A | N/A | ✓ `InstallerUpgradeTest` | P extended runbook 8.7 | N/A |
| Attachment retention parks a file it cannot delete (`_swh_retention_retry_after`) | N/A | N/A | ✓ `DataDeletionTest::test_a_file_that_cannot_be_deleted_does_not_stop_retention_for_other_tickets`, `test_a_reply_whose_file_cannot_be_deleted_does_not_stop_retention_for_other_replies` | N/A | N/A |
| Webhook delivery store reports database errors | N/A | N/A | ✓ `Deliveries` tests | P test_83 to test_86 | P `07-webhooks-warning` |
| Portal v2 send timeout and Remove while sending | N/A | N/A | N/A | ✓ test_72 | P `portal-send-timeout` |
| Test bootstrap version equals the plugin version | N/A | N/A | ✓ `VersionConstantsTest` | N/A | N/A |

## Appendix — v4.2.2 concurrency and security

Each 4.2.2 fix has a PHPUnit test next to its code. The release-level checks:

| Surface | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Retention trims report failure; the orphan-marker sweep cannot starve (#619) | N/A | N/A | ✓ `DataDeletionTest::test_a_failed_trim_keeps_the_marker_and_logs_the_id`, `test_a_later_marker_update_failure_leaves_the_files_hidden`, `test_a_key_delete_failure_keeps_the_marker`, `test_the_orphan_sweep_moves_past_a_row_whose_marker_delete_keeps_failing`, `test_ten_stuck_orphan_markers_do_not_starve_the_rows_behind_them` | N/A | N/A |
| Ticket version is claimed and bumped atomically (#590) | N/A | N/A | ✓ `TicketVersionTest::test_two_claims_with_the_same_expected_version_have_exactly_one_winner`, `test_a_claim_racing_another_process_loses_without_a_write`, `test_a_claim_with_a_stale_version_fails_and_changes_nothing`, `test_two_bumps_add_two`, `test_a_ticket_without_a_version_row_starts_at_1_and_can_be_claimed`, `test_claim_ignores_a_cached_version`, `test_a_database_error_on_a_claim_is_not_a_conflict`, `test_a_database_error_on_the_row_read_is_not_a_conflict_for_a_claim`, `test_a_claim_with_no_canonical_row_returns_false`, `test_the_update_goes_by_primary_key_with_no_subquery`, `test_a_database_error_on_the_row_read_is_logged_and_leaves_a_bump_unchanged` | N/A | N/A |
| Webhook delivery result is settled under a renewed claim; a pause mark is re-read before sending (#587, #623) | N/A | N/A | ✓ `DeliveriesTest::test_a_reclaim_before_settle_writes_anything_keeps_the_reclaim_result`, `test_a_sweep_between_settle_and_its_meta_write_finds_a_fresh_claim_and_keeps_the_result`, `test_settle_takes_the_claim_again_under_a_new_time`; `DispatcherTest::test_a_pause_and_resume_after_the_claim_is_not_sent` | N/A | N/A |
| Webhook pause mark survives settle; events stored across a pause and resume are dropped (#587, #623) | N/A | N/A | ✓ `DeliveriesTest::test_a_pause_mark_written_during_settle_is_not_overwritten_and_the_row_is_not_requeued`; `DispatcherTest::test_an_event_stored_across_a_pause_and_resume_is_not_sent`, `test_a_queued_delivery_older_than_resumed_at_fails_paused`, `test_a_delivery_created_in_the_same_second_as_the_resume_is_sent`, `test_resuming_notes_the_time_and_an_active_webhook_keeps_its_old_events` | N/A | N/A |
| Webhook small fixes: bulk pause, orphan meta sweep, resend outcome, Referer case (#587, #623) | N/A | N/A | ✓ `DeliveriesTest::test_pausing_with_1000_queued_deliveries_uses_few_queries`, `test_fail_queued_stores_the_reason_before_it_changes_the_status`, `test_orphan_delivery_meta_is_swept`; `WebhooksAjaxTest::test_a_resend_whose_copy_cron_already_failed_with_http_400_reports_success_not_paused`; `TransportTest::test_a_lower_case_referer_header_from_a_filter_is_removed` | N/A | N/A |

## Appendix — v4.2.3 portal, tickets and files (PR 6)

Each fix has a PHPUnit test next to its code; the browser-visible ones are in Playwright sections 97, 98 and 99. The E2E section count is now 94 (`SECTIONS` in `testing/scripts/test_helpdesk_pw.py`).

| Surface | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Reply over 64 KB refused in the admin, portal, inbox drawer and REST; an over-long inbound email is saved shortened (#593) | N/A | ✓ `RepliesControllerTest`, `TicketControllerTest` | ✓ `InsertHelpdeskReplyTest`; integration `ReplyLengthTest`, `ReplyBackslashTest`, `InboundEmailLengthTest` | ✓ test_99 | N/A |
| Portal v2 attachment chips and the Closed-ticket Reopen notice (#596) | N/A | N/A | ✓ `PortalV2RenderTest` | ✓ test_97 (375 px) | N/A |
| Portal v2 close and reopen: anti-spam, wrong-state and expired-link refusals | ✓ `RateLimitKeyInvariantTest`, `TokenComparisonInvariantTest` | N/A | ✓ `PortalReplyPathsTest` | ✓ test_97 | N/A |
| A closed ticket is rated once; reopening clears the rating; the CSAT tile skips merged tickets | N/A | N/A | ✓ `CsatAjaxTest`; integration `CsatOnceTest` | P test_33, test_90 | N/A |
| Ticket files found after the uploads folder moved or the site became multisite (`swh_file_search_dirs`) | ✓ `FileProxyInvariantTest` | N/A | ✓ `FileAccessTest` | ✓ test_98 | N/A |
| Permanent delete and emptying the trash delete ticket files | N/A | N/A | ✓ `DataDeletionTest`; integration `PermanentDeleteTest` | ✓ test_98 | N/A |
| Damaged attachment list shown in Site Health | N/A | N/A | ✓ `SiteHealthTest`, `DataDeletionTest` | ✓ test_99 | N/A |
| Uninstall removes personal views and ticket categories | N/A | N/A | ✓ `DataDeletionTest` | N/A | N/A |
| Merge keeps reply and note HTML; a merged source's file link keeps its original name | N/A | N/A | ✓ `MergeTicketsTest` | ✓ test_98 | N/A |
| Greek labels ending in sigma match whatever the case | N/A | N/A | ✓ `LabelNormalizeTest`, `LabelRepairTest` | N/A | N/A |
| Retention logs a failed trim once; a reply is parked; the orphan cursor keeps ticket and reply positions apart | N/A | N/A | ✓ `DataDeletionTest::test_a_failed_trim_is_logged_once`, `test_a_reply_whose_file_cannot_be_deleted_is_parked_and_keeps_its_marker`, `test_the_orphan_cursor_keeps_ticket_and_reply_positions_apart` | N/A | N/A |

## Appendix — v4.3.0 inbound email attachments (#383, #386)

| Surface | L1 | L2 | L3 | L4 | L5 |
|---|---|---|---|---|---|
| Files sent with an inbound email: stored, linked in admin and portal, refusals named in the reply | N/A | N/A | ✓ `InboundEmailTest`; integration `InboundAttachmentsTest`, `InboundReplyTest` | ✓ test_100 | R |
| Reference adapter: sender, URL and undecodable-header handling | N/A | N/A | ✓ `testing/scripts/test_webhook_notify.py` | N/A | N/A |
