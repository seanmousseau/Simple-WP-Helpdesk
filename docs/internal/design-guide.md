# Design Guide

**Audience:** plugin contributors and designers.

This doc covers the higher-level UX principles and when-to-use guidance. It defers component-level detail to existing authoritative docs:

- **Primitives, CSS classes, design tokens** → `component-inventory.md`.
- **JS module structure and build pipeline** → `js-architecture.md`.
- **Performance budgets and measured baselines** → `performance-baseline.md`.

If you came here looking for a class name or a token, you are in the wrong doc — read `component-inventory.md` instead.

## UX principles

### Frontend portal

- **Auto-detect dark mode.** The `.swh-helpdesk-wrapper` root respects `prefers-color-scheme`. Sites that force a particular theme use the `data-swh-theme="light"` escape hatch on the wrapper.
- **Accessible by default.** WCAG 2.2 AA is the floor. Specifically: focus-visible rings on every interactive element, a skip-to-content link, ARIA-live announcements for async feedback, focus management for the CSAT modal.
- **Empty states are first-class.** Anywhere the user could see nothing, they see a labelled empty state (icon + title + description, optional CTA).
- **Toast feedback for transient async outcomes.** Anything that resolves in under a few seconds and does not warrant a page change emits a toast.
- **Form errors stay visible.** Validation messages are not removed by re-render; they remain until the user fixes the field.

### Admin

- **Operator-selectable dark mode.** As of v4.0 the `swh_admin_theme` setting (Settings → Portal → Theme → Admin theme) takes one of three values: `light`, `dark`, or `auto`. In `auto` mode, `swh_admin_color_is_dark()` falls back to the user's WP admin colour scheme — `midnight`, `modern`, `ectoplasm` are treated as dark. The selector `body.swh-helpdesk-admin.swh-admin-theme-dark` activates the token overrides in `swh-shared.css` and the component overrides in `swh-admin.css`. Frontend portal has the matching `swh_portal_theme` setting with the same three values; `auto` follows `prefers-color-scheme`.
- **Admin lists are scannable.** Unread badges, priority colour chips, SLA warn/breach indicators surface at a glance without requiring the operator to open each row.
- **Two settings forms.** Main vs Tools. Tools holds destructive options and uses its own nonce. Do not move fields across the boundary without considering invariant #9 in `design-document.md`.

### Emails

- **All CSS inlined.** No `<link>`, no `<style>` survives common webmail clients. Apple Mail / iOS Mail honour an inline `@media (prefers-color-scheme: dark)` block; that is the only dark-mode path supported.
- **Logo at 32×32 in the header band.** Falls back to `get_site_icon_url(48)` if `swh_email_logo_url` is empty.
- **`<meta name="color-scheme" content="light dark">`** opts emails into client dark mode.

## Reusable patterns

### Empty states

Use the `.swh-empty-state` component whenever the user sees "nothing here". Required structure: `.swh-empty-state-icon` (inline SVG, `aria-hidden="true"`), `.swh-empty-state-title`, `.swh-empty-state-desc`. CTA link optional.

For PHP-rendered empty states, prefer the helper `swh_render_empty_state( $title, $desc, $svg_path, $heading_level = 'h2' )` (`includes/helpers.php:811-828`). Pass the heading level appropriate to the surrounding hierarchy — admin lists usually want `h2`, sub-panels `h3`.

### Toasts

Use `.swh-toast` via `window.swhToast( msg, type )` for transient feedback (`success`, `error`, `info`, `warning`). Use `warning` when an action worked but something was left undone (a webhook deleted, its log not cleared); never `error`, which says the action failed. `warning` and `error` stay until dismissed; `success` and `info` close after 4 s, paused on hover and focus. The JS is enqueued via `swh_enqueue_toast_script()` (`includes/helpers.php:864-891`), built by `@wordpress/scripts` to `assets/dist/toast.js` with a generated `toast.asset.php` manifest driving deps and cache-busting.

### Panel groups

The ticket editor sidebar uses `.swh-panel-group` + `.swh-panel-group-label` to organise Status / Priority / Assignee. Do **not** rename the input `id` attributes (`#swh-status`, `#swh-priority`, `#swh-assigned-to`) or the form field `name` attributes — the save handler depends on them.

### Confirmation prompts

Destructive admin actions use a JS-side confirm prompt before submission (e.g. delete ticket, run uninstall sweep). Never rely on browser native confirm for the primary flow — it is too easy to bypass with keyboard-only navigation. Use the toast + inline confirmation pattern documented in `component-inventory.md`.

## Component inventory

`component-inventory.md` is the source of truth for:

- Primitive list (buttons, badges, cards, panels, empty states, toasts, etc.).
- CSS class names and modifiers.
- Token vocabulary (`--swh-color-*`, `--swh-space-*`, etc.).
- Token appendix mapping light / dark values.

When adding a new primitive or token, add it to `component-inventory.md` in the same PR. Cross-link from here only if a UX principle changes.

## Token system

See `component-inventory.md` "Tokens" appendix. The short version: design tokens are CSS custom properties scoped under `.swh-helpdesk-wrapper` (frontend) and `.swh-helpdesk-admin` (admin). Dark mode mutates the values; component CSS reads only token names, never raw colours.

## JS architecture

See `js-architecture.md`. The short version: vanilla JS, `@wordpress/scripts` build, one IIFE per module, `window.swh*` namespace for the public surface (currently only `window.swhToast`).

## Dark mode reference

