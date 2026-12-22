---
title: Security
nav_order: 10
---

# Security

Simple WP Helpdesk is built with WordPress security best practices. This document summarizes the key security mechanisms in place.

---

## Client Portal Authentication

Access to ticket details is controlled by a **cryptographic token** appended to each ticket's URL:

```text
https://yoursite.com/support/?swh_ticket=123&token=AbCdEfGhIjKlMnOpQrSt
```

- Tokens are generated with `wp_generate_password(20, false)` — 20 random alphanumeric characters.
- Token comparisons always use `hash_equals()` to prevent timing-based brute-force attacks.
- Tokens are stored as post meta and never exposed in the admin-facing ticket list.
- Empty tokens are rejected before comparison (prevents `hash_equals('', '')` bypass).
- Tokens have a configurable expiration TTL (default 90 days) and auto-rotate on lookup.

---

## Anti-Spam

Three methods are available (configured in **Settings → Anti-Spam**):

| Method | How It Works |
|--------|-------------|
| **Honeypot** | A hidden form field invisible to real users; bots that fill it are silently rejected |
| **Google reCAPTCHA v2** | Server-side verification with Google's API before ticket submission is accepted |
| **Google reCAPTCHA Enterprise** | Score-based detection with a configurable threshold (0.0–1.0) |
| **Cloudflare Turnstile** | Privacy-friendly challenge verified server-side before processing |

reCAPTCHA and Turnstile protect the **new ticket form** only. Clients reach the portal through the private link to their ticket, so replying, closing, and re-opening need no CAPTCHA. Anyone who has a ticket link can post replies on that ticket, at most one every 30 seconds per IP address.

The honeypot check runs for new tickets, the ticket lookup form, and portal replies, but only while **Honeypot** is the selected method. With reCAPTCHA or Turnstile selected, the hidden field is not added or checked.

---

## Frontend Rate Limiting

All frontend form actions (ticket submission, reply, close, re-open) enforce a **30-second cooldown** per action per client IP. A portal reply that was not saved does not count, so the client can send it again at once. Limits are stored in `wp_options` (not transients) so they survive object-cache flushes and work correctly across load-balanced environments.

Each portal action type has its own rate limit key (`portal_close_`, `portal_reopen_`, `portal_reply_`), so closing a ticket does not block an immediate reopen attempt.

IP detection uses `swh_get_client_ip()`, which inspects `HTTP_X_FORWARDED_FOR` and `HTTP_X_REAL_IP` headers (in addition to `REMOTE_ADDR`) and is CDN/proxy-aware.

---

## Form & Nonce Validation

Every form submission — both frontend and admin — is protected by a **WordPress nonce**:

- Frontend submission form: `swh_submit_ticket_nonce`
- Frontend reply / close / re-open: verified before any action is taken
- Admin settings (main form): `swh_save_settings_action` / `swh_settings_nonce`
- Admin settings (Tools form): `swh_save_tools_action` / `swh_tools_nonce`

---

## Capability Checks

All admin-side operations check WordPress capabilities before executing:

| Operation | Required Capability |
|-----------|-------------------|
| Save plugin settings | `manage_options` |
| Save ticket meta (status, assignee, etc.) | `edit_post` on that ticket |
| GDPR purge / factory reset | `manage_options` |

---

## Input Sanitization & Output Escaping

All user input is sanitized on the way in and escaped on the way out:

- **Text fields:** `sanitize_text_field()`
- **Email fields:** `sanitize_email()`
- **Textarea / message bodies:** `sanitize_textarea_field()`
- **HTML fields (email templates):** `wp_kses_post()`
- **Integer options:** `absint()`
- **HTML output:** `esc_html()`, `esc_attr()`, `esc_url()`, `esc_js()`

---

## File Upload Security

