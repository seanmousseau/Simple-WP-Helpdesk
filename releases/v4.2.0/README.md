# Simple WP Helpdesk v4.2.0 — release artifacts

The GitHub `release.yml` workflow builds `simple-wp-helpdesk.zip` and attaches it to the GitHub Release when the `v4.2.0` tag is pushed. The ZIP is not stored in this folder.

## What ships

**v4.2.0 — Outbound Webhooks & Signing**

- Signed webhooks for eight ticket events, with retries, automatic pausing, a delivery log and Resend.
- A guide for developers who receive webhooks, with tested PHP, Node.js and Python examples.
- `version` and an optional `expected_version` check on REST tickets.
- A security fix: a ticket link opens only the attachments of that ticket.
- Fixes for replies, inbox bulk actions, SLA alerts, retention, factory reset and uninstall.

The full list is in [`CHANGELOG.md`](../../CHANGELOG.md) under `[4.2.0]`.

## Before you update

Make a backup first. The update changes how some existing data is handled:

- If **Attachment Retention Days** is on, files of old replies are deleted from now on.
- Wrongly stored ticket statuses and priorities, such as `closed` for `Closed`, are corrected once.
- For tickets merged before this update, the old ticket's link no longer opens their files. Staff can still open them.
- Staff may get SLA emails for old tickets.

## Install

Download the ZIP from the [GitHub Release page](https://github.com/seanmousseau/Simple-WP-Helpdesk/releases/tag/v4.2.0) and upload it under **Plugins → Add New → Upload Plugin**. Sites that already run the plugin are offered the update in the dashboard.

Webhooks need PHP's cURL extension. Sites with little traffic need a system cron.

## Docs

- Receiving webhooks: <https://seanmousseau.github.io/Simple-WP-Helpdesk/developer/webhooks.html>
- Full documentation: <https://seanmousseau.github.io/Simple-WP-Helpdesk/>
