# Accessibility (a11y)

The plugin targets **WCAG 2.2 Level AA** across both light and dark themes, in both the admin and frontend surfaces. This doc is the working reference for contributors — what we ship today, what we test against, and what we won't compromise on.

> Accessibility is not a feature. It is a quality bar that applies to every UI change. A PR that ships an inaccessible UI is incomplete.

---

## What we ship today

- **Skip-to-content** link on Settings and Reports pages — the first focusable element jumps over WP chrome.
- **`:focus-visible` focus rings** using `--swh-color-focus` — visible for keyboard users, hidden for mouse clicks.
- **44×44 px touch targets** on CSAT stars, merge toggle, and status filter chips (WCAG 2.5.5).
- **ARIA live regions** on SLA badge transitions and KPI card value updates (`aria-live="polite"`). The Satisfaction (CSAT) tile is one polite, atomic live region that announces the average and the rating count together.
- **Semantic fieldsets + `<legend>`** group every settings tab and form section.
- **Heading hierarchy** has been audited — no skipped levels, no duplicate `<h1>` across portal or admin views.
- **Helper `swh_render_empty_state( $title, $desc, $icon_svg_path, $heading_level = 'h2' )`** so every empty-state emits the correct heading level for its surrounding context.
- **Internal-note contrast** raised from AA (4.5:1) to AAA (7:1) on the amber background.
- **Rating shown as text:** a closed, rated ticket reads `Your rating: N of 5` (the stars are `aria-hidden`; colour never carries the value alone). A refused second rating (409) moves focus to the same message area.
- **Focus management on dialogs and transitions:** CSAT submit moves focus to the thank-you message; portal token expiry moves focus to the lookup form; modal Esc returns focus to the trigger.
- **Logical CSS properties** (`margin-inline-*`, `padding-block-*`) so RTL locales render correctly.

---

## Hard rules

Apply to every PR. None are negotiable.

### 1. Every interactive element must be keyboard-reachable

Test by literally tabbing through. Focus must be:

