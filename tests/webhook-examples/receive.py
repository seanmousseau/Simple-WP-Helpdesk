# A receiver for Simple WP Helpdesk webhooks. Put it next to verify.py. Python 3.8 or later.
#
#   SWH_WEBHOOK_SECRET=swhs_... python3 receive.py
#
# It checks the signature, drops repeated deliveries and answers quickly.
# Run it behind HTTPS. A real receiver must serve the URL you give the plugin over TLS.

import json
import os
import sqlite3
import sys
import time
from http.server import BaseHTTPRequestHandler, HTTPServer

from verify import verify

MAX_BODY_BYTES = 1048576
SECRET = os.environ.get("SWH_WEBHOOK_SECRET", "")
DATABASE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "seen-deliveries.sqlite")


def handle_event(event, db):
    """Your own work goes here. Use db for your own changes, so they commit with the delivery ID."""
    print("webhook", event["event"])  # never log the body or the secret


class Receiver(BaseHTTPRequestHandler):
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
        body = self.rfile.read(length)  # the raw bytes, before any JSON decoding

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

        db = sqlite3.connect(DATABASE)
        try:
            with db:  # one transaction: the delivery ID and your own changes commit together
                db.execute("CREATE TABLE IF NOT EXISTS seen (delivery_id TEXT PRIMARY KEY, seen_at INTEGER NOT NULL)")
                # The plugin delivers at least once. A repeated delivery has the same ID.
                db.execute("INSERT INTO seen (delivery_id, seen_at) VALUES (?, ?)", (delivery_id, int(time.time())))
                handle_event(event, db)
        except sqlite3.IntegrityError:
            return self.reply(200)  # already handled
        except Exception:
            return self.reply(500)  # The plugin tries again after 1 minute, then 5, 30 minutes, 2 hours and 6 hours.
        finally:
            db.close()
        self.reply(204)

    def do_GET(self):
        self.reply(405)

    def log_message(self, format, *args):
        pass  # the default log line holds the client address; log what you need yourself


if __name__ == "__main__":
    if not SECRET:
        sys.stderr.write("Set SWH_WEBHOOK_SECRET.\n")
        sys.exit(2)
    HTTPServer(("127.0.0.1", 8000), Receiver).serve_forever()
