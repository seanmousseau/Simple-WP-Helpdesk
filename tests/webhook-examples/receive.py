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