- **Visible** (focus ring present).
- **In a logical order** (DOM order = tab order; no positive `tabindex`).
- **Not trapped** (Esc dismisses any modal that doesn't have a "Close" button).

### 2. Every form control has a programmatic label

- `<label for>` paired with `id` on the input, **or**
- `aria-label` / `aria-labelledby` if no visible label exists (rare — prefer visible labels).

Placeholder text is **not** a label.

### 3. Every icon-only button has an accessible name

```php
<button type="button" aria-label="<?php esc_attr_e( 'Close', 'simple-wp-helpdesk' ); ?>">
    <span class="dashicons dashicons-no" aria-hidden="true"></span>
</button>
```

The icon itself is `aria-hidden="true"` so screen readers don't read out "dashicons-no".

### 4. Color is never the only signal

Status badges have a colored background **and** an unambiguous label. SLA states use both color and the words "Warning" / "Breach". Form errors use color + an icon + an error message.

Report change chips (`.swh-report-delta`) pair green or red with an arrow (`↑ ↓ →`), the percentage and hidden text ("better", "worse", "no change").

### 5. Contrast minimums

| Surface | Minimum |
|---|---|
| Body text | 4.5:1 |
| Large text (18px / 14px bold) | 3:1 |
| Focus rings | 3:1 against adjacent colors |
| UI components (button borders, form inputs) | 3:1 |
| Internal notes amber background | 7:1 (AAA — we exceed AA here intentionally) |

Report change chips (4.2.3), measured with the WCAG relative-luminance formula. Each chip carries its own background, so the pair is the same in the light, dark and midnight schemes and no new token was needed:

| Chip | Text token on background token | Ratio |
|---|---|---|
| `.is-good` | `--swh-color-success-text` `#155724` on `--swh-color-success-bg` `#d4edda` | 6.99:1 |
| `.is-bad` | `--swh-color-error-text` `#721c24` on `--swh-color-error-bg` `#f8d7da` | 8.25:1 |
| `.is-neutral` | `#50575e` on `#f0f0f1` | 6.43:1 |

On the dark card (`#1c1917`) the good and bad pill backgrounds measure 14.1:1 and 13.1:1, so the pill edge is clear against the page.

Check with Chrome DevTools or `mcp__plugin_chrome-devtools-mcp_chrome-devtools__lighthouse_audit`.

### 6. Heading hierarchy is consistent

- One `<h1>` per page, matching the page title.
- Never skip a level (no `<h2>` → `<h4>`).
- Use the `swh_render_empty_state` helper's `$heading_level` argument when rendering empty states inside an existing heading context.

**Page titled (2.4.2, 4.3.0):** the client portal's document title names the ticket, `[<UID>] <subject>`, for a request with a valid token; `test_102` checks it.

### 7. ARIA only where HTML can't do the job

Prefer native semantics:

- `<button>` not `<div role="button">`.
- `<fieldset>` + `<legend>` for grouped form controls.
- `<nav>`, `<main>`, `<aside>` for landmarks.
- `<details>`/`<summary>` for collapsible sections.

Use ARIA when HTML genuinely doesn't express the pattern: live regions, dialogs (`role="dialog"` + `aria-modal`), composite widgets (tablist/tab/tabpanel).

Error messages that appear without a page load use `role="alert"` on an element that is in the page from the start, or is inserted with its text. Show a hidden element before you set its text, and do not add `aria-live="polite"`: it contradicts the alert role.

### 7a. Per-component checklist — shipped surfaces

#### Shown-once secret modal (`.swh-apikey-modal`, v4.1.0 #365)

- [x] `role="dialog"`, `aria-modal="true"`, `aria-labelledby` → heading id, `aria-describedby` → warning-banner id.
- [x] Initial focus on the **Copy** button (highest-stakes action — no tab presses needed to reach it).
- [x] Wrap-around focus trap across `[Copy → readonly input → Close]` (extends with `[Cancel, Close anyway]` when the un-copied confirmation is shown).
- [x] ESC behaves like Close — triggers the "haven't copied yet?" inline confirmation if plaintext hasn't been copied.
- [x] On close, focus returns to the opener (the Generate button).
- [x] Plaintext input is `readonly` and carries `aria-label="Generated API key (copy now — you will not see this again)"`.
- [x] Copy success is announced via `aria-live="polite"` region ("API key copied to clipboard.") AND visually via a button-label flip (`Copy` → `Copied!`) for 2 s.
- [x] Backdrop click follows the same un-copied-confirmation path as Close (no silent destruction of the only copy of the secret).

#### Portal v2 composer (`.swh-portal-v2-composer`)

- [x] A failed reply is announced through `role="alert"`, in words.
- [x] While a reply is being sent, the text box is read-only and the form has `aria-busy="true"`. Nothing is disabled that has the focus, so the focus stays in place.
- [x] While a reply is being sent, the Remove buttons of the chosen files are disabled (with the `disabled` attribute), so a file cannot be dropped from a request that is already running. They work again when the request ends.
- [x] A reply with no answer after 120 seconds ends the wait. The same `role="alert"` box says the reply may already be sent and asks the client to check the conversation first. The text and files stay, and nothing is sent again by the page.
- [x] The text and the chosen files stay after a failure.

#### Portal v2 closed notice (`.swh-portal-v2-closed`, 4.2.3)

- [x] On a Closed ticket the notice replaces the reply box: the text `This ticket is closed.` and a real `<button type="submit">` named `Reopen ticket`, reachable by Tab and usable with Enter or Space. No hidden or disabled reply field is left behind.
- [x] The text and the button meet the contrast rules in light and dark, classic and violet (section 94), with no new colours; the focus ring is the 2px `--swh-primary` outline.

#### Portal v2 download chips (`.swh-msg-file`, 4.2.3)

- [x] A chip is a real link in a list (`ul.swh-msg-files`), reachable by Tab, with the accessible name `Download <file name>` (`aria-label`, translated).
- [x] The text meets 4.5:1 on the chip and the focus ring (`:focus-visible`, 2px, `--swh-primary`) meets 3:1 against the thread, in light and dark, classic and violet (section 94). The ring colour is `--swh-primary` in light too, not the shared #005fcc, which fails 3:1 on the dark surface.
- [x] A long name wraps (`overflow-wrap: anywhere`) so a chip never overflows the 375 px layout.

#### Inbox rows (`.swh-inbox-row`, 4.2.3)

- [x] A row and its checkbox show a 2px solid focus ring when reached with the keyboard (`:focus-visible`), in light, classic dark, Midnight and violet light and dark. The ring is inset (`outline-offset: -2px`), so the list's `overflow` cannot clip it. It is `#005fcc` in light (the rule reads `--swh-color-focus`, which is not defined on the inbox page, so the fallback applies), `#93c5fd` in classic dark and `--swh-primary` in violet, each at least 3:1 against the row, including the hovered and selected rows. Section 62 checks it.
- [x] (4.2.3) Unread and SLA state never ride on colour alone. An unread row has a dot with visually hidden text "Unread" and a bold title; the SLA pill says "SLA warning" or "SLA breach". Pill text is at least 4.5:1 and the dot at least 3:1 against the row in light, classic dark and violet dark. `test_96` checks it.
- [x] (4.2.3) The legacy list (`?legacy=1`) status cell carries the same signals: `swh-unread-dot` (aria-hidden) plus visually hidden "Unread", and `swh-badge swh-badge-sla-warn|breach` reading "SLA warning" or "SLA breach". Rows `swh-sla-warn` and `swh-sla-breach` add a token left border as a secondary cue only. Badge text is at least 4.5:1 and the dot at least 3:1 in light and classic dark. `test_44`, `test_50` and `test_51` check it.

#### Inbox drawer (`.swh-drawer`)

- [x] The reply box has the accessible name "Reply", not only a placeholder.
- [x] Errors use `role="alert"` and are cleared by the next successful action.
- [x] (4.2.3) Initial focus: opening the drawer moves focus to the dialog itself (`tabIndex=-1`) once, while "Loading ticket…" shows. Focus is not moved again when the ticket finishes loading.
- [x] (4.2.3) Trap: Tab and Shift+Tab stay inside the dialog (`useConstrainedTabbing`). The page behind is not made `inert` (older Safari lacks it); the trap is the mechanism.
- [x] (4.2.3) Return: Esc, the backdrop, the x button and the store `CLOSE` action give focus back to the opener if it is still attached, else to the row for that ticket (`[data-ticket-id]`, looked up at close time), else the first row, else `#swh-inbox-root`. A palette-opened drawer takes the row path.
- [x] (4.2.3) Esc order: Esc does not close the drawer while the command palette is open (the palette closes first). After a cancelled "Discard draft?" prompt, focus returns to the drawer. Section 92 checks all of it.

#### Outbound webhooks section (Integrations tab, 4.2.0)

- [x] Every input has a visible `<label>` or `<legend>`; required fields say "(required)" to screen readers as well as showing `*`.
- [x] A field error is shown under its field, tied with `aria-describedby`, marked `aria-invalid="true"`, and focus moves to the first invalid field. The error text never contains the URL.
- [x] The form-level error uses `role="alert"`. It is shown first and its text set second.
- [x] Results of save, test, pause, delete, new secret and threshold go to a polite live region (`#swh-webhooks-live`) as well as a toast.
- [x] A success that carries warnings (a delete whose delivery log was not cleared) is a `swh-toast--warning` toast, shown until dismissed (4.3.0; 4.2.3 showed it for 8 s) and clear of `#wpfooter`. It is announced once, by the live region (the toast drops its own `role`). Contrast, measured 4.2.3: the toast text is 11.1:1 (light, `#333` on `#f0f0f1`) and 13.4:1 (classic dark and Midnight, `#f1f5f9` on `#1e293b`). The amber left border is `--swh-color-warning-ui` (`#b86e00`), a token of its own so the shared `--swh-color-warning` (`#d97706`, 2.8:1 on the light surface) is unchanged. Measured with the WCAG relative-luminance formula: 3.50:1 on `#f0f0f1`, 3.99:1 on `#fff` and 3.67:1 on `#1e293b`, so the 3px border meets 3:1 for UI parts everywhere; the message text still carries the meaning.
- [x] While a request runs, every control in the section is disabled and the section has `aria-busy="true"`. When it ends, focus goes to a sensible control, not `<body>`.
- [x] Status is a word plus a shape (solid circle, hollow circle, two bars, triangle); never colour alone.
- [x] Row buttons carry the label of their webhook in `aria-label` ("Delete CRM"), and the visible text is part of it.
- [x] The secret modal follows the shown-once checklist above and returns focus to the control that opened it. The confirmation modal for delete and new secret focuses **Cancel**, closes on Escape and returns focus.
- [x] Escape closes the open form panel and returns focus to the control that opened it.
- [x] At 200% zoom (640 CSS px) the table becomes cards with no horizontal scroll.
- [x] Dark scheme and the violet theme checked: table, form, status shapes, buttons and modals keep their contrast.
- [x] **Delivery log.** The **Deliveries** control is a real `<button>` with `aria-expanded` and `aria-controls` that points at the panel. Enter and Space open and close it, and focus stays on it.
- [x] The log is a real `<table>` with a screen-reader caption and `<th scope="col">` on every header. Empty cells hold a dash and a screen-reader word, not nothing.
- [x] A delivery status is a word plus a shape (solid circle, triangle, hollow square, diamond); the error is plain text under it.
- [x] Each load or resend gives one live-region message (the count, "No deliveries yet", the error, or the resend result). The panel itself is not a live region, so nothing is read twice.
- [x] After Pause or Resume the open log reloads, and focus then returns to the toggled control (Pause after Resume, Resume after Pause), not to the page.
- [x] A resend returns focus to the same Resend button; a failed load moves it to **Try again**; **Refresh** keeps it.
- [x] A reload that gets no usable answer (not only a refused one) also moves focus to **Try again**. A resend whose answer is lost says the copy may already be queued and to check the log, reloads the log, and never resends by itself.
- [x] When both clipboard routes fail, the secret dialog's live region (`#swh-webhook-secret-live`) says to copy by hand, as well as the toast. The secret stays visible and selectable.
- [x] A success that carries warnings (delete, pause, save) shows and announces them as text with the result; a delivery-log warning is not dropped when the row disappears.
- [x] Where Resend cannot work the row says why in text ("Not for test events", "Not finished yet", "Webhook paused"); there is no disabled button, and a paused webhook shows one note above the table.
- [x] At 200% zoom (640 CSS px) and at 375 px each delivery is a card with its column name above each value. No horizontal scroll of its own. Dark scheme and violet theme checked.

#### API keys table (Integrations tab)

- [x] Real `<table>` with `<thead>` / `<tbody>` and `<th scope="col">` on every header.
- [x] Per-row Revoke button has `aria-label="Revoke key <label>"` so screen-reader users get the row context without sniffing surrounding cells.
- [x] Revoked rows: keep DOM order, drop opacity to 0.55, strike-through the label cell, and replace the Revoke button with a `<span class="swh-api-key-revoked-label">Revoked <date></span>` — opacity is a reinforcing signal, the strike-through + the textual "Revoked" label are the primary signals (no color-only encoding).
- [x] Confirmation modal for revoke uses the same dialog/aria-modal pattern; default focus is **Cancel** so accidental Enter presses don't destroy a working key.

- [x] At 375 px the seven-column table sits in `<div class="swh-table-scroll" role="region" tabindex="0" aria-label="API keys">` (`overflow-x: auto`, visible focus ring), so the region scrolls and the page does not (WCAG 1.4.10 Reflow). The Auto-assignment rules table gets the same wrapper (label "Assignment rules"). `.swh-settings-group` has `min-width: 0`; a fieldset otherwise stretches to its widest child and pushed the page sideways (#593). Section 95 asserts `scrollWidth <= clientWidth` on all ten tabs in light and classic dark with long API key labels, rules, webhooks, canned replies and templates seeded, and that the seeded rows are gone afterwards.

#### Command palette (`.swh-palette-modal`, 4.2.3)

ARIA 1.2 combobox with a listbox popup. Focus stays in the input; the selected option is announced through `aria-activedescendant`.

- [x] Input: `role="combobox"`, `aria-expanded="true"`, `aria-controls="swh-palette-listbox"`, `aria-autocomplete="list"`, `aria-activedescendant="swh-palette-opt-<id>"` (omitted when there are no results).
- [x] Results container: `role="listbox"`, `id="swh-palette-listbox"`. Each result: `role="option"`, `id="swh-palette-opt-<id>"`, `aria-selected`, `tabIndex={-1}` (options are not tab stops; Tab leaves the palette's results).
- [x] Keys in the input: `ArrowDown` / `ArrowUp` move the selection and wrap; `Home` / `End` jump to the first / last; `Enter` runs the selected result (ignored with no results or while a bulk command is running); `Esc` closes (handled by `Modal`).
- [x] The selection resets to the first result when the query changes, stays on the same item when the server's answer arrives, if the user has moved the selection (first result if they have not, or if the item is gone), and scrolls into view (`block: 'nearest'`).
- [x] (4.3.0) While the query extends the answered one, the earlier rows that still match are options (the listbox stays `aria-busy`); other earlier rows are not options.
- [x] The selected option has a 2 px inset outline as well as a background change, so it does not rely on colour. Section 91 asserts the outline is at least 3:1 against the option background in the light and dark admin themes.
- [x] The window follows the dark admin schemes (classic dark, Midnight, violet dark). Section 93 asserts input text, placeholder, group heading, row, id, meta, active row and footer text at 4.5:1, the active-row ring at 3:1, and a dark window background in each scheme.
- [x] Mouse behaviour is unchanged: clicking an option runs it; moving the pointer over one moves the selection there.

#### Admin dark canvas (4.2.3)

In the admin Dark and Midnight schemes the page canvas (`#wpcontent`, `#wpbody-content`) takes `--swh-color-bg` (violet dark: `--swh-surface-page`) on plugin screens only, so the settings heading, tab labels, legends, labels and descriptions meet 4.5:1 against it. The active tab uses the primary token, inactive tabs the text token on the subtle surface. Section 93 asserts the canvas, `.wrap h1` and both tab states in classic dark, Midnight and violet dark, plus that the light canvas and `/wp-admin/index.php` stay `rgb(240, 240, 241)`.

#### Portal dark surface (4.2.3)

`.swh-helpdesk-wrapper` gets a real dark surface in Dark and in Auto on a dark device (`--swh-color-bg`, `#0f172a`; violet `#0a0a0a`), so labels, inputs and links are measured against it, not the page behind. `Light` keeps the light surface on a dark device. Form-control borders use the muted token (`--swh-color-muted`; violet `--swh-text-muted`) so they meet 3:1 (WCAG 1.4.11) in both themes; the old `#ccc` and violet `#e5e7eb` borders were 1.61:1 and 1.24:1. Section 94 asserts the submit form and the ticket-lookup form in all four Auto/Light/Dark and device combinations, classic and violet.

### 8. Dark mode parity

Every check above applies in dark mode too. A focus ring that's visible in light mode but invisible in dark is a bug. Run audits in both modes.

---

## Toasts and timing (2.2.1, v4.3.0)

- [x] `swhToast()` pauses its timer while the toast is hovered or holds focus, and resumes with the time left.
- [x] `warning` and `error` toasts have no timer; the Dismiss button (visible focus ring) closes them. `success` and `info` close after 4 s. Checked by `test_101`.

## Testing

### Automated checks

- **Lighthouse** via Chrome DevTools MCP: `mcp__plugin_chrome-devtools-mcp_chrome-devtools__lighthouse_audit` on every new page or major UI change. Accessibility category must score ≥ 95.
- **Computed contrast sweep** (E2E sections 93 and 94, `testing/scripts/contrast_helpers.py`) — measures each named element's computed `color` against its effective background (ancestor walk, alpha composited) and asserts WCAG 2.2 ratio: 4.5:1 text, 3:1 large text, borders and icons. Covers admin and portal in dark themes, classic and violet, including the "My tickets" View buttons. Every assertion is a hard failure.
- **`chrome-devtools-mcp:a11y-debugging` skill** — use when reviewing UI work for semantic HTML, ARIA, focus, keyboard nav, tap targets, contrast.

### Manual checks per PR

For any UI-touching PR, the author confirms (in the PR description):

- [ ] Tabbed through every interactive element — focus visible, order logical, no traps.
- [ ] Tested in dark mode (frontend `prefers-color-scheme: dark`; admin under a dark WP color scheme).
- [ ] Lighthouse a11y score ≥ 95.
- [ ] No color-only signals.
- [ ] No new `tabindex > 0`.

### Screen-reader spot-checks

Once per release (Gate 2 — extended test suite) we run VoiceOver against:

- Submission form (empty, with validation errors, with file uploads).
- Portal view of a Resolved ticket (Close block + CSAT widget).
- Ticket editor with status change + reply (admin).
- Settings → General + Settings → Email Templates.

We are not running NVDA / JAWS regularly today — note this as a known limitation. Issue #TBD tracks adding NVDA to the manual sign-off.

---

## What we don't do (yet)

These are deliberate gaps — tracked, not forgotten:

- **Full WCAG AAA across the board.** We hit AAA on selected high-stakes surfaces (internal notes) but the broad target is AA. Bumping the whole UI to AAA contrast would conflict with the brand palette.
- **Voice-control specific affordances** (over and above keyboard).
- **High-contrast mode** beyond the built-in dark/light themes (Windows High Contrast Mode is supported by virtue of using semantic HTML, but not specifically tested).
- **Reduced-motion overrides** on every animated element — many animations respect `prefers-reduced-motion`, but coverage is not exhaustive. Track in `parked_features.md`.

---

## Routing

| Touching … | Read first |
|---|---|
| Any new UI | This doc + `design-guide.md` |
| A form | `design-guide.md` form patterns + this doc |
| Color tokens / palette | `component-inventory.md` + contrast section above |
| Dialogs / modals / popovers | `component-inventory.md` (dialog primitive) + ARIA section above |
| Reports / Charts | This doc — Chart.js needs explicit aria-labels on the canvas |
| Settings tab additions | This doc + `i18n.md` (every label must be translatable) |

---

## When in doubt

Ask the user. Accessibility decisions sometimes trade off against brand or layout density; those trade-offs require explicit approval, not a unilateral call by the implementer.
