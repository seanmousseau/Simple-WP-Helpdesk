---
title: Inbound email reference adapter
nav_exclude: true
---

# Inbound email reference adapter

`dovecot-sieve/webhook-notify.py` reads one email on stdin and sends it, attachments included, to the [inbound email webhook](../../inbound-webhook.md). Copy it and change it: it is a starting point for your own mail setup, not part of the plugin.

It needs Python 3.8 or later and no packages.

| What it does | Detail |
|---|---|
| Sends | The one `From` address with its display name, the `Subject` (decoded), the plain-text body, and every part that has a file name and content |
| Refuses | A message without exactly one `From` header holding one address, a group, or an encoded word in the address. It is logged and not retried |
| Requires HTTPS | `http://` is accepted for `localhost` and `127.0.0.1` only, for tests |
| Keeps the secret out of the process list | The secret is read from a file, and the email travels in the request body |
| Waits | 60 seconds for each request |
| Handles `413` | Sends once more without the files, with a line in the text that lists their names |
| Refuses redirects | A redirect would pass the secret to another address. Set the final URL |
| Exit status | `0` when the webhook answered, also with `success: false`, or the `From` header was refused; `75` (temporary failure) for anything else: `comment_insert_failed` and a `200` that is not the webhook's JSON (nearly always nothing was saved; for the rare cases that post a reply twice, see #703 and #705), and an unreadable settings file included |

An email with HTML only has no plain-text body. It is added only if it has files.

> **Important:** The webhook trusts the `From` header. Your mail server must reject or quarantine mail that fails SPF, DKIM or DMARC before this adapter sees it.

---

## Settings file

Create `webhook-notify.env` beside the script, or pass another path as the first argument:

```text
SWH_WEBHOOK_URL=https://example.com/wp-json/swh/v1/inbound-email
SWH_WEBHOOK_SECRET=your-secret-here
SWH_WEBHOOK_LOG=/var/log/swh-inbound.log
```

`SWH_WEBHOOK_LOG` is optional. Messages also go to stderr. Only the account that runs the script needs to read the file. That is `vmail` for Dovecot on many systems (mailcow included), and `swhmail` in the Postfix example below:

```bash
# Dovecot
# chown root:vmail webhook-notify.env
# Postfix pipe
# chown root:swhmail /etc/swh/webhook-notify.env
# Both
# chmod 640 /path/to/webhook-notify.env
```

Keep the file out of version control.

## Test it

Save an email from the ticket's client, with the ticket ID in the subject, as `message.eml`:

```bash
python3 webhook-notify.py < message.eml
```

```text
swh-inbound: HTTP 200 {"success":true,"attachments_saved":2,"attachments_refused":0}
```

---

## Dovecot Sieve (including mailcow)

1. Copy `webhook-notify.py` and `webhook-notify.env` to a folder Dovecot can read, and make the script executable.
2. Name that folder in `sieve_pipe_bin_dir`, enable `vnd.dovecot.pipe` for global scripts only, and **raise the time limit**. The default is 10 seconds, after which Dovecot stops the script.
3. Edit the addresses in `helpdesk-webhook.sieve` and load it as a global "before" script.
4. Compile it with `sievec` if Dovecot cannot write beside it, and after every change.
5. Restart Dovecot.

For Dovecot 2.3:

```text
plugin {
  sieve_plugins = sieve_extprograms
  sieve_global_extensions = +vnd.dovecot.pipe
  sieve_pipe_bin_dir = /usr/local/lib/dovecot/sieve-pipe
  sieve_pipe_exec_timeout = 150s
  sieve_before = /usr/local/lib/dovecot/sieve/helpdesk-webhook.sieve
}
```

