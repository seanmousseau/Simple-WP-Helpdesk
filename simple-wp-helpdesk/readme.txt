=== Simple WP Helpdesk ===
Contributors: seanmousseau
Tags: helpdesk, tickets, support, customer service, ticketing
Requires at least: 6.0
Tested up to: 6.7
Stable tag: 4.3.0
Requires PHP: 8.0
License: AGPL-3.0-or-later
License URI: https://www.gnu.org/licenses/agpl-3.0.html

A lightweight ticketing system built natively for WordPress. No third-party services — all data stays on your server.

== Description ==

Simple WP Helpdesk is a full-featured helpdesk and ticketing system that runs entirely on WordPress core data structures. No custom database tables, no external services, no subscriptions.

**Key Features:**

* Custom Post Type for tickets — no custom database tables
* Frontend submission form and secure token-based client portal via `[submit_ticket]` shortcode
* Optional `[helpdesk_portal]` shortcode for standalone portal pages
* Tabbed settings panel with 7 tabs (General, Assignment & Routing, Email Templates, Messages, Anti-Spam, Canned Responses, Tools)
* Bulk "Set Status" action on the ticket list — update multiple tickets at once
* Multi-file upload with client-side validation and configurable size/count limits
* Technician role with optional assignment restriction
* HTML and plain-text email notifications — 14 fully customizable templates with dynamic placeholders and conditional blocks
* Background automation — auto-close resolved tickets and scheduled data retention
* Anti-spam on all forms — honeypot, Google reCAPTCHA v2, and Cloudflare Turnstile
* CDN/proxy-aware rate limiting (persistent, survives cache flushes)
* Protected file uploads served through a proxy endpoint
* Token expiration with configurable TTL and auto-rotation for portal links
* "Resend my ticket links" client lookup form
* Internationalization (i18n) ready with full text-domain support
* Reply by email: an inbound webhook turns email replies, with their attachments, into ticket replies
* GDPR tools — per-email data purge, data retention policies, and full uninstall cleanup
* GitHub auto-updater — new releases delivered directly to the WordPress dashboard

== Installation ==

