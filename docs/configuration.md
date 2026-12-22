---
title: Configuration
nav_order: 4
---

# Configuration

Navigate to **Tickets → Settings** in your WordPress dashboard. Settings are organized across ten tabs:

1. [General](#general) — priorities, statuses, uploads, SLA, appearance toggles
2. [Assignment & Routing](#assignment--routing) — default assignee, routing rules, fallback email, helpdesk page
3. [Portal](#portal) — CSAT widget, frontend & admin theme controls
4. [Email Templates](#email-templates) — 14 customizable email events with placeholders
5. [Messages](#messages) — frontend success and error strings
6. [Anti-Spam](#anti-spam) — honeypot, reCAPTCHA v2 / Enterprise, Turnstile
7. [Integrations](#integrations) — inbound email webhook (see also [Inbound Email Webhook](inbound-webhook))
8. [Canned Responses](#canned-responses) — reusable reply templates
9. [Templates](#templates) — pre-filled request types for the submission form
10. [Tools](#tools) — retention, client data purge, factory reset

---

## General

| Setting | Description | Default |
|---------|-------------|---------|
| **Custom Priorities** | Comma-separated list of priority levels. Two labels that differ only in case, spaces, hyphens or underscores are refused when you save | `Low, Medium, High` |
| **Default Priority** | Priority assigned to new tickets | `Medium` |
| **Custom Statuses** | Comma-separated list of workflow statuses. Two labels that differ only in case, spaces, hyphens or underscores are refused when you save | `Open, In Progress, Resolved, Closed` |
| **Default Status** | Status assigned to new tickets | `Open` |
| **Resolved Status** | Triggers the auto-close countdown | `Resolved` |
| **Closed Status** | Disables further client replies | `Closed` |
| **Re-Opened Status** | Assigned when a client re-opens a closed ticket | `Open` |
| **Auto-Close Days** | Days after "Resolved" before automatic closure (0 = disabled) | `3` |
| **Max File Upload Size** | Maximum file size per upload in MB | `5` |
| **Max Files Per Upload** | Maximum number of files per submission (0 = unlimited) | `5` |
| **SLA Warn Hours** | Hours before a ticket is flagged as an SLA warning. Use fewer hours than the breach setting; otherwise no warning is given and a notice appears on the settings screen | `0` (disabled) |
| **SLA Breach Hours** | Hours before a ticket is flagged as an SLA breach | `0` (disabled) |
| **Restrict Technicians** | When enabled, technicians only see and open tickets assigned to them: in the inbox, search, ticket screens, bulk actions and the REST API. Administrators always see every ticket | Off |

The General tab also exposes optional **Violet Theme** for admin chrome accents.

---

## Assignment & Routing

| Setting | Description |
|---------|-------------|
| **Default Assignee** | Technician automatically assigned to every new ticket |
| **Fallback Alert Email** | Receives new-ticket and client-reply notifications when no assignee is set |
| **Helpdesk Page** | The page clients land on when clicking their portal link. Use the `[helpdesk_portal]` page if you have a dedicated portal, or the `[submit_ticket]` page for a combined layout. **All portal links in emails point here.** |

### Auto-assignment rules

Route tickets to specific technicians based on category. Add one or more rules mapping a **Category** to an **Assignee**. The first matching rule wins; if no rule matches, the default assignee is used.

### Email routing priority (admin notifications)

1. The ticket's assigned technician
2. The default assignee (if set)
3. The fallback alert email (if set)
4. The site admin email

### SLA Breach Alerts

When `SLA Warn Hours` or `SLA Breach Hours` is non-zero, an hourly cron job scans open tickets and:

- Marks a ticket as a warning or a breach at the matching time. If the warning hours are not fewer than the breach hours, only the breach is marked.
- Adds a row-level highlight on the admin ticket list.
- Emits a polite ARIA-live announcement on the badge.
- Sends a daily digest email to the fallback alert address listing breached tickets.

---

## Portal

Frontend portal appearance and the post-close customer-satisfaction widget.

### Customer Satisfaction (CSAT)

| Setting | Description | Default |
|---------|-------------|---------|
| **Show CSAT widget** | Renders a 1–5 star rating after the client closes a ticket | On |
| **Prompt text** | Heading shown above the star buttons | "How would you rate the support you received?" |
| **Thank-you message** | Shown after a rating is submitted | "Thanks for your feedback!" |
| **Skip link label** | Text for the dismiss link | "Skip" |

When **Show CSAT widget** is off, no rating widget renders and the AJAX endpoint is not exposed.

### Theme

| Setting | Options | Notes |
|---|---|---|
| **Frontend portal theme** | `Auto` / `Light` / `Dark` | `Auto` follows the visitor's `prefers-color-scheme`. `Light` / `Dark` pin the portal. |
| **Admin theme** | `Light` / `Dark` / `Auto` | `Auto` follows the user's WP admin color scheme (Midnight / Modern / Ectoplasm are treated as dark). |

See [Dark Mode](#dark-mode) below for details on how this propagates.

---

## Email Templates

Customize the subject line and body of every email the plugin sends. Click **Reset to default** below any template to restore the original text. Use the **Template** list and **Send Test Email** button at the top of the tab to send a sample of any of these emails to your inbox. Save your changes first: the sample uses the saved text.

### Available placeholders

| Placeholder | Value |
|-------------|-------|
| `{name}` | Client's name |
| `{email}` | Client's email address |
| `{ticket_id}` | Unique ticket ID (e.g. `TKT-0001`) |
| `{title}` | Ticket title / summary |
| `{status}` | Current ticket status |
| `{priority}` | Current priority level |
| `{message}` | Message body |
| `{ticket_url}` | Secure client portal link |
| `{admin_url}` | WordPress admin edit link (technicians only) |
| `{autoclose_days}` | Configured auto-close threshold |
| `{site_name}` | Site name from WordPress |

### Conditional blocks

Wrap any template section in `{if key}...{endif key}` to include it only when that placeholder has a non-empty value:

```text
{if message}
Message: {message}
{endif message}
```

Unreplaced placeholders are automatically removed from the final output.

### Subject lines and `[TKT-XXXX]`

The reply-by-email webhook extracts the ticket ID by matching `[TKT-XXXX]` in the inbound subject. **Keep the `[TKT-{ticket_id}]` token in every outbound subject template** or replies cannot be threaded back to the ticket. See [Inbound Email Webhook](inbound-webhook).

### Email events (16 templates)

**Sent to client (10):**

- New ticket received (confirmation)
- Technician replied
- Status changed (no reply)
- Technician replied + status changed (combined)
- Ticket resolved
- Ticket re-opened
- Ticket auto-closed
- Ticket closed by client (confirmation)
- Lookup — "Your open tickets" (sent by the lookup form)
- Ticket merged (when an admin merges a duplicate)

**Sent to technician/admin (6):**

- New ticket submitted
- Client replied
- Client re-opened ticket
- Client closed ticket
- Ticket assigned to technician
- SLA breach digest (daily roll-up)

### Branding

The header band displays your site logo (set via **Logo URL**) and site name. If no logo URL is set, the site icon is used as a fallback at 32×32 px. All CSS is inlined for email client compatibility.

---

## Messages

Customize the frontend text shown to clients after form actions:

| Message Key | When Shown |
|-------------|-----------|
| Success — New Ticket | After a ticket is successfully submitted |
| Success — Reply Sent | After a client reply is sent |
| Success — Ticket Closed | After a client closes a resolved ticket |
| Success — Ticket Re-Opened | After a client re-opens a closed ticket |
| Error — Spam Check Failed | Anti-spam validation failed |
| Error — Invalid Token | Ticket portal URL is invalid or expired |
| Error — General | Catch-all for unexpected errors |

---

## Anti-Spam

| Method | Description |
|--------|-------------|
| **None** | No anti-spam protection |
| **Honeypot** | Invisible hidden field; catches basic bots with no user friction |
| **Google reCAPTCHA v2** | "I'm not a robot" checkbox; requires Site Key + Secret Key |
| **Google reCAPTCHA Enterprise** | Score-based; requires Site Key, Project ID, API Key, and a score threshold (0.0 = likely bot, 1.0 = likely human) |
| **Cloudflare Turnstile** | Privacy-friendly CAPTCHA alternative; requires Site Key + Secret Key |

reCAPTCHA and Turnstile protect the **new ticket form** only. Clients reach the portal through the private link to their ticket, so replying, closing, and re-opening need no CAPTCHA. Anyone who has a ticket link can post replies on that ticket, at most one every 30 seconds per IP address.

The honeypot check runs for new tickets, the ticket lookup form, and portal replies.

---

## Integrations

Third-party integrations and inbound channels.

### Reply-by-Email Webhook

| Field | Description |
|---|---|
| **Webhook URL** | `https://yoursite.com/wp-json/swh/v1/inbound-email` (read-only, shown for copy) |
| **Webhook Secret** | Required. Blank disables the endpoint. Your mail provider must send `Authorization: Bearer <secret>` on every POST. Compared in constant time. |

*Since 4.3.0.* Files sent with an email are attached to the reply. **Max File Upload Size** and **Max Files Per Upload** on the General tab apply to them, and PHP's `post_max_size` limits the whole email. See [Size limits and server settings](inbound-webhook#size-limits-and-server-settings).

Full setup instructions, request format, response codes, and troubleshooting: **[Inbound Email Webhook](inbound-webhook)**.

### Outbound webhooks

*Since 4.2.0.* Send a signed HTTPS request to your own service when something happens to a ticket. Manage webhooks in **Settings → Integrations → Outbound webhooks**.

| Field | Description |
|---|---|
| **Label** | A name for you, 1 to 60 characters. |
| **Target URL** | Must start with `https://` and point to a public address. A private or loopback address is refused. If the host name cannot be found right now, the webhook is still saved, with a warning. Saving a new URL resets the failure count. An auto-pause stays until you resume. |
| **Events** | One or more of: ticket created, reply added, status changed, ticket assigned, ticket closed, ticket reopened, SLA breached, satisfaction rating submitted. |
| **Send events to this webhook** | Untick to keep the webhook saved but paused. |

**Signing secret.** Creating a webhook, or choosing **New secret**, shows its secret once in a dialog. Copy it then; it cannot be shown again. Your receiver uses it to check the `X-SWH-Signature` header. A new secret replaces the old one at once, including for deliveries waiting to be retried.

**Test.** Saving a webhook sends one test event, and the **Test** button sends another. The result appears in the row in plain words. A failed test does not undo a save. A test never counts toward auto-pause, and a webhook shows **Never delivered** until a delivery succeeds.

**Status.**

| Status | Meaning |
|---|---|
| **Enabled** | Active, and something has been delivered. |
| **Never delivered** | Active, but nothing has been delivered yet. |
| **Paused** | Switched off by you. Nothing is sent. Events that were waiting are dropped. |
| **Auto-paused** | Stopped after too many failed deliveries in a row. Use **Resume** once the receiver works. |

**Auto-pause threshold.** A webhook pauses after this many failed deliveries in a row. Default 20; allowed 1 to 1000. A delivery counts as failed once its last retry has failed.

**Deliveries.** Choose **Deliveries** on a row to open its log. It loads when you open it and shows the newest 100 deliveries, newest first. Choose **Refresh** to load it again. Times are in the time zone of your site.

| Column | Meaning |
|---|---|
| **Time** | When the delivery was stored. |
| **Event** | The event that caused it. A test event shows as **Test ping**. |
| **Delivery ID** | The ID your receiver gets in the `X-SWH-Delivery-ID` header. A retry keeps it; a resend gets a new one. |
| **Status** | **Queued** (waiting to be sent or retried), **Sending**, **Delivered** or **Failed**. A failed or retrying delivery says why in plain words. |
| **Response** | The HTTP status your receiver answered, or a dash. |
| **Attempts** and **Duration** | How many times it was tried, and how long the last try took. |
| **Next retry** | When the next try is due. Only queued deliveries have one. |

The log never shows the body of an event, its headers or your secret.

**Resend.** **Resend** queues a copy of a finished delivery, with the same body and a new delivery ID. It is not sent at once: the next scheduled run sends it, within about a minute. You can resend 10 deliveries a minute. A delivery that is queued or being sent has no Resend button, because resending it would deliver it twice. Test events cannot be resent; use **Test**. A paused webhook cannot resend; resume it first. If the queue for the webhook is full, the copy is refused and the message says so. If the copy has already failed, the message says so.

**Delete** removes the webhook and its delivery log.

---

## Canned Responses

Pre-written reply templates that speed up ticket responses.

- Click **+ Add Response** to create a new template.
- Enter a **Title** (visible only in the selector) and a **Body** (inserted into the reply field).
- Save via the main **Save Changes** button.

To use a canned response in a ticket, open the ticket editor, click the **Canned Response** picker in the conversation section, and select a template. The body is inserted into the active reply field.

---

## Templates

Pre-configured submission types that pre-fill the ticket description field when a client selects them on the frontend form.

- Click **+ Add Template** to create a new request type.
- Enter a **Label** (shown as the option name in the dropdown) and a **Description** (the pre-filled text).
- Save via the main **Save Changes** button.

When templates are configured, the submission form displays a **Request Type** dropdown. Selecting an option populates the description field with the corresponding template body, which the client can then edit before submitting.

---

## Tools

### Automated Data Retention

| Setting | Description | Default |
|---------|-------------|---------|
| **Purge Old Attachments** | Delete files attached to tickets and replies older than N days (0 = disabled) | `0` |
| **Purge Old Tickets** | Delete entire tickets that were not changed and got no reply or note for N days (0 = disabled) | `0` |

Both jobs include tickets in the Trash. They run hourly in micro-batches to avoid server timeouts, so a large backlog takes a while. Attachment retention leaves an internal note on the ticket and does not change the replies.

If a file cannot be removed, the Danger Zone and uninstall still delete the ticket and report that some files could not be removed ("Some files may remain"); a database error while the files are being checked shows "deletion stopped" and leaves the ticket as it was. When uninstall leaves a file, it also keeps the folder's `.htaccess` and `index.php`, so the file stays protected, and logs one line. Attachment retention keeps the attachment list of a file it could not delete. It parks that ticket or reply for one day and tries up to 5 tickets and 5 replies in each run, so one file that can never be deleted does not stop the others. The park time is stored as `_swh_retention_retry_after`.

No tool deletes files that you added to your Media Library, or files that another ticket still uses. One exception: a ticket from before v1.0 can point at a Media Library item (`_ticket_attachment_id`). Retention and ticket deletion delete that item unless it is attached to another post or another ticket or reply links to its file. The check does not see other pre-1.0 tickets that point at the same item, or files in an uploads subfolder that is a link to somewhere outside the uploads folder, so in those cases an item another ticket still uses can be deleted. That also applies to the Danger Zone and to uninstalling.

### Uninstallation Behavior

Check **Delete all Plugin Data when uninstalled** to permanently remove all tickets (also those in the Trash), attachments, settings, personal saved views, and ticket categories when the plugin is deleted from WordPress. A factory reset keeps personal views and categories.

### Danger Zone (Manual Cleanup)

| Action | Effect |
|--------|--------|
| **Purge All Tickets** | Permanently deletes every ticket and its attachments, including tickets in the Trash |
| **GDPR / Client Data Purge** (the **Delete Client Data** button) | Permanently deletes the tickets whose requester has a specific email address, with their replies and files, including tickets in the Trash. Replies that person wrote on other people's tickets stay, and so does a file that another ticket still references, except for the Media Library item of a ticket from before v1.0 (see above) |
| **Factory Reset** | Permanently deletes every ticket and its attachments, **and** resets all settings to defaults. If it cannot read or delete the settings, it stops with a "factory reset stopped" notice; the tickets are already deleted and some settings may be too, so run it again. API keys, the inbound webhook secret, and shared views are deleted |

If webhook settings or delivery records cannot be fully deleted, a factory reset also stops with the "factory reset stopped" notice, before it resets your settings; run it again. If the database fails while a ticket is being deleted, the tool stops with a "deletion stopped" notice and a factory reset leaves your settings as they were. Tickets that were already deleted stay deleted. A factory reset that stops after the tickets are gone (webhook data or settings step) may have deleted some settings; run it again to finish.

---

## Toast Notifications

After saving settings, a toast notification slides in from the bottom-right corner confirming the save. It closes after about 4 seconds (the countdown pauses while you hover over or focus it) and can be closed immediately with the **×** button. Warning and error notifications stay until you close them.

The `?swh_notice=saved` redirect query parameter triggers the toast on page load. The parameter is removed from the URL via `history.replaceState()` so a page refresh does not re-trigger the notification.

---

## Dark Mode

Simple WP Helpdesk renders cleanly in dark mode in three places.

### Frontend (client-facing)

The submission form, client portal, My Tickets dashboard, and lookup form follow the **Portal → Frontend portal theme** setting:

- `Auto` (default) — follow `prefers-color-scheme`. On a dark device the portal gets a dark surface of its own, not just light text on your page background.
- `Light` — pin to light regardless of OS preference.
- `Dark` — pin to dark, with the same dark surface on a light device.

### Admin (staff-facing)

The **Portal → Admin theme** setting controls staff pages:

- `Light` / `Dark` — explicit.
- `Auto` — follow the user's WordPress **Profile → Color Scheme**. **Midnight**, **Modern**, and **Ectoplasm** are treated as dark; all others render as light.

### Email

Emails opt in to client dark mode via `<meta name="color-scheme" content="light dark">` and a `@media (prefers-color-scheme: dark)` block emitted by `swh_wrap_html_email()`. Apple Mail (macOS / iOS) honour the directive; webmail clients that strip `<style>` tags fall back to the inlined light theme — readable in both modes.

---

## Accessibility

The plugin targets WCAG 2.2 AA across both light and dark modes.

- **Skip-to-content link** on Settings and Reports pages.
- **`:focus-visible` focus rings** — high-contrast outlines for keyboard users, no outline on mouse clicks.
- **44×44 px touch targets** on CSAT stars, merge toggle, and status filter chips.
- **ARIA live regions** announce SLA badge transitions and KPI updates.
- **Semantic fieldsets + legends** group every settings tab.
- **Heading hierarchy** audited — no skipped levels or duplicate `<h1>`s across portal and admin views.
- **Internal-note contrast** raised from AA to AAA (7:1) on the amber background.
