---
title: REST API
nav_order: 7
---

# REST API

Simple WP Helpdesk exposes a small REST surface under the `/wp-json/swh/v1/` namespace. This page is the operator- and integrator-facing reference.

Since 4.1.0 it covers tickets, replies and some read-only lists. Calls authenticate with an [API key](api-keys). The [API Reference](api-reference) describes every endpoint, field and status code.

---

## Available endpoints

| Method | Path | Purpose | Status |
|---|---|---|---|
| `GET` `POST` | `/wp-json/swh/v1/tickets` | List and create tickets | Stable (v4.1+) |
| `GET` `PATCH` | `/wp-json/swh/v1/tickets/<id>` | Read and update one ticket | Stable (v4.1+) |
| `GET` `POST` | `/wp-json/swh/v1/tickets/<id>/replies` | List and add replies | Stable (v4.1+) |
| `GET` | `/wp-json/swh/v1/tickets/<id>/replies/<reply_id>/attachments/<index>` | Download one reply attachment (the `attachments[].url` of a reply) | Stable (v4.2.1+) |
| `GET` | `/wp-json/swh/v1/users/technicians` | Staff who can be assigned | Stable (v4.1+) |
| `GET` | `/wp-json/swh/v1/categories` | Ticket categories | Stable (v4.1+) |
| `GET` | `/wp-json/swh/v1/settings/public` | Settings that are safe to share | Stable (v4.1+) |
| `GET` | `/wp-json/swh/v1/openapi.json` | The OpenAPI 3.1 description | Stable (v4.1+) |
| `POST` | `/wp-json/swh/v1/inbound-email` | Accept replies from a mail provider's inbound webhook | Stable (v3.0+) |

The ticket endpoints are described in full in the [API Reference](api-reference). The inbound email webhook is described below.

---

## `POST /wp-json/swh/v1/inbound-email`

Converts an inbound email reply into a `helpdesk_reply` comment on the matching ticket. The full setup guide, payload format, provider examples (Mailgun / SendGrid / Postmark), and troubleshooting live on the dedicated page:

**→ [Inbound Email Webhook](inbound-webhook)**

Quick summary:

- **Auth:** `Authorization: Bearer <secret>` where `<secret>` matches **Tickets → Settings → Integrations → Webhook Secret**.
- **Body:** JSON or form-encoded. Must contain `subject` (with `[TKT-XXXX]`), `sender` (or `from`), and `body-plain` (or `text`) unless files are sent. Postmark's `Subject`, `From`, `TextBody` and `Attachments` are also read.
- **Files (since 4.3.0):** `attachments[]` with `filename`, `content_type` and base64 `content`, in JSON.
- **Returns:** `200 {"success":true,"attachments_saved":N,"attachments_refused":M}` on accept; `200 {"success":false,"error":"..."}` for soft failures; `413` when the request is over `post_max_size`; `401`/`503` for auth and configuration errors.

---

## Version check on ticket updates

A `status` or `priority` you send is matched to the configured label ignoring case, and runs of spaces, hyphens and underscores count as one, so `in-progress` finds "In Progress". Greek final sigma (`ς`) and `σ` count as the same letter, so `ΚΛΕΙΣΤΟΣ`, `κλειστος` and `κλειστοσ` all find the label `κλειστος`. For the same reason, a settings list that holds both the `…ς` and the `…σ` form of one label is refused when saved, as a label collision.

Every ticket returned by `swh/v1/tickets` carries a `version` (starting at 1) that rises with each change. To avoid overwriting someone else's edit, send the `version` you last read as `expected_version` in a `PATCH /wp-json/swh/v1/tickets/<id>`. If the ticket has changed since, nothing is updated and the response is `409` with code `swh_rest_version_conflict` and `data.current_version`. Reload the ticket and retry. A patch with no fields only compares the version and does not raise it. `expected_version` is optional; leave the key out and the update is applied as before. Sending it as `null` is a `400`. When you send it, the version is taken in one atomic database step before anything is written: of any number of requests holding the same version, exactly one is applied and the rest get `409`. Reload the ticket and retry. With `expected_version`, a request refused with `400` for invalid input never changes the version and a patch that mixes valid and invalid fields is refused whole, with nothing stored. That promise covers the checks made before the version is taken. The version and the field changes are stored together in one database transaction (InnoDB): another request never reads the new version with the old fields, a write that fails is rolled back with the version (a `500`, nothing changed), and a request that loses the race may wait for the winner's write to finish before it gets its `409`. On a site whose tables are not InnoDB (or where the `swh_ticket_write_transactions` filter is off) there is no transaction, and a failure after the version is taken can leave the version raised. Without it, the valid fields are still stored and raise the version before the `400`. If the database fails while the version is taken, the response is `500` and nothing is changed, so retry it; it is never a `409`. A value that is not a whole number of 1 or more, `null` included, is rejected with `400`.

---

## Stability guarantees

The endpoints listed under "Available endpoints" are **stable for the v4.x line**. Specifically:

- Paths and methods will not change without a major version bump.
- Response shapes will not change in a backwards-incompatible way.
- Authentication mechanisms will not be removed or weakened.
- Deprecations follow the [Deprecation Policy](developer/deprecations) — minimum two-minor-release notice before removal.

The `/wp-json/swh/v1/inbound-email` endpoint specifically has this guarantee since v3.0.

---

## Reporting issues

REST-specific issues — wrong status codes, missing headers, payload shape problems — go through the standard [issue tracker](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues). Security issues with the REST surface (auth bypass, capability escalation, etc.) follow the [Security Policy](https://github.com/seanmousseau/Simple-WP-Helpdesk/blob/main/SECURITY.md) — please report privately via GitHub Security Advisories.

---

## See also

- [Inbound Email Webhook](inbound-webhook) — the only currently-stable endpoint, in detail
- [Security](security) — token auth model, anti-spam, capability checks
- [Hooks Reference](hooks) — PHP hooks for in-process integration (no REST round-trip)