1. Download `simple-wp-helpdesk.zip` from the [latest release](https://github.com/seanmousseau/Simple-WP-Helpdesk/releases/latest).
2. In WordPress, go to **Plugins > Add New > Upload Plugin** and install the ZIP.
3. Activate the plugin. A **Tickets** menu appears in the dashboard.
4. Create a page (e.g., "Support") and add the shortcode `[submit_ticket]`.
5. Go to **Tickets > Settings > Assignment & Routing** and set the **Helpdesk Page** to that page.

== Frequently Asked Questions ==

= Does this plugin create custom database tables? =

No. Simple WP Helpdesk uses WordPress core data structures exclusively — custom post types, comments, post meta, comment meta, and options.

= Can clients view and reply to their tickets? =

Yes. Each ticket has a secure, token-based portal link. Clients can view conversation history, reply, upload attachments, and close or reopen tickets.

= Does it work with page builders? =

Yes. The `[submit_ticket]` shortcode is scoped under `.swh-helpdesk-wrapper` for compatibility with Elementor, Divi, Beaver Builder, and others.

= What anti-spam options are available? =

Honeypot (default, no config needed), Google reCAPTCHA v2, and Cloudflare Turnstile. All three protect the submission form, lookup form, and portal reply form.

= Can technicians be restricted to only their assigned tickets? =

Yes. Enable "Restrict Technicians" in Settings > Assignment & Routing. Technicians will only see tickets assigned to them. Admins always see all tickets.

= Can clients reply by email with attachments? =

Yes. Connect your mail server or inbound-email service to the webhook under Tickets > Settings > Integrations. Files sent with the email, inline pictures included, are attached to the reply with the same type, size and count limits as portal uploads. Your mail service must check SPF, DKIM and DMARC: the plugin trusts the sender address it is given. Setup guide: https://seanmousseau.github.io/Simple-WP-Helpdesk/inbound-webhook

== Screenshots ==

1. Frontend ticket submission form
2. Client portal with conversation history
3. Admin ticket editor with sidebar meta box
4. Settings page — General tab
5. Settings page — Email Templates tab

== Changelog ==

= 4.3.0 =
* Added: Inbound email replies keep their attachments (`attachments`, or Postmark's `Attachments`); files are checked and stored like portal uploads, and any file not added is named in the reply. A reference mail adapter is in `docs/examples/inbound-email/`. (#383)
* Added: The portal page's browser title names the ticket when the link carries a valid token. (#662)
* Changed: The inbound webhook also reads Postmark's `From`, `Subject` and `TextBody`; answers 413 `payload_too_large` above `post_max_size`; answers `empty_body` for markup-only text with no files; and refuses a sender address it would have to repair. Once a reply is saved, the webhook answers success, so a retry cannot add it twice. (#383)
* Changed: The command palette shows matches as you type and waits 80 ms before searching. (#661)
* Fixed: The Unassigned, My Open and High priority inbox views include "In Progress" and renamed statuses. (#678)
* Fixed: The Resolved this week inbox view lists tickets resolved in the last 7 days; it was always empty.
* Fixed: A PHP `exit` mid-save rolls the save back; a throwing hook listener no longer turns a stored change into a server error; a rating sent during a reopen can't stay on or hold up the reopened ticket. (#651, #652, #653)
* Fixed: Reports Weekly Trend counts the first and last day of each week; dark-mode, contrast and settings-tab layout fixes; notifications pause on hover and warnings stay until dismissed. (#660, #663, #666, #670)

= 4.2.3 =
* Added: A Satisfaction tile in Reports; portal v2 lists each reply's attachments and shows a "Reopen ticket" notice on a closed ticket; unread and SLA indicators in the inbox; revoked API keys can be deleted; "Send Test Email" has a template picker. (#593, #596)
* Added: Filter `swh_file_search_dirs` (folders to search for old ticket files) and filter `swh_ticket_write_transactions` (turns the ticket write transaction off).
* Changed: The status, closed, reopened and assigned hooks fire after a versioned change is fully stored. Saving a webhook with a new URL resets its failure count. A second rating of a closed ticket is refused (409). (#630)
* Fixed: Reports charts and tiles, dark mode across the admin and the portal, keyboard use of the command palette and ticket drawer, and replies over 64 KB (now refused with a message). (#593, #596)
* Fixed: Ticket edits with a version are stored all at once; webhook pause, resume, URL edit and resend edge cases; permanent delete removes a ticket's files; a backslash in a reply is kept; staff-only notes stay hidden from the portal. (#593, #596, #630)
* Removed: The "Coming soon: Native integrations" placeholder. Use outbound webhooks and the REST API instead.

= 4.2.2 =
* Security: New uploads get a random suffix in their stored name, so a deleted file's name is never reused and an old link cannot open another ticket's file. Downloads and emails still show the original name. (#619)
* Fixed: Two requests that hold the same ticket version can no longer both succeed; one gets 409 and writes nothing. A database error while claiming the version on a write now returns 500 (`swh_rest_server_error`); on the read-only paths (empty patch, mark-read) a database error while reading the version can still answer 409. (#590)
* Fixed: Simultaneous webhook changes (saves, failures, pauses, results) no longer overwrite each other. (#587, #623)
* Changed: A PATCH with `expected_version` that mixes valid and invalid fields is refused whole. The inbox drawer answers 400 with a message for a value it cannot accept.
* Changed: Webhook events stored before a webhook was paused and enabled again are not sent after the resume.

= 4.2.1 =
* Fixed: Correctness patch. Saves that fail now leave nothing behind (uploaded files, half-saved replies); deletes check every file first; attachment retention parks a file it cannot delete for a day instead of blocking. (#588, #599)
* Fixed: Upgrades from old versions now run the skipped assignee step once, and the hourly events are retried if scheduling fails. (#580, #589)
* Fixed: SLA breaches that cannot be stored are retried, not announced; busy sites no longer miss new warnings. (#581, #589)
* Fixed: Webhook delivery store reports database errors, and the webhook screen handles failed loads, resends and edits. (#586, #599)
* Changed: A reply's attachment `url` in REST and webhooks points at an access-checked download route for files in `swh-helpdesk/`; a receiver needs an API key with `read` scope, and Media Library files keep their public address. A logged-in WordPress user with the right capability can also use the route without an API key. (#583)
* Changed: A classic-portal reply to a resolved ticket sends `ticket.replied` with status Resolved, then `ticket.reopened`. (#599)
* Security: Files are served with `Cache-Control: no-store, private` and the folder check uses a directory separator. (#599)

= 4.2.0 =
* Added: Outbound webhooks. Send a signed HTTPS request to your own service when a ticket is created, replied to, changes status, is assigned, is closed or re-opened, breaches its SLA, or gets a satisfaction rating. Manage them under Settings → Integrations → Outbound webhooks. (#371, #372, #376)
* Added: Delivery queue sent by cron once a minute. After a 429, a 5xx or a connection error the plugin tries again after 1 minute, 5 minutes, 30 minutes, 2 hours and 6 hours. A webhook that fails 20 deliveries in a row (adjustable) is paused. Quiet sites need a system cron. (#373)
* Added: Delivery log with a Resend button for the newest 100 deliveries of each webhook. (#375)
* Added: Receiver guide with PHP, Node.js and Python examples, linked from the settings screen. Delivery is at least once, so receivers must drop repeated delivery IDs. (#377)
* Added: `version` on REST tickets and an optional `expected_version` on PATCH. (#565)
* Security: Webhook requests go only to public HTTPS addresses, are pinned to the address that was checked, and never follow redirects. (#374)
* Security: A ticket link now opens only that ticket's own attachments (and files of its visible replies), not the files of other tickets. Staff are not affected. Tickets merged before this update: their old link no longer opens the files that moved to the target; use the target ticket's link.
* Security: Internal notes are never sent in a webhook. Webhook secrets are shown once and never returned again.
* Changed: `swh_ticket_created` now also fires for tickets created in wp-admin and through the REST API, and `swh_ticket_replied` now also fires for inbox drawer replies. Portal replies and merge notes fire it after their files are saved. Existing listeners will receive events they did not get before.
* Changed: With Attachment Retention Days on, this update starts to permanently delete the files of old replies (older versions only deleted ticket files).
* Changed: Client replies in the portal no longer need a CAPTCHA (the honeypot and the 30-second limit stay).
* Fixed: Inbox bulk actions and the command palette store the configured status and priority labels, and fire the closed/reopened events. Statuses and priorities that were stored as `closed`, `in_progress` or `high` are repaired once. A repaired In Progress ticket counts for the SLA check again, so you may get a breach email. A repaired Closed ticket can be rated and reopened by its client again; a repaired Resolved ticket can be auto-closed if it still carries an old resolved time. Labels with non-English capitals now work in bulk actions.
* Fixed: SLA breaches are found on time east of UTC. Sites never reactivated since before 3.0 now get the hourly events and may send SLA emails for old tickets, one per hour with up to 20 tickets each, until all are marked. wp-admin no longer rewrites all ticket comments on every request.
* Fixed: Report charts now load Chart.js from the plugin and not from a CDN. Deleting data now includes tickets in the Trash. Factory Reset and uninstall remove every setting and webhook. Several reply paths (drawer, portal, merge) no longer lose attachments or fire events too early. See CHANGELOG.md for the full list.
* Note: The plugin does not register WordPress's personal data exporter or eraser. Use Settings → Tools → Delete Client Data.

= 4.1.1 =
* Fixed: REST API attachment-URL validation in `swh_insert_helpdesk_reply()` now rejects path-traversal segments (`..`, `%2e%2e`, single-dot) in addition to the existing uploads-baseurl prefix check. (#530)
* Fixed: REST priority field accepts case-insensitive input (`medium` / `MEDIUM` / `Medium`) and stores the operator-configured canonical label, matching the status field's behavior. OpenAPI spec documents the case-insensitive write / canonical-echo read. (#532)
* Fixed: `POST /swh/v1/tickets` response now reflects the stored status + priority instead of echoing empty strings when the caller omits them — defaults from `swh_get_defaults()` are seeded before the response payload is built. (#533)
* Security: `swh_get_client_ip()` X-Forwarded-For handling is now spoof-resistant. Opt-in `SWH_TRUSTED_PROXIES` constant (CIDR list) walks the XFF chain right-to-left and returns the first untrusted hop. Without the constant, v4.1.0 leftmost behavior is preserved. (#534)
* Fixed: Shown-once API key modal restores focus to the Generate button on every close path (Close / Close anyway / Escape / backdrop). Captures the trigger button explicitly so the async generate round-trip's button-disabled blur doesn't strand focus on `<body>`. WCAG 2.4.3. (#535)
* Fixed: Removed the unused `geist-400.woff2` preload — link pointed at the unhashed path while the @font-face loaded the hashed bundle, so every admin/portal page logged a "preloaded but not used" console warning. Font has `font-display: swap` so no visible change. (#536)
* Fixed: Drawer + bulk-bar Status/Priority `SelectControl`s now read operator-configured labels from a new `swhInbox.statusLabels` / `swhInbox.priorityLabels` localize payload sourced from `swh_get_statuses()` / `swh_get_priorities()`. The hardcoded `Low / Normal / High / Urgent` enum silently mismatched the configured `Low / Medium / High` defaults. (#537)
* Tests: `tests/bootstrap.php` `wp_unslash()` stub mirrors WP core's array recursion. (#531)
* Tests: +18 PHPUnit regressions covering the above (traversal URLs, priority canonicalization, default seeding, XFF rightmost-pop, IPv4+IPv6 CIDR matching, array unslash).
* Internal: Documented `SWH_TRUSTED_PROXIES` constant in `docs/api-keys.md`.

= 4.1.0 =
* Added: Public REST API v1 (`swh/v1`) — tickets CRUD, replies, technicians, categories, public-settings allowlist. Bearer auth via API keys or WP Application Passwords. (#362, #363, #364, #366)
* Added: API key management under Settings → Integrations → API Keys. Bcrypt-hashed, scoped read/write, revocable, optional per-key rate-limit override. Plaintext shown once at generation. (#365)
* Added: Per-key + per-IP rate limiting with `X-RateLimit-*` and `Retry-After` headers. (#367)
* Added: OpenAPI 3.1 spec served at `GET /wp-json/swh/v1/openapi.json`, plus admin Tools → Helpdesk API Reference page (vendored Redoc, no CDN) and Pages site embed. (#368)
* Added: Opt-in API access audit log per ticket (Settings → Integrations toggle, default off). (#369)
* Changed: `swh_save_ticket_data()` now delegates ticket-field mutations to a new context-neutral `swh_update_ticket_fields()` helper; the REST PATCH path uses the same helper. (invariant #19)
* Changed: Reply insertion refactored to a context-neutral `swh_insert_helpdesk_reply()` helper used by both admin and REST. (invariant #20)
* Changed: Admin-internal REST controllers moved from `swh/v1` to `swh-admin/v1` to prevent collision with the public surface.
* Security: IP-bucket rate-limit transient keys hash IPs via `hash_hmac('sha256', $ip, wp_salt('nonce'))` so keys cannot be reverse-mapped to source IPs.
* Security: Public-settings endpoint uses an explicit allowlist (no wildcards); CI drift detector fails if a known-secret key is added.
* Fixed: `docs/internal/extended-test-plan.md` §5.2 aligned with the v4.0+ default-view snap-back behavior. (#504)

= 4.0.7 =
* Security: Cleared 7 Dependabot alerts (2 high, 5 medium). All were build-time transitive devDeps from @wordpress/scripts (serialize-javascript RCE, minimatch ReDoS, webpack-dev-server, uuid). Resolved via npm overrides. None ship in the plugin. (#501)
* Documentation: New REST API endpoint reference page covering the stable inbound-email webhook and previewing the v4.1.0 REST surface. (#500)
* Documentation: Multi-agent fact-check audit of internal docs caught factual errors across design-document, data-dictionary, api-contract, config-reference, js-architecture, design-guide, component-inventory, and coding-guide. Added a style-guide rule against numeric source-line citations. (#502)
* Documentation: v4.0.6 retrospective added to lessons-learned. Documents the contract-docs-from-memory finding and the "fact-check pass" default for future doc PRs. (#498)
* CI: CHANGELOG check auto-skips on docs-only PRs via path-based detection. No more manual labeling required. (#499)

= 4.0.6 =
* Accessibility: Canned-response and ticket-template settings sections converted from non-semantic `<div>` containers to `<ul role="list">` with `<li role="listitem">` rows so screen readers announce row count + position. Visual rendering unchanged. (#458)
* Accessibility: Auto-assignment rules table gains an `aria-label`, `scope="col"` on every `<th>`, and per-row `aria-label` ("Rule N — category" / "Rule N — assignee" / "Remove Rule N") on selects and Remove buttons. Dynamic new-row insertion computes the index by counting siblings. (#458)
* Accessibility: Portal v2 CSAT widget now emits `role="status"` + `aria-label="Customer satisfaction rating"` on the `.swh-alert-info` container so screen readers announce the rating prompt after ticket close. (#458)
* Accessibility: Settings tab buttons' `:focus-visible` focus ring now actually applies — the prior `.swh-tab-button` CSS hook was never emitted into rendered markup (dead selector). Replaced with `[role="tab"]` across `swh-shared.css` and `swh-admin.css` so settings tabs get the documented 2px primary-color focus ring on keyboard navigation. (#458)
* Testing: RC E2E selector sweep — converted all 10 deferred tests (test_18, 19, 23, 39, 45, 56, 58, 61, 62, 64) from styling-hook classes to load-bearing semantic selectors (`fieldset:has(> legend)`, `#…-list > li`, `#…-body > tr`, `[role="status"].swh-alert-success`, `a[href="#swh-main-content"]`, etc.). Each conversion was paired with a small a11y companion patch where the markup needed one. Closes #458.

= 4.0.5 =
* Fixed: Settings page tab bar — with 10 tabs, the bar wrapped to a second row at typical admin viewports and the wrapper border drew between rows, leaving any tab on the last row visually detached. Switched to flex-wrap with per-tab bottom borders so every row gets its own underline; active tab uses a 2px primary-color underline. (#479)
* Fixed: Anti-Spam settings — Turnstile Site/Secret Key rows now hide when Spam Prevention isn't "Turnstile" (matches the existing reCAPTCHA pattern). (#481)
* Changed: Settings — consistent group headings across all tabs. Assignment & Routing splits into Routing / SLA Breach Alerts / Auto-Assignment Rules; Messages splits into Success / Error; Anti-Spam wraps the table in a Spam Detection group. (#482)
* Changed: Settings — removed duplicate Frontend Portal Theme + Admin Theme rows from the Assignment & Routing tab (v4.0.3 moved them to Portal but left the legacy copies). Same option keys; pure UI cleanup. (#480)
* Documentation: Internal docs refresh capturing five RC-build lessons — helpdesk_ticket CPT is not in core REST; /swh/v1 endpoints reject HTTP Basic Auth with regular passwords (use application passwords); `comments_clauses` short-circuit only honors `--post_id` (singular); SMTP relay 5.7.1 sender restriction; env-file `$`-must-be-single-quoted convention. (#441–#445)
* Tooling: RC extended-test scripts now use paramiko for SSH (closes the recurring Semgrep OSS subprocess-shell-injection alert). `paramiko==3.5.1` added to testing requirements. (#447)
* Security (build only): `qs` 6.15.1 → 6.15.2 closes Dependabot alert #14. `npm audit --omit=dev` is still 0 vulnerabilities; remaining alerts are all transitive devDependencies of `@wordpress/scripts` pinned behind upstream. (#453)

= 4.0.4 =
* Fixed: portal v2 now renders the CSAT widget after a client closes a ticket. Previously the v4.0.3 `portal.csat_enabled` toggle was a no-op on portal v2 because the post-close redirect skipped the legacy inline-render branch. The widget now appears on any closed-ticket view until the client rates or the rating meta is set. (#477)
* Fixed: frontend ticket submissions with `swh_default_assignee` set via wp-cli or pre-4.0 sites no longer skip the "Ticket Assigned to You" email. `swh_apply_assignment_rules()` now falls back to the legacy flat option when grouped storage hasn't been written through the settings UI. (#476)
* Changed: Email-templates settings tab — every subject field is now labelled `(Subject)` (the abbreviated `(Sub)` variants are gone), and the "Ticket Merged" template moves into the Client section next to Auto-Closed. Eliminated the now-empty "Emails Sent to Client (System)" heading. UI-only; option keys unchanged. (#439, #440)

= 4.0.3 =
* Added: new **Portal** settings tab — surfaces frontend/admin theme picker and operator-configurable CSAT widget controls that were previously hardcoded (enable toggle, prompt text, thank-you message, skip-link label). (#471)
* Added: new **Integrations** settings tab — surfaces the inbound webhook shared secret and previews REST API (v4.1), outbound webhooks (v4.2), and native Slack/Teams/Discord (v4.3). (#472)
* Changed: closes the v4.0.0 storage-group ↔ admin-UI-tab gap (#356) — two storage groups (`swh_settings_portal`, `swh_settings_integrations`) finally have UI entry points. No schema changes; existing settings are unaffected.

= 4.0.2 =
* Fixed: drawer + bulk-action assignment was silently broken — REST controllers wrote `_ticket_assigned`, but the rest of the plugin (lifecycle hook, email dispatch, legacy editor, admin list) used `_ticket_assigned_to`. Consolidated to the canonical key across all surfaces; one-shot upgrade migration copies orphaned values. (#434, #435)
* Fixed: drawer + bulk assignments now actually send the "Ticket Assigned to You" email — previously the email was inlined in the legacy editor save path so only the legacy editor triggered it. Refactored to a single `swh_send_assignment_email` listener hooked to `swh_ticket_assigned`. (RC follow-up to #434/#435)
* Fixed: webhook-inserted reply comments now attribute to the actual sender (`comment_author` = parsed display name, `comment_author_email` = parsed address) instead of always using the ticket-level client name. (#438)
* Added: drawer now shows an unread-reply indicator (red dot in the header) when a ticket has incoming activity since last view. Auto-clears 1.5s after the drawer opens. (#436)
* Added: drawer Assignee dropdown — the read-only `#<id>` span is replaced with a labelled `SelectControl` backed by a new `GET /swh/v1/technicians` endpoint. (#434)
* Added: per-user default inbox view — pin any built-in or saved view as your personal default via a ☆/★ toggle next to each view link; auto-selected on next inbox load. New `PUT /swh/v1/views/default` endpoint. (#437)

= 4.0.1 =
* Fixed: default email subject templates now wrap `[{ticket_id}]` so client replies to notification emails are parsed by the inbound webhook (#433). Previously 14 of 15 default subject templates shipped without the literal `[ ]` brackets the webhook regex requires; the webhook returned `no_ticket_id` and the reply was silently dropped. Existing installs with customised subjects are not affected.

= 4.0.0 =
* Added: Workflow-First Admin Inbox — React/Redux inbox shell with left-rail view switching, optimistic updates, and ⌘K command palette (#349–#353).
* Added: Quick-reply drawer with optimistic-concurrency version guard (409 conflict detection), draft persistence in localStorage (#350).
* Added: Saved views — personal and global, CRUD via REST, left-rail management (#352).
* Added: Bulk actions — status, priority, assign, tag, close with per-ticket version validation (#353).
* Added: Portal v2 messenger-style layout replacing the legacy table UI (#354).
* Added: Violet theme opt-in — Geist font, CSS custom properties, dark variant (#355).
* Added: Settings schema migration (group-based `swh_settings_*` option bags) with backwards-compatible shim (#356).
* Added: `TicketVersion` optimistic-concurrency counter (`_swh_version` post meta) — invariant #18 (#350).
* Added: Reports redesign — range selector (7d/30d/90d/YTD/custom), prior-period delta chips, drill-down inbox navigation (#359).
* Added: Views settings page for admins to manage global saved views (#352).
* Changed: Minimum PHP version raised to 8.0; minimum WordPress version raised to 6.0.
* Changed: Pre-3.0 filter hooks deprecated via `swh_apply_deprecated_filter()` (#393 / #362).
* Internal: PSR-4 autoloading, `@wordpress/scripts` build pipeline, Playwright E2E suite expanded to 73+ sections.

= 3.7.0 =
* Added: 7 lifecycle action hooks for integrators — `swh_ticket_replied`, `swh_ticket_status_changed`, `swh_ticket_closed`, `swh_ticket_reopened`, `swh_ticket_assigned`, `swh_sla_breached`, `swh_csat_submitted` (#361). See `docs/developer/hooks.md`.
* Added: `swh_get_option( $group, $key, $default )` helper — read-through wrapper preparing for the v4.0 settings schema split (#391).
* Added: `swh_apply_deprecated_filter()` and `swh_do_deprecated_action()` helpers for hook deprecations going forward (#393).
* Added: PSR-4 autoload for plugin classes (additive — existing `require_once` calls still work) (#394).
* Added: `@wordpress/scripts` build system; toast notifications now ship as a built ES module from `assets/dist/toast.js` (#390).
* Internal: component inventory and v4.0 gap manifest (#392); performance baseline scripts + numbers at COUNT=100 (#395); plan and discovery docs under `docs/internal/`.

= 3.6.0 =
* Added: Admin dark mode follows WP `admin_color` (midnight/modern/ectoplasm); new `swh_admin_color_is_dark()` helper (#339)
* Added: Email HTML opt-in to client dark mode via `color-scheme: light dark` meta + `prefers-color-scheme` media query (#340)
* Added: Skip-to-content link on Settings and Reports pages (#341)
* Added: CSAT widget focus management — focus moves to success message on submit, Esc dismisses (#342)
* Added: Heading hierarchy audit and shared `swh_render_empty_state()` helper (#343)
* Added: `aria-live` announcements for SLA badge and KPI card updates (#344)
* Added: `:focus-visible` for keyboard-only focus rings (#345)
* Added: Portal token-expiry moves focus to the lookup form (#346)
* Added: ≥44×44 touch targets on CSAT stars, merge toggle, and filter chips (WCAG 2.5.5 AA) (#347)
* Added: E2E sections 59–64 covering all v3.6.0 dark-mode and a11y additions
* Fixed: Internal-note text contrast bumped to AAA on amber background (#348)

= 3.5.0 =
* Added: Unified badge system — `.swh-badge` base + `.swh-badge-{slug}` modifiers in `swh-shared.css`; all hardcoded hex colours removed (#329, #330)
* Added: Design token scales — shadow (`--swh-shadow-*`), z-index (`--swh-z-*`), and easing (`--swh-ease-*`) tokens (#331)
* Added: Reusable `swhToast()` notification component — auto-dismiss toast with success/error/info variants (#333)
* Added: Settings save shows toast instead of legacy WP admin notice; URL param cleaned on display (#334)
* Added: Reports page KPI skeleton loaders and `aria-busy` coverage (#332, #335)
* Added: Focus return to first `.swh-alert-error` on page load for screen-reader users (#336)
* Added: Ticket list row hover transition and focus rings on row actions and badges (#337)
* Added: `prefers-reduced-motion` global safeguard in `swh-shared.css` (#337)
* Added: E2E test sections 57 (toast) and 58 (reports loading states)
* Changed: Duplicate `.swh-badge` block removed from `swh-frontend.css`

= 3.4.1 =
* Added: Frontend Portal Theme setting — "Force light mode" option pins portal to light mode on sites without dark mode support (#327)
* Fixed: `make e2e-docker` teardown trap now uses absolute path via `$(CURDIR)` so Docker containers reliably stop when make is run from an OneDrive alias path (#325)
* Fixed: Reporting KPI endpoint now checks individual sub-function transients before running SQL, eliminating redundant queries on a KPI cache miss (#326)

= 3.4.0 =
* Added: Frontend dark mode via `prefers-color-scheme: dark` token overrides in `swh-shared.css`; escape hatch via `[data-swh-theme="light"]` (#321)
* Added: Shared `.swh-empty-state` component applied to My Tickets portal, admin ticket list, canned responses, and assignment rules (#319)
* Added: Portal My Tickets replaced table with accessible `.swh-ticket-card-list` card layout (#320)
* Added: Email template branded header band with logo, site name, and footer; `swh_email_logo_url` option (#317)
* Added: Reporting KPI stats cards (Total Tickets, Open, Avg Resolution, Avg First Response) above chart grid (#318)
* Added: Settings tab dashicons, General tab fieldset groups, and `.swh-danger-zone` CSS class (#323)
* Added: Ticket editor `.swh-ticket-panel` group layout with status colour dot (#322)
* Changed: Pre-push hook requires Docker (no host PHP fallback) (#313)
* Removed: Claude Code Review CI workflow — replaced by manual `/review` invocation (#312)

= 3.3.0 =
* Added: RTL stylesheet (`swh-rtl.css`) with directional overrides; loaded conditionally via `is_rtl()` (#125)
* Added: WCAG 2.2 AA heading hierarchy — screen-reader h2 on submission form; h2→h4 skip fixed in portal close CTA (#170)
* Added: Responsive breakpoints for admin ticket list, meta boxes, settings tabs, and frontend form (#251)
* Added: Empty-state messages for report charts when no ticket data is available (#254)
* Added: Styled file input — removed last inline style; CSS class-driven (#255)
* Added: Real upload progress bar via `XMLHttpRequest.upload.onprogress` (#256)
* Added: Unsaved-changes `beforeunload` warning on the settings page (#257)
* Changed: Ticket editor conversation bubbles use semantic CSS classes instead of inline styles; notes visually distinct from public replies (#253)
* Changed: Additional design tokens added to `swh-shared.css` — surface, focus, success-accent, text-secondary, bg-highlight, track (#250)
* Changed: Remaining hard-coded hex values in `swh-admin.css` and `swh-frontend.css` replaced with design tokens
* Fixed: Ticket editor merge form AJAX network errors now display an inline error message (#252)
* Changed: `SWH_VERSION` bumped to `3.3.0`

= 3.2.0 =
* Added: `make test-docker` — full gate (lint/PHPCS/PHPStan/PHPUnit/Semgrep) inside the phptest container; no host PHP or semgrep required (#292)
* Added: `make e2e-docker` — self-contained E2E; spins up Docker stack, runs Playwright suite with MailHog, tears down in one command (#294)
* Added: `make coverage` — PHPUnit coverage report (Clover) via pcov (#301)
* Added: MailHog automated email assertions in E2E suite (#288); `mailhog/mailhog:v1.0.1` service added to `docker-compose.test.yml` (#295)
* Added: `docker/mailhog-smtp.php` MU-plugin routes `wp_mail()` through MailHog SMTP when `MAILHOG_SMTP_HOST` is set (#296)
* Added: `coverage.yml` CI workflow — PHP 8.2 + pcov, uploads Clover report to Codecov (#301)
* Added: `release.yml` CI workflow — builds ZIP and creates GitHub Release on `v*.*.*` tag push; replaces manual ZIP step (#302)
* Added: Pre-push hook auto-detects Docker; prefers `make test-docker`, falls back to `make test` (#293)
* Fixed: Expired portal token page now shows an error alert with a direct link to the ticket lookup form instead of a blank error (#258)
* Changed: Status badges use modern pill styling (`border-radius:9999px`) replacing the legacy Bootstrap-era alert colours (#259)
* Changed: CSS custom properties extracted to `swh-shared.css` — single source for colour, spacing, radius, and font tokens (#260)
* Changed: CSAT star widget upgraded with `role="radiogroup"` / `role="radio"` ARIA semantics and keyboard navigation (#262)
* Changed: Sortable admin column headers receive `aria-sort="none"` via inline script (#263)
* Changed: Admin menu unread badge has `aria-live="polite"` and descriptive `aria-label` (#264)
* Changed: All font sizes and spacing now reference design tokens — `--swh-font-*`, `--swh-space-*` (#265, #266)
* Changed: Active settings tab position persisted in `sessionStorage` and restored on reload/form submission (#267)
* Changed: Progress bar indeterminate animation wrapped in `prefers-reduced-motion: no-preference` (#268)
* Changed: CSAT star rating uses `clamp(22px, 5vw, 28px)` for responsive sizing instead of fixed `28px` (#269)
* Changed: Honeypot fields use `clip-path:inset(50%)` off-screen technique instead of `left:-9999px` (#270)
* Changed: Merge Ticket section collapsed by default with a `max-height`/`opacity` expand transition (#271)
* Changed: Ticket lookup form toggle animates with `max-height`/`opacity` slide instead of instant show/hide (#272)
* Changed: File attachment inputs wrapped in a drag-and-drop zone accepting `dragover`/`drop` events (#273)
* Changed: After file selection/drop, UI displays per-file type icon + filename + human-readable size (#274)
* Changed: CSAT rating prompt auto-dismisses after 60 seconds (#275)
* Changed: `SWH_VERSION` bumped to `3.2.0`

= 3.1.0 =
* Fixed: Conversation timestamps now use `wp_date()` with UTC source (`comment_date_gmt`), respecting the site timezone and date/time format options (#121)
* Fixed: Portal ticket title promoted to `<h1>` for correct heading hierarchy (#247)
* Fixed: Conversation log max-height now uses `60vh` viewport-relative CSS class instead of fixed `400px` inline style (#248)
* Fixed: Ticket UID block inline styles extracted to `.swh-ticket-uid` CSS class (#249)
* Added: Dedicated "Send Reply" and "Save Note" buttons in the ticket editor conversation meta box (#97)
* Added: Unread reply count badge (`.awaiting-mod`) on the admin menu item; clears when the ticket is opened (#101)
* Added: `swh-has-unread` CSS class on ticket list rows with new client replies; cleared on admin view (#102)
* Added: "Send Test Email" button in Settings → Email Templates with inline AJAX feedback (#103)
* Added: `languages/simple-wp-helpdesk.pot` translation file for i18n support (#123)
* Added: `Makefile` local gate — `make test` (lint/phpcs/phpstan/phpunit/semgrep), `make e2e` (Playwright), `make test-all` (#276)
* Added: Pre-push git hook runs `make test` before every push (#277)
* Added: Docker Compose test stack (`docker-compose.test.yml`) with WordPress, MySQL, WP-CLI, and phptest services (#278, #279)
* Added: GitHub Actions PHP matrix (7.4/8.1/8.2/8.3) with lint, PHPCS, PHPStan, PHPUnit, and Composer audit (#280, #282)
* Added: GitHub Actions E2E matrix (WP 5.3 + latest) running Playwright in Docker (#281, #287)
* Added: PR template with pre-PR gate, E2E coverage, and release checklists (#283)
* Added: `testing/.env.example` documenting all test environment variables (#284)
* Changed: `swh_send_email()` now returns `bool` (the `wp_mail()` return value) instead of `void`
* Changed: `SWH_VERSION` bumped to `3.1.0`

= 3.0.0 =
* Added: Categories / departments taxonomy (`helpdesk_category`) with admin column and ticket-list filter (#127)
* Added: Ticket templates — pre-filled request types selectable at submission, stored as `_ticket_template` meta (#132)
* Added: CC / Watcher support — comma-separated CC addresses on tickets; outgoing email sends Cc headers (#129)
* Added: First response time tracking — `_ticket_first_response_at` meta set on first staff reply, shown in ticket editor (#136)
* Added: Ticket merge — move all replies from a source ticket into a target ticket via admin UI (#133)
* Added: SLA breach alerts — configurable warn/breach hour thresholds, hourly cron, row CSS classes, admin digest email (#128)
* Added: Auto-assignment rules — JS rule builder maps categories to assignees; applied on ticket submission (#126)
* Added: Reply-by-email inbound webhook at `/wp-json/swh/v1/inbound-email` with Bearer token auth and quoted-reply stripping (#131)
* Added: Reporting dashboard — status breakdown (doughnut), weekly trend (bar), avg resolution time, avg first response time with Chart.js (#135, #137)
* Added: PHPUnit origname test for `swh_handle_multiple_uploads()` (#241)
* Added: PHPUnit CSAT handler building-block tests (#242)
* Added: PHPUnit `ReportingTest` covering `swh_report_status_breakdown()` and `swh_report_avg_resolution_time()` row exclusion
* Added: PHPUnit `InboundEmailTest` covering ticket-ID parser, sender validator, and quoted-reply stripper

= 2.5.0 =
* Added: PHPUnit + WP-Mock unit test infrastructure (HelpersTest, EmailTest, TicketTest)
* Added: reCAPTCHA Enterprise support — new settings for Project ID, API Key, Score Threshold, and Enterprise Assessment API
* Added: CSAT rating now rejected when ticket status is not the configured closed status
* Added: User-visible error when wp_insert_post() fails on ticket submission
* Added: Skipped upload count included in submission response when files exceed size limit
* Added: PCRE failure logging and template preservation in swh_parse_template()
* Added: JS string localisation for canned response UI via wp_localize_script (swhAdmin.i18n)
* Added: aria-label on all canned response title and body inputs (PHP-rendered and JS-built rows)
* Added: Typed wrapper helpers for PHPStan L9 (swh_get_string_meta, swh_get_int_meta, swh_get_string_option, swh_get_int_option, swh_get_string_comment_meta)
* Added: i18n wrapping for swh_plugin_description_html() strings
* Changed: PHPStan raised to Level 9 with full mixed-type narrowing
* Changed: actions/checkout bumped v4→v6 in CI workflows
* Fixed: Double wp_unslash() on canned response save removed
* Fixed: Attachment origname now stored with sanitize_text_field (preserves spaces) instead of sanitize_file_name
* Fixed: get_posts() return values guarded with is_array() in class-portal.php
* Fixed: My Tickets "View" cell now shows fallback text when link is unavailable
* Fixed: Lookup email skipped (with log entry) when no usable ticket links can be generated
* Fixed: [helpdesk_portal] shortcode docblock updated to reflect My Tickets / lookup form no-token behaviour

= 2.4.2 =
* Fixed: Correct icon now shown in expanded admin sidebar menu (favicon-32.png restored as SWH_MENU_ICON)
* Changed: Plugin icons now bundled in assets/ instead of loaded from external CDN

= 2.4.1 =
* Fixed: Original filenames with spaces now preserved correctly in attachment meta (sanitize_file_name replaced with sanitize_text_field)
* Fixed: Backslashes in canned response titles/bodies no longer stripped on save (removed redundant wp_unslash in settings handler)
* Fixed: default_status shortcode attribute now correctly applied (array_keys wrapper removed from status validation)

= 2.4.0 =
* Changed: Plugin author updated to Sean Mousseau with link to GitHub repository
* Changed: Plugin details modal now shows full feature list instead of the bare plugin header description
* Fixed: Extra blank line between changelog versions removed from readme.txt

= 2.3.0 =
* Added: My Tickets Dashboard — portal without token shows open ticket table for logged-in users or lookup form for guests
* Added: Original attachment filenames preserved and displayed as link labels in portal and admin sidebar
* Added: XHR upload progress bar on ticket submission form
* Added: CSAT satisfaction prompt (1–5 stars) shown to client after closing a ticket; rating stored in _ticket_csat meta
* Added: Humanised timestamps in portal conversation history ("3 hours ago", "Yesterday", etc.)
* Added: [submit_ticket] / [helpdesk_portal] shortcode attributes: show_priority, default_priority, default_status, show_lookup
* Added: Playwright/pytest browser test suite (34 end-to-end scenarios)
* Changed: Resolved → Close CTA redesigned as a prominent two-part block (primary CTA + de-emphasised reply link)
* Changed: PHPStan analysis level raised from 6 to 8 (zero errors; added non-object and foreach guards)
* Fixed: Shortcode detection in page dropdown now uses has_shortcode() for reliable attribute-aware matching
* Fixed: Canned response Insert button non-functional in ticket editor (swh-admin.js not enqueued on post.php)
* Fixed: Canned responses not cleaned up on factory reset or plugin uninstall
* Fixed: Bulk status change now syncs _resolved_timestamp meta
* Fixed: wp_unslash() applied to canned response POST inputs before sanitization
* Fixed: Duplicate icon constant define block removed

= 2.2.0 =
* Added: Bulk "Set Status" action on ticket list for all configured statuses with confirmation notice
* Added: Shortcode annotations in Helpdesk Page dropdown (shows [submit_ticket] / [helpdesk_portal] where found)
* Added: Canned Responses — manage reply templates in Settings; insert picker in ticket editor
* Added: Plugin branding icons in admin menu, Settings header, and WordPress update UI
* Changed: PHPStan analysis level raised from 5 to 6 (zero errors)
* Fixed: CDN icon constants (SWH_ICON_1X, SWH_ICON_2X, SWH_MENU_ICON) were used but never defined at runtime
* Fixed: CDP test transient priming and curl availability guard

= 2.1.0 =
* Added: Ten extensibility hooks for customizing statuses, priorities, email headers, templates, file types, submission data, auto-close threshold, and rate limit TTL
* Added: ARIA tab interface on settings page with full keyboard navigation (Arrow, Home, End keys)
* Added: Explicit label associations on all admin and frontend form inputs
* Added: ARIA live regions — role=log on conversation, role=status on success messages, role=alert on error messages
* Added: aria-hidden on honeypot wrappers, aria-expanded on lookup toggle
* Added: Dedicated swh-admin.css asset (extracted from inline PHP)
* Added: Inline docblocks on all hook registrations and PHPDoc on all functions
* Changed: var → const/let in JavaScript files; multi-line CSS rule format; normalised PHP brace style and indentation; HTML void element audit
* Fixed: Focus styles restored (2px focus rings on form controls and buttons)
* Fixed: PHPStan level-5 type errors resolved; PHPCS zero warnings

= 2.0.0 =
* Changed: Refactored single-file architecture into modular file structure with includes/, admin/, and frontend/ directories
* Changed: Replaced custom GitHub updater with plugin-update-checker library
* Added: Conditional blocks in email templates (`{if key}...{endif key}`)
* Added: Optional `[helpdesk_portal]` shortcode for standalone portal pages
* Added: WordPress-compliant readme.txt
* Fixed: Attachment links in emails now show clean filenames instead of raw query parameters
* Fixed: Settings save now redirects back to the correct settings page and tab
* Fixed: Client reopen form silently did nothing when submitted without text or attachments
* Fixed: Closing a ticket blocked immediate reopen due to shared rate limit key; each action now has its own key
* Fixed: Changing Settings → Helpdesk Page had no effect on generated portal links; setting is now read directly
* Fixed: New-ticket emails linked to the submission page instead of the configured portal page

= 1.9.0 =
* Added: Configurable portal token expiration (default 90 days) with auto-rotation on lookup
* Added: Persistent rate limiting via wp_options (survives cache flushes)
* Added: Cron job locking to prevent duplicate processing
* Added: Comment isolation from WordPress feeds, widgets, and comment counts
* Added: Meta cache priming for admin list and cron loops
* Added: Optional technician restriction to assigned tickets only
* Added: Inline DOM notifications replace browser alert() dialogs
* Fixed: Missing is_wp_error() checks on wp_insert_post and wp_insert_comment
* Fixed: Header injection in file proxy Content-Disposition
* Fixed: intval() changed to absint() for ticket ID sanitization
* Fixed: Extra closing div tag in error output
* Changed: Thorough uninstall cleanup (cron hooks, upload dir, rate-limit options, technician role)

= 1.8 =
* Added: CDN/proxy-aware rate limiting
* Added: Protected file uploads with proxy endpoint
* Added: Anti-spam on portal forms
* Added: Client ticket lookup with email resend
* Added: Internationalization (i18n) support

== Upgrade Notice ==

= 4.3.0 =
Inbound email replies can now carry attachments, so requests get larger: check `post_max_size`, `memory_limit` (at least 5 times `post_max_size`) and your web server's body limit, and keep PHP's `display_errors` off. Senders that post text only need no change.

= 4.2.3 =
Ticket hooks now fire after the change is fully stored; a new filter turns that off. Updating removes a satisfaction rating left on a ticket reopened earlier, so it can be rated again. Back up first.

= 4.2.2 =
New uploads get a random suffix in their stored name; files uploaded earlier keep theirs. A ticket PATCH with expected_version that mixes valid and invalid fields is now refused whole. Safe drop-in upgrade.

= 4.2.1 =
Correctness patch. A reply's attachment link in REST and webhooks now needs an API key with read scope to download, or a logged-in WordPress user with the right capability (files in the helpdesk folder only; Media Library files stay public). REST clients that send `"expected_version": null` in a ticket PATCH now get a 400 and must leave the key out. No data-shape changes otherwise; safe drop-in upgrade.

= 4.2.0 =
Attachment Retention Days, if on, now deletes files of old replies. A ticket link opens only its own files; links of tickets merged earlier lose their files. Wrongly stored statuses are repaired once. Back up first.

= 4.0.7 =
Security + documentation maintenance release. Cleared 7 Dependabot alerts on build-time devDeps (none ship in the plugin). REST API docs scaffolded ahead of v4.1.0. Multi-agent fact-check audit of internal docs caught and fixed factual errors. CHANGELOG CI gate now auto-skips docs-only PRs. No data-shape changes; safe drop-in upgrade.

= 4.0.6 =
Accessibility patch. Settings page list-of-rows sections (canned responses, ticket templates) now use proper list semantics. Auto-assignment rules table gains per-row aria-labels. Portal v2 CSAT widget announces itself to screen readers. Settings tab buttons get the documented focus ring on keyboard navigation. Plus the v3.4.x RC tooling — paramiko-based SSH executor — landed earlier in the cycle. No data-shape changes; safe drop-in upgrade.

= 4.0.5 =
Settings page polish + RC tooling. Tab bar now wraps cleanly instead of leaving orphan rows visually detached; section headings are consistent across all tabs; duplicate Theme controls removed; Anti-Spam Turnstile fields hide when not in use. Internal docs refresh from RC-build lessons. Extended-test scripts now use paramiko for SSH. `qs` build-dep auto-bumped. No data-shape changes; safe drop-in upgrade.

= 4.0.4 =
Bug-fix patch: portal v2 now renders the CSAT widget after a client closes a ticket (the v4.0.3 toggle was a no-op on portal v2); frontend submissions with `swh_default_assignee` set via wp-cli no longer skip the assignee email; Email Templates tab gains consistent `(Subject)` labels and groups "Ticket Merged" under the Client section. Safe drop-in upgrade.

= 4.0.3 =
Settings UX patch: new **Portal** and **Integrations** tabs surface configuration for previously-hardcoded features (CSAT widget) and existing storage groups (inbound webhook secret). No schema changes; safe drop-in upgrade.

= 4.0.2 =
Bug-fix + small-feature patch: drawer assignment now works, assignee emails fire from drawer/bulk paths, webhook replies show per-message authors, drawer shows unread-reply indicator, and users can pin a default inbox view. Safe drop-in upgrade with a one-shot meta-key migration for any tickets assigned via the broken drawer flow.

= 4.0.1 =
Bug-fix patch: default email subjects now include `[{ticket_id}]` so client replies actually reach the inbound webhook. Safe to install; existing customised subjects are preserved.

= 4.0.0 =
Major release: PHP 8.0+ and WordPress 6.0+ now required. Includes a new workflow-first inbox, portal v2, settings migration, and optimistic-concurrency version guard. Read the changelog before upgrading. Back up your database first.

= 3.1.0 =
Locale-aware timestamps, unread reply indicators, and the new test-email tool. Upgrade recommended.

= 2.5.0 =
Security patch: empty portal tokens are now rejected before hash comparison (previously `hash_equals('','')` could bypass access control). Also adds reCAPTCHA Enterprise support, PHPStan L9, PHPUnit tests, and several bug fixes. Upgrade recommended.

= 2.4.0 =
Cosmetic release: author attribution corrected, plugin details modal now shows the full feature description.

= 2.0.0 =
Major refactor release. Modular file structure, improved email templates with conditional blocks, optional dedicated portal page, and several bug fixes including portal link routing and client reopen flow. Includes all v1.9.0 security features. No breaking changes.

= 1.9.0 =
Security hardening release. Adds token expiration, persistent rate limiting, and comment isolation. Recommended for all users.
