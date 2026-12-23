# v4.x Roadmap (living document)

Major lane. **Breaking changes allowed.** Raises minimums (PHP 8.0, WP 6.0), introduces a new admin paradigm, and lays the integration foundation for everything downstream.

Last updated: 2026-12-22

---

## Lane theme

> Workflow-first admin → eventing → webhooks → email.

Each release builds on the last. The order is load-bearing: **v4.1 needs the v3.7 hooks + v4.0 settings migration, v4.2 needs the v4.1 REST surface, v4.3 needs v4.2 signed webhooks.** Don't reorder.

> ⚠️ **Foundation in v3.7.** Several primitives that v4.x depends on land in v3.7.0 ("v4 Foundations") rather than v4.0 — lifecycle action hooks, `swh_get_option()` helper, deprecation helper, JS architecture, PSR-4 autoload, component inventory, perf baseline. See `archive/release_v3.x.x_roadmap.md` for the full list. v4.x assumes those primitives are in place.

---

## v4.0.0 — Workflow-First Admin

Milestone: [#18](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/18) — 0/12 closed
Theme: Inbox-style triage, command palette, portal v2, modernization. Breaking changes allowed.

See [`docs/internal/component-inventory.md`](component-inventory.md) for the existing component manifest and v4.0 gaps.

### Foundation

- [x] [#356](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/356) — Settings schema migration (`swh_options` → topic sub-options) — **enables v4.1 API key storage**
- [x] [#357](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/357) — Bump PHP minimum to 8.0
- [x] [#358](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/358) — Bump WordPress minimum to 6.0
- [x] [#360](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/360) — Deprecate pre-3.0 filter hooks

### Admin UX rewrite

- [x] [#349](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/349) — Inbox-style Tickets admin page
- [x] [#350](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/350) — Quick-reply drawer from inbox preview
- [x] [#351](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/351) — Command palette (Ctrl/Cmd+K)
- [x] [#352](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/352) — Saved views (per-user filter persistence)
- [x] [#353](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/353) — Sticky bulk-action bar on selection

### Frontend + reporting

- [x] [#354](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/354) — Portal v2 — conversation-first layout
- [x] [#355](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/355) — Indigo design refresh (opt-in) + typography upgrade — shipped as **Violet theme** opt-in
- [x] [#359](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/359) — Reports redesign — drill-down + period-over-period

### Migration cost

- v3.5 → v4.0 upgrade routine handles `swh_options` split-out.
- Hosts on PHP 7.4 / WP 5.3–5.9 stay on the v3.6 LTS branch.

---

## v4.0.x patch series — bug-fix lane between v4.0.0 and v4.1.0

Locked sequence (agreed 2026-05-25). Each patch ships independently; later items don't depend on earlier ones except where noted.

### v4.0.1 ✅ shipped 2026-05-25

Single-issue patch — closes [#433](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/433): default email subject templates now wrap `[{ticket_id}]` so client replies actually reach the inbound webhook. RC-verified end-to-end via `webhook_roundtrip.py` against the live dev environment.

### v4.0.2 — 5 issues

Milestone: [#24](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/24). Bug-fix batch. Surfaced during v4.0.0 deep-dive sweep + RC testing.

### v4.0.3 — Settings page revamp

Milestone: [#27](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/27). Correctness patch on the storage-group ↔ UI-tab gap left over from v4.0.0 (#356). Closes the "features advertised with no way to use them" issue surfaced 2026-05-25.

- [#470](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/470) — Umbrella: align admin UI tabs with the 7 storage groups
- [#471](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/471) — New **Portal** tab: CSAT operator controls (previously hardcoded) + portal/admin theme settings
- [#472](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/472) — New **Integrations** tab (sparse): inbound webhook secret + coming-soon placeholders for v4.1/v4.2/v4.3
- [#473](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/473) — Docs sync (config-reference, data-dictionary, roadmap)
- [#474](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/474) — Playwright sections 74 (Portal/CSAT) + 75 (Integrations)

**Decision deferred:** reCAPTCHA stays on the Anti-Spam tab. Moving it to Integrations would fragment a cohesive panel (JS-driven row hiding tied to `spam_method`). Revisit in v4.1 when API-key management lands and a real "third-party credentials" pattern exists.

**Notifications tab also deferred** — `Migration.php` explicitly leaves that group unseeded; nothing to surface yet.

### Renumbered patches

- v4.0.4 (was v4.0.3) — Milestone [#25](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/25). Email-templates wording tweaks (#439, #440).
- v4.0.5 (was v4.0.4) — Milestone [#26](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/26). Docs + dev-experience cleanup. Includes:

- [#441](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/441) – [#447](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/447) — extended-test runbook docs + dev-experience refactors surfaced while building the RC suite
- [#453](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/453) — clear 8 Dependabot alerts (npm devDeps; zero end-user impact)
- [#458](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/458) — finish the deferred E2E selector sweep (~10 legacy-PHP tests)

### After v4.0.4 — comprehensive documentation review

Full pass before v4.1 work starts. Scope (agreed 2026-05-25):

1. `docs/internal/*.md` — architecture, invariants, conventions, test/security/API contracts, data dictionary, config reference, design guide, component inventory, JS arch, perf baseline, release roadmaps
2. `docs/*.md` operator docs + **the GitHub Pages site itself** (`docs/index.md`, Jekyll config, plugin/feature pages) — full rewrite-or-prune pass; Pages site is currently a "dog's breakfast" per operator
3. `CLAUDE.md` (root) — sanity-check after the rest is fixed

Why this timing: v4.0.x patches will surface 2–3 doc-rot items per release that are cheaper to fold in once at the end. v4.1's major additions (event surface, public REST) will rewrite chunks of `api-contract.md` and `data-dictionary.md` anyway — starting v4.1 from a clean doc baseline is the goal.

### After docs review — finish v4.x test refactor

Close [#458](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/458) if not already absorbed into v4.0.4. This is the last of the PR 4.x sweep (selector conversions for legacy PHP admin/settings tests). Lower priority than docs, but blocks the "every E2E test uses semantic selectors" exit criterion in `test-coverage-matrix.md`.

---

## v4.1.0 — Event Surface & REST API

Milestone: [#19](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/19) — 9/9 closed (was 10; lifecycle hooks moved to v3.7). **Shipped 2026-05-27** — tag + milestone closure happen in Phase 12.
Theme: Public REST API v1, scoped API keys, OpenAPI spec, per-key rate limiting. Sits on top of v3.7 lifecycle hooks ([#361](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/361)) and v4.0 settings split ([#356](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/356)).
**Depends on:** v3.7 lifecycle action hooks ([#361](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/361)) + v4.0 settings schema migration ([#356](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/356)).

- ~~[#361](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/361) — Lifecycle action hooks~~ → **moved to v3.7** (de-risks v4.1 by giving hooks a release cycle to settle)
- [x] [#362](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/362) — REST API v1: tickets CRUD (`swh/v1/tickets`) (PR #511)
- [x] [#363](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/363) — REST API v1: replies (`swh/v1/tickets/{id}/replies`) (PR #512)
- [x] [#364](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/364) — REST API v1: read-only endpoints (technicians, categories, settings) (PR #513)
- [x] [#365](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/365) — API key management UI (scoped, per-key rate limit, revocable) (PR #509, #514)
- [x] [#366](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/366) — Per-endpoint capability + permission_callback wiring (PR #510)
- [x] [#367](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/367) — Per-key + per-IP rate limiting (60/min default) (PR #515)
- [x] [#368](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/368) — OpenAPI 3.1 spec + admin Redoc viewer + Pages embed (PR #516)
- [x] [#369](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/369) — Opt-in API access audit log (last 10 accesses per ticket) (PR #517)
- [x] [#370](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/370) — Playwright: 7 new sections (76–82) for REST API (PR #518, #520)
- [x] [#504](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/504) — extended-test-plan §5.2 alignment (Phase 11 docs sweep)

---

## v4.2.0 — Outbound Webhooks & Signing

Milestone: [#20](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/20) — built on `release/v4.2.0`; the issues close when the release is tagged
Theme: HMAC-SHA256 signed outbound webhooks consuming the v3.7 lifecycle action hooks via v4.1's REST surface.
**Depends on:** v3.7 lifecycle action hooks ([#361](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/361)) + v4.1 REST API ([#362](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/362)).

- [x] [#371](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/371) — Subscription UI (per-event checkboxes, secret, target URL)
- [x] [#372](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/372) — HMAC-SHA256 payload signing (`X-SWH-Signature`, timestamp, delivery ID)
- [x] [#373](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/373) — Delivery queue with retries after 1 minute, 5 minutes, 30 minutes, 2 hours and 6 hours (WP-Cron, 6 attempts in all)
- [x] [#374](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/374) — SSRF gate: block private IPs, https-only (`http://localhost` and `http://127.0.0.1` only while `WP_DEBUG` is on, plus exact hosts from the `swh_webhook_allowed_hosts` filter), 10s timeout, 1MB cap
- [x] [#375](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/375) — Delivery log UI (last 100 per subscription, redeliver button)
- [x] [#376](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/376) — Per-subscription test event + ping endpoint validation
- [x] [#377](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/377) — Receiver guide `docs/developer/webhooks.md`, with PHP, Node.js and Python examples that CI runs against one signed fixture
- [x] [#378](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/378) — Playwright: 4 new sections (UI, signing, retry, SSRF), sections 83–86, with a receiver container in the Docker stack

---

## v4.2.1 — Correctness Patch

Shipped 2026-12-18. Fixes only; no new features and no data-shape changes beyond the `_swh_retention_retry_after` and `swh_settings_version` keys. Plan: `archive/plan_v4.2.1.md`. Issues: #580, #581, #582, #583, #586, #588, #589, #599. Issues for 4.2.2 are unchanged.

---

## v4.2.2 — Concurrency & Security

Shipped 2026-12-18. Atomic ticket versions (#590), compare-and-set webhook writes (#587, #623), random upload name suffixes (#619), and the open code-scanning and Dependabot alerts cleared (#622). Plan: `archive/plan_v4.2.2.md`.

---

## v4.2.3 — Polish

Shipped 2026-12-21. Reports and dark-mode fixes, keyboard use, portal v2 and ticket files, a Satisfaction tile, ticket edits stored in one transaction, webhook pause and resend fixes, and a working integration test suite. Plan: `archive/plan_v4.2.3.md`. Issues: #593, #596, #597, #630, #632 (plus PRs #603 and #544). Playwright sections 90–99.

---

## v4.3.0 — Email attachments & fixes

Milestone: [#21](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/21) — 14 issues in scope. Ready for release (flipped to shipped after the tag).
Theme: file attachments from email replies, and the v4.2.3 leftovers. Plan: `plan_v4.3.0.md`. Playwright sections 100–102.

- [x] [#383](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/383) — Inbound email keeps file attachments
- [x] [#386](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/386) — Browser tests: inbound email attachments
- [x] [#651](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/651) — A PHP `exit` mid-save leaves the database connection clean
- [x] [#652](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/652) — A listener error after the save is no longer reported as a failed save
- [x] [#653](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/653) — A rating can't stick on a ticket that staff are reopening
- [x] [#660](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/660) — Reports Weekly Trend counts the first and last day of each week
- [x] [#661](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/661) — Command palette suggestions appear faster
- [x] [#662](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/662) — The portal page title names the ticket
- [x] [#663](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/663) — Light-mode contrast: portal file hint, revoked API key label
- [x] [#664](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/664) — Release runbook and test-tooling gaps
- [x] [#666](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/666) — Toasts pause on hover and focus
- [x] [#670](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/670) — Dark-mode leftovers from the v4.2.3 visual sweep
- [x] [#672](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/672) — Semgrep bump to clear Dependabot alerts
- [x] [#678](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/678) — Inbox views list "In Progress" tickets and renamed statuses (added during the build)

[#384](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/384) (SMTP plugin compatibility) was closed as already done.

Out of scope: DKIM verification (not planned), and [#385](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/385), [#671](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/671) and [#673](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/673) (parked; reviewed after v4.3.0 ships). See `parked_features.md`.

### Follow-ups (outside v4.3.0, no milestone)

Opened while building v4.3.0:

- [#674](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/674) — the `swh_allowed_file_types` filter doesn't change the types the server accepts
- [#675](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/675) — dark mode: legacy ticket list controls are still light
- [#676](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/676) — toasts that stay on screen stack on top of each other
- [#677](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/677) — light mode: revoked API key rows dim their text below 4.5:1
- [#687](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/687) — the browser-test run got about 5 minutes slower per CI leg

Removed 2026-12-19 (not planned; see `parked_features.md`):
- ~~[#379](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/379) — Slack native~~
- ~~[#380](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/380) — Microsoft Teams~~
- ~~[#381](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/381) — Discord~~
- ~~[#382](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/382) — Zapier app~~ (parked earlier)

---

## Open decisions (need user input)

1. **Indigo design refresh ([#355](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/355))** — opt-in or default? Land in v4.0 alongside the inbox redesign or hold for v4.1+? Risks UI churn fatigue if shipped together with the inbox rewrite.
2. **v3.6 LTS branch** — explicit policy or informal? Decide before v4.0 ships so users on PHP 7.4 know what they're getting.
3. **OpenAPI spec hosting ([#368](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/368))** — admin-hidden page (current plan) or also public docs site?

---

## How this doc stays current

- Update milestone tables when issues open/close (just the count + state).
- When a release ships, archive its full section under "Shipped" at the bottom and tighten the next-up section.
- New v4.x ideas → propose in `new_features_discussion.md` first, promote to a milestone issue once shaped.
