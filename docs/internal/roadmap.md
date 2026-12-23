# Roadmap — north star

The **living roadmap** for Simple WP Helpdesk. This is the top-level view: where the product is going, on what time horizon, and what we are deliberately not doing.

Per-version execution detail lives in `release_v4.x.x_roadmap.md` (active) and `archive/release_v3.x.x_roadmap.md` (shipped). Indefinitely deferred ideas live in `parked_features.md`. Free-floating brainstorm content (unapproved) lives in `new_features_discussion.md`.

> Nothing in this document is committed until it lands in a milestone with user approval. Roadmap entries are **directions**, not promises.

---

## Identity

Before adding to this roadmap, every idea is checked against the plugin's identity:

- **Native WordPress.** No third-party SaaS, no custom DB tables, no required external services.
- **Lightweight.** A site running SWH should not feel slower than one without it.
- **Operator-controllable.** Every behavior is a setting, a hook, or a filter.
- **Secure by default.** Tokens are constant-time-compared. Inputs are sanitized. Outputs are escaped. CSRF is enforced. Capabilities are checked.
- **Accessible.** WCAG 2.2 AA in both themes, both surfaces.
- **i18n-complete.** Every string translatable.

Ideas that violate identity don't make the roadmap — they go to `parked_features.md` with a rationale, or get reshaped until they fit.

---

## Horizons

| Horizon | Meaning |
|---|---|
| **Now** | Currently shipping work — the active milestone. |
| **Next** | The next milestone after the current one. Themes are settled; specific issues are mostly in. |
| **Later** | Direction we're heading, theme-only. No issue-level commitment yet. |
| **Watching** | Things we're aware of but haven't decided whether to pursue. |

---

## Now

**v4.3.0 — Email attachments and fixes.** Ready for release ([milestone](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/21); `plan_v4.3.0.md`; flipped to released after the tag).

- Inbound email replies keep their file attachments ([#383](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/383), browser tests [#386](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/386)).
- Ticket-save and satisfaction-rating edge cases ([#651](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/651), [#652](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/652), [#653](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/653)).
- Reports, command palette, portal title, contrast, toast and dark-mode fixes ([#660](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/660), [#661](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/661), [#662](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/662), [#663](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/663), [#666](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/666), [#670](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/670)).
- Inbox views list "In Progress" tickets and renamed statuses ([#678](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/678)).
- Release-runbook and test-tooling gaps ([#664](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/664)) and the Semgrep dependency alerts ([#672](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/672)).

See `release_v4.x.x_roadmap.md` for the issue list.

**v4.2.3 — Polish.** Released 2026-12-21 (`archive/plan_v4.2.3.md`). Reports and dark-mode fixes, keyboard use, portal v2 and ticket files, a Satisfaction tile, ticket edits stored in one transaction, webhook pause and resend fixes, and a working integration test suite (#593, #596, #597, #630, #632).

**v4.2.2 — Concurrency and security.** Released 2026-12-18 (`archive/plan_v4.2.2.md`). New uploads never reuse a deleted file's name (#619). The REST ticket version check becomes one atomic step (#590), and webhook writes become compare-and-set so simultaneous changes can't undo each other (#587, #623). The open Dependabot and code-scanning alerts are cleared (#622). No new features.

**v4.2.1 — Correctness patch.** Shipped 2026-12-18. A sweep of saves, deletes, upgrades, SLA, webhooks and the REST API so that a failed step no longer leaves half-saved data or a wrong answer. No new features. Its plan is `archive/plan_v4.2.1.md`.

**v4.2.0 — Outbound webhooks and signing.** Signed HTTPS requests to an operator's own service when a ticket event happens: a management screen, a queue with retries, a delivery log with Resend, an address check that keeps webhooks off the private network, and [a guide for the developer who receives them](../developer/webhooks.md).

---

## Next

Not planned yet. After v4.3.0 ships, the maintainer reviews the parked items: the Integrations overview page ([#385](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/385)), email threading ([#671](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/671)) and Basic auth on the inbound webhook ([#673](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/673)). See `parked_features.md`.

DKIM verification is not planned: it is the mail service's job. Native Slack, Microsoft Teams, Discord and Zapier integrations are not planned either; the v4.1 REST API and the v4.2 signed webhooks connect the helpdesk to those services.

---

## Later

In rough order of strategic priority. No commitment until promoted to a milestone.

### Workflows & automation

Operator-defined rules ("when a ticket sits in `Resolved` for 7 days, auto-close and notify"; "when a ticket from a VIP email arrives, set priority to High and assign to Sean"). Distinct from the current single-purpose Auto-Close and Auto-Assignment features — generalized rule engine.

### Multi-mailbox support

Support multiple inbound mailboxes per site, each with its own `_ticket_email` matching rule and routing default. Pairs with `sender_mismatch` improvements on the inbound webhook (handle CC'd replies, group replies, distribution lists).

### Knowledge base / canned-response evolution

Promote canned responses from a flat list into a categorized library with search. Eventually: AI-assisted suggestion ("this question looks like Q15 from your KB — insert the answer?").

### Advanced reporting

CSAT trends, technician scorecards, response-time histograms, SLA compliance reports. Export to CSV / PDF.

---

## Watching

We aren't committing to these, but they're on our radar:

- **Block editor (Gutenberg) blocks for `[submit_ticket]` and `[helpdesk_portal]`.** Many sites are now block-only; shortcode-only is increasingly second-class.
- **WP CLI subcommands** (`wp swh ticket list`, `wp swh purge-old-attachments`, etc.) for ops automation.
- **Custom statuses with workflow states** (allowed transitions, not just a free list of labels).
- **WP_DEBUG-aware verbose logging** that doesn't leak PII.
- **Multisite support.** Currently single-site only; multisite is a non-trivial expansion of the security model.

---

## Explicitly not doing

For the record — these have been considered and rejected, with rationale:

| Idea | Why not |
|---|---|
| Custom DB tables | Conflicts with "no custom DB tables" identity. Comments + post meta have served us through v4. |
| Bundled SMTP / outbound mail provider | WordPress already has WP Mail SMTP and equivalents. Adding another would be reinventing a mature ecosystem. |
| Cloud-hosted SaaS option | Conflicts with "native WordPress, data stays on your server" identity. |
| Replacing WP Comments as the reply storage | Same as custom tables. Comments are battle-tested and hooked-everywhere. |
| Required Composer install at runtime | The plugin ships `vendor/` committed. Site admins can't run `composer install`. |

Long-form rationales for any of the above live in `parked_features.md`.

---

## How this doc gets updated

- **Promote** when a Later/Watching item moves into Next: open the milestone, the issues, update `release_v4.x.x_roadmap.md`, and move the entry from Later/Watching into Next here.
- **Demote** when a Next item slips: move it back to Later with a one-line note about what blocked it.
- **Park** when an idea is rejected: cut from this doc, paste into `parked_features.md` with rationale.
- **All edits require user approval** before merging.

When updating, also touch `release_v4.x.x_roadmap.md` if the change affects a near-term milestone, and CLAUDE.md if the change adds or removes a top-level doc.
