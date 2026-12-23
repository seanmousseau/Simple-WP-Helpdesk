---
title: Inbound Email Webhook
nav_order: 6
---

# Inbound Email Webhook

Simple WP Helpdesk exposes a REST endpoint that turns email replies into ticket comments. Connect your mail server or inbound-email service to the webhook and your clients can hit **Reply** in their email client: the reply and its files land on the correct ticket.

This page covers setup, the request format, attachments, limits, responses, troubleshooting, and [upgrading to 4.3.0](#upgrading-to-430).

---

## What it does

- Accepts `POST /wp-json/swh/v1/inbound-email`.
- Authenticates the request with a shared secret you set in **Tickets → Settings → Integrations**.
- Extracts the ticket ID from the email subject line (e.g. `[TKT-1234]`).
- Verifies the sender's email address matches the ticket's client email.
- Strips quoted-reply lines (anything starting with `>`).
- Stores the files sent with the email, inline pictures included, and attaches them to the reply (since v4.3.0).
- Creates a `helpdesk_reply` comment on the ticket, attributed to the sender. A message over 64 KB (65,535 bytes) is kept but shortened, with a note at the end that gives the original size.
- Updates the ticket's last activity time (since v4.3.0).
- Reopens the ticket if it was previously **Resolved** or **Closed**.
- Sends the admin/assignee notification email, with the reply text and the list of refused files. The files themselves are not attached to that email.

---

## Setup

### 1. Generate a strong secret

Use any random 32+ character string. Examples:

```bash
openssl rand -base64 32
# or
python3 -c "import secrets; print(secrets.token_urlsafe(32))"
```

### 2. Store it in SWH settings

1. Go to **Tickets → Settings → Integrations**.
2. Paste your secret into **Webhook Secret**.
3. Save.

The endpoint URL is shown on the same page:

```text
https://yoursite.com/wp-json/swh/v1/inbound-email
```

> **The webhook is disabled when the secret is blank.** A blank secret returns `503 swh_not_configured` for every request.

### 3. Connect your mail to the endpoint

Whatever sends the request must:

- POST to the endpoint URL over HTTPS.
- Send `Authorization: Bearer <your-secret>` on every request.
- Send the email in the [format below](#request-format).

If you run your own mail server, or your provider cannot set headers or send JSON, use the [reference adapter](https://github.com/seanmousseau/Simple-WP-Helpdesk/tree/main/docs/examples/inbound-email). It covers Dovecot Sieve (mailcow included), a Postfix pipe, serverless relays and Postmark.

The secret is compared in constant time with `hash_equals()`.

### 4. Check your server limits

Attachments make requests much larger than text replies. See [Size limits and server settings](#size-limits-and-server-settings).

---

## Sender authentication is your mail service's job

The webhook trusts the sender address in the request. It does not check SPF, DKIM or DMARC, and it cannot: it never sees the original message. A forged `From:` that matches the ticket's client email is accepted, with its files. Set your mail server or provider to reject or quarantine mail that fails these checks, before it reaches the webhook.

---

## Outbound email requirement

For replies to reach their ticket, your notification emails **must** include `[TKT-XXXX]` in the subject. The default templates do. For example, the "tech replied" subject is:

```text
New Reply to Ticket [{ticket_id}] {title}
```

If you change subjects in **Tickets → Settings → Email Templates**, keep the `[{ticket_id}]` token. `{ticket_id}` already contains the `TKT-` prefix. The webhook matches `/\[(TKT-\d+)\]/i` against the subject.

---

## Request format

Send JSON (`Content-Type: application/json`). Form-encoded requests work for text. Field names are case-sensitive.

### Fields

| Field | Postmark name | Required | Contents |
|---|---|---|---|
| `subject` | `Subject` | Yes | Must contain `[TKT-XXXX]` |
| `body-plain`, or `text` | `TextBody` | Yes, unless files are sent | Plain text. HTML is not read |
| `sender`, or `from` | `From` | Yes | `email@example.com` or `Name <email@example.com>` |
| `attachments` | `Attachments` | No | A list of files (see below) |
| `attachments[].filename` | `Attachments[].Name` | Yes, per file | File name, with its extension |
| `attachments[].content_type` | `Attachments[].ContentType` | No | Not used to decide the type |
| `attachments[].content` | `Attachments[].Content` | Yes, per file | The file, base64-encoded |

A Postmark name is read only when the plugin's own name is absent. If the request has an `attachments` key, `Attachments` is ignored. Postmark's `FromName` and `FromFull` are not read, so a reply that comes through Postmark's `From` is attributed to the address unless `From` carries a name.

The display name in the sender field, when present, is the reply's author. Decode encoded headers (`=?utf-8?…?=`) before you send them. Send one address: the one in the last `<…>`, at the end of the value. A list of addresses, an address the plugin would have to change, or a value over 1,000 bytes answers `sender_mismatch` (since 4.3.0). Before `<…>`, send nothing, one double-quoted name, or a plain name without `" ( ) < > , ; : @ \`.

Content must be standard base64 (not the URL-safe alphabet). Spaces and line breaks inside it are allowed.

File uploads in a `multipart/form-data` request are not read. Mailgun and SendGrid post files that way, so convert them to `attachments` with a [relay](https://github.com/seanmousseau/Simple-WP-Helpdesk/tree/main/docs/examples/inbound-email#serverless-relay).

### JSON example

```json
{
  "sender": "Jane Doe <jane@example.com>",
  "subject": "Re: New Reply to Ticket [TKT-1234] Printer",
  "body-plain": "The log is attached.",
  "attachments": [
    {
      "filename": "printer.txt",
      "content_type": "text/plain",
      "content": "UGFwZXIgamFtCg=="
    }
  ]
}
```

### cURL test

```bash
curl -X POST https://example.com/wp-json/swh/v1/inbound-email \
  -H 'Authorization: Bearer your-secret-here' \
  -H 'Content-Type: application/json' \
  -d '{"sender":"jane@example.com","subject":"Re: [TKT-1234]","body-plain":"Log attached.","attachments":[{"filename":"printer.txt","content":"UGFwZXIgamFtCg=="}]}'
```

The answer:

```json
{ "success": true, "attachments_saved": 1, "attachments_refused": 0 }
```

### Mailgun, SendGrid and Postmark

| Provider | What it posts | What you need |
|---|---|---|
| Mailgun Routes | Form fields `sender`, `subject`, `body-plain`; files as multipart uploads | A relay for files, or to add the bearer header if your route cannot |
| SendGrid Inbound Parse | Multipart form with `from`, `subject`, `text` and file uploads | A relay, to add the bearer header and convert files |
| Postmark Inbound | JSON with `From`, `Subject`, `TextBody`, `Attachments` | A relay to add the bearer header, if Postmark cannot send it. The field names need no mapping |

Postmark's `From` is a bare address (the name is in `FromName`, which is not read), and Postmark cannot send a Bearer header, so reading its field names helps only behind a relay that adds the header.

---

## Attachments

*Since v4.3.0.* Files sent with an email are attached to the reply. They get the same checks and the same protected folder as portal uploads, and clients and staff download them the same way. **Purge Old Attachments** applies to them too.

Every file in the list is treated alike, so **inline pictures are saved**, including logos in email signatures. Each one takes a place in the file count.

### What is accepted

| Limit | Value |
|---|---|
| File types | `jpg`, `jpeg`, `jpe`, `gif`, `png`, `pdf`, `doc`, `docx`, `txt`. The `swh_allowed_file_types` filter does not change this list |
| Size of each file | **Max File Upload Size** (default 5 MB) |
| Files per email | **Max Files Per Upload** (default 5; 0 = no limit). Only the first entries in the list, up to this number, are considered |
| Whole request | PHP's `post_max_size` |

WordPress decides the type from the file name and its bytes. The `content_type` you send has no say. A file named `photo.jpg` that is not a picture is refused or renamed by WordPress's own check.

### The refusal note

A file that is not added never blocks the reply. The reply ends with a note that names each one:

```text
[Some attached files were not added to this reply:]
- setup.exe: the file type is not allowed
- video.pdf: the file is larger than 5 MB
```

The reasons are:

| Reason | Cause |
|---|---|
| `the file type is not allowed` | The extension is not in the list, or the bytes do not match it |
| `the file is larger than N MB` | Over **Max File Upload Size** |
| `more than N files were attached` | Past **Max Files Per Upload** |
| `the file could not be read` | No file name, empty content, or invalid base64 |
| `the file could not be saved` | The server could not write the file |

The note lists at most 20 files, then `- and N more`. A file with no name shows as `(unnamed file)`. The client's portal and the staff notification show the note.

An email with files and no text is saved as `Attached file(s)`. If every file is refused and there is no text, the reply holds only the note.

---

## Size limits and server settings

`post_max_size` is the size limit for one inbound email. A request whose `Content-Length` is larger gets HTTP `413`, even if PHP could have read it, and nothing is saved.

Base64 makes files about one third larger. With the default 5 files of 5 MB, allow about 40 MB for a full email.

| Where | Setting | Set it to |
|---|---|---|
| PHP | `post_max_size` | The largest email you accept, for example `40M` |
| PHP | `memory_limit` | At least 5 times `post_max_size`, for example `200M` |
| PHP | `display_errors` | `Off`, as on any live site |
| Apache | `LimitRequestBody` | At least `post_max_size` in bytes, if you set it |
| nginx | `client_max_body_size` | At least `post_max_size`. The nginx default is `1m` |

With `display_errors` on, PHP prints its own warning about an oversize request and sends HTTP `200` before the plugin can answer `413`. Your sender then gets a `200` whose body is that warning instead of JSON, and nothing is saved. The reference adapter treats such an answer as a temporary failure and tries again later. Turn `display_errors` off and log errors instead.

`upload_max_filesize` does not apply: the files travel inside the JSON body. A CDN, firewall or proxy in front of the site can have its own limit. When the web server or a proxy refuses a request, you get its `413` page, not the JSON answer below.

---

## Response codes

| Status | Body | Meaning |
|---|---|---|
| `200` | `{"success":true,"attachments_saved":N,"attachments_refused":M}` | Reply added to the ticket |
| `200` | `{"success":false,"error":"no_ticket_id"}` | Subject did not contain `[TKT-XXXX]` |
| `200` | `{"success":false,"error":"ticket_not_found"}` | No ticket has that ID |
| `200` | `{"success":false,"error":"sender_mismatch"}` | Sender is not the ticket's client email |
| `200` | `{"success":false,"error":"empty_body"}` | No text left after removing quoted lines and markup, and no files |
| `200` | `{"success":false,"error":"comment_insert_failed"}` | The reply could not be saved. No files are kept |
| `401` | `{"code":"swh_unauthorized",…}` | Missing or wrong bearer secret |
| `413` | `{"success":false,"error":"payload_too_large","message":"…"}` | Larger than `post_max_size` |
| `503` | `{"code":"swh_not_configured",…}` | No secret is set |

A body that is not valid JSON, sent as `application/json`, gets WordPress's own `400`.

Problems with the email itself answer `200` with `success: false`, so your provider does not retry them. Check the body, not only the status.

> **Important:** Mail providers retry on any non-2xx answer. An email answered with `413` is sent again, unchanged, until the provider gives up. Set the limits above high enough, or use a sender that retries without the files, as the reference adapter does.

---

## Security model

- **Bearer secret.** Compared with `hash_equals()`. A missing header is unauthorized.
- **Sender pinning.** The sender must match the ticket's client email (case-insensitive). This stops one client from writing to another's ticket, but it relies on your mail service to reject forged addresses.
- **Files are decoded last.** Nothing is written until the secret, the ticket and the sender have passed. Temporary copies are deleted.
- **Same file checks as the portal.** See [Attachments](#attachments). The plugin does not scan files for malware.
- **Plain text only.** HTML bodies are not read, and the text is filtered with `wp_kses_post`.
- **No internal notes.** The webhook creates public replies only.

See the [Security](security) page for the broader picture.

---

## Troubleshooting

### Every request returns `401 swh_unauthorized`

The `Authorization: Bearer …` header isn't reaching WordPress. Most common causes:

1. **Apache strips it.** Some Apache configs drop `Authorization` before PHP sees it. Add to `.htaccess`:
   ```apache
   SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
   ```
2. **Provider can't set custom headers.** Use a [relay](https://github.com/seanmousseau/Simple-WP-Helpdesk/tree/main/docs/examples/inbound-email#serverless-relay) that checks the caller and adds the header.
3. **Secret mismatch.** Re-copy the secret — trailing whitespace or newline characters break the match.

### Every request returns `503 swh_not_configured`

The **Webhook Secret** in **Integrations** is blank. Set it.

### Replies return `sender_mismatch`

The "from" address on the inbound email isn't the same one the ticket was opened with. Common causes:

- The client replied from a different mailbox (work vs. personal).
- Your mail provider rewrites the envelope sender (e.g. for DMARC alignment) and the rewritten address is what gets posted.
- Someone CC'd a coworker who replied to the thread.

**Workaround:** ask the client to reply from the same address that opened the ticket, or open a new ticket from their secondary address.

> CC support and multi-address ticket linking is on the [v4.x roadmap](https://github.com/seanmousseau/Simple-WP-Helpdesk/issues).

### Requests return `413`

The email is larger than `post_max_size`, or the web server or proxy refused it. A JSON answer with `payload_too_large` comes from the plugin, and a line about it is in the PHP error log. An HTML page comes from the web server or proxy. See [Size limits and server settings](#size-limits-and-server-settings).

### An oversize email gets `200` with a PHP warning

The body starts with `PHP Warning: POST Content-Length of … bytes exceeds the limit`, or a similar message, instead of JSON. PHP's `display_errors` is on. Turn it off; the same request then gets `413`. See [Size limits and server settings](#size-limits-and-server-settings).

### Files are missing from a reply

Read the note at the end of the reply. If there is no note, the files never arrived as `attachments`: your provider posts them as multipart uploads, or your script sends text only.

### The same reply appears twice

The webhook does not detect repeats. A sender that retries after a slow `200`, or a sieve rule that runs once per mailbox, adds the reply each time. Allow at least 60 seconds for the request.

Another plugin's error does not cause this: once the reply is saved, the webhook answers success even if code hooked to the reply, the reopen or the staff email fails. Look in the PHP error log for `Simple WP Helpdesk: inbound email on ticket`.

### Replies return `no_ticket_id`

The inbound subject didn't contain `[TKT-XXXX]`. Either:

- The outbound notification template was edited to remove the token — restore it in **Settings → Email Templates**.
- The client's mail client rewrote the subject (some "Smart Reply" features do this). The reply will be rejected; ask the client to keep the subject prefix.

### Replies return `ticket_not_found`

The subject contained a UID but no ticket has that `_ticket_uid` meta. Either the ticket was deleted, or the UID was hand-typed and doesn't match.

### Debugging tip

Run the cURL test above against your site with a real ticket ID and that ticket's client address. If it succeeds but your provider's requests fail, look at the path between them: auth header, field names, content type, size.

---

## Upgrading to 4.3.0

Senders that post text only, with a well-formed sender value, need no change: the reply, the author and the staff email are the same. Check these points before you update:

| Change | What to do |
|---|---|
| Files are now stored and attached to replies. Before 4.3.0 they were ignored | Expect uploads to use disk space. If your sender already posts `attachments` or Postmark's `Attachments`, those files now appear on tickets |
| Inline pictures count as files | Raise **Max Files Per Upload** if signature logos push out real files |
| Requests with files are much larger | Raise `post_max_size`, `memory_limit` and your web server's limit |
| The sender value must name one mailbox. An unquoted display name with `" ( ) < > , ; : @ \` answers `sender_mismatch` | Quote such names, as email headers do |
| A request over `post_max_size` answers `413`, also for text that PHP could read before | Check `post_max_size`, and that your sender handles `413` |
| Success answers have two new keys, `attachments_saved` and `attachments_refused` | Only matters if your sender compares the whole body |
| A message that is only markup WordPress removes, with no files, answers `empty_body`. It was saved as an empty reply | Nothing |
| Inbound replies update the ticket's last activity time, and the ticket version changes before `swh_ticket_replied` fires | Nothing, unless your code depends on that order |
| Postmark's `From`, `Subject` and `TextBody` are read | A mapping relay is no longer needed for field names |

---

## Related

- [Configuration → Integrations tab](configuration#integrations)
- [Email Templates](configuration#email-templates) — keep `[TKT-{ticket_id}]` in subjects
- [Reference adapter and relay examples](https://github.com/seanmousseau/Simple-WP-Helpdesk/tree/main/docs/examples/inbound-email)
- [Security](security)
