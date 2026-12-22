# Component Inventory

Manifest of shared CSS/JS primitives in Simple WP Helpdesk. Use this as
the source of truth before adding new components — prefer extending an
existing primitive over inventing a new one.

If a primitive you need is not listed here, check the **v4.0 component
gaps** section at the bottom: it may already be planned (with a tracking
issue) and worth waiting on rather than re-implementing locally.

Last refreshed: v4.0.6 (2026-05-26)

---

## Existing primitives (v3.7.0)

### `.swh-empty-state`

**Type:** CSS class + PHP helper (`swh_render_empty_state()`)
**File:** `simple-wp-helpdesk/assets/swh-shared.css:106-128`
**PHP helper:** `simple-wp-helpdesk/includes/helpers.php:796-829`
**Since:** v3.5.0 (CSS), v3.6.0 (PHP helper)
**Tokens consumed:** `--swh-space-xl`, `--swh-space-lg`, `--swh-space-sm`, `--swh-space-xs`, `--swh-space-md`, `--swh-color-muted`, `--swh-color-text`, `--swh-color-text-secondary`, `--swh-font-md`, `--swh-font-sm`

**A11y notes:**
- The helper escapes title/desc and accepts a configurable heading level
  (default `h2`) so the empty state slots into surrounding heading
  hierarchy correctly. Pass `h3` when nested inside a sub-section that
  already owns an `h2`.
- The icon `<svg>` is rendered with `aria-hidden="true"` — decorative only.
- `<path>` markup passed in is filtered through `wp_kses()` (only `d`,
  `fill-rule`, `clip-rule` attributes allowed).
- A `:focus-visible` ring is applied to any `a` inside `.swh-empty-state`
  via `body.swh-helpdesk-admin` selector in `swh-shared.css:193-200`.

**Required structure:**
- `.swh-empty-state-icon` — `<svg>` (decorative, `aria-hidden="true"`)
- `.swh-empty-state-title` — heading (h1–h6)
- `.swh-empty-state-desc` — `<p>` description
- Optional CTA `<a>` after the description

**Example markup:**

```html
<div class="swh-empty-state">
  <svg class="swh-empty-state-icon" viewBox="0 0 24 24" aria-hidden="true">
    <path d="M12 2L2 22h20L12 2z"/>
  </svg>
  <h2 class="swh-empty-state-title">No tickets yet</h2>
  <p class="swh-empty-state-desc">When someone submits a ticket it will appear here.</p>
  <a class="button button-primary" href="...">Configure settings</a>
</div>
```

**PHP helper signature:**

```php
swh_render_empty_state( string $title, string $desc, string $icon_svg_path, string $heading_level = 'h2' ): void
```

---

### `.swh-toast`

**Type:** CSS class + JS module (`window.swhToast()`)
**CSS file:** `simple-wp-helpdesk/assets/swh-admin.css:439-498`
**JS source:** `simple-wp-helpdesk/assets/src/toast/index.js`
**JS build:** `simple-wp-helpdesk/assets/dist/toast.js` (+ `toast.asset.php`)
**PHP enqueue helper:** `swh_enqueue_toast_script()` in `includes/helpers.php:853+`
**Since:** v3.5.0 (CSS + inline `swhToast()`); rebuilt with `@wordpress/scripts` in v3.7.0 (legacy inline implementation removed — call `window.swhToast()` which is loaded via the built module).
**Tokens consumed:** `--swh-space-lg`, `--swh-space-sm`, `--swh-space-md`, `--swh-color-surface`, `--swh-color-border`, `--swh-radius-md`, `--swh-radius-sm`, `--swh-shadow-md`, `--swh-z-toast`, `--swh-transition-normal`, `--swh-ease-out`, `--swh-color-success-accent`, `--swh-color-danger`, `--swh-color-warning-ui`, `--swh-color-primary`, `--swh-color-text`, `--swh-color-muted`, `--swh-color-focus`

**Variants:**
- `.swh-toast--success` — green left border
- `.swh-toast--error` — red left border
- `.swh-toast--info` — primary blue left border
- `.swh-toast--warning` (4.2.3) — amber left border (`--swh-color-warning-ui`, `#b86e00`, defined in `swh-shared.css`). Used for a success that carries a warning. Contrast is recorded in `accessibility.md`. The footer offset applies only on pages with `body.swh-helpdesk-admin`: there every toast sits `40px` higher (`bottom: calc( var( --swh-space-lg ) + 40px )`). The 40px is a fixed measurement of `#wpfooter` at 375 px and 1280 px, not read from the page, so a footer of another height (a plugin adding to it) is not tracked.
- `.swh-toast--visible` — applied by JS to fade/slide the toast in

**A11y notes:**
- The dismiss button has its own `:focus-visible` outline.
- Timing contract (4.3.0, WCAG 2.2.1): `success` and `info` close after 4000 ms or the `duration` passed; the timer pauses while the toast is hovered or focused and resumes with the time left. `warning` and `error` set no timer (`duration` is ignored) and stay until dismissed. Dismissing a focused toast moves focus to another toast's Dismiss button, else back to where focus was before.
- The toast container is positioned `bottom-right` with `z-index: var(--swh-z-toast)` so it sits above modal/dropdown layers.
- Integrators that wire toasts to ARIA live announcements should look at
  the v3.6.0 `aria-live` region (test_64) instead of relying on toast DOM
  insertion alone — toasts are visual, not announced by default.

