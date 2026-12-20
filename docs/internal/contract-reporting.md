# Contract: Reporting

The **Tickets → Reports** dashboard. KPI cards + four chart panels backed by AJAX endpoints with one-hour caching.

> Touch this contract before adding new KPIs, changing cache TTL, or modifying the chart data shape.

---

## Surface

| Entry point | Render |
|---|---|
| Admin submenu page `Reports` (`admin/class-reporting-ui.php`) | Page layout, asset enqueue, Chart.js loader |
| AJAX endpoint per panel (`admin/class-reporting.php`) | JSON data response |

### Panels

| Panel | KPI / Chart | Data source |
|---|---|---|
| **KPI Cards** (5) | Total tickets, Open tickets, Avg resolution time, Avg first response, Satisfaction (CSAT) | Aggregate query on `wp_posts` + `wp_postmeta` |
| **Status Breakdown** | Doughnut chart by status | Group-by `_ticket_status` |
| **Weekly Trend** | Bar chart, selected range | Group-by ticket created day |
| **Avg Resolution Time** | Number on KPI card; trend over time computed in same endpoint | Diff between `post_date` and the resolved `swh_ticket_status_changed` timestamp meta |
| **Avg First Response** | Number on KPI card | Diff between `post_date` and first `helpdesk_reply` from a staff user |

---

## AJAX endpoints

All POST, all `nonce`-protected via `wp_create_nonce( 'swh_reporting' )`. All require `current_user_can( 'edit_posts' )` (technicians + admins).

| Action | Returns |
|---|---|
| `swh_report_kpi_cards` | `{ total, open, avg_resolution_seconds, avg_first_response_seconds, csat_avg, csat_count }` |
| `swh_report_status_breakdown` | `{ labels: string[], counts: number[] }` |
| `swh_report_weekly_trend` | `{ labels: string[], counts: number[] }` |

### Response envelope

The `swh_report_data` action returns the same envelope for every `type` (`kpi`, `status_breakdown`, `weekly_trend`, `avg_resolution_time`, `first_response_time`): exactly the keys `data`, `range`, `prior`, `prior_range`. `prior` and `prior_range` are `null` when `compare_to_prior` is off. `ReportingTest::test_report_envelope_has_data_range_prior_prior_range_keys` pins this.

### `swh:report-refresh` (page-internal event)

`assets/dist/reports-v2.js` is the only script that fetches report data (one request per `kpi` plus each `.swh-report-card[data-report-type]`, on load and on every range change). It sets `aria-busy="true"` (and shows the KPI skeletons for `kpi`) before each fetch, then dispatches `swh:report-refresh` on `document` with `detail = { type, payload }`, where `payload` is the envelope above or `{ __error: string }`. `assets/swh-reports.js` only listens: it renders `payload.data` into the Chart.js charts (kept per canvas and updated in place, never re-created), the KPI tiles and the averages, clears `aria-busy`, and sends `{ __error }` to the card's empty-state message. `swh-reports` is a script dependency of `swh-reports-v2` so the listener exists first.

Endpoint paths are private — these are admin-ajax actions, not REST endpoints. Promotion to the public REST API is in scope for v4.1 (see `roadmap.md`).

---

## Caching

| Cache | TTL | Invalidation |
|---|---|---|
| KPI cards aggregate | 1 hour transient (`swh_report_kpi_cards`) | On every `swh_ticket_status_changed`, `swh_ticket_created` |
| Status breakdown | 1 hour transient (`swh_report_status_breakdown`) | Same |
| Weekly trend | 1 hour transient (`swh_report_weekly_trend`) | Same |

Cache invalidation is **event-driven**, not time-only. After any ticket creation or status transition, the relevant transients are deleted so the next dashboard load is fresh.

A fresh install with no tickets shows zeroes / empty charts, not "loading" — explicit empty state.

---

## Frontend behavior

- The page renders the cards with a "loading" placeholder.
- Fetching is owned by `reports-v2` (see `swh:report-refresh` above); the first fetch uses the saved range, default 30 days.
- Card and KPI labels are range-neutral (`Avg. Resolution`, `Weekly Trend`, ...): never name a fixed window such as "30d" in a label, because the range bar changes it. Total and Open filter on created date; the resolution averages filter on modified date (unchanged).
- **Change chips (4.2.3).** Each of the four cards shows a chip built by `reports-v2` with `textContent`: an arrow, the percentage and a visually hidden suffix (`screen-reader-text`), so direction is never colour alone. `directionClass( key, pct )` returns `is-neutral` when `|pct| < 0.05`, otherwise `is-good` for a decrease and `is-bad` for an increase on the lower-is-better keys. Text for the hidden suffix comes from `swhReports.i18n` (`delta_better`, `delta_worse`, `delta_same`).

  | Chip (`data-delta-for`) | Compares | Reads | Direction |
  |---|---|---|---|
  | `status_breakdown` | Count of the statuses the Open KPI counts (every status except the configured closed and resolved ones, `swhReports.doneStatuses`) | `Open ↑ 12.3%` | lower is better |
  | `avg_resolution_time` | `avg_seconds` | `↑ 12.3%` | lower is better |
  | `first_response_time` | `avg_seconds` | `↑ 12.3%` | lower is better |
  | `weekly_trend` | Sum of `opened` over the weeks | `Opened ↑ 12.3%` | always neutral |

  Total volume stays neutral (more tickets is not good or bad). A prior value of 0 reads `— no prior data`. `directionClass` is exported on `window.swhReportsV2` for the Playwright suite.
