---
title: Receiving Webhooks
nav_order: 3
parent: Development Guide
---

# Receiving webhooks

*Since 4.2.0.* Simple WP Helpdesk can send a signed HTTPS request to your own service when something happens to a ticket. This guide is for the developer who writes that service. You need only this page. To add a webhook in the admin, see [Configuration](../configuration#outbound-webhooks).

Your service must do four things:

1. Read the **raw** request body.
2. Check the signature and the timestamp. Reject the request if either is wrong.
3. Drop a delivery whose ID you have seen before.
4. Answer with a 2xx status within 5 seconds.

Working code for steps 1 to 3 is in the PHP, Node.js and Python examples below. It uses only the standard library of each language.

---

## Overview

### Why requests are signed

Anyone can send a POST request to your URL. The signature proves that the request came from your helpdesk, because only the helpdesk and you know the secret. The timestamp is part of the signed text, so a request that someone captured cannot be sent again later.

The plugin signs each attempt with the secret of the webhook. You see the secret once, when you create the webhook or choose **New secret**. Store it in an environment variable or a secrets manager, never in source code or in a log.

### Request headers

Every request is a `POST` with these seven headers.

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `User-Agent` | `Simple-WP-Helpdesk/` plus the plugin version, for example `Simple-WP-Helpdesk/4.2.0` |
| `X-SWH-Event` | The event name, for example `ticket.replied`, or `ping` for a test. Same as `event` in the body. |
| `X-SWH-Delivery-ID` | A UUID that identifies this delivery. It stays the same across retries. Same as `delivery_id` in the body. |
| `X-SWH-Subscription-ID` | A UUID that identifies the webhook. Use it to tell your webhooks apart when several send to one URL. |
| `X-SWH-Timestamp` | Unix time in seconds, taken when **this attempt** was signed. Each retry has a new one. |
| `X-SWH-Signature` | `sha256=` followed by 64 lowercase hex characters: the HMAC-SHA256 of the timestamp, a dot and the raw body, keyed with the secret. |

The secret looks like `swhs_` followed by 40 letters and digits. Use it as it is, as text.

### Request body

The body is one JSON object. The plugin builds it when the event happens, stores it, and sends exactly those bytes on every attempt.

| Field | Type | Meaning |
|---|---|---|
| `version` | string | Body format. Always `"1"` in 4.2.0. |
| `event` | string | One of the events in [Event catalog](#event-catalog), or `ping`. |
| `delivery_id` | string | UUID of the delivery. The same value as the `X-SWH-Delivery-ID` header. |
| `timestamp` | integer | Unix time in seconds when the event **happened**. This is not the signing time. |
| `data` | object | The ticket, in the same shape as the [REST API](../rest-api) ticket. For `ticket.replied` it also holds `reply`. |
| `changes` | object | Before and after values. Only on `ticket.status_changed` and `ticket.assigned`. The key is left out otherwise. |

Do not depend on the order of keys. New fields can appear in `data` in a later release; ignore the ones you do not know. A change that removes or renames a field raises `version`.

The body is UTF-8. Slashes and non-ASCII characters are not escaped.

**`data` is the ticket as it is when the event is stored.** That is at the end of the request that caused it. If the same request changes the ticket twice, both events show the final ticket. Use `changes` for what changed.

| Field in `data` | Type | Meaning |
|---|---|---|
| `id` | integer | Ticket ID. |
| `subject` | string | Ticket subject. |
| `status` | string | Status label, as configured on the site. |
| `priority` | string | Priority label, as configured on the site. |
| `assignee` | object | `id` (integer or `null`) and `display_name` (string or `null`). Both are `null` when nobody is assigned. |
| `requester` | object | `email` (string) and `name` (string or `null`). |
| `category` | object | `id`, `name` and `slug`. All `null` when the ticket has no category. |
| `version` | integer | Counter that rises when a reply is added or the ticket's fields change. SLA and satisfaction (CSAT) changes do not raise it. Use it to tell which copy of the ticket is newer, not to drop an event. |
| `sla` | object | `due_at` (Unix time, or `null` when breach tracking is off) and `breached` (boolean). |
| `csat` | object | `score` (1 to 5, or `null`) and `comment`, which is reserved and always `null`. |
| `created_at`, `updated_at` | integer | Unix time in seconds. |
| `first_response_at` | integer or `null` | Time of the first staff reply. |
| `links` | object | `self` and `replies`: REST API URLs of the ticket. They need an API key or a logged-in user. |
| `reply` | object | Only on `ticket.replied`. See below. |

The `reply` object:

| Field | Type | Meaning |
|---|---|---|
| `id` | integer | Reply ID. |
| `body` | string | The reply text as stored. Treat it as untrusted text and escape it before you show it. |
| `author` | object | `type` (`staff` or `client`), `id` (user ID, or `null` for a client), `display_name` and `email`. `display_name` and `email` are `null` when the reply has none. |
| `is_internal_note` | boolean | Always `false`. |
| `created_at` | integer | Unix time in seconds. |
| `attachments` | list | Each item has `id`, `url`, `filename`, `mime` and `size`. `id`, `mime` and `size` are always `null`. `filename` is `null` when the original name is not known. For a file in the plugin's upload folder, `url` is the address of the REST download route, `GET /wp-json/swh/v1/tickets/<ticket>/replies/<reply>/attachments/<index>`, as in the REST API. It is not a portal link. Send an [API key](../api-keys) with `read` scope in the `Authorization: Bearer` header to download the file; without a key the answer is `401`. A file that a REST client attached from the Media Library has no route, and `url` stays its public Media Library address. Before 4.2.1 every `url` was the stored upload address, which the protected uploads folder refuses for the plugin's own files. |
| `links` | object | `self` and `ticket`: REST API URLs. |

**Internal notes are never sent.** Neither the note nor an event caused by it leaves the site. The automatic lines "ticket closed by client" and "re-opened by client" are not sent as replies either; the status events cover them. A re-open that comes with a message from the client is sent as `ticket.replied`. Since 4.2.1, the `ticket.replied` of a reply to a resolved ticket from the classic portal carries the status the ticket had when the reply was saved (Resolved); the re-open follows as its own `ticket.reopened` event, as it does with portal v2. Before 4.2.1 that event carried the re-opened status.

The body holds personal data: names, email addresses and the text of replies. Treat it like the tickets themselves. Keep it only as long as you need it.

---

## Verification algorithm

Do these steps in this order. Stop and reject the request at the first failure.

```text
secret    = the secret of the webhook, from your configuration
body      = the raw request body, exactly as received (bytes)
timestamp = the X-SWH-Timestamp header
signature = the X-SWH-Signature header

1. If the secret, timestamp or signature is missing, reject.
2. If timestamp is not 1 to 12 digits, reject.
3. If signature is not "sha256=" plus 64 lowercase hex characters, reject.
4. If |now - timestamp| is more than 300 seconds, reject.
5. expected = "sha256=" + hex( HMAC-SHA256( key = secret, message = timestamp + "." + body ) )
6. If expected and signature are not equal in a constant-time comparison, reject.
7. Only now parse the body as JSON.
8. If delivery_id was handled before, answer 2xx and do nothing else.
9. Store the work and delivery_id together, in one transaction. If delivery_id is already stored, do nothing.
10. Answer 2xx.
```

Notes:

- **Step 2 uses the header, not the body.** The `timestamp` field in the body is when the event happened. After a retry it can be hours older than the request.
- **Step 4 limits replays.** Five minutes covers clock differences. Keep your server clock correct with NTP.
- **Step 5 signs bytes.** `body` is the bytes you received. Do not decode and encode the JSON again; see [Common pitfalls](#common-pitfalls).
- **Step 6 must be constant-time.** A normal `==` stops at the first different character, and that lets an attacker find a signature one character at a time. Use `hash_equals()` in PHP, `timingSafeEqual()` in Node.js and `hmac.compare_digest()` in Python. The comparison functions need two values of the same length, which steps 2 and 3 guarantee.
- **Steps 8 to 10 are about repeats.** See [Retry semantics](#retry-semantics).
- **Answer with the right status.** Use 401 for a failed signature and 400 for a body you cannot read. The plugin does not retry either, because it treats any answer other than 2xx, 429 or 5xx as final. If your own code fails for a temporary reason, answer 500 so that the plugin tries again.

To try a receiver on your own machine, run the WordPress site with `WP_DEBUG` set to `true`, start the receiver, and give the webhook a URL such as `http://127.0.0.1:8000/`. Without `WP_DEBUG` the plugin refuses that address. If WordPress runs in a container, `127.0.0.1` is the container itself, not your computer. Then use **Test** to send a `ping`. Turn `WP_DEBUG` off again, and never leave a production site with it on.

Test your code against the fixture in [`tests/fixtures/webhook-signature.json`](https://github.com/seanmousseau/Simple-WP-Helpdesk/blob/main/tests/fixtures/webhook-signature.json). It holds a secret, a timestamp, a body and the signature that the plugin makes for them. The body has quotes, backslashes, HTML and emoji on purpose. If your code accepts this fixture, and rejects it after you change one byte of the body, it handles raw bodies correctly. The fixture is old, so the replay check would reject it today. Set the clock: the `verify` examples below read it from `SWH_NOW`, and the functions take it as an optional last argument.

---

## PHP example

[`verify.php`](https://github.com/seanmousseau/Simple-WP-Helpdesk/blob/main/tests/webhook-examples/verify.php) has `swh_verify()`, which does steps 1 to 6, and a command-line wrapper. It needs PHP 8.0 or later.

<!-- example:verify.php -->
```php
<?php
// Verify a Simple WP Helpdesk webhook. Standard library only. PHP 8.0 or later.
//
//   SWH_WEBHOOK_SECRET=swhs_... php verify.php BODY_FILE TIMESTAMP SIGNATURE
//
// BODY_FILE holds the raw request body, byte for byte.
// TIMESTAMP is the X-SWH-Timestamp header. SIGNATURE is the X-SWH-Signature header.
// Exit code: 0 valid, 1 not valid, 2 bad usage.
// SWH_NOW (Unix seconds) replaces the clock; use it in tests only.

const TOLERANCE_SECONDS = 300;

function swh_verify(string $body, ?string $timestamp, ?string $signature, string $secret, ?int $now = null): bool
{
    if ($secret === '' || $timestamp === null || $signature === null) {
        return false;
    }
    // Check the shape first. Header values come from the network.
    if (!preg_match('/\A[0-9]{1,12}\z/', $timestamp)) {
        return false;
    }
    if (!preg_match('/\Asha256=[0-9a-f]{64}\z/', $signature)) {
        return false;
    }
    // Reject old and future timestamps, so a captured request cannot be replayed later.
    if (abs(($now ?? time()) - (int) $timestamp) > TOLERANCE_SECONDS) {
        return false;
    }
    // Sign the exact bytes you received: the timestamp, a dot, then the raw body.
    $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    return hash_equals($expected, $signature); // constant-time compare
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $secret = getenv('SWH_WEBHOOK_SECRET');
    $file   = $argv[1] ?? '';
    $body   = $file !== '' && is_file($file) ? file_get_contents($file) : false;
    if (!is_string($secret) || $secret === '' || !is_string($body)) {
        fwrite(STDERR, "usage: SWH_WEBHOOK_SECRET=... php verify.php BODY_FILE TIMESTAMP SIGNATURE\n");
        exit(2);
    }
    $now = getenv('SWH_NOW');
    if ($now !== false && !preg_match('/\A[0-9]{1,12}\z/', $now)) {
        fwrite(STDERR, "usage: SWH_NOW must be Unix seconds\n");
        exit(2);
    }
    $valid = swh_verify($body, $argv[2] ?? null, $argv[3] ?? null, $secret, $now === false ? null : (int) $now);
    fwrite(STDERR, $valid ? "valid\n" : "invalid\n");
    exit($valid ? 0 : 1);
}
```

Try it on the fixture. `SWH_NOW` sets the clock, because the fixture is old:

```bash
$ jq -j .body tests/fixtures/webhook-signature.json > /tmp/body
$ SWH_NOW=1766000010 SWH_WEBHOOK_SECRET="$(jq -j .secret tests/fixtures/webhook-signature.json)" \
    php tests/webhook-examples/verify.php /tmp/body "$(jq -j .timestamp tests/fixtures/webhook-signature.json)" "$(jq -j .signature tests/fixtures/webhook-signature.json)"
valid
```

The next file is a complete receiver. It reads the raw body from `php://input` (at most 1 MiB, a limit this example chose; the plugin has no such limit on what it sends), verifies it, and drops repeated delivery IDs. Only one insert into a SQLite table with a unique key decides whether a delivery is a repeat. Your own code runs in the same transaction. If it throws, the transaction rolls back, the ID is not recorded, and the receiver answers 500, so the plugin's retry is handled. A unique-key error in your own code is an error, not a repeat. Put the file next to `verify.php`, and set `SWH_DEDUP_DB` to a path outside the folder your web server serves, or the database could be downloaded. IDs older than 7 days are deleted (keep them at least 7 days, and longer if your cron can stop for days, because an interrupted delivery is sent again when cron runs): the plugin sends one delivery again for at most about 8.6 hours of retries, plus up to 3 days for a delivery that was interrupted. It is a starting point: in production, run it behind HTTPS, and use the database you already have.

<!-- example:receive.php -->
```php
<?php
// A receiver for Simple WP Helpdesk webhooks. Put it next to verify.php.
//
//   SWH_WEBHOOK_SECRET=swhs_... SWH_DEDUP_DB=/var/lib/swh/seen.sqlite php -S 127.0.0.1:8000 receive.php
//
// It checks the signature, drops repeated deliveries and answers quickly.
// Run it behind HTTPS. A real receiver must serve the URL you give the plugin over TLS.
//
// SWH_DEDUP_DB is the path of the database of seen delivery IDs. Keep it outside the
// folder that your web server serves: a file inside it could be downloaded.

require __DIR__ . '/verify.php';

const MAX_BODY_BYTES = 1048576;
// Forget a delivery ID after 7 days. The plugin sends the same ID again for at most
// about 8.6 hours of retries plus 3 days for a delivery that was interrupted, so 7 days is safe.
const SEEN_KEEP_SECONDS = 7 * 86400;

function reply(int $status): void
{
    http_response_code($status);
    exit;
}

// Your own work goes here. Use $db for your own changes, so they commit with the delivery ID.
// Throw to answer 500, so that the plugin tries again.
function handle_event(array $event, PDO $db): void
{
    error_log('webhook ' . $event['event']); // never log the body or the secret
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405);
}
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY_BYTES) {
    reply(413);
}

$secret = getenv('SWH_WEBHOOK_SECRET');
$dbPath = getenv('SWH_DEDUP_DB');
if (!is_string($secret) || $secret === '' || !is_string($dbPath) || $dbPath === '') {
    error_log('Set SWH_WEBHOOK_SECRET and SWH_DEDUP_DB.');
    reply(500);
}
// Read at most one byte more than the limit: a chunked body has no Content-Length.
$body = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1); // the raw bytes, before any JSON decoding
if (!is_string($body)) {
    reply(400);
}
if (strlen($body) > MAX_BODY_BYTES) {
    reply(413);
}

$timestamp = $_SERVER['HTTP_X_SWH_TIMESTAMP'] ?? null;
$signature = $_SERVER['HTTP_X_SWH_SIGNATURE'] ?? null;
if (!swh_verify($body, $timestamp, $signature, $secret)) {
    reply(401);
}

// Decode only after the signature is valid.
$event = json_decode($body, true);
if (!is_array($event) || !is_string($event['event'] ?? null) || !is_string($event['delivery_id'] ?? null)) {
    reply(400);
}

try {
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE IF NOT EXISTS seen (delivery_id TEXT PRIMARY KEY, seen_at INTEGER NOT NULL)');

    $db->beginTransaction();
    $db->prepare('DELETE FROM seen WHERE seen_at < ?')->execute([time() - SEEN_KEEP_SECONDS]);
    // The plugin delivers at least once. A repeated delivery has the same ID.
    // Only this insert decides whether it is a repeat: no row inserted means seen before.
    $insert = $db->prepare('INSERT OR IGNORE INTO seen (delivery_id, seen_at) VALUES (?, ?)');
    $insert->execute([$event['delivery_id'], time()]);
    if ($insert->rowCount() === 0) {
        $db->commit();
        reply(200); // already handled
    }
    handle_event($event, $db); // any error here, including one of your own, rolls everything back
    $db->commit();
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack(); // the ID is not recorded, so the retry is handled
    }
    reply(500); // The plugin tries again after 1 minute, then 5, 30 minutes, 2 hours and 6 hours.
}
reply(204);
```

---

## Node.js example

[`verify.mjs`](https://github.com/seanmousseau/Simple-WP-Helpdesk/blob/main/tests/webhook-examples/verify.mjs) exports `verify()`, which does steps 1 to 6, and has a command-line wrapper. It needs Node.js 18 or later.

<!-- example:verify.mjs -->
```js
// Verify a Simple WP Helpdesk webhook. Standard library only. Node.js 18 or later.
//
//   SWH_WEBHOOK_SECRET=swhs_... node verify.mjs BODY_FILE TIMESTAMP SIGNATURE
//
// BODY_FILE holds the raw request body, byte for byte.
// TIMESTAMP is the X-SWH-Timestamp header. SIGNATURE is the X-SWH-Signature header.
// Exit code: 0 valid, 1 not valid, 2 bad usage.
// SWH_NOW (Unix seconds) replaces the clock; use it in tests only.

import { createHmac, timingSafeEqual } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const TOLERANCE_SECONDS = 300;

// body is a Buffer of the raw bytes. timestamp and signature are the header values, or undefined.
export function verify(body, timestamp, signature, secret, now = Math.floor(Date.now() / 1000)) {
  if (!secret || typeof timestamp !== 'string' || typeof signature !== 'string') {
    return false;
  }
  // Check the shape first. Header values come from the network.
  if (!/^[0-9]{1,12}$/.test(timestamp) || !/^sha256=[0-9a-f]{64}$/.test(signature)) {
    return false;
  }
  // Reject old and future timestamps, so a captured request cannot be replayed later.
  if (Math.abs(now - Number(timestamp)) > TOLERANCE_SECONDS) {
    return false;
  }
  // Sign the exact bytes you received: the timestamp, a dot, then the raw body.
  const expected = Buffer.from(
    'sha256=' + createHmac('sha256', secret).update(`${timestamp}.`).update(body).digest('hex'),
  );
  const received = Buffer.from(signature);
  // timingSafeEqual throws when the lengths differ, so check them first.
  return expected.length === received.length && timingSafeEqual(expected, received);
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const [file, timestamp, signature] = process.argv.slice(2);
  const secret = process.env.SWH_WEBHOOK_SECRET;
  let body;
  try {
    body = readFileSync(file);
  } catch {
    body = undefined;
  }
  if (!secret || body === undefined) {
    console.error('usage: SWH_WEBHOOK_SECRET=... node verify.mjs BODY_FILE TIMESTAMP SIGNATURE');
    process.exit(2);
  }
  const rawNow = process.env.SWH_NOW;
  if (rawNow !== undefined && !/^[0-9]{1,12}$/.test(rawNow)) {
    console.error('usage: SWH_NOW must be Unix seconds');
    process.exit(2);
  }
  const now = rawNow === undefined ? undefined : Number(rawNow);
  const valid = verify(body, timestamp, signature, secret, now);
  console.error(valid ? 'valid' : 'invalid');
  process.exit(valid ? 0 : 1);
}
```

Run it the same way as the PHP version: `node tests/webhook-examples/verify.mjs /tmp/body "$TIMESTAMP" "$SIGNATURE"` with `SWH_WEBHOOK_SECRET` and `SWH_NOW` set.

A receiver on `node:http`. It collects the raw chunks and passes the buffer to `verify()` before anything parses it. It keeps the IDs in memory for 7 days, and records an ID only after your handler succeeded. If you use Express, do not put `express.json()` in front of this route; use `express.raw({ type: 'application/json' })` and pass `req.body` (a Buffer) to `verify()`.

<!-- example:receive.mjs -->
```js
// A receiver for Simple WP Helpdesk webhooks. Put it next to verify.mjs. Node.js 18 or later.
//
//   SWH_WEBHOOK_SECRET=swhs_... node receive.mjs
//
// It checks the signature, drops repeated deliveries and answers quickly.
// Run it behind HTTPS. A real receiver must serve the URL you give the plugin over TLS.

import { createServer } from 'node:http';
import { verify } from './verify.mjs';

const MAX_BODY_BYTES = 1048576;
const secret = process.env.SWH_WEBHOOK_SECRET;
if (!secret) {
  console.error('Set SWH_WEBHOOK_SECRET.');
  process.exit(2);
}

// Delivery IDs seen so far, with the time. This is lost on restart. In production, use a
// database with a unique key on the ID, and write it in the same transaction as your own changes.
// Forget an ID after 7 days. The plugin sends the same ID again for at most about 8.6 hours
// of retries plus 3 days for a delivery that was interrupted, so 7 days is safe.
const SEEN_KEEP_MS = 7 * 86400 * 1000;
const seen = new Map();

// Your own work goes here. Throw to answer 500, so that the plugin tries again.
function handleEvent(event) {
  console.log('webhook', event.event); // never log the body or the secret
}

createServer((req, res) => {
  const end = (status) => res.writeHead(status).end();
  if (req.method !== 'POST') return end(405);

  const chunks = [];
  let size = 0;
  req.on('data', (chunk) => {
    size += chunk.length;
    if (size > MAX_BODY_BYTES) {
      end(413);
      req.destroy();
      return;
    }
    chunks.push(chunk);
  });
  req.on('end', () => {
    if (res.writableEnded) return;
    const body = Buffer.concat(chunks); // the raw bytes, before any JSON parsing
    if (!verify(body, req.headers['x-swh-timestamp'], req.headers['x-swh-signature'], secret)) {
      return end(401);
    }

    // Parse only after the signature is valid.
    let event;
    try {
      event = JSON.parse(body.toString('utf8'));
    } catch {
      return end(400);
    }
    if (typeof event?.event !== 'string' || typeof event?.delivery_id !== 'string') return end(400);

    // The plugin delivers at least once. A repeated delivery has the same ID.
    const now = Date.now();
    for (const [id, at] of seen) if (now - at > SEEN_KEEP_MS) seen.delete(id);
    if (seen.has(event.delivery_id)) return end(200); // already handled
    try {
      handleEvent(event);
    } catch {
      return end(500); // Not recorded, so the retry is handled. The plugin tries again after 1 minute, then 5, 30 minutes, 2 hours and 6 hours.
    }
    seen.set(event.delivery_id, now); // only after the handler succeeded
    end(204);
  });
}).listen(8000, '127.0.0.1');
```

---

## Python example

[`verify.py`](https://github.com/seanmousseau/Simple-WP-Helpdesk/blob/main/tests/webhook-examples/verify.py) has `verify()`, which does steps 1 to 6, and a command-line wrapper. It needs Python 3.8 or later.

<!-- example:verify.py -->
```python
# Verify a Simple WP Helpdesk webhook. Standard library only. Python 3.8 or later.
#
#   SWH_WEBHOOK_SECRET=swhs_... python3 verify.py BODY_FILE TIMESTAMP SIGNATURE
#
# BODY_FILE holds the raw request body, byte for byte.
# TIMESTAMP is the X-SWH-Timestamp header. SIGNATURE is the X-SWH-Signature header.
# Exit code: 0 valid, 1 not valid, 2 bad usage.
# SWH_NOW (Unix seconds) replaces the clock; use it in tests only.

import hashlib
import hmac
import os
import re
import sys
import time

TOLERANCE_SECONDS = 300


def verify(body, timestamp, signature, secret, now=None):
    """body is bytes. timestamp and signature are the header values, or None."""
    if not secret or timestamp is None or signature is None:
        return False
    # Check the shape first. Header values come from the network.
    if not re.fullmatch(r"[0-9]{1,12}", timestamp):
        return False
    if not re.fullmatch(r"sha256=[0-9a-f]{64}", signature):
        return False
    # Reject old and future timestamps, so a captured request cannot be replayed later.
    if abs((time.time() if now is None else now) - int(timestamp)) > TOLERANCE_SECONDS:
        return False
    # Sign the exact bytes you received: the timestamp, a dot, then the raw body.
    signed = timestamp.encode("ascii") + b"." + body
    expected = "sha256=" + hmac.new(secret.encode("utf-8"), signed, hashlib.sha256).hexdigest()
    # compare_digest is constant-time. Encode first: it rejects non-ASCII str.
    return hmac.compare_digest(expected.encode("ascii"), signature.encode("ascii"))


def main(argv):
    secret = os.environ.get("SWH_WEBHOOK_SECRET", "")
    try:
        with open(argv[1], "rb") as handle:
            body = handle.read()
    except (IndexError, OSError):
        body = None
    if not secret or body is None:
        sys.stderr.write("usage: SWH_WEBHOOK_SECRET=... python3 verify.py BODY_FILE TIMESTAMP SIGNATURE\n")
        return 2
    timestamp = argv[2] if len(argv) > 2 else None
    signature = argv[3] if len(argv) > 3 else None
    raw_now = os.environ.get("SWH_NOW")
    if raw_now is not None and not re.fullmatch(r"[0-9]{1,12}", raw_now):
        sys.stderr.write("usage: SWH_NOW must be Unix seconds\n")
        return 2
    now = int(raw_now) if raw_now is not None else None
    valid = verify(body, timestamp, signature, secret, now)
    sys.stderr.write("valid\n" if valid else "invalid\n")
    return 0 if valid else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
```

Run it the same way as the PHP version: `python3 tests/webhook-examples/verify.py /tmp/body "$TIMESTAMP" "$SIGNATURE"` with `SWH_WEBHOOK_SECRET` and `SWH_NOW` set.

A receiver on `http.server`, threaded; reads time out after 10 seconds, so a client that stops sending cannot block the others. The delivery IDs are in SQLite. It works like the PHP one: one insert decides if a delivery is a repeat, a failure in your code rolls back and answers 500, and `SWH_DEDUP_DB` must point outside your web folder. Put it next to `verify.py`. If you use Flask, call `request.get_data()` before anything else reads the body, and do not use `request.json`. In Django, use `request.body`.

<!-- example:receive.py -->
```python
# A receiver for Simple WP Helpdesk webhooks. Put it next to verify.py. Python 3.8 or later.
#
#   SWH_WEBHOOK_SECRET=swhs_... SWH_DEDUP_DB=/var/lib/swh/seen.sqlite python3 receive.py
#
# SWH_PORT (default 8000) sets the port it listens on, on 127.0.0.1.
#
# It checks the signature, drops repeated deliveries and answers quickly. It is threaded,
# and a client that stops sending is dropped after 10 seconds, so it cannot hold up the others.
# Run it behind HTTPS. A real receiver must serve the URL you give the plugin over TLS.

import json
import os
import sqlite3
import sys
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from verify import verify

MAX_BODY_BYTES = 1048576
PORT = int(os.environ.get("SWH_PORT", "8000"))
SECRET = os.environ.get("SWH_WEBHOOK_SECRET", "")
# The database of seen delivery IDs. Keep it outside the folder that your web server serves:
# a file inside it could be downloaded.
DATABASE = os.environ.get("SWH_DEDUP_DB", "")
# Forget a delivery ID after 7 days. The plugin sends the same ID again for at most about
# 8.6 hours of retries plus 3 days for a delivery that was interrupted, so 7 days is safe.
SEEN_KEEP_SECONDS = 7 * 86400


def handle_event(event, db):
    """Your own work goes here. Use db for your own changes, so they commit with the delivery ID.
    Raise to answer 500, so that the plugin tries again."""
    print("webhook", event["event"])  # never log the body or the secret


class Receiver(BaseHTTPRequestHandler):
    timeout = 10  # seconds to wait for the client to send; a slower read is dropped

    def reply(self, status):
        self.send_response(status)
        self.send_header("Content-Length", "0")
        self.end_headers()

    def do_POST(self):
        try:
            length = int(self.headers.get("Content-Length", ""))
        except ValueError:
            return self.reply(411)
        if length < 0 or length > MAX_BODY_BYTES:
            return self.reply(413)
        try:
            body = self.rfile.read(length)  # the raw bytes, before any JSON decoding
        except OSError:  # the read timed out or the client left: close without answering
            self.close_connection = True
            return

        timestamp = self.headers.get("X-SWH-Timestamp")
        signature = self.headers.get("X-SWH-Signature")
        if not verify(body, timestamp, signature, SECRET):
            return self.reply(401)

        # Decode only after the signature is valid.
        try:
            event = json.loads(body)
            delivery_id = event["delivery_id"]
            if not isinstance(event["event"], str) or not isinstance(delivery_id, str):
                raise ValueError
        except (ValueError, KeyError, TypeError):
            return self.reply(400)

        repeated = False
        db = sqlite3.connect(DATABASE)
        try:
            with db:  # one transaction: the delivery ID and your own changes commit together
                db.execute("CREATE TABLE IF NOT EXISTS seen (delivery_id TEXT PRIMARY KEY, seen_at INTEGER NOT NULL)")
                db.execute("DELETE FROM seen WHERE seen_at < ?", (int(time.time()) - SEEN_KEEP_SECONDS,))
                # The plugin delivers at least once. A repeated delivery has the same ID.
                # Only this insert decides whether it is a repeat: no row inserted means seen before.
                inserted = db.execute(
                    "INSERT OR IGNORE INTO seen (delivery_id, seen_at) VALUES (?, ?)", (delivery_id, int(time.time()))
                )
                if inserted.rowcount == 0:
                    repeated = True
                else:
                    handle_event(event, db)  # any error here, including one of your own, rolls everything back
        except Exception:
            # The ID is not recorded, so the retry is handled. The plugin tries again after
            # 1 minute, then 5, 30 minutes, 2 hours and 6 hours.
            return self.reply(500)
        finally:
            db.close()
        self.reply(200 if repeated else 204)

    def do_GET(self):
        self.reply(405)

    def log_message(self, format, *args):
        pass  # the default log line holds the client address; log what you need yourself


if __name__ == "__main__":
    if not SECRET or not DATABASE:
        sys.stderr.write("Set SWH_WEBHOOK_SECRET and SWH_DEDUP_DB.\n")
        sys.exit(2)
    ThreadingHTTPServer(("127.0.0.1", PORT), Receiver).serve_forever()
```

---

## Event catalog

Eight events can be subscribed to. A ninth, `ping`, is the test event. Closing a ticket sends two events, `ticket.status_changed` and `ticket.closed`, and each has its own delivery ID. The same is true for a re-open.

| Event | Sent when | Extra fields |
|---|---|---|
| `ticket.created` | A ticket is created: from the public form, in wp-admin or through the REST API. | |
| `ticket.replied` | A client or staff member adds a reply that is not an internal note. Replies by email, through the portal, in the inbox drawer and through the REST API all count. | `data.reply` |
| `ticket.status_changed` | The status changes to another status. | `changes.status` with `from` and `to` |
| `ticket.assigned` | The assignee changes, including when it is cleared. `null` means nobody. | `changes.assignee` with `from` and `to` (user IDs) |
| `ticket.closed` | The status moves from a non-closed status to a closed one. | |
| `ticket.reopened` | The status moves from a closed status to a non-closed one. | |
| `sla.breached` | The hourly SLA check marks a ticket as breached, the first time only. | |
| `csat.submitted` | A client rates a closed ticket. | The rating is in `data.csat.score`. |
| `ping` | An admin saves a webhook or chooses **Test**. | `data` has `site_url`, `plugin_version` and `message`. |

The samples below are built by the plugin's own payload code from invented people on `example.com`, and a test keeps them current. Delivery IDs, times and ticket data are made up, and the `links` use `example.com` where yours use your site. Samples are indented here; the real body has no spaces or line breaks.

### `ticket.created`

Sent once for each new ticket.

<!-- sample:ticket.created -->
```json
{
    "version": "1",
    "event": "ticket.created",
    "delivery_id": "0b8f2d1c-5e3a-4c7b-9a61-2f4d8e6b7c10",
    "timestamp": 1765980000,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "Open",
        "priority": "Medium",
        "assignee": {
            "id": null,
            "display_name": null
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 1,
        "sla": {
            "due_at": 1766008800,
            "breached": false
        },
        "csat": {
            "score": null,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1765980000,
        "first_response_at": null,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        }
    }
}
```

### `ticket.replied`

A staff reply. `data.reply.author.type` is `staff` here and `client` for a client reply.

<!-- sample:ticket.replied -->
```json
{
    "version": "1",
    "event": "ticket.replied",
    "delivery_id": "3c9a7e52-1b04-4d86-a2f3-6e5d9c8b0a41",
    "timestamp": 1765981200,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "Open",
        "priority": "Medium",
        "assignee": {
            "id": null,
            "display_name": null
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 1,
        "sla": {
            "due_at": 1766008800,
            "breached": false
        },
        "csat": {
            "score": null,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1765981200,
        "first_response_at": 1765981200,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        },
        "reply": {
            "id": 900,
            "body": "I have restarted the print server. Can you try again?",
            "author": {
                "type": "staff",
                "id": 7,
                "display_name": "Sam Rivera",
                "email": "sam.rivera@example.com"
            },
            "is_internal_note": false,
            "created_at": 1765981200,
            "attachments": [],
            "links": {
                "self": "https://example.com/wp-json/swh/v1/tickets/42/replies/900",
                "ticket": "https://example.com/wp-json/swh/v1/tickets/42"
            }
        }
    }
}
```

### `ticket.status_changed`

`changes.status` has the old and the new label.

<!-- sample:ticket.status_changed -->
```json
{
    "version": "1",
    "event": "ticket.status_changed",
    "delivery_id": "7d1e4b90-8a2c-4f35-b6d7-0c3a5e9f1b82",
    "timestamp": 1765981300,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "In Progress",
        "priority": "Medium",
        "assignee": {
            "id": null,
            "display_name": null
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 3,
        "sla": {
            "due_at": 1766008800,
            "breached": false
        },
        "csat": {
            "score": null,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1765981300,
        "first_response_at": 1765981200,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        }
    },
    "changes": {
        "status": {
            "from": "Open",
            "to": "In Progress"
        }
    }
}
```

### `ticket.assigned`

`changes.assignee` holds user IDs. `null` means nobody: here the ticket was unassigned before.

<!-- sample:ticket.assigned -->
```json
{
    "version": "1",
    "event": "ticket.assigned",
    "delivery_id": "a52f6c08-3d7e-4b19-8e40-9f1c2d3b4a65",
    "timestamp": 1765981260,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "Open",
        "priority": "Medium",
        "assignee": {
            "id": 7,
            "display_name": "Sam Rivera"
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 2,
        "sla": {
            "due_at": 1766008800,
            "breached": false
        },
        "csat": {
            "score": null,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1765981260,
        "first_response_at": null,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        }
    },
    "changes": {
        "assignee": {
            "from": null,
            "to": 7
        }
    }
}
```

### `ticket.closed`

Sent together with a `ticket.status_changed` event. It has no `changes`.

<!-- sample:ticket.closed -->
```json
{
    "version": "1",
    "event": "ticket.closed",
    "delivery_id": "e4b8a1d3-6c52-4f07-9d2e-1a7b3c5f8e96",
    "timestamp": 1765990000,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "Closed",
        "priority": "Medium",
        "assignee": {
            "id": null,
            "display_name": null
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 6,
        "sla": {
            "due_at": 1766008800,
            "breached": false
        },
        "csat": {
            "score": null,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1765990000,
        "first_response_at": 1765981200,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        }
    }
}
```

### `ticket.reopened`

Sent together with a `ticket.status_changed` event. It has no `changes`.

<!-- sample:ticket.reopened -->
```json
{
    "version": "1",
    "event": "ticket.reopened",
    "delivery_id": "1f6d3a7b-9e04-4c28-b5a1-8d2e7f4c0b53",
    "timestamp": 1765995000,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "Open",
        "priority": "Medium",
        "assignee": {
            "id": null,
            "display_name": null
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 7,
        "sla": {
            "due_at": 1766008800,
            "breached": false
        },
        "csat": {
            "score": null,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1765995000,
        "first_response_at": 1765981200,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        }
    }
}
```

### `sla.breached`

`data.sla.breached` is `true`.

<!-- sample:sla.breached -->
```json
{
    "version": "1",
    "event": "sla.breached",
    "delivery_id": "58c2e9f4-0b7a-4d13-a6e8-3b5d1c7f9a24",
    "timestamp": 1766008800,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "Open",
        "priority": "Medium",
        "assignee": {
            "id": null,
            "display_name": null
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 2,
        "sla": {
            "due_at": 1766008800,
            "breached": true
        },
        "csat": {
            "score": null,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1766008800,
        "first_response_at": null,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        }
    }
}
```

### `csat.submitted`

The rating is `data.csat.score`, from 1 to 5.

<!-- sample:csat.submitted -->
```json
{
    "version": "1",
    "event": "csat.submitted",
    "delivery_id": "b9d4f1a6-2e83-4c70-8b5a-6f0e3d7c1a98",
    "timestamp": 1765991000,
    "data": {
        "id": 42,
        "subject": "Printer on floor 2 is offline",
        "status": "Closed",
        "priority": "Medium",
        "assignee": {
            "id": null,
            "display_name": null
        },
        "requester": {
            "email": "jordan.lee@example.com",
            "name": "Jordan Lee"
        },
        "category": {
            "id": null,
            "name": null,
            "slug": null
        },
        "version": 6,
        "sla": {
            "due_at": 1766008800,
            "breached": false
        },
        "csat": {
            "score": 5,
            "comment": null
        },
        "created_at": 1765980000,
        "updated_at": 1765991000,
        "first_response_at": 1765981200,
        "links": {
            "self": "https://example.com/wp-json/swh/v1/tickets/42",
            "replies": "https://example.com/wp-json/swh/v1/tickets/42/replies"
        }
    }
}
```

### `ping`

The test event. `data` is not a ticket. `X-SWH-Event` is `ping`.

<!-- sample:ping -->
```json
{
    "version": "1",
    "event": "ping",
    "delivery_id": "c6e0b3d8-4f19-4a52-9c7d-2b8a5e1f3d07",
    "timestamp": 1765980000,
    "data": {
        "site_url": "https://helpdesk.example.com",
        "plugin_version": "4.2.0",
        "message": "Test delivery from Simple WP Helpdesk"
    }
}
```


---

## Retry semantics

**Delivery is at least once.** The plugin sends the request, then saves the result. If PHP stops between the two, for example when the server restarts, the plugin cannot know that the receiver got the request. After about 5 minutes it sends it again, with the same `X-SWH-Delivery-ID`. So your service **must** drop a delivery ID it has already handled. The receivers above do this.

**A result that cannot be stored.** If the receiver answered 2xx but the site database cannot store the result, the delivery stays claimed. After the 5-minute stale window it is sent again with the same delivery ID, so drop repeats by ID. When the attempt limit or 3 days is reached, it ends as `interrupted` and counts toward auto-pause.

**Drafts.** A ticket that is first saved as a draft in wp-admin sends `ticket.created` at that first save, not when you publish it.

**Deactivating the plugin.** Deliveries that are still queued when the plugin is deactivated are not lost. They are sent after the plugin is activated again, so a delivery can arrive long after the event that caused it. Use `timestamp` to tell how old it is.

**Order is not guaranteed.** Events are sent as they become due, and a retry can arrive after events that happened later. Do not assume that `ticket.created` arrives before `ticket.replied`. Use `data.version`, then `data.updated_at`, to decide which copy of the ticket is newer, and keep that newer copy. Do not use the body `timestamp` for this: it is the time of the event, and the ticket data is read a moment later. Never drop a `ticket.replied` event because its `version` is lower than one you have: a reply that arrives late is still a reply. Use the delivery ID to find repeats. Changes to SLA or satisfaction (CSAT) data do not raise `version`, and the times are in whole seconds. Two events can therefore be equal in both values. If that matters to you, read the current ticket with `GET /wp-json/swh/v1/tickets/<id>`, authenticated with an [API key](../api-keys); see the [API Reference](../api-reference).

**What your answer means.**

| Your answer | What the plugin does |
|---|---|
| 2xx | The delivery is done. The response body is ignored. |
| 429, 5xx | Tries again later, see the schedule below. |
| No answer within 10 seconds, a refused connection, a failed TLS handshake or a DNS failure | Tries again later. |
| Any other status: 3xx, 400, 401, 403, 404, 408 and so on | Final. The delivery is marked failed and is **not** retried. |

**Schedule.** The first attempt is made by the next scheduled run, which can take up to a minute. After a failure that can be retried, the plugin waits 1 minute, then 5 minutes, 30 minutes, 2 hours and 6 hours. That is six attempts in about 8.6 hours. After the sixth failure the delivery is marked failed.

| Attempt | Wait after a retryable failure |
|---|---|
| 1 | 1 minute |
| 2 | 5 minutes |
| 3 | 30 minutes |
| 4 | 2 hours |
| 5 | 6 hours |
| 6 | none: the delivery fails |

**What changes between attempts.** The body and the delivery ID stay the same. The `X-SWH-Timestamp` and the signature are new on every attempt, so your 5-minute check works for retries. The secret is read again for each attempt. If an admin chooses **New secret** while a delivery is waiting, the next attempt uses the new secret, and a receiver that still has the old one rejects it. Change the secret on your side first if you can accept both for a short time.

**Resend.** An admin can resend a finished delivery from the delivery log. The copy has the same body except for a **new** delivery ID, so your duplicate check will not drop it.

**Store before you answer.** Save the event, or put it on a queue, before you send the 2xx. The plugin does not send it again after a 2xx, so work that was only in memory is lost if your process stops.

**Timing.** Answer within 5 seconds. A receiver that takes 5 seconds or more is marked slow, and the plugin sends to other webhooks first, so your deliveries may wait. The hard limit is 10 seconds. At that point the plugin gives up on the attempt and tries again later. Answer with a 2xx status first and do slow work afterwards, in a queue or a background job.

**Redirects are not followed.** A 301 or 302 answer is final, and the delivery fails. Give the plugin the final URL.

**Failing webhooks are paused.** After 20 failed deliveries in a row, by default, the plugin pauses the webhook and drops what was waiting. The limit can be changed in the settings. A test never counts. `swh_webhook_failed` reports one delivery, not the health of the endpoint: a later delivery can succeed. It does not fire for a delivery failed because its webhook was paused, including one paused while the request was in flight. An admin resumes the webhook once the receiver works. Events stored before the resume are never sent after it. (If the plugin cannot read the time of the resume when it checks, it does not fail the delivery.)

**The site needs cron.** Deliveries are sent by WordPress cron, once a minute. WordPress cron runs only when somebody visits the site. On a quiet site, webhooks wait until the next visit, and with `DISABLE_WP_CRON` they are never sent. The site owner should add a system cron job:

```bash
* * * * * curl -s "https://yoursite.com/wp-cron.php?doing_wp_cron" > /dev/null
```

See [Troubleshooting](../troubleshooting#outbound-webhooks-arrive-late-or-not-at-all) for the WP-CLI variant and how to check.

**Where the site's own limits are.**

- The plugin needs the PHP cURL extension. Without it, nothing is sent.
- A proxy that is set only through environment variables such as `HTTPS_PROXY` is ignored. A proxy set in WordPress (`WP_PROXY_HOST`) is used.
- Events are stored at the end of the request that caused them. If PHP stops with a fatal error before that, the webhooks of that request are lost.
- Only a public HTTPS address is allowed, and the plugin checks it again before every attempt. Private and loopback addresses are refused, with two exceptions. **While `WP_DEBUG` is on**, `http://localhost` and `http://127.0.0.1` (any port) are accepted. Site code can also allow exact host names with the `swh_webhook_allowed_hosts` filter ([Hooks Reference](../hooks#swh_webhook_allowed_hosts)).
- At most 1,000 deliveries wait across the site. Beyond that, a webhook that already has its equal share of them waiting (1,000 divided by the number of webhooks, at least 1) gets its new events stored as **failed** with the reason `queue_full`, and `swh_webhook_failed` fires. They are not sent and not retried; after the receiver works again, an admin can resend them from the log. Other webhooks keep queuing. This usually means that cron does not run or that your receiver is down.
- A factory reset, and uninstalling with **Delete all Plugin Data when uninstalled**, delete every webhook and delivery. Deleting a ticket deletes its deliveries. If the site database fails while a delivery is stored or deleted, nothing is sent from a half-stored delivery, and a delivery of a deleted ticket that was left behind is deleted instead of sent. A factory reset or uninstall checks that every webhook option and delivery is gone: if some are left it stops and says so (the factory reset shows the "deletion stopped" notice; the uninstall keeps the plugin), and you run it again. When you delete a webhook and part of its delivery log cannot be removed, the webhook is deleted and the screen warns you; those entries stay until a factory reset. When you pause a webhook and some queued deliveries cannot be marked failed at once, it is paused and the next run (within a minute) fails them.
- The plugin stores each delivery, with its body, in the site's database. It keeps the newest 100 finished deliveries of each webhook and deletes older ones. Deliveries that are still waiting are kept.

**Changing the URL.** Saving a new URL resets the failure count. An auto-pause stays until you resume. A request that is still on its way to the old URL when you save is not counted, whatever it returns.

---

## Common pitfalls

**Using a re-encoded body instead of the raw body.** The most common mistake. The signature covers the bytes that the plugin sent. If you decode the JSON and encode it again, spacing, key order, number format and Unicode escapes can change, and the signature no longer matches. Take the bytes first, check them, and parse afterwards. Keep the parsed copy for your logic, not for verification.

| Language | Raw bytes | Do not use for verification |
|---|---|---|
| PHP | `file_get_contents('php://input')` | `json_encode(json_decode(...))`, `$_POST` |
| Node.js | The `Buffer` from `req`, or `express.raw()` | `JSON.stringify(req.body)` |
| Python | `request.get_data()`, `self.rfile.read(n)` | `json.dumps(request.json)` |

**Middleware that changes the body.** A body parser, a framework that reads the stream before your handler, a security filter that trims whitespace, or a proxy that rewrites the body all break the signature. Mount the webhook route before the JSON middleware, or give it a raw-body parser. If a request fails only in production, compare the bytes your code sees with a capture from the receiving server.

**Trailing slashes and other redirects.** The plugin does not follow redirects, and a 3xx answer is final. If your framework answers `/hooks/swh` with a 301 to `/hooks/swh/`, or redirects HTTP to HTTPS or `example.com` to `www.example.com`, every delivery fails. Enter in the plugin the exact URL that answers with 2xx. Test it with `curl -i -X POST`.

**Reading the time from the body.** The `timestamp` field in the body is when the event happened. The header `X-SWH-Timestamp` is when the attempt was signed. Check the replay window against the header. A retry after 2 hours has a header from just now and a body time from 2 hours ago.

**Comparing signatures with `==`.** Use a constant-time function, as in the examples. Check the length and the format first, so that a signature of the wrong length is rejected and does not raise an error.

**Trusting an unchecked body.** Do not parse, log or act on the body before the signature is valid. Cap the size you read, as the receivers do. The 1 MiB limit is the examples' choice, not the plugin's: pick one that fits your events. Do not log the secret or the whole body; both hold sensitive data.

**Changing the secret in the wrong order.** A new secret applies at once, also to deliveries that wait for a retry. See [Retry semantics](#retry-semantics).

**Whitespace in the secret.** Copy the secret exactly. A trailing newline from a file or a `.env` editor makes every signature wrong.

**Treating two events as one.** A close is `ticket.status_changed` plus `ticket.closed`. Pick one, or handle both and keep your handler idempotent.

**Doing slow work before you answer.** Anything over 5 seconds gets the webhook marked slow. Anything over 10 seconds is a failed attempt, the plugin tries again, and you get the same delivery again.

**Refusing valid requests with a 4xx.** A 4xx answer, other than 429, is final. If a bug in your receiver answers 400 or 404 for good requests, the deliveries fail, and the webhook can be auto-paused after 20 in a row. Answer 500 or 503 for your own temporary problems. After you fix the bug, the admin can resend the failed deliveries from the log.

**Skipping HTTPS.** Always serve the receiver over HTTPS with a valid certificate. The plugin verifies the certificate on every attempt and does not accept a plain `http://` URL, except for a host that site code has allowed.

---

## Hosting notes

With a read-replica plugin (HyperDB, LudicrousDB), a save right after another save can answer “Could not save the webhook”; saving again works. Send reads of `swh_webhook_*` options to the primary database to avoid it.

With a persistent object cache (Redis, Memcached), the plugin reads the webhook list from the database whenever it decides something, so a cached copy never causes a delivery to a deleted or paused webhook.

---

## See also

- [Configuration: Outbound webhooks](../configuration#outbound-webhooks): add a webhook, send a test, read the delivery log.
- [Hooks Reference](../hooks): `swh_webhook_failed` and `swh_webhook_allowed_hosts`.
- [Troubleshooting](../troubleshooting#outbound-webhooks-arrive-late-or-not-at-all): late or missing deliveries, system cron.
- [Security](../security): how the plugin protects the webhook URL and the secret.