**Required structure:**

```html
<div class="swh-toast swh-toast--success swh-toast--visible" role="status">
  <span class="swh-toast__message">Settings saved.</span>
  <button type="button" class="swh-toast__dismiss" aria-label="Dismiss">×</button>
</div>
```

**JS API (v3.7.0+):**

```js
window.swhToast( 'Settings saved.', 'success' ); // 'success' | 'error' | 'info' | 'warning'
```

PHP-side, enqueue the script through `swh_enqueue_toast_script()` — it
reads `toast.asset.php` for dependencies and the hashed version so the
`wp_enqueue_script` call stays in sync with the build automatically.

---

### `.swh-badge`

**Type:** CSS class
**File:** `simple-wp-helpdesk/assets/swh-shared.css:77-104`
**Since:** v3.4.0 (consolidated in #330)
**Tokens consumed:** `--swh-radius-pill`, `--swh-font-sm`, `--swh-transition-fast`, `--swh-ease-out`, `--swh-color-focus`, `--swh-radius-sm`, plus status-/SLA-specific colour pairs (see below)

**Variants (status, keyed on `sanitize_title( $status )`):**
- `.swh-badge-open` — info blue
- `.swh-badge-closed` — error red
- `.swh-badge-in-progress` — warning amber
- `.swh-badge-resolved` — success green

**Variants (SLA):**
- `.swh-badge-sla-warn` — warning amber
- `.swh-badge-sla-breach` — solid danger with white text

Custom status slugs follow the same pattern: define
`.swh-badge-<slug>` consuming a contrast-safe bg/text pair from the
token table.

**A11y notes:**
- `:where(a, button)` selector applies pointer + brightness-hover
  feedback only when the badge is interactive.
- `:focus-visible` ring lights up via `--swh-color-focus`.
- The white-on-red `sla-breach` variant uses `--swh-color-on-solid`
  (white) for contrast against the solid `--swh-color-danger` background.
- A pill is visual-only — pair with `aria-label` if the colour alone
  conveys status to screen-reader users.

**Example markup:**

```html
<span class="swh-badge swh-badge-in-progress">In Progress</span>
<a class="swh-badge swh-badge-open" href="...">Open (12)</a>
```

---

### `.swh-bubble`

**Type:** CSS class
**File:** `simple-wp-helpdesk/assets/swh-admin.css:94-130`
**Since:** v2.x (conversation UI redesign, #253)
**Tokens consumed:** `--swh-space-sm`, `--swh-space-md`, `--swh-space-xs`, `--swh-radius-sm`, `--swh-color-primary`, `--swh-color-warning-bg`, `--swh-color-warning-bd`, `--swh-color-bg-subtle`, `--swh-color-border-subtle`, `--swh-color-info-bg`, `--swh-color-muted`

**Variants:**
- `.swh-bubble-note` — internal note (yellow background, warning border)
- `.swh-bubble-user` — client message (subtle grey)
- `.swh-bubble-tech` — staff reply (info blue)

**Sub-elements:**
- `.swh-bubble-meta` — block-level meta strip (author, etc.)
- `.swh-bubble-timestamp` — muted relative time
- `.swh-bubble-attachments` — attachment chip row

**A11y notes:** Bubbles are visual containers — author/timestamp are
expressed in text in `.swh-bubble-meta`. The internal-note variant
should be paired with explicit text ("Internal note") rather than
relying on colour alone.

**Required structure:**

```html
<div class="swh-bubble swh-bubble-tech">
  <span class="swh-bubble-meta">
    Tech Alice
    <span class="swh-bubble-timestamp">2 hours ago</span>
  </span>
  <p>Sure, I'll look into that today.</p>
  <div class="swh-bubble-attachments">...</div>
</div>
```

---

### `.swh-panel-group`

**Type:** CSS class
**File:** `simple-wp-helpdesk/assets/swh-admin.css:335-372`
**Since:** v3.4.0 (ticket editor side-panel redesign, #322)
**Tokens consumed:** `--swh-space-sm`, `--swh-space-xs`, `--swh-color-border-subtle`, `--swh-font-sm`, `--swh-color-text-secondary`

**Sub-element:**
- `.swh-panel-group-label` — small uppercase tracking-wide label

**A11y notes:**
- The label uses font-weight + letter-spacing for visual hierarchy; it
  is *not* a heading — the surrounding meta box `<h2>` from WP already
  provides the structural heading.
- Do **not** rename the `name` attributes of inputs inside the group
  (`ticket_status`, `ticket_priority`, `ticket_assigned_to` in
  particular) — the `save_post` handler in
  `admin/class-ticket-editor.php` reads them by `name`. The IDs
  (`#swh-status`, `#swh-priority`, `#swh-assigned-to`) are JS/CSS
  hooks only.

**Required structure:**

```html
<div class="swh-panel-group">
  <span class="swh-panel-group-label">Status</span>
  <select id="swh-status" class="swh-select" name="ticket_status">...</select>
</div>
<div class="swh-panel-group">
  <span class="swh-panel-group-label">Priority</span>
  <select id="swh-priority" class="swh-select" name="ticket_priority">...</select>
</div>
<div class="swh-panel-group">
  <span class="swh-panel-group-label">Assigned to</span>
  <select id="swh-assigned-to" class="swh-select" name="ticket_assigned_to">...</select>
</div>
```

---

### `.swh-skeleton` (shimmer loader)

**Type:** CSS class + `@keyframes swh-shimmer`
**File:** `simple-wp-helpdesk/assets/swh-admin.css:407-437`
**Since:** v3.5.0 (#332)
**Tokens consumed:** `--swh-color-surface`, `--swh-color-bg-subtle`, `--swh-radius-sm`

**Variants (sizing wrappers):**
- `.swh-kpi-skeleton` — 2rem × 60%, centred margin
- `.swh-chart-skeleton` — 200px × 100%

**A11y notes:**
- `pointer-events: none; user-select: none;` so screen readers / kbd
  users don't tab into the placeholder.
- Animation respects `prefers-reduced-motion: reduce` via the global
  override in `swh-shared.css:166-174`.
- Pair the skeleton container with `aria-busy="true"` on the live
  region while the real content is loading.

**Required structure:**

```html
<div class="swh-kpi-card" aria-busy="true">
  <div class="swh-skeleton swh-kpi-skeleton"></div>
</div>
```

---

### `.swh-helpdesk-wrapper`

**Type:** CSS class + `data-swh-theme` attribute
**File:** `simple-wp-helpdesk/assets/swh-frontend.css:3-14` (root rules);
`simple-wp-helpdesk/assets/swh-shared.css:130-163` (dark-mode tokens + light escape hatch);
`simple-wp-helpdesk/assets/swh-shared.css:185-200` (focus-visible scope)
**Since:** Pre-v3.0 (root frontend wrapper); `data-swh-theme` added in v3.6.0 (#321)
**Tokens consumed:** all dark-mode-overridable tokens — see token list at end of this doc

**Behaviour:**
- Default — follows `prefers-color-scheme: dark` and remaps `--swh-color-bg`, `--swh-color-text`, `--swh-color-primary`, etc. to dark equivalents.
- Add `data-swh-theme="light"` on the wrapper to *force* light mode
  regardless of OS preference. Driven by the `swh_portal_theme` setting
  (`'auto'` vs `'light'`), set in `class-portal.php` and
  `class-shortcode.php`.

**A11y notes:**
- The wrapper is also the scope for `:focus-visible` rings on every
  SWH-owned interactive element (button, a, select, textarea, input,
  `[role="tab"]`, `[role="radio"]`, `.swh-badge`). Stomping this scope
  would break the v3.6.0 focus-ring contract.
- Dark-mode tokens hit WCAG 16:1 (text) and 4.6:1 (secondary) — don't
  swap them out for a smaller contrast ratio.

**Required structure:**

```html
<div class="swh-helpdesk-wrapper" data-swh-theme="light">
  <!-- portal / shortcode markup -->
</div>
```

---

### `.swh-skip-link`

**Type:** CSS class
**File:** `simple-wp-helpdesk/assets/swh-shared.css:202-233`
**JS focus handler:** `simple-wp-helpdesk/assets/swh-admin.js:433+` (delegated click → focus target)
**Since:** v3.6.0 (#341)
**Tokens consumed:** `--swh-z-toast`, `--swh-color-primary`, `--swh-color-on-solid`, `--swh-radius-sm`, `--swh-shadow-md`, `--swh-color-focus`

**Behaviour:**
- Visually hidden by default using `clip-path: inset(50%)` + 1×1 box (mirrors WP core `.screen-reader-text` to avoid RTL scroll-width issues).
- Becomes visible at top-left on `:focus` / `:focus-visible`.
- The accompanying JS handler intercepts the click and calls `.focus()` on the target so the browser actually moves the focus ring, not just the scroll position.

**A11y notes:**
- Must be the first focusable element in the document for the skip-to-content contract to work.
- Target element should have `tabindex="-1"` so JS-driven focus succeeds.

**Required structure:**

```html
<a class="swh-skip-link" href="#swh-main-content">Skip to content</a>
...
<div id="swh-main-content" tabindex="-1">...</div>
```

---

### `.swh-danger-zone`

**Type:** CSS class
**File:** `simple-wp-helpdesk/assets/swh-admin.css:260-272`
**Since:** v3.4.0 (settings page visual hierarchy, #323)
**Tokens consumed:** `--swh-color-danger`, `--swh-color-danger-surface`, `--swh-space-md`, `--swh-space-xl`, `--swh-radius-sm`

**A11y notes:**
- The `h3` inside the zone inherits `--swh-color-danger` for emphasis. Pair destructive actions with an explicit `aria-describedby` pointing to the explanatory paragraph; colour alone is not a signal.
- Submit buttons inside should carry a confirm step (JS `confirm()` or a typed-confirmation pattern).

**Required structure:**

```html
<section class="swh-danger-zone">
  <h3>Delete all Plugin Data when uninstalled</h3>
  <p id="dz-desc">Removes every ticket, attachment, and setting.</p>
  <label><input type="checkbox" name="swh_delete_on_uninstall" aria-describedby="dz-desc"> Yes, delete on uninstall</label>
</section>
```

---

### `.swh-ticket-card-list`

**Type:** CSS class
**File:** `simple-wp-helpdesk/assets/swh-frontend.css:412-454+`
**Since:** v3.4.0 (My Tickets portal redesign, #320)
**Tokens consumed:** `--swh-space-lg`, `--swh-space-sm`, `--swh-space-md`, `--swh-color-bg`, `--swh-color-border`, `--swh-color-border-subtle`, `--swh-radius-md`, `--swh-transition-normal`, `--swh-color-primary`, `--swh-color-bg-highlight`

**Sub-elements:**
- `.swh-ticket-card` — single row (flex layout, hover lifts the shadow)
- `.swh-ticket-card--unread` — left primary border + highlight background
- `.swh-ticket-card-body` — flexes to fill, truncates title with ellipsis
- `.swh-ticket-card-title` — single-line truncated title

**A11y notes:**
- The list is a `<ul>` with `list-style: none` — the semantic list role is preserved for AT users.
- For "unread" rows, supplement the colour cue with `aria-label="Unread"` or a visible "New" pill — colour-only is not accessible.

**Required structure:**

```html
<ul class="swh-ticket-card-list">
  <li class="swh-ticket-card swh-ticket-card--unread">
    <div class="swh-ticket-card-body">
      <p class="swh-ticket-card-title">Printer offline in lobby</p>
      <p class="swh-text-secondary">Opened 2h ago · In Progress</p>
    </div>
    <a href="...">View</a>
  </li>
</ul>
```

---

### Dark-mode token system

**Type:** CSS custom-property overrides (no class)
**Files:**
- Frontend portal: `simple-wp-helpdesk/assets/swh-shared.css:130-147` (`@media (prefers-color-scheme: dark) .swh-helpdesk-wrapper`)
- Frontend light escape hatch: `simple-wp-helpdesk/assets/swh-shared.css:149-163` (`.swh-helpdesk-wrapper[data-swh-theme="light"]`)
- Admin: `simple-wp-helpdesk/assets/swh-shared.css:235-250` (`body.swh-helpdesk-admin.swh-admin-theme-dark`)

**Since:** v3.6.0 (frontend dark + portal opt-out, #321; admin dark, #339)

**Activation rules:**
- **Frontend** — automatic via `prefers-color-scheme: dark`. Sites that force light mode set `swh_portal_theme = 'light'`, which adds `data-swh-theme="light"` to every `.swh-helpdesk-wrapper` and overrides the media query.
- **Admin** — operator-selectable via the `swh_admin_theme` setting (Settings → Portal → Theme): `light` / `dark` / `auto`. In `auto` mode, `swh_admin_color_is_dark()` falls back to the user's WP `admin_color` (`midnight`, `modern`, or `ectoplasm` → dark). The settings / reports / ticket-list controllers add the class `swh-admin-theme-dark` to `<body>` (alongside the always-present `swh-helpdesk-admin` class). The dual-class selector (`body.swh-helpdesk-admin.swh-admin-theme-dark`) is load-bearing — both classes must be present.

**Token surface remapped:** `--swh-color-bg`, `--swh-color-bg-subtle`,
`--swh-color-surface`, `--swh-color-bg-highlight`, `--swh-color-border`,
`--swh-color-border-input`, `--swh-color-border-subtle`,
`--swh-color-text`, `--swh-color-text-secondary`, `--swh-color-muted`,
`--swh-color-primary`, `--swh-color-track`, `--swh-color-danger-text` (v4.2.3: `#d63638` in light, red-300 `#fca5a5` in dark, so it holds 4.5:1 on the tinted email-template rows). Inbox row checkboxes in the dark schemes are custom boxes driven by `--swh-inbox-check-bg/-border/-on/-ink` (v4.2.3).

In dark, `--swh-color-muted` is slate-400 `#94a3b8` (it was slate-500, 3.1:1 on the surface; v4.2.3), so muted small text such as the portal file hint, the API-key suffix and the "Revoked" label reaches 4.5:1. `--swh-color-danger-text` colours the settings "Reset to default" link and the required asterisk; the editor's inline hint colours are the `.swh-field-hint` class. The ticket editor's Comments list, Categories box and internal-note box are restyled with these tokens under `body.swh-helpdesk-admin.swh-admin-theme-dark`. Verified by `test_93` and `test_94`. In light mode the portal file hint and the "Revoked" label use `--swh-color-text-secondary`, because muted is below 4.5:1 on the form and the striped table row; a revoked key row is dimmed per cell, never as a whole row (v4.3.0, #663).

**Settings form controls and buttons in admin dark (v4.2.3):** inside `.wrap`, `input`/`select`/`textarea` in `.swh-settings-group` and `.form-table` get `color-scheme: dark`, `--swh-color-bg-subtle` background, `--swh-color-text` text and a `--swh-color-text-secondary` border (the `border-input` token is only 2.4:1 on the canvas, so it cannot meet the 3:1 UI-border rule). Secondary `.button`s take `--swh-color-primary` for text and border; delete buttons use the literal `#fca5a5` (the value `swh-webhooks.css` already uses for its dark delete buttons) with the same hover/focus treatment; inputs, selects, textareas and buttons get a 2px `--swh-color-primary` focus outline with a 2px offset (WP's 1px box-shadow is about 2.9:1 there); `.widefat`/`.striped` tables take the page tokens. No new colours. Verified by `test_93` per tab.

**A11y notes:**
- All dark-mode mappings target WCAG-AA contrast or better against the
  paired `--swh-color-text` value. Don't introduce a new dark variant
  without re-verifying the contrast ratio for the surface it sits on.
- The `prefers-reduced-motion` override in `swh-shared.css:166-174`
  applies regardless of theme — every transition gets clamped to
  0.01ms when the user requests reduced motion.

---

**Portal v2 ticket view, dark (4.2.3).** `.swh-portal-v2` reads `--swh-surface-card`, `--swh-surface-elev`, `--swh-text-*`, `--swh-border`, `--swh-primary`; in dark these come from the `--swh-color-*` set via `:where()` (violet overrides win). New local tokens: `--swh-border-strong` (staff bubble border, 3:1), `--swh-warn-bg`/`--swh-warn-fg` (`.swh-pill-priority`) and `--swh-notice-bg`/`--swh-notice-fg` (composer-error banner); in light they fall back to `--swh-color-warning-bg`/`-text` (4.96:1). No new colours. Checked by `test_94`.

**Portal anchor buttons, violet (4.2.3).** The violet link rule is `a:not(:where(.swh-btn))` (`:where()` keeps its specificity at 0,2,1 so the portal v2 `.swh-alert a` override still wins); `.swh-btn` anchors (the "My tickets" View buttons) take `--swh-primary` / `--swh-primary-fg`, with `--swh-primary-hover` on hover and focus, so the label always contrasts with its own fill in light and dark. Checked by `test_94`.

**Inbox rows, dark (4.2.3).** `.swh-inbox-row` and its id, email and age cells change colour under `body.swh-admin-theme-dark` (classic and Midnight) and `.swh-theme-violet` tokens (violet dark). Contrast is checked by `test_93`. The chips row, left rail (view links, add, default toggle) and focus rings follow the same palette; test_93 sweeps the whole `.swh-inbox`.

**Inbox row indicators (4.2.3).** An unread row (`.is-unread`) has a dot (`.swh-inbox-row-unread-dot`, 8 px, `--swh-primary`, light blue in classic dark) before the title with a visually hidden "Unread" (`.screen-reader-text`), and a bold title (`.swh-inbox-row-title-text`, which truncates while the dot and pill keep their size). An SLA state shows a pill `swh-badge swh-badge-sla-warn|breach` with the words "SLA warning" or "SLA breach". `swh-shared.css` is not loaded on the inbox page, so `admin-inbox/style.scss` gives the pill its own shape and colour pair (the shared `--swh-color-*` tokens, with the same values as fallbacks). `test_96` checks the pill text at 4.5:1 and the dot at 3:1 in light, classic dark and violet dark.

**Legacy list indicators (4.2.3).** The `ticket_status` cell of the `WP_List_Table` list shows `.swh-unread-dot` (8 px, `--swh-color-primary`, `aria-hidden`) followed by a visually hidden "Unread" when `_swh_unread` is `1`, then the status badge, then `swh-badge swh-badge-sla-warn|breach` ("SLA warning" or "SLA breach") from `_ticket_sla_status`. Rows `.swh-sla-warn` and `.swh-sla-breach` get a 3 px left border in `--swh-color-warning` or `--swh-color-danger` (`swh-rtl.css` flips it to the right). The shared `.swh-badge` styles load on this page, so no new badge CSS.

## v4.1 primitives

### Report change chip (`.swh-report-delta`)

**Status:** Shipped in 4.2.3 (#596).
**Used by:** Tickets → Reports cards (status, weekly trend, resolution time, first-response time).
**Files:** `simple-wp-helpdesk/assets/src/reports-v2/index.js`, `simple-wp-helpdesk/assets/src/reports-v2/style.scss`.

A pill with an arrow (`↑`, `↓`, `→`), a percentage and a hidden `.screen-reader-text` suffix (better, worse, no change). Modifiers: `.is-good` (success tokens), `.is-bad` (error tokens), `.is-neutral` (grey). The pill carries its own background and text colour, so it reads the same in the light, dark and midnight schemes. Hook for tests: `data-delta-for="<report type>"`.

### Portal download chip (`.swh-msg-file`)

**Status:** Shipped in 4.2.3 (#596).
**Used by:** Portal v2 thread (`.swh-msg-files` list under a message bubble), server-rendered by `_message.php` and built by `createBubble()` for a reply just sent.
**Files:** `simple-wp-helpdesk/frontend/templates/portal-v2/_message.php`, `simple-wp-helpdesk/assets/src/portal-v2/index.js`, `simple-wp-helpdesk/assets/src/portal-v2/style.scss`.

A pill link with the file's original name. It uses existing tokens only (`--swh-surface-card`, `--swh-border-strong`, `--swh-text-body`, `--swh-primary` for the focus ring), so the dark and violet schemes need no colour override. The focus ring uses `--swh-primary` in light and dark (a rule at the specificity of the shared `.swh-helpdesk-wrapper a:focus` ring in `swh-shared.css`), because the shared `--swh-color-focus` (#005fcc) is 2.98:1 on the dark surface; in light it changed from #005fcc to the primary token. Test hook: `a.swh-msg-file`.

### Webhook table and status badge (`.swh-webhooks-table`, `.swh-webhook-status`)

**Status:** Shipped in 4.2.0 (#371 UI, #376).
**Used by:** Settings → Integrations → Outbound webhooks.
**Files:** `simple-wp-helpdesk/admin/class-webhooks-ui.php`, `simple-wp-helpdesk/assets/swh-webhooks.js`, `simple-wp-helpdesk/assets/swh-webhooks.css`.

One `<tbody class="swh-webhook-item">` per webhook: a main row and a hidden `.swh-webhook-detail` row for the delivery log. The empty state is `#swh-webhooks-empty` in its own `<tbody>`, using `.swh-empty-state`. Below 783 px the table turns into one card per webhook; each cell carries `data-label`.

The status badge pairs a word with a shape, so colour is never the only cue: solid circle (Enabled), hollow circle (Never delivered), two bars (Paused), triangle (Auto-paused). Shapes and colours have dark-scheme variants.

The table and the form panel set their own background from the shared tokens. Text that sits on the page itself (headings, the threshold label) does not set a colour, because the dark schemes change the tokens but not the page background.

Stable ids for tests: `#swh-webhooks-add`, `#swh-webhooks-form-panel`, `#swh-webhook-label`, `#swh-webhook-url`, `#swh-webhook-enabled`, `#swh-webhook-save`, `#swh-webhooks-table`, `#swh-webhook-secret-modal`, `#swh-webhook-confirm-modal`, `#swh-webhooks-live`, `#swh-webhook-threshold`.

### Shown-once secret modal (`.swh-apikey-modal`)

**Status:** Shipped in v4.1.0 Phase 6 (#365 UI half).
**Used by:** Integrations tab → REST API keys → Generate, and Outbound webhooks → add a webhook or create a new secret (4.2.0). The webhook copy has its own ids (`#swh-webhook-secret-modal`) and script, and reuses the `.swh-apikey-modal*` classes.
**Files:** `simple-wp-helpdesk/admin/class-settings.php` (markup in `swh_render_api_keys_section()`), `simple-wp-helpdesk/assets/swh-api-keys.js`, `simple-wp-helpdesk/assets/swh-api-keys.css`.

The "shown-once secret" interaction has a single defining constraint: the user is about to see a high-stakes secret that **cannot be recovered later**. The modal's job is to make that unambiguous, then make the copy action feel reliable, then make closing the modal a deliberate decision.

Reuse this pattern any time the plugin returns a secret that the operator will never see again (future: HMAC signing secret rotation, one-time recovery codes).

**Visual hierarchy (top → bottom):**

```text
┌─────────────────────────────────────────────────────────┐
│ ⚠  This is the only time you will see this key. Copy   │  ← Warning banner
│    it now — it cannot be recovered later.               │    (full width, warning tokens)
├─────────────────────────────────────────────────────────┤
│ API key generated                                       │  ← Heading (h2)
│                                                         │
│ Store this key in your password manager or secrets      │  ← Body explainer
│ vault before closing this dialog. Once closed, only…    │
│                                                         │
│ ┌─────────────────────────────────────┐  ┌──────────┐   │  ← Plaintext input
│ │ swhk_aBcD1eFgH2iJkL3mNoP4qRsT5uVwX… │  │ 📋 Copy │   │    + Copy button
│ └─────────────────────────────────────┘  └──────────┘   │
│                                                         │
│ ┌─────────────────────────────────────────────────┐     │  ← Inline "Close
│ │ You haven't copied the key yet. Close anyway?   │     │    anyway?" confirm
│ │  [ Cancel ]  [ Close anyway ]                   │     │    (hidden until Close
│ └─────────────────────────────────────────────────┘     │    is pressed without
│                                                         │    a prior copy)
├─────────────────────────────────────────────────────────┤
│                                              [ Close ]  │  ← Footer
└─────────────────────────────────────────────────────────┘
```

**Warning placement + weight:** above the heading as a full-width banner using `--swh-color-warning-bg` background, 4px left border in `--swh-color-warning-text`, bold text, leading triangle-alert glyph. The warning is read first by sighted users and is the `aria-describedby` target for screen-reader users — so it announces alongside the dialog heading.

**Copy feedback:**

- Pattern: **button label flip**, not toast. Toasts compete with the modal for attention and can be missed; a button label flip is collocated with the action.
- On success: button background flips to `--swh-color-success-accent`, label changes from "Copy" → "Copied!", icon implicitly changes (the success colour reads as a checkmark vibe). After **2000 ms** the button reverts to its idle state.
- `aria-live="polite"` region announces "API key copied to clipboard." once.
- Copy fallback: if the Clipboard API is unavailable or rejects, the script falls back to `select() + execCommand('copy')`. If both fail, a toast surfaces "Copy failed — select the field and copy manually."

**Focus management:**

- Initial focus: **Copy button** (highest-stakes primary action — get the user to the right action without any tab presses).
- Tab order: `[Copy] → [Readonly input] → [Close]`. When the inline "Close anyway?" confirmation is shown, the order extends to `[…, Cancel, Close anyway]`.
- Focus trap: wrap-around. Shift+Tab from the first element jumps to the last; Tab from the last wraps to the first.
- ESC: behaves like clicking Close. If the plaintext hasn't been copied, shows the inline confirmation and focuses Cancel. If it has, closes immediately.
- On close: focus returns to the element that opened the modal (the Generate button).
- The readonly input is `aria-label`'d "Generated API key (copy now — you will not see this again)" so a screen reader user who tabs to it hears the same context-loaded label without re-announcing the dialog name.

**Close behaviour (un-copied case):** an inline confirmation slot reveals inside the dialog (not a nested modal — that would compound focus management). Wording: **"You haven't copied the key yet. Close anyway?"** with `[Cancel]` (default focus) and `[Close anyway]` (danger styling). Cancel hides the slot and returns focus to Copy. The same flow fires from the ESC key and from a backdrop click.

**Plaintext lifecycle:**

- Held in a closure-scoped JS variable + the readonly input value while the modal is open.
- Never written to `localStorage`, `sessionStorage`, `window`, or any persistent location.
- On close, both holders are wiped to empty string / null in the same animation frame.
- The plaintext arrives ONLY in the AJAX response body — never server-rendered into the page HTML.

**Dark-mode tokens used:**

- Surface: `--swh-color-bg` / dark override `#1f1f23`.
- Body text: `--swh-color-text` / dark `#f0f0f1`.
- Help / secondary text: `--swh-color-text-secondary` / dark `#c0c0c5`.
- Warning banner: `--swh-color-warning-bg`, `--swh-color-warning-text` (no dark-mode-specific override — warning colour identity is consistent across themes).
- Inline confirmation banner: `--swh-color-error-bg`, `--swh-color-error-text`, `--swh-color-danger` (left border).
- Copy CTA idle: WP `.button-primary` (inherits theme).
- Copy CTA success: `--swh-color-success-accent`.
- Focus ring: `--swh-color-focus`, `--swh-color-primary-shadow`.
- Plaintext input: `--swh-color-bg-subtle` background, `--swh-color-border-input` border / dark override `#2a2a2f` + `#45454a`.

**Revoke confirmation modal:** sibling pattern reused for the row-level revoke action. Same dialog shell, no warning banner (no secret involved), single-paragraph body interpolating the key label, `[Cancel]` (default focus) + `[Revoke key]` (danger styling). ESC closes; focus returns to the originating Revoke button.

---

## v4.0 component gaps (planned, not yet built)

These primitives do **not** exist in the codebase today. v4.0 UI work
will introduce them. Before reinventing one of these locally, check the
linked issue — and prefer reaching for `@wordpress/components` (which
v3.7.0's `@wordpress/scripts` build pipeline now makes trivially
available) rather than writing a bespoke implementation. The v4.0
indigo-refresh ([#355](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/355))
will retoken every primitive — primitives shipped before #355 lands
risk needing a token rewrite.

### `.swh-modal`

**Status:** Not yet built — needed by v4.0 admin UI work.
**Tracking issue:** part of the v4.0 admin-UX rewrite milestone ([#18](https://github.com/seanmousseau/Simple-WP-Helpdesk/milestone/18)).
**Recommended base:** `@wordpress/components` `Modal` covers focus trap, ESC dismissal, ARIA wiring, and overlay; usually only token-level styling on top is needed.
**Depends on:** indigo-refresh ([#355](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/355)) for final colour tokens.

### `.swh-drawer` (quick-reply)

**Status:** Shipped in v4.0 ([#350](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/350)); focus handling added in v4.2.3.
**Source:** `assets/src/admin-inbox/components/TicketDrawer.jsx` and its children (`DrawerHeader`, `MetaRow`, `Thread`, `Composer`, `ConflictBanner`).
**Shape:** `<aside class="swh-drawer" role="dialog" aria-modal="true" tabindex="-1">` inside a `.swh-drawer-backdrop`. No `@wordpress/components` base; it is a custom slide-in panel.
**Focus:** `useConstrainedTabbing()` from `@wordpress/compose` (merged with `useMergeRefs`). The dialog takes focus once on open and traps Tab. On every close (Esc, backdrop, the x button, store `CLOSE`) one effect returns focus: to the opener if it is still attached and is not another ticket's row, else to the current ticket's row, the first row, or `#swh-inbox-root`. `useFocusReturn()` is not used: it skips the return when focus has already left the dialog, as it has after a backdrop click. See the "Inbox drawer" checklist in `accessibility.md`.

### `.swh-virtual-list` (inbox virtualization)

**Status:** Not yet built.
**Tracking issue:** [#349 — Inbox-style Tickets admin page](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/349)
**Recommended base:** Consider `@tanstack/react-virtual` or a small bespoke virtualizer; `@wordpress/components` does not ship virtualization. Token surface will reuse `.swh-ticket-card-list` styling.
**Depends on:** indigo-refresh ([#355](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/355)) and the v4.0 settings-schema migration ([#356](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/356)) for saved-view persistence.

### Command palette (`.swh-palette-modal`, Ctrl/Cmd+K)

**Status:** Shipped in v4.0 ([#351](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/351)); keyboard model added in v4.2.3.
**Source:** `assets/src/admin-inbox/components/CommandPalette.jsx`, `palette.scss`.
**Built on:** `@wordpress/components` `Modal` and `TextControl`. The input is the combobox, the results are a `role="listbox"` of `.swh-palette-item` buttons (`role="option"`, `tabIndex={-1}`). One ordered `items` list (bulk commands, tickets, views) drives both click and keyboard, so they cannot drift apart.
**Search:** the query is fetched 80 ms after the last key. While it extends the answered query, the earlier rows that still match are options at once (a number matches the ticket ID, otherwise every word must be in the title); the server's answer replaces them. Otherwise the old rows stay dimmed and inert. An answer older than the one shown is dropped. Once the user has moved the keyboard selection, it follows its item when the answer arrives; before that, it stays on the first result. If the fetch fails, the rows stay as they are and `aria-busy` is cleared.
**State:** the selected option is `aria-selected="true"` and gets a hover-coloured background plus a 2 px inset outline (a non-colour cue). Violet recolours both.
**Dark schemes (4.2.3):** the `Modal` renders in a portal under `<body>`, outside `#swh-inbox-root`, so the dark rules hang off the body class (`body.swh-admin-theme-dark:not(.swh-theme-violet)` in `palette.scss` for classic dark and Midnight; `.swh-theme-violet.swh-admin-theme-dark` in `theme-violet/components.scss`, which reads the `--swh-surface-*`, `--swh-text-*`, `--swh-border` tokens). They colour the window frame (`.swh-palette-modal.components-modal__frame`), input, placeholder, group labels, rows (hover, selected, primary), id and meta text, loading text and footer, using the same values as the inbox rows. No new tokens. The light muted grey changed from `#787c82` to `#646970` (4.2:1 became 5.7:1 on white). Checked by `test_93` in light, classic dark, Midnight and violet dark.
**Keys and ARIA:** see the "Command palette" checklist in `accessibility.md`.

### `.swh-tabs` (saved views)

**Status:** Not yet built.
**Tracking issue:** [#352 — Saved views (per-user filter persistence)](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/352)
**Recommended base:** `@wordpress/components` exports `TabPanel`; v3.7's existing `[role="tab"]` focus-ring scope in `swh-shared.css:185-200` already handles keyboard styling.
**Depends on:** indigo-refresh ([#355](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/355)) and per-user storage from settings split ([#356](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/356)).

---

## Appendix — design tokens referenced by the primitives above

All tokens are defined in `simple-wp-helpdesk/assets/swh-shared.css:1-75`
under the `:root` selector. Frontend dark mode and admin dark mode each
remap a subset (see "Dark-mode token system" entry).

**Colours:** `--swh-color-primary`, `--swh-color-primary-dark`,
`--swh-color-primary-shadow`, `--swh-color-danger`,
`--swh-color-danger-dark`, `--swh-color-danger-surface`,
`--swh-color-success-bg`, `--swh-color-success-bd`,
`--swh-color-success-text`, `--swh-color-success-accent`,
`--swh-color-error-bg`, `--swh-color-error-bd`,
`--swh-color-error-text`, `--swh-color-warning`,
`--swh-color-warning-bg`, `--swh-color-warning-bd`,
`--swh-color-warning-text`, `--swh-color-info-bg`,
`--swh-color-info-bd`, `--swh-color-info-text`, `--swh-color-text`,
`--swh-color-text-secondary`, `--swh-color-muted`,
`--swh-color-border`, `--swh-color-border-input`,
`--swh-color-border-subtle`, `--swh-color-bg`,
`--swh-color-bg-subtle`, `--swh-color-bg-highlight`,
`--swh-color-surface`, `--swh-color-star`, `--swh-color-focus`,
`--swh-color-track`, `--swh-color-note-bg`,
`--swh-color-note-border`, `--swh-color-note-text`,
`--swh-color-note-bg-hover`, `--swh-color-note-bd-hover`,
`--swh-color-on-solid`.

**Radius:** `--swh-radius-sm` (4px), `--swh-radius-md` (5px), `--swh-radius-pill` (9999px).

**Spacing:** `--swh-space-xs` (5px), `--swh-space-sm` (10px), `--swh-space-md` (15px), `--swh-space-lg` (20px), `--swh-space-xl` (30px).

**Typography:** `--swh-font-sm` (12px), `--swh-font-base` (15px), `--swh-font-md` (16px), `--swh-line-height` (1.6).

**Motion:** `--swh-transition-fast` (0.1s), `--swh-transition-normal` (0.2s), `--swh-ease-out`, `--swh-ease-in-out`.

**Elevation / shadow:** `--swh-shadow-sm`, `--swh-shadow-md`, `--swh-shadow-lg`.

**Z-index scale:** `--swh-z-base` (1), `--swh-z-dropdown` (100), `--swh-z-modal` (200), `--swh-z-toast` (300).