Dovecot 2.4 uses a different configuration syntax. See the [sieve extprograms documentation](https://doc.dovecot.org/2.4.2/core/plugins/sieve_extprograms.html). `150s` covers two 60-second attempts.

Dovecot runs the script with few environment variables. If the log shows that `python3` is not found, put its full path on the first line of the script.

The rule uses `:try`, so a failed call does not stop delivery, and the message stays in the mailbox. Nothing sends it again: watch the log.

**mailcow:** keep the rule out of the files mailcow tracks in git (`global_sieve_before` among them), because an update replaces them. The web interface does not accept `vnd.dovecot.pipe`. Put the script, the rule and the settings in your own folder under `data/conf/dovecot/`, mount it in `docker-compose.override.yml`, and set the options above in `data/conf/dovecot/extra.conf`.

---

## Postfix pipe

Use this when there is no Dovecot, or when you want failed calls retried. Exit status `75` makes Postfix keep the message in its queue and try again.

Create the `swhmail` account (no login, no home needed), and give it the settings file as shown above.

In `master.cf`:

```text
swhwebhook unix - n n - - pipe
  user=swhmail argv=/usr/local/bin/webhook-notify.py /etc/swh/webhook-notify.env
```

In `main.cf`, send a copy of the helpdesk address to the pipe, so the mailbox still gets the message:

```text
recipient_bcc_maps = hash:/etc/postfix/recipient_bcc
transport_maps = hash:/etc/postfix/transport
swhwebhook_destination_recipient_limit = 1
```

```text
# /etc/postfix/recipient_bcc
support@example.com    support@helpdesk.invalid

# /etc/postfix/transport
support@helpdesk.invalid    swhwebhook:
```

Run `postmap` on both files, then `postfix reload`. If you already set either `_maps` option, add to it.

A message that keeps failing is returned to its sender when the queue lifetime ends.

---

## Serverless relay

Use a relay when your provider cannot send the bearer header, or posts files as multipart uploads (Mailgun, SendGrid). This Cloudflare Worker accepts either JSON or a form post, converts uploads to `attachments`, adds the header, and retries once without files on `413`.

> ⚠️ **Warning:** The relay adds your secret to whatever it forwards, so it must check the caller itself. This one requires HTTP Basic credentials: put them in the URL you give the provider (`https://user:password@relay.example.com/`), or check your provider's request signature instead.

Set three secrets: `SWH_WEBHOOK_URL`, `SWH_WEBHOOK_SECRET`, and `RELAY_LOGIN` (`user:password`).

```js
const digest = async (text) =>
  new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text)));

async function allowed(request, env) {
  const [sent, wanted] = await Promise.all([
    digest(request.headers.get('Authorization') || ''),
    digest('Basic ' + btoa(env.RELAY_LOGIN)),
  ]);
  return sent.reduce((diff, byte, i) => diff | (byte ^ wanted[i]), 0) === 0;
}

function base64(bytes) {
  let binary = '';
  for (let i = 0; i < bytes.length; i += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
  }
  return btoa(binary);
}

async function toPayload(request) {
  if ((request.headers.get('Content-Type') || '').includes('application/json')) {
    return request.json(); // Postmark: the webhook reads its field names.
  }
  const payload = {};
  const files = [];
  for (const [key, value] of await request.formData()) {
    if (typeof value === 'string') {
      // SendGrid sends the number of files in a field named `attachments`.
      if (key !== 'attachments' && key !== 'Attachments') {
        payload[key] = value;
      }
    } else {
      files.push({
        filename: value.name,
        content_type: value.type,
        content: base64(new Uint8Array(await value.arrayBuffer())),
      });
    }
  }
  payload.attachments = files;
  return payload;
}

function withoutFiles(payload) {
  const files = payload.attachments || payload.Attachments || [];
  const note = ['[Attachments not sent, because the email was too large for the server:]']
    .concat(files.map((file) => '- ' + (file.filename || file.Name)))
    .join('\n');
  const smaller = { ...payload };
  delete smaller.attachments;
  delete smaller.Attachments;
  const key = ['body-plain', 'text', 'TextBody'].find((name) => name in smaller) || 'body-plain';
  smaller[key] = [smaller[key], note].filter(Boolean).join('\n\n');
  return smaller;
}

export default {
  async fetch(request, env) {
    if (request.method !== 'POST' || !(await allowed(request, env))) {
      return new Response('Unauthorized', { status: 401 });
    }
    // Never send the secret in plain text.
    if (new URL(env.SWH_WEBHOOK_URL).protocol !== 'https:') {
      return new Response('SWH_WEBHOOK_URL must be https://', { status: 500 });
    }
    const send = (payload) =>
      fetch(env.SWH_WEBHOOK_URL, {
        method: 'POST',
        redirect: 'manual',
        headers: {
          Authorization: 'Bearer ' + env.SWH_WEBHOOK_SECRET,
          'Content-Type': 'application/json',
        },
        body: JSON.stringify(payload),
      });
    const payload = await toPayload(request);
    let response = await send(payload);
    if (response.status === 413 && (payload.attachments?.length || payload.Attachments?.length)) {
      response = await send(withoutFiles(payload));
    }
    const text = await response.text();
    if (response.status === 200) {
      let answer = null;
      try {
        answer = JSON.parse(text);
      } catch (e) {}
      // A 200 that is not the webhook's JSON (a PHP warning with display_errors on),
      // or a reply that could not be saved: answer 503 so the provider retries.
      if (!answer || typeof answer.success !== 'boolean' || answer.error === 'comment_insert_failed') {
        return new Response(text, { status: 503 });
      }
    }
    return new Response(text, {
      status: response.status,
      headers: { 'Content-Type': response.headers.get('Content-Type') || 'text/plain' },
    });
  },
};
```

The relay returns the webhook's status, so your provider retries when the site is down. It answers `503` instead of `200` when the answer is not the webhook's JSON, or is `comment_insert_failed`, so those are retried too. Nearly always nothing was saved. In two rare cases the reply was saved and the retry posts it twice: a plugin printed text after the reply was saved, so the answer is not JSON (#705), or the files could not be linked and the reply could not then be removed (#703). The webhook doesn't yet detect a repeated delivery; a duplicate can be deleted, while a lost reply can't be recovered. Other `success: false` answers stay `200`: a retry would not change them. It refuses a `SWH_WEBHOOK_URL` that is not `https://`. The relay's own memory and request limits apply to large emails.

---

## Postmark

Postmark posts JSON that the webhook reads as it is: `From`, `Subject`, `TextBody` and `Attachments` (`Name`, `ContentType`, `Content`). Only the bearer header is needed. If Postmark cannot send it from your inbound settings, use the relay above and give Postmark its URL with the credentials.

Postmark retries an inbound message that is not answered with a success status. The relay's retry without files stops an oversized email from being retried until Postmark gives up.

---

## See also

- [Inbound Email Webhook](../../inbound-webhook.md): request format, limits and response codes