- Chart.js renders on the event; a range click updates the existing chart rather than stacking a new one.
- All charts have explicit `aria-label`s on the `<canvas>` for screen readers.
- KPI value updates announce via `aria-live="polite"` (see `accessibility.md`).
- **Satisfaction (CSAT) tile (4.2.3).** `swh_report_csat_query()` returns the average `_ticket_csat` (ratings 1 to 5 only, rounded to one decimal) and the number of ratings for tickets **created** in the range; `swh_report_kpi_data_query()` exposes them as `csat_avg` and `csat_count`, so the prior window comes from the same second call. Counting is by ticket created date because no rating timestamp exists (a known limitation: a rating given today on an old ticket lands in the range that holds the ticket's creation). Reopening a ticket clears `_ticket_csat`, so a reopened ticket counts as unrated in the CSAT tile until it is closed and rated again. Ratings left on tickets that were reopened before 4.2.3 are removed once on update to 4.2.3 (`swh_cleanup_stale_csat()`, flag `swh_csat_cleanup_v1`); Only a ticket whose stored status is a current configured status other than the closed one loses its rating; Closed tickets (merged-away sources included), the default "Closed" label and any status not in the configured list keep theirs, since a renamed closed status leaves old tickets with the old label. Runs after the 4.2.0 label repair. A ticket merged into another (`_swh_merged_into` set) is not counted, and its rating is not copied to the target, so a merged conversation counts once. Only the CSAT tile excludes merged-away tickets: the other KPI tiles, charts and drill-downs still count them as before. The tile reads `4.3 / 5` and `12 ratings` (`1 rating`), or `No ratings yet` at a count of 0. It renders visible when `portal.csat_enabled` is on and hidden when it is off; `swh-reports.js` un-hides it whenever `csat_count > 0` (so ratings that already exist still show with CSAT turned off) and hides it again at 0 when CSAT is off.

---

## Invariants

1. **All endpoints capability-check.** `current_user_can( 'edit_posts' )` minimum. Technicians may see all reports (no per-assignee filtering today).
2. **All endpoints nonce-check.** Single nonce action `swh_reporting`.
3. **Transients invalidate event-driven.** Don't rely on TTL alone — staleness on UI for an hour after a ticket transition is a regression.
4. **Empty-state must render.** A panel with zero data renders a clear "No data yet" message, not a blank box.
5. **No PII in chart labels.** Status names, dates, and counts only — no client names or emails.

---

## Performance budget

| Endpoint | Target (warm cache) | Target (cold cache) |
|---|---|---|
| KPI cards | <50ms | <500ms |
| Status breakdown | <50ms | <300ms |
| Weekly trend | <50ms | <300ms |

Measured in `performance-baseline.md`. Exceeding the cold-cache budget on a 10k-ticket dataset is a regression.

---

## What integrators may rely on

- The panels enumerated above exist and remain in the admin Reports page.
- KPI cards include at least: total, open, avg resolution, avg first response, CSAT. Additional cards may be added.
- Capability requirement remains `edit_posts` minimum within v4.x.

## What integrators may NOT rely on

- The AJAX action names (those become deprecated when v4.1 promotes them to REST).
- The chart data shape (Chart.js-friendly today; subject to change when REST endpoints land).
- The exact transient keys.

---

## API Access meta box (per-ticket audit log)

**Where:** Ticket editor (`helpdesk_ticket` post type), side context, low priority. Title: "API Access".

**Visibility:** Conditional. Only rendered when *Settings → Integrations → "Enable API access log"* is on (option key `swh_settings_integrations.api_audit_log_enabled`). When the toggle is off, the meta box is not registered — operators who don't opt in never see it.

**What it shows:** Up to 10 most-recent REST API requests against this ticket. Columns: Date, Key, Action, Route. Newest first. When no entries exist (yet): a plain "No API requests recorded for this ticket." message — no empty table is rendered.

**Where the data lives:** `_swh_api_access_log` post meta on the ticket (see `data-dictionary.md`). Writer: `SWH\Admin\ApiAccessLog::record()` invoked by `Rest\V1\TicketsController` (GET single, POST, PATCH) and `Rest\V1\RepliesController` (GET list per-ticket, POST). Collection GETs (`/tickets` list) do NOT write entries.

**Privacy:** the box surfaces only what `ApiAccessLog::record()` stores. Never includes request bodies, query strings, IP addresses, or response payloads. Renderer is `esc_html`-strict; the `aria-label="API access log for this ticket"` + `<th scope="col">` cells preserve a11y semantics.

**Lifecycle:** entries are FIFO-trimmed to 10 per ticket. Toggling the feature off does NOT delete existing entries (idempotent operator-friendly behaviour). Cascades automatically on `wp_delete_post`.

Introduced 4.1.0 (#369).

---

## Routing

| Touching … | Read also |
|---|---|
| Add a KPI or chart | This doc + `data-dictionary.md` (any new meta) + `accessibility.md` (charts) |
| Change cache behaviour | This doc + `performance-baseline.md` |
| Promote endpoints to REST | `roadmap.md` (v4.1) + `api-contract.md` |
| Touch the page layout | `design-guide.md` + `component-inventory.md` |
| Add per-assignee filtering | This doc + `security-model.md` (don't leak others' tickets) |
