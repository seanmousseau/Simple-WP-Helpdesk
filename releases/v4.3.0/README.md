# Simple WP Helpdesk v4.3.0 — release artifacts

When the `v4.3.0` tag is pushed, the GitHub `release.yml` workflow builds `simple-wp-helpdesk.zip` and attaches it to the GitHub Release. The ZIP is not kept in this folder.

## What ships

**v4.3.0 — Email attachments & fixes**

- **Email attachments:**
  - Files sent with an inbound email are attached to the reply. They are checked and stored by the same code as portal uploads.
  - A file that is not added is named in the reply and in the staff email. A photo with no text is accepted.
  - The webhook also reads Postmark's `From`, `Subject` and `TextBody`, and its `Attachments`.
  - A reference mail adapter is in `docs/examples/inbound-email/`, and the endpoint is in the OpenAPI spec.
- **Inbox and portal:**
  - **Unassigned**, **My Open** and **High priority** now list "In Progress" tickets and tickets with renamed statuses.
  - The command palette shows matching tickets as you type on, and searches sooner.
  - The portal page's browser title names the ticket.
- **Dark mode and accessibility:**
  - Fixed light leftovers in dark mode and overlapping settings tabs.
  - Notification pop-ups pause on hover and focus. Warnings and errors stay until you dismiss them.
  - Two light-mode texts now reach 4.5:1 contrast.
- **Fixes:**
  - A satisfaction rating can no longer hold up a reopen or stay on a reopened ticket.
  - A PHP `exit` during a ticket save rolls the save back.
  - A listener that throws after a change is stored no longer makes REST, the drawer or bulk actions report a server error.
  - The Reports **Weekly Trend** counts the first and last day of each week.
- **Security:** the inbound webhook refuses a sender address it would have to repair, and a value that lists several addresses.
- **Developer tooling:** Semgrep and `domutils` updates clear Dependabot alerts. Nothing shipped in the plugin changes.

The full list is in [`CHANGELOG.md`](../../CHANGELOG.md) under `[4.3.0]`.

## Before you update

Make a backup first. If your mail setup posts text only, with a well-formed sender value, it needs no change. Check these points:

- **Larger requests:** requests that carry files are much larger than text replies. Check `post_max_size`, set `memory_limit` to at least 5 times `post_max_size`, and check your web server's body limit.
- **HTTP 413:** a request larger than `post_max_size` is answered with `413 payload_too_large`, even if PHP could have read it. `post_max_size` is now the size limit for an inbound email.
- **`display_errors` must be off:** with PHP's `display_errors` on, an oversize request gets HTTP 200 with PHP's warning as the body instead of the 413, and nothing is saved. Live sites normally have it off.
- **Markup-only text:** an email whose text is only markup that WordPress removes, with no files, answers `empty_body`. 4.2.3 saved an empty reply.
- **Sender values:** an address that would need repair, or a list of addresses, is refused. Quote a display name that holds `" ( ) < > , ; : @ \`.
- **Shared reply helper:** inbound replies now update the ticket's last activity time, and the ticket version changes before `swh_ticket_replied` fires.
- **Inline pictures:** they are saved as attachments, signature logos included, and count toward **Max Files Per Upload**.
- **Errors after a save:** once the reply is saved, an error from a hook listener, the reopen or the staff email is logged and the webhook still answers success.

See [Upgrading to 4.3.0](../../docs/inbound-webhook.md#upgrading-to-430).

## Known issues

They are planned for 4.3.1. Only #703 and #705 concern code new in 4.3.0 (the inbound recovery path and the reference adapter's retries); the others are older.

- Inbox: custom saved views, which can only be created over REST, apply no filter. ([#693](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/693))
- Inbox: with the ticket drawer open, opening another ticket from Cmd+K leaves the drawer on "Loading ticket…". Close it with Esc and open the ticket again. ([#694](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/694))
- Reports, dark mode: the custom-range date inputs stay light and show even when hidden, and chart legend and axis text is low contrast. ([#695](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/695))
- Ticket editor, dark mode: the attachment link on an internal note has low contrast (2.69:1). ([#696](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/696))
- Inbox: the filtered views leave out tickets that have no last-activity time, such as tickets created with wp-cli. The All view lists them. ([#697](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/697))
- Reports: when nothing was resolved in the period, the resolution chip reads "down 100%" while the tile reads N/A. ([#698](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/698))
- Ticket editor: a long attachment name in the Ticket Details box does not wrap, so the page scrolls sideways. ([#699](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/699))
- Inbound email and ticket saves: when a third-party hook listener throws mid-save, a database write fails, or a listener calls `exit`, the inbound webhook can report a reply as saved while its file links, inbox state or `swh_ticket_replied` event are missing. A failed write of the attachment links loses the reply text; if removing that reply also fails, a redelivery posts it twice (the relay example answers 503, so the reply is delivered again only if your provider retries 503 answers; the reference adapter reports a temporary failure, which only its Postfix pipe set-up retries). Also, some clean-up after a reopen can be skipped. The command palette can open a ticket that a `-word` search would exclude, if Enter is pressed before the server answers. Normal mail and normal saves are not affected. ([#703](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/703))
- Inbound email: for a `200` answer that is not the webhook's JSON, the relay example answers 503, so the reply is delivered again only if your provider retries 503 answers. The reference adapter reports it as a temporary failure (exit 75), which its Postfix pipe set-up retries; the Dovecot rule keeps the message in the mailbox and doesn't retry. If a plugin prints text after the reply is saved, a redelivery posts the reply twice; delete the copy. The webhook doesn't yet detect a repeated delivery. ([#705](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues/705))

## Install

Download the ZIP from the [GitHub Release page](https://github.com/seanmousseau/Simple-WP-Helpdesk/releases/tag/v4.3.0). Upload it under **Plugins → Add New → Upload Plugin**. Sites that already run the plugin are offered the update in the dashboard.

## Docs

- Inbound email webhook: <https://seanmousseau.github.io/Simple-WP-Helpdesk/inbound-webhook>
- Full documentation: <https://seanmousseau.github.io/Simple-WP-Helpdesk/>
