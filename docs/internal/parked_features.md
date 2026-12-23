# Parked Features (living document)

Features that were on a roadmap (or seriously considered) and have been intentionally deprioritized. Not cancelled — parked. Each entry says **why it's parked** and **what would have to change** to bring it back.

Last updated: 2026-12-22

---

## Zapier app

**Originally:** v4.3.0 — issue [#382](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/382) (closed 2026-05-04, "not planned").
**Parked:** 2026-05-04.

### Why parked

- Maintainer (Sean) doesn't use Zapier and has no internal pull for it.
- Separate repo + Zapier platform compliance is a meaningful maintenance surface (auth flows, schema drift, listing reviews).
- The v4.1 REST API + v4.2 signed webhooks cover the same automation use cases for users on Zapier, Make, n8n, IFTTT, or anything custom.
- A community-built Zapier wrapper can sit on top of the public API later without us owning it.

### What would bring it back

- Real, repeated user requests (not "would be nice" — actual people asking).
- A community contributor willing to own the Zapier-side code.
- Direct revenue tie (e.g. paid tier where Zapier listing is a meaningful acquisition channel).

### Successor / alternative

v4.1 REST API ([#362](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/362)–[#370](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/370)) + v4.2 webhooks ([#371](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/371)–[#378](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/378)).

---

## Native Slack, Microsoft Teams and Discord integrations

**What it was:** v4.3.0 milestone ([#21](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/21)): [#379](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/379) Slack, [#380](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/380) Teams, [#381](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/381) Discord, each a pre-formatted message to the service's incoming webhook. Removed 2026-12-19 by maintainer decision; the issues are closed as not planned.

**Why removed:** maintainer decision. Points recorded with it:
- Each one is its own payload format (Slack blocks, Adaptive Cards, Discord embeds) to keep up with as the providers change them.
- The v4.2 signed webhooks already reach these services through the operator's own receiver or an automation service (Make, n8n, Zapier's "Catch Hook").

**What would bring it back:** a maintainer decision, for example a community contributor willing to own a provider's integration, or clear demand that webhooks plus an automation service don't meet.

**Successor / alternative:** outbound webhooks (`docs/developer/webhooks.md`), the REST API, and the action hooks. The FAQ entry "Can I integrate with Slack / Teams / Discord / Zapier?" tells operators how.

---

## Integrations overview page

**What it was:** v4.3.0, [#385](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/385): a **Settings → Integrations** landing view with one card each for the REST API, webhooks, inbound email and SMTP. **Parked:** 2026-12-21.

**Why parked:** without Slack, Teams, Discord and Zapier, the page would show four cards above an **Integrations** tab that already shows those four things, and the SMTP card can't report a real status.

**What would bring it back:** the maintainer's review after v4.3.0 ships (keep or drop).

**Successor / alternative:** the **Integrations** tab itself.

---

## Inbound email threading by `In-Reply-To` / `References`

**What it was:** part of [#383](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/383), split out as [#671](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/671). **Parked:** 2026-12-21.

**Why parked:** every outbound template keeps the `[TKT-XXXX]` subject tag, which already matches a reply to its ticket, and reply-by-email is lightly used, so the gain is small.

**What would bring it back:** unmatched replies showing up in practice, or the maintainer's review after v4.3.0 ships.

**Successor / alternative:** keep the tag in the subject.

---

## HTTP Basic auth on the inbound webhook

**What it was:** raised during v4.3.0 planning, [#673](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/673): accept the inbound secret as a Basic-auth password, so services that can't send a Bearer header (Postmark, SendGrid) could post directly. **Parked:** 2026-12-21.

**Why parked:** pending a change to the [bearer auth ADR](adr/0005-bearer-auth-inbound-webhook.md) and a security review (credentials in the provider's stored URL, Apache stripping `Authorization`, logging of URLs with credentials). Reason to confirm with maintainer.

**What would bring it back:** the maintainer's review after v4.3.0 ships, with a new or amended ADR.

**Successor / alternative:** the relay in the [reference adapter](../examples/inbound-email/README.md).

---

## DKIM verification in the plugin (not planned)

**What it was:** part of [#383](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/383). **Decided:** 2026-12-21. This one is not parked for review.

**Why not:** checking the sender (SPF, DKIM, DMARC) is the mail service's job. The plugin trusts what reaches its webhook and never sees the original message. See [the security model](security-model.md).

**What would bring it back:** the plugin receiving mail itself over SMTP.

**Successor / alternative:** enforce SPF, DKIM and DMARC on your mail server.

---

## Candidates to consider parking

These are still on the roadmap but worth a deliberate keep/park decision before they land. Not parked yet — listed here so the question is in front of us.

### Indigo design refresh ([#355](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/355)) — RESOLVED

**Decision (2026-05-22):** Option A — shipped as opt-in in v4.0.0 as the **Violet theme**. Setting: `swh_settings_general.use_violet_theme` (default false). Palette: Vivid Violet (violet-800 primary, Geist Sans typography). Scope: admin + portal; emails out of scope.

See:
- Design spec: `docs/superpowers/specs/2026-05-22-v4.0.0-violet-theme-design.md`
- Implementation plan: `docs/superpowers/plans/2026-05-22-v4.0.0-violet-theme.md`
- CHANGELOG entry under v4.0.0

---

## Format

Each parked entry should answer:
1. **What it was** — milestone + issue link + date parked.
2. **Why parked** — concrete reasons, not "we'll get to it."
3. **What would bring it back** — the trigger conditions for un-parking.
4. **Successor / alternative** — what users do instead.

Don't park things silently. If something gets dropped from a milestone, it lands here with reasoning, even if the answer is "no real demand yet."
