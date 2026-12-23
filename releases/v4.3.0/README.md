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

## Install

Download the ZIP from the [GitHub Release page](https://github.com/seanmousseau/Simple-WP-Helpdesk/releases/tag/v4.3.0). Upload it under **Plugins → Add New → Upload Plugin**. Sites that already run the plugin are offered the update in the dashboard.

## Docs

- Inbound email webhook: <https://seanmousseau.github.io/Simple-WP-Helpdesk/inbound-webhook>
- Full documentation: <https://seanmousseau.github.io/Simple-WP-Helpdesk/>
