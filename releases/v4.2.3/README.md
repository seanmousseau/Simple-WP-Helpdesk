# Simple WP Helpdesk v4.2.3 — release artifacts

When the `v4.2.3` tag is pushed, the GitHub `release.yml` workflow builds `simple-wp-helpdesk.zip` and attaches it to the GitHub Release. The ZIP is not kept in this folder.

## What ships

**v4.2.3 — Polish**

- **Reports:**
  - A Satisfaction tile shows the average rating and the number of ratings for tickets created in the range.
  - The charts and averages draw again, and the tiles follow the 7, 30 and 90 day buttons.
  - Change chips are green or red, with an arrow and hidden text.
- **Dark mode and keyboard use:**
  - The whole plugin admin area follows the dark colour schemes, and the portal follows the Dark and Auto theme.
  - The settings page no longer scrolls sideways on narrow screens.
  - The command palette and the ticket drawer work from the keyboard, and inbox rows show a focus ring.
- **Portal and tickets:**
  - The portal lists each reply's attachments under their original names and shows a "Reopen ticket" notice on a closed ticket.
  - A closed ticket can be rated once. Reopening it allows a new rating after the next close.
  - Replies over 64 KB are refused with a clear message.
  - The inbox and the ticket list show unread and SLA indicators.
- **Files:**
  - Permanently deleting tickets, or emptying the trash, deletes their uploaded files.
  - Old files are found again after the uploads folder was renamed or the site became multisite.
  - Site Health lists tickets whose attachment list was damaged.
- **Webhooks:**
  - A webhook paused during a delivery no longer counts or announces that delivery's failure.
  - The resend message and the delivery log are clearer.
- **Admin:** revoked API keys can be deleted, and "Send Test Email" has a template picker.
- **Concurrency:** a ticket change made with a version number is stored all at once on InnoDB databases.
- **Developer tooling:** the wp-phpunit integration suite now runs, in CI on MySQL 8.0 and MariaDB 10.6 and 11.4. None of this ships in the plugin.

The full list is in [`CHANGELOG.md`](../../CHANGELOG.md) under `[4.2.3]`.

## Before you update

Make a backup first. The update changes how some existing data and events behave:

- **Hooks fire after COMMIT:** `swh_ticket_status_changed`, `swh_ticket_closed`, `swh_ticket_reopened` and `swh_ticket_assigned` now fire after a versioned change is fully stored, so a listener sees all of it. A listener that throws does so after the change is saved. The new filter `swh_ticket_write_transactions` returns `false` to go back to the 4.2.2 behaviour.
- **Webhook URL change:** saving a webhook with a new URL resets its failure count. An auto-pause stays until you resume it.
- **Pause with a delivery in flight:** a plain Pause marks a delivery that is already being sent. Its failure is not counted and not announced, and it is not sent after a resume.
- **Satisfaction ratings:** updating removes a rating left on a ticket that was reopened before this version, so it can be rated again after its next close. A second rating of a closed ticket is refused with `409`.
- **Staff-only notes:** a note stored with a flag other than `1` is now hidden from the portal and from read-only API keys, and REST reports `is_internal_note: true`.
- **Long replies:** a reply over 65,535 bytes is refused. An over-long inbound email is saved shortened with a note.
- **Warning toast:** the warning after deleting a webhook is shown as a warning and stays long enough to read.
- **Integrations tab:** the "Coming soon: Native integrations" placeholder is gone. Slack, Teams, Discord and Zapier are not planned; use outbound webhooks and the REST API.

## Install

Download the ZIP from the [GitHub Release page](https://github.com/seanmousseau/Simple-WP-Helpdesk/releases/tag/v4.2.3). Upload it under **Plugins → Add New → Upload Plugin**. Sites that already run the plugin are offered the update in the dashboard.

## Docs

- Receiving webhooks: <https://seanmousseau.github.io/Simple-WP-Helpdesk/developer/webhooks.html>
- Full documentation: <https://seanmousseau.github.io/Simple-WP-Helpdesk/>
