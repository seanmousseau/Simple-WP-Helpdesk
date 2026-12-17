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
