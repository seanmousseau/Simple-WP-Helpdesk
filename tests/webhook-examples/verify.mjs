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
