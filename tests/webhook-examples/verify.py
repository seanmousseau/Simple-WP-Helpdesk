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