- File uploads are processed exclusively through WordPress's `wp_handle_upload()`.
- **Allowed MIME types:** JPEG, PNG, GIF, PDF, DOC, DOCX, TXT. Extendable via the `swh_allowed_file_types` filter.
- Upload size is enforced both client-side (JavaScript) and server-side (PHP).
- Files are stored in a dedicated `/swh-helpdesk/` subdirectory inside the WordPress uploads folder, protected by an `.htaccess` file that denies all direct access.
- Files are never served by direct URL — all downloads go through `swh_serve_file()`, which verifies the portal token before streaming the file.
- Before deleting any file, the path is validated with `realpath()` to confirm it falls within the uploads folder, preventing path traversal attacks. Files in your Media Library, and files that another ticket still uses, are kept. The one exception is the Media Library item of a ticket from before v1.0; see [Automated Data Retention](configuration.md#automated-data-retention).

---

## Assignee Validation

When saving a ticket, the assigned user ID is verified to belong to either the `administrator` or `technician` role. Invalid user IDs are silently discarded, preventing privilege escalation via forged form submissions.

---

## Inbound Webhook Authentication

The reply-by-email endpoint (`POST /wp-json/swh/v1/inbound-email`) requires:

1. A valid `Authorization: Bearer <token>` header matching the `swh_inbound_secret` option.
2. The sender email address must match the `_ticket_email` meta on the target ticket (verified via `hash_equals()`).

This prevents unauthorized parties from injecting replies into tickets.

**Sender authentication is your mail service's job.** The plugin trusts the address it is given. Set your mail server or provider to reject mail that fails SPF, DKIM or DMARC.

*Since 4.3.0* the endpoint also accepts files, as base64 in the JSON body. They are decoded only after both checks pass, then get the same type, size and count checks and the same protected folder as portal uploads. The plugin does not scan them for malware.

See [Inbound Email Webhook](inbound-webhook) for full payload format, rejection reasons, and provider configuration.

---

## Outbound Webhooks

*Since 4.2.0.* The plugin can send a signed request to a URL that an administrator sets. See [Configuration](configuration#outbound-webhooks) to set one up.

- **Who can manage them.** Only users with `manage_options`, with a nonce on every action.
- **Signing.** Each request has an `X-SWH-Signature` header: HMAC-SHA256 of the timestamp, a dot and the body, made with the secret of the webhook. The timestamp changes on every attempt, so a receiver can reject old requests. The guide [Receiving webhooks](developer/webhooks) shows how to check it.
- **The secret.** It is shown once, when the webhook is created or you choose **New secret**. The plugin has to keep it to sign, so it is stored in the database, but it is never shown again, never logged, and never sent in a REST response or in the public settings.
- **Where requests can go.** Only HTTPS URLs whose addresses are all public. There are two exceptions. While `WP_DEBUG` is on, `http://localhost` and `http://127.0.0.1` are accepted, so that a developer can test a receiver. And site code can allow exact host names with the `swh_webhook_allowed_hosts` filter; no setting in the admin does this. Addresses on private networks, loopback, link-local (including cloud metadata) and other reserved ranges are refused. The plugin checks again before every attempt, connects to the address it checked, and does not follow redirects. This keeps a webhook from being used to reach your internal network. One exception: if your site sends its requests through a WordPress HTTP proxy (`WP_PROXY_HOST` and `WP_PROXY_PORT`), the proxy looks up the name itself, so connecting to the checked address cannot be enforced. Block private addresses on the proxy.
- **What a body holds.** Ticket data: subject, requester name and email, and the text of replies. An internal note is never sent.
- **How long bodies are kept.** The plugin stores each delivery, with its body, in the site's database, for its log and for Resend. It keeps the newest 100 finished deliveries of each webhook and deletes older ones. Deliveries that wait for a retry are kept until they finish. A delivery is also deleted with its ticket, with its webhook, by a factory reset, and by uninstalling with **Delete all Plugin Data when uninstalled**. **Delete Client Data** removes the deliveries of the tickets it deletes. Your receiver keeps its own copy, which you must delete yourself.
- **WordPress privacy tools.** The plugin does not register a personal data exporter or eraser. Use **Delete Client Data** (Settings → Tools).

---

## Reporting Vulnerabilities

Please use [GitHub Security Advisories](https://github.com/seanmousseau/Simple-WP-Helpdesk/security/advisories/new) to report vulnerabilities privately. Do not open a public issue for security concerns.