| Surface | Activation | Selector | Defined in |
|---|---|---|---|
| Frontend portal | `prefers-color-scheme: dark` (auto) or `data-swh-theme="dark"`. The wrapper takes `background: var(--swh-color-bg)` plus padding and radius (violet: `--swh-surface-page`, via `.swh-theme-violet .swh-helpdesk-wrapper`) | `@media (prefers-color-scheme: dark)` in `swh-shared.css` | `swh-shared.css`, `theme-violet/components.scss` |
| Frontend portal escape | `swh_portal_theme=light` setting | `.swh-helpdesk-wrapper[data-swh-theme="light"]` | `swh-shared.css` |
| Admin pages | `swh_admin_theme` setting (Light / Dark / Auto). Auto falls back to per-user WP admin colour (midnight / modern / ectoplasm) | `body.swh-helpdesk-admin.swh-admin-theme-dark` | `swh-shared.css` (tokens) and `swh-admin.css` (components) |
| Email | `<meta name="color-scheme">` + inline `@media (prefers-color-scheme: dark)` | inline in wrapper | `swh_wrap_html_email()` at `class-email.php:145` |

**Dark canvas rule (4.2.3).** The dark schemes flip tokens, so the WordPress canvas must go dark too. One rule under `body.swh-helpdesk-admin.swh-admin-theme-dark` sets `#wpcontent, #wpbody-content` to `--swh-color-bg` (violet: `--swh-surface-page`). `.wrap` text, headings, legends, labels, descriptions and `.nav-tab` states read tokens there. The scope is the plugin-screen body class, so `/wp-admin/index.php` and other screens keep the light canvas. Do not add token colours on text that sits on the canvas without this rule; do not add colours outside the existing dark palette.

**Wrapped settings tabs (4.3.0).** `#swh-tabs` has `padding-bottom: 12px` in both themes, so a second tab row never touches the panel.

**Dark leftovers (4.3.0, #670).** The dark canvas rule now includes `body`, so a short screen stays dark below the panel; `#wpfooter` text and links read tokens. `#swh-inbox-root` is `display: flow-root` in dark, so the inbox margin cannot show a light strip. Core paints checkboxes white and a near-black select chevron: legacy-list checkboxes and `.swh-settings-group` / `.form-table` selects are restyled (the chevron is a fixed `#94a3b8` SVG). Canned-response and template fields share the settings field rule. The skip link takes `#0f172a` text on the non-violet dark primary. Verified by `test_93`.

**Inbox rows (4.2.3).** `.swh-inbox`, `-list`, `-row` (odd `#0f172a`, even `#1e293b`, hover and selected `#1e3a5f`), `-id`, `-email`, `-age`, chips, empty, loading and error states have a `body.swh-admin-theme-dark:not(.swh-theme-violet)` branch in `admin-inbox/style.scss`. Violet dark reads its own tokens in `theme-violet/components.scss` (`.swh-inbox-list` on `--swh-surface-card`, even rows on `--swh-surface-elev`). Light rows keep `#fff` / `#f6f7f7`. Rows and their checkboxes take a 2px inset `:focus-visible` outline (`#005fcc` in light, through an undefined `--swh-color-focus` hook that falls back; `#93c5fd` in classic dark, `--swh-primary` in violet).

**Classic ticket editor (4.2.3).** Under the dark body class `.postbox` sits on `--swh-color-bg-subtle` with `--swh-color-text` titles (`.hndle`, `.postbox-header h2`). `.swh-bubble-user` reads `--swh-color-text` on `--swh-color-bg-subtle`; `-tech` and `-note` keep their light `--swh-color-info-bg` / `--swh-color-warning-bg` backgrounds in dark, so their text is `--swh-color-info-text` / `--swh-color-warning-text`. Timestamps use `--swh-color-text-secondary` (user) or the same info/warning text token (tech, note) in both themes; the grey muted token measured 4.3:1 on those light backgrounds.

## Violet theme tokens (v4.0.0, opt-in)

Activated when `body.swh-theme-violet` is present (toggled by `swh_settings_general.use_violet_theme`). Combined with `.swh-admin-theme-dark` for dark variant.

| Token | Light | Dark |
|---|---|---|
| `--swh-primary` | `#5b21b6` | `#a78bfa` |
| `--swh-primary-soft-bg` | `#ede9fe` | `rgba(46,16,101,0.4)` |
| `--swh-surface-page` | `#fafafa` | `#0a0a0a` |
| `--swh-surface-card` | `#fff` | `#1c1917` |
| `--swh-text-strong` | `#2e1065` | `#f4f4f5` |
| `--swh-text-muted` | `#6b7280` | `#a1a1aa` |
| `--swh-border` | `#e5e7eb` | `#27272a` |

Spacing scale: `--swh-space-1` through `--swh-space-7` (4 / 8 / 12 / 16 / 20 / 28 / 40).
Radius scale: `--swh-radius-{sm,md,lg,full}` (4 / 8 / 12 / 999).
Shadows: `--swh-shadow-{sm,md,lg}` with primary-tinted alpha.
Font: Geist Sans 400/500/600/700, self-hosted under OFL 1.1.

**Known limitation:** Operators using a custom logo (`swh_email_logo_url`) may need to re-upload a theme-appropriate version. The violet theme uses a different surface palette than the current identity.

## Update protocol

Update this doc when:
- A new high-level UX principle is added (e.g. a new accessibility commitment).
- A new reusable pattern is named (the kind of thing that becomes a recurring shape across screens, not a one-off component).
- A new top-level surface is added (e.g. an iframe widget, a block editor block).
- The dark-mode wiring changes.

For component-level changes, update `component-inventory.md`. For JS-level changes, update `js-architecture.md`. This doc holds the principles, not the inventory.
