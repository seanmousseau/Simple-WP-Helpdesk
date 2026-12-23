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

The URL must be https://, except for localhost and 127.0.0.1 (for tests).

A message without exactly one From header holding exactly one address, written
plainly (no group, no encoded word in the address), is not sent.

Exit status: 0 when the webhook answered HTTP 200 (the answer may still be
{"success": false}, which a retry would not change) or the message was refused for
its From header, 75 (EX_TEMPFAIL) otherwise, so that a mail server that queues on
75 tries again later. {"success": false, "error": "comment_insert_failed"} and a
200 that is not the webhook's JSON also give 75: nearly always nothing was saved.
In rare cases the reply was saved and a retry posts it twice: a plugin printed
text after the save (issue #705), or the reply could not be removed after its
files failed to link (issue #703).
"""

import base64
import json
import os
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from email.errors import InvalidHeaderDefect
from email.parser import BytesParser
from email.policy import EmailPolicy
from email.utils import getaddresses

TIMEOUT = 60
TEMPFAIL = 75
SETTINGS = ("SWH_WEBHOOK_URL", "SWH_WEBHOOK_SECRET", "SWH_WEBHOOK_LOG")


class Policy(EmailPolicy):
    """The default policy, but one header that cannot be decoded does not stop the message."""

    def header_fetch_parse(self, name, value):
        try:
            return super().header_fetch_parse(name, value)
        except UnicodeError:
            # The parser raises on half a surrogate pair. A sender it cannot read is refused.
            if name.lower() == "from":
                raise
            # Any other header is read with its encoded words and character sets left as written.
            return super().header_fetch_parse(name, value.replace("=?", "=_").replace("*=", "="))


POLICY = Policy()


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
        value = os.environ.get(key, "").strip()
        if value:
            settings[key] = value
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
                    "filename": readable(name),
                    "content_type": part.get_content_type(),
                    "content": base64.b64encode(data).decode("ascii"),
                }
            )
    return found


def readable(text):
    """Raw 8-bit header bytes as text: UTF-8, or Latin-1 when they are not UTF-8."""
    try:
        data = text.encode("utf-8", "surrogateescape")
    except UnicodeEncodeError:  # Half a surrogate pair, which UTF-8 cannot carry.
        return text.encode("utf-8", "replace").decode("utf-8")
    try:
        return data.decode("utf-8")
    except UnicodeDecodeError:
        return data.decode("latin-1")


def sender_of(message):
    """'"Name" <address>' from the only From address, or None when there is not exactly one.

    The raw header is never sent: a display name can hold another address.
    """
    try:
        headers = message.get_all("From", [])
        if len(headers) != 1 or len(headers[0].addresses) != 1:
            return None
        # Raw 8-bit or dotted names are defects too, so only an unparseable address list counts.
        if any(isinstance(defect, InvalidHeaderDefect) for defect in headers[0].defects):
            return None
        if len(headers[0].groups) != 1 or headers[0].groups[0].display_name is not None:
            return None
        address = headers[0].addresses[0]
        spec = address.addr_spec
        # The undecoded header must give the same address: an encoded word can stand for one.
        raw = [value for key, value in message.raw_items() if key.lower() == "from"]
        written = getaddresses([raw[0].replace("\r", "").replace("\n", "")])
        if len(written) != 1 or "=?" in written[0][1] or written[0][1] != spec:
            return None
        name = " ".join(readable(address.display_name).translate({ord(c): None for c in '<>"\\'}).split())
    except Exception:  # A header the parser cannot read is refused too.
        return None
    # A non-ASCII address cannot be a ticket's client address.
    if "@" not in spec or spec == "<>" or not all(ord(c) < 128 for c in spec):
        return None
    # Quoted, so that a comma or an @ in the name is not read as a second address.
    return '"%s" <%s>' % (name, spec) if name else spec


def build_payload(message, sender):
    return {
        "sender": sender,
        "subject": readable(str(message.get("Subject", ""))),
        "body-plain": readable(text_body(message)),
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


def is_allowed_url(url):
    try:
        parts = urllib.parse.urlsplit(url)
    except ValueError:
        return False
    if parts.scheme == "https":
        return bool(parts.hostname)
    return parts.scheme == "http" and parts.hostname in ("localhost", "127.0.0.1")


def is_final_answer(body):
    """True for the webhook's JSON, unless it says nothing was saved (a retry may succeed)."""
    try:
        answer = json.loads(body)
    except (ValueError, TypeError):
        return False
    return isinstance(answer, dict) and "success" in answer and answer.get("error") != "comment_insert_failed"


def main():
    default_env = os.path.join(os.path.dirname(os.path.abspath(__file__)), "webhook-notify.env")
    # Read all of stdin first: the mail server reports an error if the pipe is left unread.
    raw = sys.stdin.buffer.read()
    try:
        settings = load_settings(sys.argv[1] if len(sys.argv) > 1 else default_env)
    except (OSError, UnicodeDecodeError) as error:
        log({}, "cannot read the settings file: %s" % type(error).__name__)
        return TEMPFAIL
    url = settings.get("SWH_WEBHOOK_URL", "")
    secret = settings.get("SWH_WEBHOOK_SECRET", "")
    if not is_allowed_url(url) or not secret:
        log(settings, "not configured: set SWH_WEBHOOK_URL (https://) and SWH_WEBHOOK_SECRET")
        return TEMPFAIL
    try:
        message = BytesParser(policy=POLICY).parsebytes(raw)
        sender = sender_of(message)
        if sender is None:
            log(settings, "refused, not sent: the message needs one From header with one address")
            return 0
        payload = build_payload(message, sender)
        status, body = post(url, secret, payload)
        if status == 413 and payload["attachments"]:
            log(settings, "HTTP 413, sending again without %d attachment(s)" % len(payload["attachments"]))
            status, body = post(url, secret, without_attachments(payload))
    except Exception as error:  # Any failure must end in a temporary-failure status.
        # Only network errors are quoted: other messages can hold header values or the secret.
        detail = ": %s" % error if isinstance(error, OSError) else ""
        log(settings, "not sent: %s%s" % (type(error).__name__, detail))
        return TEMPFAIL
    log(settings, "HTTP %d %s" % (status, body[:500]))
    # A 200 that is not the webhook's JSON is a challenge or error page.
    return 0 if status == 200 and is_final_answer(body) else TEMPFAIL


if __name__ == "__main__":
    sys.exit(main())
