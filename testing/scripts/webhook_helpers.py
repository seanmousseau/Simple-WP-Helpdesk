"""
Helpers for the outbound-webhook Playwright sections (83-86).

The mock receiver is a container of the Docker test stack (`docker/webhook-receiver/`).
Tests control it over HTTP on the published port. WordPress reaches it only as
`http://webhook-receiver:8090/hook`: a test-only mu-plugin exempts that one host name
through `swh_webhook_allowed_hosts`, so 127.0.0.1 and private addresses stay blocked.

Delivery is driven through WP-CLI, never by sleeping:

  make_due(wpcli)      moves every queued delivery to "now", so no test waits for a retry delay.
  run_dispatch(wpcli)  runs the cron handler once, as WP-Cron would.

Claiming a delivery is one conditional database update, so a background WP-Cron run
that happens to overlap cannot send an attempt twice. Callers wait for a condition
(`wait_until`) and assert on what the receiver recorded, not on timing.

Functions take the `wpcli(cmd)` helper of test_helpdesk_pw.py as an argument, to avoid a
circular import (the same pattern as wp_cli_helpers.py).
"""
from __future__ import annotations

import base64
import hashlib
import hmac
import json
import os
import re
import time
import urllib.error
import urllib.request
from typing import Callable, Iterable, Optional

from wp_cli_helpers import _php_str

RECEIVER_URL = os.environ.get("WEBHOOK_RECEIVER_URL", "http://127.0.0.1:8090").rstrip("/")
RECEIVER_HOST = "webhook-receiver"
# The address WordPress uses. Plain HTTP on port 8090: allowed only because of the mu-plugin.
RECEIVER_TARGET = f"http://{RECEIVER_HOST}:8090/hook"

_UUID = re.compile(r"\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\Z")


def is_uuid(value: str) -> bool:
    return bool(_UUID.match(value or ""))


# ── Receiver ──────────────────────────────────────────────────────────────────

def _call(method: str, path: str, payload=None, timeout: float = 5.0) -> bytes:
    data = None if payload is None else json.dumps(payload).encode()
    req = urllib.request.Request(RECEIVER_URL + path, data=data, method=method)
    if data is not None:
        req.add_header("Content-Type", "application/json")
    with urllib.request.urlopen(req, timeout=timeout) as resp:  # nosemgrep -- local test receiver, not user-controlled
        return resp.read()


def receiver_reachable() -> bool:
    try:
        _call("GET", "/control/requests", timeout=3)
        return True
    except (urllib.error.URLError, OSError, ValueError):
        return False


def reset_receiver() -> None:
    """Forget every recorded request and the script."""
    _call("POST", "/control/reset", {})


def script_responses(codes: Iterable) -> None:
    """Queue the answers for the next POST /hook calls: ints, or {"code": 302, "location": "/x"}."""
    _call("POST", "/control/script", list(codes))


def received(path: Optional[str] = None) -> list:
    """Every recorded request, oldest first. Each has method, path, headers (lower-case keys), body (bytes)."""
    rows = json.loads(_call("GET", "/control/requests"))
    out = []
    for row in rows:
        row["body"] = base64.b64decode(row.get("body_b64", ""))
        if path is None or row["path"] == path:
            out.append(row)
    return out


def wait_until(condition: Callable[[], bool], timeout: float = 30.0, interval: float = 0.5) -> bool:
    """Poll a condition. Returns whether it became true before the deadline."""
    deadline = time.time() + timeout
    while True:
        if condition():
            return True
        if time.time() >= deadline:
            return False
        time.sleep(interval)


# ── Signature, checked here and not by plugin code ───────────────────────────

def expected_signature(secret: str, timestamp: str, body: bytes) -> str:
    """`sha256=` plus HMAC-SHA256 of "<X-SWH-Timestamp>.<raw body>", as documented."""
    mac = hmac.new(secret.encode(), timestamp.encode() + b"." + body, hashlib.sha256)
    return "sha256=" + mac.hexdigest()


def signature_ok(request: dict, secret: str) -> bool:
    headers = request["headers"]
    got = headers.get("x-swh-signature", "")
    want = expected_signature(secret, headers.get("x-swh-timestamp", ""), request["body"])
    return hmac.compare_digest(got, want)


# ── Cron, through WP-CLI ──────────────────────────────────────────────────────

# PHP passed to `wp eval '...'`: the shell quoting is single quotes, so the PHP uses double quotes only.
_MAKE_DUE_PHP = (
    '$ids = get_posts(array("post_type"=>"swh_webhook_delivery","post_status"=>"swh_queued",'
    '"numberposts"=>-1,"fields"=>"ids")); '
    'foreach ($ids as $id) { update_post_meta($id, "_swh_webhook_next_attempt_at", time() - 1); } '
    'wp_cache_flush(); echo count($ids);'
)


