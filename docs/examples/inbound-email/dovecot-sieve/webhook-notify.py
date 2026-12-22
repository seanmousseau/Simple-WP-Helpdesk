#!/usr/bin/env python3
"""Reference adapter: send one email to the Simple WP Helpdesk inbound webhook.

Reads a raw RFC 5322 message on stdin and POSTs it as JSON, attachments included,
to /wp-json/swh/v1/inbound-email. Python 3.8 or later, standard library only.

Usage: webhook-notify.py [ENV_FILE] < message.eml

Settings come from ENV_FILE (default: webhook-notify.env beside this script).
An environment variable of the same name takes priority over the file:

    SWH_WEBHOOK_URL     https://example.com/wp-json/swh/v1/inbound-email
    SWH_WEBHOOK_SECRET  the Webhook Secret from the plugin settings
    SWH_WEBHOOK_LOG     optional log file; messages also go to stderr

Exit status: 0 when the webhook answered HTTP 200 (the answer may still be
{"success": false}, which a retry would not change), 75 (EX_TEMPFAIL) otherwise,
so that a mail server that queues on 75 tries again later.
"""

import base64
import json
import os
import sys
import time
import urllib.error
import urllib.request
from email import policy
from email.parser import BytesParser

TIMEOUT = 60
TEMPFAIL = 75
SETTINGS = ("SWH_WEBHOOK_URL", "SWH_WEBHOOK_SECRET", "SWH_WEBHOOK_LOG")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """A followed redirect would drop the body and pass the secret to the new address."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def load_settings(path):
    settings = {}
    try:
        with open(path, encoding="utf-8") as handle:
            for line in handle:
                key, sep, value = line.strip().partition("=")
                if sep and not key.startswith("#"):
                    settings[key.strip()] = value.strip().strip("\"'")
    except FileNotFoundError:
        pass
    for key in SETTINGS:
        if os.environ.get(key):
            settings[key] = os.environ[key]
    return settings


def log(settings, text):
    line = "swh-inbound: " + " ".join(text.split())
    print(line, file=sys.stderr)
    path = settings.get("SWH_WEBHOOK_LOG")
    if path:
        try:
            with open(path, "a", encoding="utf-8") as handle:
                handle.write(time.strftime("%Y-%m-%dT%H:%M:%S%z ") + line + "\n")
        except OSError as error:
            print("swh-inbound: cannot write the log file: %s" % error, file=sys.stderr)


def text_body(message):
    """The plain-text body. An HTML-only email has none."""
    part = message.get_body(preferencelist=("plain",))
    if part is None:
        return ""
    try:
        return part.get_content()
    except (LookupError, ValueError):  # Unknown or wrong charset.
        return (part.get_payload(decode=True) or b"").decode("utf-8", "replace")


def attachments(message):
    """Every part with a file name and content, inline images included."""
    found = []
    for part in message.walk():
        name = part.get_filename()
        if not name:
            continue
        if part.get_content_type() == "message/rfc822":
            data = part.get_payload(0).as_bytes()
        else:
            data = part.get_payload(decode=True)
        if data:
            found.append(
                {
                    "filename": name,
                    "content_type": part.get_content_type(),
                    "content": base64.b64encode(data).decode("ascii"),
                }
            )
    return found


def build_payload(raw):
    message = BytesParser(policy=policy.default).parsebytes(raw)
    return {
        "sender": str(message.get("From", "")),
        "subject": str(message.get("Subject", "")),
        "body-plain": text_body(message),
        "attachments": attachments(message),
    }


def without_attachments(payload):
    """The same email as text, naming the files that are left out."""
    names = ["- " + " ".join(item["filename"].split()) for item in payload["attachments"]]
    note = "\n".join(["[Attachments not sent, because the email was too large for the server:]"] + names)
    smaller = dict(payload, attachments=[])
    smaller["body-plain"] = (payload["body-plain"].rstrip() + "\n\n" + note).lstrip()
    return smaller


def post(url, secret, payload):
    """Returns (HTTP status, start of the response body)."""
    request = urllib.request.Request(
        url,
        data=json.dumps(payload).encode("utf-8"),
        headers={
            "Authorization": "Bearer " + secret,
            "Content-Type": "application/json",
            # Some firewalls and CDNs refuse the default Python user agent.
            "User-Agent": "swh-inbound-adapter/1.0",
        },
        method="POST",
    )
    try:
        with urllib.request.build_opener(NoRedirect).open(request, timeout=TIMEOUT) as response:
            return response.status, response.read(2000).decode("utf-8", "replace")
    except urllib.error.HTTPError as error:
        return error.code, error.read(2000).decode("utf-8", "replace")


def is_webhook_answer(body):
    try:
        return "success" in json.loads(body)
    except (ValueError, TypeError):
        return False


def main():
    default_env = os.path.join(os.path.dirname(os.path.abspath(__file__)), "webhook-notify.env")
    settings = load_settings(sys.argv[1] if len(sys.argv) > 1 else default_env)
    # Read all of stdin first: the mail server reports an error if the pipe is left unread.
    raw = sys.stdin.buffer.read()
    url = settings.get("SWH_WEBHOOK_URL", "")
    secret = settings.get("SWH_WEBHOOK_SECRET", "")
    if not url.startswith(("https://", "http://")) or not secret:
        log(settings, "not configured: set SWH_WEBHOOK_URL and SWH_WEBHOOK_SECRET")
        return TEMPFAIL
    try:
        payload = build_payload(raw)
        status, body = post(url, secret, payload)
        if status == 413 and payload["attachments"]:
            log(settings, "HTTP 413, sending again without %d attachment(s)" % len(payload["attachments"]))
            status, body = post(url, secret, without_attachments(payload))
    except Exception as error:  # Any failure must end in a temporary-failure status.
        log(settings, "not sent: %s: %s" % (type(error).__name__, error))
        return TEMPFAIL
    log(settings, "HTTP %d %s" % (status, body[:500]))
    # A 200 that is not the webhook's JSON is a challenge or error page.
    return 0 if status == 200 and is_webhook_answer(body) else TEMPFAIL


if __name__ == "__main__":
    sys.exit(main())
