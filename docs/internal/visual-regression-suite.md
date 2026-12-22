# Manual Visual Regression Suite

A human-in-the-loop visual sweep run **once per release**, immediately before the `dev → main` PR is opened. Driven by the Playwright MCP against the dev WordPress instance. Output: a folder of dated screenshots under `releases/vX.Y.Z/visual/` plus a sign-off block in the `dev → main` PR description.

**This suite is non-negotiable** — see `planning-and-release-process.md` Gate 3.

---

## Why this suite exists

Automated E2E catches functional regressions (clicks, forms, REST responses). It does **not** catch:

- CSS regressions on previously-working layouts.
- Dark-mode token regressions.
- Spacing / contrast / focus-ring drift introduced by unrelated CSS edits.
- Visual breakage in WP admin chrome states that no E2E spec asserts on.
- Email-template rendering issues that look fine in MailHog's plain renderer but ugly in a real inbox.

The manual suite covers exactly those gaps with a fixed list of pages to capture in fixed states.

---

## Prerequisites

| | Value |
|---|---|
| Dev WP instance | `https://dev-direct.seanmousseau.com/` (see global `~/.claude/CLAUDE.md`) |
| Auth | `~/.claude/dev-secrets.env` for HTTP Basic on `/claude/`; WP login via temporary token |
| Browser | Playwright MCP (`mcp__plugin_playwright_playwright__*`) at 1440×900 |
| Output dir | `releases/vX.Y.Z/visual/` (git-ignored via `releases/*/visual/`; every run stays local, see [Baseline rule](#baseline-rule)) |

Before starting:

1. Confirm the release branch is fully deployed to the dev instance (`git log` on dev matches `release/vX.Y.Z` HEAD).
2. Flush WP object cache (`wp cache flush`).
3. Seed at least one ticket per status (`Open`, `In Progress`, `Resolved`, `Closed`) plus one CSAT-rated ticket and one SLA-breached ticket.
4. `mkdir -p releases/vX.Y.Z/visual/{settings,admin,portal,email,darkmode}`

### Baseline rule

- Each release's `releases/vX.Y.Z/visual/` stays local and git-ignored (`.gitignore`). Never commit it.
- Keep only the previous release's set, because the next sweep diffs against it (Sign-off step 1). When a new sweep starts, delete every older set. The sign-off block in the PR description is the record.
- A fresh clone has no baseline. Rebuild it by running the sweep on the previous release tag, or skip the diff and say so in the sign-off.
- `testing/visual/baselines/` (the automated suite, committed) is a different thing and follows its own rules.

---

## Screenshot checklist

For every screenshot below, save as `vX.Y.Z-<group>-<slug>.png` under the corresponding subfolder.

### Settings (one per tab)

| Slug | Page | Notes |
|---|---|---|
| `01-general` | Settings → General | Defaults, no in-progress edits |
| `02-routing` | Settings → Assignment & Routing | At least one auto-assignment rule visible |
| `02-routing-empty` | Settings → Assignment & Routing (v4.2.3) | No rules saved: "No rules configured" shows. Then click **+ Add Rule**: the empty state is gone and one new unsaved row shows. Light and classic dark |
| `03-portal` | Settings → Portal | CSAT enabled, Auto theme |
| `04-emails` | Settings → Email Templates | First template expanded |
| `05-messages` | Settings → Messages | All keys visible |
| `06-antispam-honeypot` | Settings → Anti-Spam (Honeypot selected) | — |
| `06-antispam-recaptcha` | Settings → Anti-Spam (reCAPTCHA v2 selected) | Conditional rows visible |
| `06-antispam-recaptcha-enterprise` | Settings → Anti-Spam (reCAPTCHA Enterprise) | Threshold row visible |
| `06-antispam-turnstile` | Settings → Anti-Spam (Turnstile) | — |
| `07-integrations` | Settings → Integrations | Inbound webhook URL + secret, API keys, outbound webhooks section |
| `07-apikeys-revoked` | Settings → Integrations → API keys (v4.2.3) | One active key and one revoked key. Only the revoked row shows **Delete**. Also capture the "Delete key permanently?" dialog. Light and classic dark |
| `07-webhooks-table` | Settings → Integrations → Outbound webhooks | At least two webhooks: one enabled, one paused |
| `07-webhooks-log` | Same, Deliveries open on one webhook | Delivered, failed and queued rows visible |
| `07-webhooks-secret` | Same, after saving a new webhook | Shown-once secret dialog. The secret is real: mask or crop it before the image is saved, keep the visual output folder out of version control, and delete the test webhook or choose **New secret** after the capture |
| `07-webhooks-warning` | Same, after a delete that returned a warning | Integrations after a delete that answered with the `log_not_cleared` warning. Force it with a filter or a read-only database user for the delivery table, or route the delete answer in a script. The amber warning toast is visible, readable, and clear of the page footer: capture it scrolled to the bottom, in light and dark, at 375 px and 1280 px (4.2.3 captures: `releases/v4.2.3/visual/settings/v4.2.3-settings-07-webhooks-warning-{light,dark,midnight}-{375,1280}.png`) |
| `07-webhooks-confirm` | Same, after choosing Delete | Confirmation dialog |
| `08-canned` | Settings → Canned Responses | At least one entry |
| `09-templates` | Settings → Templates | At least one entry |
| `10-tools` | Settings → Tools | Retention values + danger zone visible; wrapped tab row clear of the first heading (every tab) |
| `07-integrations-375` | Settings → Integrations at 375 px wide (v4.2.3) | Several API keys saved. The page does not scroll sideways; the API keys table scrolls inside its own region. Capture light and classic dark |

### Admin chrome

| Slug | Page |
|---|---|
| `inbox-light` | Tickets list, light mode, default sort |
| `inbox-unread` | Tickets list with at least one unread (blue dot) row |
| `inbox-sla-warn` | Tickets list with an SLA-warn badge visible |
| `inbox-sla-breach` | Tickets list with an SLA-breach badge visible |
| `editor-open` | Ticket editor, Open ticket, full conversation visible |
| `editor-resolved` | Ticket editor, Resolved ticket, with internal note |
| `editor-closed` | Ticket editor, Closed ticket |
| `editor-inbound-refused` | Ticket editor, a reply from an inbound email with file links and the "[Some attached files were not added to this reply:]" note, one line per file (4.3.0) |
| `merge-ui` | Ticket editor with the Merge panel open |
| `reports` | Reports page, all five KPI cards (including Satisfaction (CSAT)) loaded, both charts painted |
| `palette-open` | Tickets list with the command palette open (Ctrl/Cmd+K) and a query typed: window, input, placeholder, group headings, rows and the active row. Capture light, classic dark and violet dark (v4.2.3) |

### Portal (frontend)

| Slug | Page |
|---|---|
| `submit-form` | `[submit_ticket]` empty form, light mode |
| `submit-form-with-template` | Same with a Request Type selected |
| `lookup-form` | `[helpdesk_portal]` with lookup form visible |
| `portal-active` | Portal view of an Open ticket (token in URL) |
| `portal-resolved` | Portal view of a Resolved ticket — Close block visible |
| `portal-closed` | Portal view of a Closed ticket — the `.swh-portal-v2-closed` notice and Reopen button visible, no reply box (light, dark, 375 px) |
| `portal-attachments` | Portal view of a ticket whose messages carry download chips (light, dark, 375 px) |
| `portal-inbound-refused` | Portal view of the same reply: chips and the refusal note, long file names wrapping (light, dark, 375 px) (4.3.0) |
| `portal-send-timeout` | Portal reply composer after a send got no answer for 120 s: the "may already be sent" message, text and file kept |
| `csat-prompt` | CSAT widget visible (just after close) |
| `csat-thanks` | Post-rating thank-you state |
| `my-tickets` | Logged-in dashboard with at least 2 tickets |

### Email rendering

For each, pick the template in the **Template** list, send it with the **Send Test Email** button (Settings → Email Templates) and capture. Every one of the 16 emails can be sent this way (4.2.3):

| Slug | Template | Capture |
|---|---|---|
| `email-newticket-light` | New ticket (client) | Apple Mail / Gmail web, light |
| `email-newticket-dark` | New ticket (client) | Apple Mail dark |
| `email-reply-light` | Technician replied | Apple Mail light |
| `email-resolved-light` | Ticket resolved | Apple Mail light |
| `email-autoclose-light` | Ticket auto-closed | Apple Mail light |

### Dark mode parity

For each light-mode capture below, also capture the dark-mode equivalent (`-dark` suffix):

- `settings/01-general`
- `settings/03-portal`
- `settings/07-integrations`
- `settings/07-webhooks-table`, `settings/07-webhooks-log` and `settings/07-webhooks-secret` (also the violet theme)
- every settings tab (`settings/01-general` to `settings/10-tools`), in classic dark, Midnight and violet dark: text, form controls, buttons, "Existing keys" heading, API-key and webhook dialogs (v4.2.3)
- `admin/inbox-unread-sla` (4.2.3): the new inbox with one unread row carrying an "SLA breach" pill and one read row with "SLA warning", in light, classic dark and violet dark: dot, bold title and pill text readable
- `admin/legacy-list-unread-sla` (4.2.3): the legacy list (`?legacy=1`) with one unread row, one "SLA breach" row and one "SLA warning" row, in light and classic dark: dot, badge text and left border readable; RTL shows the border on the right
- `admin/inbox-light` (capture `inbox-dark`), and `admin/inbox-violet-dark` (4.2.3): odd, even and selected rows readable
- `admin/editor-open` (capture `editor-open-dark`), in classic dark, Midnight and violet dark (4.2.3): heading, metabox titles, client / technician / note bubbles with meta and timestamp readable
- `portal/submit-form` (capture `submit-form-dark`)
- `portal/portal-active` (capture `portal-active-dark`)
- `portal/ticket-dark` (4.2.3): ticket view in Dark and Auto on a dark device, classic and violet: bubbles, header, composer, priority pill, composer-error banner and CSAT widget readable

#### Retaken for #670 (v4.3.0)

Captured from the E2E Docker stack (Python Playwright, 1440×900) in classic dark, Midnight and violet dark, as `releases/v4.3.0/visual/darkmode/v4.3.0-<name>-<mode>-1440.png` (local, git-ignored). Check on the next sweep:

| Name | Expected |
|---|---|
| `inbox` | No light strip between the admin bar and the "Tickets" header |
| `legacy-list` | Row and select-all checkboxes are dark |
| `settings-canned`, `settings-templates` | Inputs and textareas are dark |
| `settings-spam` | The page below the panel and the footer are dark; the select chevron is visible |
| `settings-routing` | Select chevrons are visible |
| `settings-tools` (and every other settings tab) | The wrapped tab row is at least 8 px above the panel's first content, in light and dark. The Danger Zone email field is dark in dark mode |
| `skip-link` | Readable when focused (dark text on indigo; white on violet) |

For frontend: toggle OS appearance to Dark (or set portal theme to `Dark`).
For admin: switch the active WP user's Profile → Color Scheme to **Midnight**.

---

## Sign-off

After capturing every screenshot:

1. Open the previous release's `releases/v<prev>/visual/` folder side-by-side.
2. Diff each screenshot visually. A diff that wasn't called out in the release plan is a regression — **file an issue against the current milestone before merging**.
3. Paste the following block into the `dev → main` PR description, replacing the placeholders:

```text
## Visual regression sign-off (vX.Y.Z)

- Captured: <date>
- Captured by: <agent or human>
- Folder: releases/vX.Y.Z/visual/
- Diffs reviewed: yes
- Unexpected diffs: <count> (issues: #NNN, #NNN) — or "none"
```

`dev → main` cannot merge until this block is present.

---

## Automating capture (Playwright MCP)

The capture itself is scripted via the Playwright MCP. Pseudo-flow:

```text
1. browser_resize 1440x900
2. browser_navigate <wp-admin URL with one-time login token>
3. For each entry in the checklist:
   a. browser_navigate <page URL>
   b. browser_evaluate — hide cache/admin notices; ensure dark-mode toggles are set
   c. browser_take_screenshot — save under releases/vX.Y.Z/visual/<group>/<slug>.png
4. For dark-mode rows: set portal/admin theme, repeat capture loop.
5. For email rows: navigate to Settings → Email Templates → pick the template → Send Test Email → MailHog → capture rendered email.
```

The diff step is intentionally human — automated pixel diffing would block on noise. The whole point of this suite is to put eyes on the output.

---

## Related

- `extended-test-plan.md` — release-candidate functional sign-off (different from this visual suite, runs at Gate 2)
- `testing-overview.md` — top-level testing map
- `planning-and-release-process.md` — release gates