def make_due(wpcli) -> int:
    """Move every queued delivery to now, so a retry does not wait for its real delay. Returns how many."""
    out = wpcli(f"eval '{_MAKE_DUE_PHP}'")
    try:
        return int(out.strip().splitlines()[-1])
    except (ValueError, IndexError):
        return -1


def run_dispatch(wpcli) -> None:
    """Run the delivery cron handler once."""
    wpcli("eval '\\SWH\\Webhooks\\Dispatcher::run();'")


def dispatch_until(wpcli, condition: Callable[[], bool], timeout: float = 40.0, make_due_first: bool = True) -> bool:
    """Make queued deliveries due and dispatch, repeating until a condition on the receiver holds."""
    deadline = time.time() + timeout
    while True:
        if make_due_first:
            make_due(wpcli)
        run_dispatch(wpcli)
        if condition():
            return True
        if time.time() >= deadline:
            return False


# ── Subscriptions and deliveries, through WP-CLI ─────────────────────────────

def _json_out(out: str):
    for line in reversed(out.strip().splitlines()):
        line = line.strip()
        if line.startswith(("{", "[")):
            try:
                return json.loads(line)
            except ValueError:
                continue
    return None


def _eval(wpcli, php: str) -> str:
    """Run PHP with `wp eval`. The shell quoting is single quotes, so `php` must use double quotes only."""
    assert "'" not in php, "single quote in PHP would break the shell quoting"
    return wpcli(f"eval '{php}'")


def create_subscription(wpcli, label: str, events: list, url: str = RECEIVER_TARGET) -> Optional[dict]:
    """Create an enabled webhook. Returns {"id", "secret"}, or None. The secret stays in memory."""
    ev = base64.b64encode(json.dumps(events).encode()).decode()
    php = (
        f'$r = \\SWH\\Webhooks\\Subscriptions::create({_php_str(label)}, {_php_str(url)}, '
        f'json_decode(base64_decode("{ev}"), true), true); '
        '\\SWH\\Webhooks\\Dispatcher::sync_schedule(); '
        'echo json_encode(array("id"=>$r["subscription"]["id"],"secret"=>$r["secret"]));'
    )
    return _json_out(_eval(wpcli, php))


def delete_subscriptions(wpcli, label_prefix: str) -> None:
    """Delete every webhook whose label starts with the prefix, and its deliveries."""
    php = (
        f'$p = {_php_str(label_prefix)}; '
        'foreach (\\SWH\\Webhooks\\Subscriptions::all(true) as $s) { '
        'if (strpos($s["label"], $p) === 0) { '
        '\\SWH\\Webhooks\\Subscriptions::delete($s["id"]); '
        '\\SWH\\Webhooks\\Deliveries::delete_for_subscription($s["id"]); } } '
        '\\SWH\\Webhooks\\Dispatcher::sync_schedule();'
    )
    _eval(wpcli, php)


def _last_int(out: str) -> int:
    lines = out.strip().splitlines()
    return int(lines[-1]) if lines and lines[-1].strip().lstrip("-").isdigit() else -1


def count_subscriptions(wpcli, label_prefix: str = "") -> int:
    php = (
        f'$p = {_php_str(label_prefix)}; $n = 0; '
        'foreach (\\SWH\\Webhooks\\Subscriptions::all(true) as $s) { if (strpos($s["label"], $p) === 0) { $n++; } } '
        'echo $n;'
    )
    return _last_int(_eval(wpcli, php))


def subscription_state(wpcli, sub_id: str) -> Optional[dict]:
    """{"label", "enabled"} as stored, or None when the webhook does not exist."""
    php = (
        f'$s = \\SWH\\Webhooks\\Subscriptions::find({_php_str(sub_id)}, true); '
        'echo json_encode($s ? array("label"=>$s["label"],"enabled"=>(bool)$s["enabled"]) : null);'
    )
    out = _eval(wpcli, php).strip().splitlines()
    try:
        return json.loads(out[-1]) if out else None
    except ValueError:
        return None


def deliveries(wpcli, sub_id: str) -> list:
    """Stored deliveries of a webhook, newest first, without the body."""
    php = f'echo json_encode(\\SWH\\Webhooks\\Deliveries::for_subscription({_php_str(sub_id)}, 100));'
    return _json_out(_eval(wpcli, php)) or []


def count_delivery_posts(wpcli, sub_id: str = "") -> int:
    """How many delivery records exist (for one webhook, or all)."""
    php = (
        'global $wpdb; '
        f'$sid = {_php_str(sub_id)}; '
        'if ($sid === "") { $n = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type=\\"swh_webhook_delivery\\""); } '
        'else { $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key=\\"_swh_webhook_subscription_id\\" AND meta_value=%s", $sid)); } '
        'echo (int) $n;'
    )
    return _last_int(_eval(wpcli, php))
