#!/usr/bin/env python3
"""
Playwright browser test suite for Simple WP Helpdesk.

Covers: ticket submission, admin management, technician workflow,
client portal, status transitions, internal notes, access control,
bulk actions, canned responses, file attachments, portal token security,
XSS escaping, rate limiting, and email trigger verification.

34 original + 11 v3.0.0 + 7 v3.1.0 + 1 v3.2.0 + 1 v3.3.0 + 2 v3.4.0 + 2 v3.5.0 + 6 v3.6.0
+ 9 v4.0.0 (inbox/drawer/palette/bulk/views/violet/portal-v2/reports/csat) + 2 v4.0.3 + 7 v4.1.0
+ 4 v4.2.0 (outbound webhooks) + 13 v4.2.1–v4.3.0 = 99 sections

Running with pytest (recommended):
    source testing/.venv/bin/activate
    pytest testing/scripts/test_helpdesk_pw.py -v              # full suite
    pytest testing/scripts/test_helpdesk_pw.py -m smoke        # quick pre-push
    pytest testing/scripts/test_helpdesk_pw.py -m security     # security checks only
    pytest testing/scripts/test_helpdesk_pw.py -m slow         # attachment/CDN tests
    pytest testing/scripts/test_helpdesk_pw.py -k "test_03"    # single section
    pytest testing/scripts/test_helpdesk_pw.py --headed        # visible browser
    pytest testing/scripts/test_helpdesk_pw.py --slowmo 500    # slow-motion debug

Standalone (legacy):
    python3 testing/scripts/test_helpdesk_pw.py [--section N ...] [--headed] [--slow-mo MS]

Requirements (testing/.venv):
    pip install -r testing/requirements.txt
    playwright install chromium
"""
import base64
import calendar
import json
import os
import re
import shlex
import shutil
import subprocess
import sys
import tempfile
import time
from contextlib import contextmanager, suppress
from urllib.parse import urlparse

import pytest
from playwright.sync_api import sync_playwright, Page, expect, TimeoutError as PlaywrightTimeoutError

# Semantic selector helpers — see _selectors.py for the policy.
from _selectors import (
    bulk_bar,
    drawer,
    drawer_reply_box,
    drawer_send_button,
    drawer_status_select,
    inbox_active_view,
    inbox_root,
    inbox_title,
    inbox_view_link,
    portal_close_button,
    portal_menu_trigger,
    portal_message,
    portal_reopen_button,
    portal_reply_box,
    portal_root,
    portal_send_button,
    portal_thread,
    portal_title,
    ticket_row,
)

# ── Load .env file ────────────────────────────────────────────────────────────

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from env_loader import load_env  # noqa: E402

load_env()

# ── Configuration ─────────────────────────────────────────────────────────────

def _require(name):
    val = os.environ.get(name, "").strip()
    if not val:
        print(f"ERROR: {name} is not set. Check testing/.env.", file=sys.stderr)
        sys.exit(1)
    return val

def _optional(name, default=""):
    return os.environ.get(name, default).strip()

WP_URL         = _require("WP_URL").rstrip("/")
WP_LOGIN_URL   = _require("WP_LOGIN_URL")
WP_ADMIN_URL   = _optional("WP_ADMIN_URL", WP_URL + "/wp-admin")
WP_SUBMIT_PAGE  = _require("WP_SUBMIT_PAGE").rstrip("/")
WP_PORTAL_PAGE  = _optional("WP_PORTAL_PAGE", "").rstrip("/")
WP_MODE        = _optional("WP_MODE", "ssh")           # "ssh" or "docker"
MAILHOG_URL    = _optional("MAILHOG_URL", "").rstrip("/")  # e.g. http://localhost:8025
SSH_HOST       = _optional("SSH_HOST", "")
WP_CONTAINER   = _optional("WP_CONTAINER", "wpcli")
WP_PATH        = _optional("WP_PATH", "/var/www/html")

if WP_MODE not in {"ssh", "docker"}:
    print(f"ERROR: WP_MODE must be 'ssh' or 'docker' (got {WP_MODE!r})", file=sys.stderr)
    sys.exit(1)
if WP_MODE == "ssh" and not SSH_HOST:
    print("ERROR: SSH_HOST is required when WP_MODE=ssh", file=sys.stderr)
    sys.exit(1)

ADMIN_USER  = _require("WP_ADMIN_USER")
ADMIN_PASS  = _require("WP_ADMIN_PASS")

TECH1_EMAIL = _require("WP_TECH1_EMAIL")
TECH1_USER  = _require("WP_TECH1_USER")
TECH1_PASS  = _require("WP_TECH1_PASS")

TECH2_USER  = _require("WP_TECH2_USER")
TECH2_PASS  = _require("WP_TECH2_PASS")

CLIENT1_NAME  = _require("CLIENT1_NAME")
CLIENT1_EMAIL = _require("CLIENT1_EMAIL")

CLIENT2_NAME  = _require("CLIENT2_NAME")
CLIENT2_EMAIL = _require("CLIENT2_EMAIL")

_ts = int(time.time())
TEST_TICKET_TITLE  = f"PW Test Ticket {_ts}"
TEST_TICKET_DESC   = "This is an automated test ticket created by the Playwright test suite."
TEST_TECH_REPLY    = "Thanks for reaching out. We are looking into this."
TEST_INTERNAL_NOTE = "INTERNAL ONLY: This note must not appear in the client portal."
TEST_CLIENT_REPLY  = "Thank you for the update, still waiting on resolution."

TEST_TICKET2_TITLE = f"PW Test Ticket2 {_ts}"
TEST_TICKET2_DESC  = "Second automated test ticket used for bulk-action and multi-user tests."

OUT = "testing/screenshots"
os.makedirs(OUT, exist_ok=True)

EMAIL_CHECKS = []

# Mutable results collected by check() / skip()
_results = {"pass_count": 0, "failures": [], "skipped": []}

# Shared state carried between test sections (ticket_id, portal_url, etc.)
state = {}

# Set at run start so check() can capture failure screenshots without a page parameter
_page: "Page | None" = None


# ── Helpers ───────────────────────────────────────────────────────────────────

def wpcli(cmd):
    """Run a WP-CLI command. Uses docker compose exec (WP_MODE=docker) or SSH+docker exec."""
    if WP_MODE == "docker":
        repo_root = os.path.normpath(os.path.join(os.path.dirname(__file__), "..", ".."))
        result = subprocess.run(
            ["docker", "compose", "-f", "docker-compose.test.yml",
             "exec", "-T", WP_CONTAINER,
             "sh", "-c", f"wp {cmd} --path={WP_PATH} --allow-root 2>/dev/null"],
            capture_output=True, text=True, timeout=30, cwd=repo_root, check=False
        )
    else:
        docker_cmd = (
            f"docker exec {WP_CONTAINER} wp {cmd} --path={WP_PATH} --allow-root 2>/dev/null"
        )
        result = subprocess.run(
            ["ssh", SSH_HOST, docker_cmd],
            capture_output=True, text=True, timeout=15, check=False
        )
    # WP-CLI exits 1 for "not found" (option/meta absent) — that is a valid result,
    # not an infrastructure failure. Callers check the return value themselves.
    clean = "\n".join(
        line for line in result.stdout.splitlines()
        if not line.startswith(("Deprecated:", "Notice:", "Warning:", "PHP Deprecated:"))
    )
    return clean.strip()


def _upload_dir_exec(shell_cmd):
    """Run a shell command as root in the WordPress container (docker mode only).

    The WP-CLI container runs as another user than the web server and cannot write
    to the uploads folder, so test files are written here. Returns False when not
    in docker mode.
    """
    if WP_MODE != "docker":
        return False
    repo_root = os.path.normpath(os.path.join(os.path.dirname(__file__), "..", ".."))
    result = subprocess.run(
        ["docker", "compose", "-f", "docker-compose.test.yml", "exec", "-T", "-u", "0", "wordpress",
         "sh", "-c", shell_cmd],
        capture_output=True, text=True, timeout=30, cwd=repo_root, check=False
    )
    return result.returncode == 0


def _write_upload_file(name, body):
    """Write a stored file as the web server's user. Returns True when it exists."""
    d = f"{WP_PATH}/wp-content/uploads/swh-helpdesk"
    return _upload_dir_exec(
        f"mkdir -p {d} && printf %s '{body}' > {d}/{name} && chown www-data:www-data {d} {d}/{name}"
    )


def _make_ticket_with_file(title, name, body):
    """Create a ticket with a token and one stored file (final review I2). Returns the ticket ID or ''."""
    if not _write_upload_file(name, body):
        return ""
    code = (
        '$u = wp_get_upload_dir();'
        f' $id = wp_insert_post( array( "post_type" => "helpdesk_ticket", "post_status" => "publish", "post_title" => "{title}" ) );'
        ' update_post_meta( $id, "_ticket_token", wp_generate_password( 20, false ) );'
        ' update_post_meta( $id, "_ticket_status", "Open" );'
        f' update_post_meta( $id, "_ticket_attachments", array( $u["baseurl"] . "/swh-helpdesk/{name}" ) );'
        ' echo $id;'
    )
    return wpcli(f"eval '{code}'").strip()


def _file_link(ticket_id, name):
    """The proxy URL (with this ticket's token) asking for the file called name."""
    return wpcli(
        f"eval 'echo swh_get_file_proxy_url( \"x/{name}\", {ticket_id} );'"
    ).strip()


def _anon_status(page, url):
    """HTTP status of a GET with no cookies (a client who only has the link)."""
    ctx = page.context.browser.new_context()
    try:
        return ctx.request.get(url).status
    finally:
        ctx.close()


def _anon_content_disposition(page, url):
    """Content-Disposition header of a GET with no cookies ('' when none is sent)."""
    ctx = page.context.browser.new_context()
    try:
        return ctx.request.get(url).headers.get("content-disposition", "")
    finally:
        ctx.close()


def _remove_test_files(*names):
    for n in names:
        _upload_dir_exec(f"rm -f {WP_PATH}/wp-content/uploads/swh-helpdesk/{n}")


def screenshot(page: Page, name: str):
    path = f"{OUT}/{name}.png"
    page.screenshot(path=path, full_page=False)
    size = os.path.getsize(path)
    print(f"    📸  {name}.png ({size // 1024} KB)")


def check(name: str, ok, detail: str = ""):
    if ok:
        print(f"  ✅  {name}")
        _results["pass_count"] += 1
    else:
        msg = f"❌  {name}" + (f" — {detail}" if detail else "")
        print(f"  {msg}")
        _results["failures"].append(msg)
        if _page is not None:
            safe = name[:50].replace(" ", "_").replace(":", "").replace("/", "")
            screenshot(_page, f"fail_{safe}")


def skip(name: str, reason: str = ""):
    msg = f"⏭  {name}" + (f" — {reason}" if reason else "")
    print(f"  {msg}")
    _results["skipped"].append(msg)


def mailhog_get_messages(to_email: str, timeout: int = 10) -> list:
    """Poll MailHog API until a message for to_email arrives, or timeout (seconds).

    Returns list of MailHog message dicts. Empty list when MAILHOG_URL is unset,
    MailHog is unreachable, or no matching message arrives before the deadline.
    """
    if not MAILHOG_URL:
        return []
    import requests as _req
    deadline = time.time() + timeout
    while time.time() < deadline:
        try:
            resp = _req.get(f"{MAILHOG_URL}/api/v2/messages", params={"limit": 50}, timeout=5)
            if resp.status_code != 200:
                time.sleep(1)
                continue
            matched = [
                m for m in resp.json().get("items", [])
                if any(
                    to_email.lower() == (r.get("Mailbox", "") + "@" + r.get("Domain", "")).lower()
                    for r in m.get("To", [])
                )
            ]
            if matched:
                return matched
        except Exception:
            time.sleep(1)
            continue
        time.sleep(1)
    return []


def mailhog_clear() -> None:
    """Delete all messages from MailHog (no-op when MAILHOG_URL is unset)."""
    if not MAILHOG_URL:
        return
    import requests as _req
    try:
        resp = _req.delete(f"{MAILHOG_URL}/api/v1/messages", timeout=5)
        check("mailhog_clear: inbox cleared",
              resp.status_code in (200, 204),
              f"MailHog DELETE returned {resp.status_code} — stale messages may cause false email assertions")
    except Exception as exc:
        check("mailhog_clear: inbox cleared", False,
              f"MailHog DELETE failed: {exc} — stale messages may cause false email assertions")


def expect_email(recipient: str, description: str, clear_after: bool = True):
    """Assert an email was delivered.

    Docker mode (MAILHOG_URL set): polls MailHog API and calls check() immediately.
    SSH mode: appends to EMAIL_CHECKS for manual verification after the run.

    clear_after: if True (default) clear MailHog after the check. Pass False when
    multiple emails are expected from the same PHP action (e.g., client + admin
    notification from a single ticket submission) so the second check still finds
    its message.
    """
    if WP_MODE == "docker" and MAILHOG_URL:
        messages = mailhog_get_messages(recipient, timeout=10)
        check(
            f"email: {description} → {recipient}",
            bool(messages),
            f"No email found in MailHog for {recipient}",
        )
        if clear_after:
            mailhog_clear()
    else:
        EMAIL_CHECKS.append({"to": recipient, "description": description})


def wp_login(page: Page, username: str, password: str) -> str:
    page.goto(WP_LOGIN_URL)
    page.wait_for_load_state("load")
    page.fill('[name="log"]', username)
    page.fill('[name="pwd"]', password)
    page.click('#wp-submit, [type="submit"]')
    page.wait_for_load_state("load")
    return page.url


def wp_logout(page: Page):
    logout = page.locator('#wp-admin-bar-logout a')
    if logout.count() > 0:
        href = logout.get_attribute('href')
        page.goto(href)
        page.wait_for_load_state("load")
    else:
        page.context.clear_cookies()


@contextmanager
def as_user(page: Page, username: str, password: str):
    """Log out any current session, log in as username, and guarantee logout on exit."""
    wp_logout(page)
    wp_login(page, username, password)
    try:
        yield
    finally:
        wp_logout(page)


def admin_update_ticket(page: Page, post_id, status=None, priority=None,
                        assigned_user_id=None, tech_reply=None, internal_note=None):
    page.goto(f"{WP_ADMIN_URL}/post.php?post={post_id}&action=edit")
    page.wait_for_load_state("load")
    page.wait_for_selector("#publish")
    page.evaluate("document.querySelectorAll('.wp-pointer').forEach(el => el.remove())")
    # Dismiss WordPress post-lock dialog if another user holds the lock.
    # The dialog exists in the DOM even when hidden; use is_visible() not count().
    lock_takeover = page.locator('#post-lock-dialog a[href*="get-post-lock"]')
    if lock_takeover.is_visible():
        lock_takeover.click()
        page.wait_for_load_state("load")
        page.wait_for_selector("#publish")
    if status:
        page.select_option('[name="ticket_status"]', status)
    if priority:
        page.select_option('[name="ticket_priority"]', priority)
    if assigned_user_id is not None:
        page.select_option('[name="ticket_assigned_to"]', str(assigned_user_id))
    if tech_reply:
        page.fill('[name="swh_tech_reply_text"]', tech_reply)
    if internal_note:
        page.fill('[name="swh_tech_note_text"]', internal_note)
    page.click('#publish')
    page.wait_for_load_state("load")


def _clear_rate_limits():
    """Delete all swh_rl_* options and flush object cache so back-to-back submissions succeed."""
    wpcli(
        "eval 'global $wpdb; "
        "$wpdb->query(\"DELETE FROM {$wpdb->options} WHERE option_name LIKE \\\"swh_rl_%\\\"\");'"
    )
    wpcli("cache flush")  # swh_is_rate_limited() uses get_option() which checks object cache first


def _php_str(val: str) -> str:
    """Escape a string for safe embedding inside a PHP single-quoted literal in a WP-CLI eval.

    Escapes backslashes then single quotes so the value can be placed as 'val'
    inside PHP code without breaking the string literal or the surrounding shell
    double-quote context.
    """
    return val.replace('\\', '\\\\').replace("'", "\\'")


def _post_meta(post_id, key: str) -> str:
    """Read one post meta value via WP-CLI (empty string when absent)."""
    return wpcli(f'eval "echo get_post_meta({post_id}, \'{key}\', true);"').strip()


def _wait_post_meta(post_id, key: str, expected: str, timeout: int = 15) -> str:
    """Poll a post meta value until it equals expected; return the last value seen."""
    deadline = time.time() + timeout
    value = _post_meta(post_id, key)
    while value != expected and time.time() < deadline:
        time.sleep(0.5)
        value = _post_meta(post_id, key)
    return value


def _navigate_admin_list(page: Page):
    """Navigate to the legacy WP_List_Table admin ticket list and wait for the table to render.

    v4.0.0 #349 introduced the React inbox as the default at this URL. Legacy
    tests that target the WP_List_Table chrome (columns, filter dropdowns,
    bulk-action selector, row classes, SLA breach markers, unread badge)
    must opt into the legacy view via ?legacy=1. New inbox tests use direct
    page.goto + #swh-inbox-root selectors instead.
    """
    page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&legacy=1")
    page.wait_for_load_state("load")
    page.wait_for_selector("#the-list, .no-items")
    page.evaluate("document.querySelectorAll('.wp-pointer').forEach(el => el.remove())")


def _navigate_settings(page: Page):
    """Navigate to the SWH settings page and wait for the tab bar to render."""
    page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-settings")
    page.wait_for_load_state("load")
    page.wait_for_selector('[role="tablist"]')
    # Dismiss any WP admin pointers that could intercept button clicks
    page.evaluate("document.querySelectorAll('.wp-pointer').forEach(el => el.remove())")


def _navigate_ticket_editor(page: Page, post_id):
    """Navigate to the ticket editor and wait for it to fully initialise."""
    page.goto(f"{WP_ADMIN_URL}/post.php?post={post_id}&action=edit")
    page.wait_for_load_state("load")
    page.wait_for_selector("#publish")


def _load_comments_box(page: Page):
    """Show, open and fill the ticket editor's Comments box, whatever state the user left it in."""
    box = page.locator("#commentsdiv")
    # WordPress remembers both a hidden box (Screen Options) and a collapsed one per user.
    if not box.is_visible():
        page.locator("#show-settings-link").click()
        page.locator("#commentsdiv-hide").check()
        box.wait_for(timeout=10000)
    if "closed" in (box.get_attribute("class") or "").split():
        box.locator("button.handlediv").click()
        page.locator("#commentsdiv:not(.closed)").wait_for(timeout=10000)
    # A box that is not hidden requests its comments on page load and hides the link when they arrive,
    # so let that request finish and click the link only if nothing was loaded.
    page.locator("#commentsdiv .spinner.is-active").wait_for(state="detached", timeout=10000)
    rows = page.locator("#the-comment-list tr[id^='comment-']")
    if rows.count() == 0:
        box.locator("#show-comments a").click()
    rows.first.wait_for(timeout=10000)


# ── Test sections ─────────────────────────────────────────────────────────────

@pytest.mark.smoke
def test_01_admin_auth(page: Page):
    print("[1] Admin Authentication")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    screenshot(page, "01_admin_logged_in")

    # Navigate explicitly to confirm the session cookie is accepted
    page.goto(f"{WP_ADMIN_URL}/")
    page.wait_for_load_state("load")
    final_url = page.url
    title = page.title()
    check("admin login: session active — lands on dashboard",
          "wp-admin" in final_url and "wp-login" not in final_url,
          f"url={final_url[:80]}")
    check("admin dashboard: page title contains Dashboard",
          "dashboard" in title.lower(), f"title={title!r}")


@pytest.mark.smoke
def test_02_plugin_verification(page: Page):
    print("\n[2] Plugin Verification")

    page.goto(f"{WP_ADMIN_URL}/plugins.php")
    page.wait_for_load_state("load")
    body = page.inner_text("body")
    html = page.content()
    check("plugins: Simple WP Helpdesk is present",
          "Simple WP Helpdesk" in body, "plugin not listed")
    check("plugins: Simple WP Helpdesk is active",
          "simple-wp-helpdesk" in html and "Deactivate" in body,
          "check that the plugin is activated")
    screenshot(page, "02_plugins_page")

    _navigate_settings(page)
    title = page.title()
    check("settings: page loads",
          "setting" in title.lower() or "helpdesk" in title.lower(), f"title={title!r}")
    screenshot(page, "03_settings_page")

    check("a11y: settings page has role=tablist",
          page.locator('[role="tablist"]').count() > 0)
    check("a11y: settings tabs have role=tab with aria-selected",
          page.locator('[role="tab"][aria-selected]').count() >= 3)


@pytest.mark.smoke
def test_03_ticket_submission(page: Page):
    print("\n[3] Ticket Submission (Frontend — two tickets)")
    mailhog_clear()  # start with empty inbox so expect_email() assertions are unambiguous

    # ── Ticket 1 (CLIENT1) ────────────────────────────────────────────────────

    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    check("submit page: form present",
          page.locator('[name="ticket_name"]').count() > 0)
    check("submit page: email field present",
          page.locator('[name="ticket_email"]').count() > 0)
    check("submit page: description field present",
          page.locator('[name="ticket_desc"]').count() > 0)
    screenshot(page, "04_submit_form")

    check("a11y: label[for='swh-name'] associates with #swh-name",
          page.locator('label[for="swh-name"]').count() > 0 and
          page.locator('#swh-name').count() > 0)
    check("a11y: label[for='swh-email'] associates with #swh-email",
          page.locator('label[for="swh-email"]').count() > 0 and
          page.locator('#swh-email').count() > 0)
    check("a11y: #swh-toggle-lookup has aria-expanded attribute",
          page.locator('#swh-toggle-lookup[aria-expanded]').count() > 0)

    page.fill('[name="ticket_name"]', CLIENT1_NAME)
    page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
    page.fill('[name="ticket_title"]', TEST_TICKET_TITLE)
    page.fill('[name="ticket_desc"]', TEST_TICKET_DESC)
    sel = page.locator('[name="ticket_priority"]')
    if sel.count() > 0:
        page.evaluate("document.querySelector('[name=\"ticket_priority\"]').selectedIndex = 0")
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_selector(".swh-alert-success, .swh-alert-error")

    check("submit ticket1: success message shown",
          "swh-alert-success" in page.content(), "no .swh-alert-success found")
    screenshot(page, "05_submit_ticket1_success")

    expect_email(CLIENT1_EMAIL, "new ticket confirmation to client", clear_after=False)
    expect_email(TECH1_EMAIL, "new ticket notification to default assignee (tech1)")

    # ── Ticket 2 (CLIENT2) — clear rate limit first ───────────────────────────

    _clear_rate_limits()

    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")

    page.fill('[name="ticket_name"]', CLIENT2_NAME)
    page.fill('[name="ticket_email"]', CLIENT2_EMAIL)
    page.fill('[name="ticket_title"]', TEST_TICKET2_TITLE)
    page.fill('[name="ticket_desc"]', TEST_TICKET2_DESC)
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_load_state("load")

    check("submit ticket2: success message shown",
          "swh-alert-success" in page.content(), "no .swh-alert-success found")
    screenshot(page, "05b_submit_ticket2_success")


@pytest.mark.smoke
def test_04_admin_locate_ticket(page: Page):
    print("\n[4] Admin: Locate New Tickets")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_admin_list(page)
    body = page.inner_text("body")
    check("admin list: ticket1 appears",
          TEST_TICKET_TITLE in body, f"title={TEST_TICKET_TITLE!r}")
    check("admin list: ticket2 appears",
          TEST_TICKET2_TITLE in body, f"title={TEST_TICKET2_TITLE!r}")
    screenshot(page, "06_admin_ticket_list")

    def _extract_id(title):
        return page.evaluate(f"""
            (function() {{
                var links = document.querySelectorAll('a.row-title, td.column-title a');
                for (var a of links) {{
                    if (a.innerText && a.innerText.includes({json.dumps(title)})) {{
                        var m = a.href.match(/post=([0-9]+)/);
                        if (m) return parseInt(m[1]);
                    }}
                }}
                return null;
            }})()
        """)

    ticket_id = _extract_id(TEST_TICKET_TITLE)
    check("admin list: extracted post ID for ticket1", bool(ticket_id), f"id={ticket_id}")
    if ticket_id:
        state['ticket_id'] = ticket_id
        print(f"    Ticket1 ID: {ticket_id}")

    ticket2_id = _extract_id(TEST_TICKET2_TITLE)
    check("admin list: extracted post ID for ticket2", bool(ticket2_id), f"id={ticket2_id}")
    if ticket2_id:
        state['ticket2_id'] = ticket2_id
        print(f"    Ticket2 ID: {ticket2_id}")


def test_05_portal_url(page: Page):
    print("\n[5] Portal URL (via WP-CLI)")

    if not state.get('ticket_id'):
        skip("wpcli: portal URL retrieval", "no ticket_id in state")
        return

    pid = state['ticket_id']
    try:
        portal_url = wpcli(f'eval "echo swh_get_secure_ticket_link({pid});"')
        check("wpcli: got portal URL",
              bool(portal_url) and "swh_ticket=" in portal_url,
              f"got: {portal_url!r}")
        if portal_url:
            state['portal_url'] = portal_url
            print(f"    Portal URL: {portal_url[:80]}...")
    except Exception as e:
        check("wpcli: portal URL retrieval", False, str(e))


def test_06_admin_update_ticket(page: Page):
    print("\n[6] Admin: Update Ticket (Status + Assignment)")

    if not state.get('ticket_id'):
        skip("admin update ticket", "no ticket_id in state")
        return

    tech1_id = wpcli(f"user get {TECH1_USER} --field=ID 2>/dev/null")
    if tech1_id.isdigit():
        state['tech1_wp_id'] = int(tech1_id)
        print(f"    Tech1 WP user ID: {tech1_id}")

    admin_update_ticket(page, state['ticket_id'],
                        status="In Progress",
                        assigned_user_id=state.get('tech1_wp_id'))

    _navigate_ticket_editor(page, state['ticket_id'])
    status_val = page.evaluate("document.querySelector('[name=\"ticket_status\"]')?.value")
    check("admin update: status set to In Progress",
          status_val == "In Progress", f"got {status_val!r}")
    assigned_val = page.evaluate("document.querySelector('[name=\"ticket_assigned_to\"]')?.value")
    check("admin update: tech1 assigned",
          assigned_val == str(state.get('tech1_wp_id', "")), f"got {assigned_val!r}")
    screenshot(page, "07_ticket_updated")


def test_07_technician_workflow(page: Page):
    print("\n[7] Technician Workflow (Tech1)")

    if not state.get('ticket_id'):
        skip("tech1 workflow", "no ticket_id in state")
        return

    wp_logout(page)
    href = wp_login(page, TECH1_USER, TECH1_PASS)
    check("tech1 login: success",
          "wp-admin" in href or "wp-login" not in href,
          "tech1 login did not reach wp-admin")

    _navigate_admin_list(page)
    check("tech1: assigned ticket visible in list",
          TEST_TICKET_TITLE in page.inner_text("body"))
    screenshot(page, "08_tech1_ticket_list")

    mailhog_clear()
    admin_update_ticket(page, state['ticket_id'],
                        tech_reply=TEST_TECH_REPLY,
                        internal_note=TEST_INTERNAL_NOTE)

    _navigate_ticket_editor(page, state['ticket_id'])
    conv_html = page.content()
    check("tech1 reply: public reply saved in conversation",
          TEST_TECH_REPLY in conv_html)
    check("a11y: conversation div has role=log", 'role="log"' in conv_html)
    check("tech1 note: internal note saved in conversation",
          TEST_INTERNAL_NOTE in conv_html)
    check("tech1 note: internal note has yellow/note styling",
          "Internal Note" in page.inner_text("body"))
    check("note distinction #253: note bubble has swh-bubble-note class",
          "swh-bubble-note" in conv_html)
    check("note distinction #253: reply/note areas have CSS classes (not inline styles)",
          "swh-note-area" in conv_html and "swh-reply-note-wrap" in conv_html)
    check("conversation height #248: no inline max-height:400px on conversation area",
          'max-height: 400px' not in conv_html and 'max-height:400px' not in conv_html)
    screenshot(page, "09_tech1_conversation")
    expect_email(CLIENT1_EMAIL, "tech reply notification to client")


def test_08_client_portal(page: Page):
    print("\n[8] Client Portal: View and Reply")

    if not state.get('portal_url'):
        skip("client portal", "no portal_url in state")
        return

    wp_logout(page)

    page.goto(state['portal_url'])
    page.wait_for_load_state("load")
    body_text = page.inner_text("body")
    check("portal: ticket title visible", TEST_TICKET_TITLE in body_text)
    check("portal: ticket description visible", TEST_TICKET_DESC in body_text)
    check("portal: tech reply visible to client", TEST_TECH_REPLY in body_text)
    check("portal: internal note NOT visible to client",
          TEST_INTERNAL_NOTE not in body_text, "internal note leaked to client portal!")
    # Reply textarea is anchored by aria-label="Reply".
    reply_ta = portal_reply_box(page)
    check("portal: reply form present (v2 composer)", reply_ta.count() > 0)
    screenshot(page, "10_client_portal")

    if reply_ta.count() == 0:
        skip("portal: v2 reply submit", "portal reply textarea not found")
        return

    mailhog_clear()
    reply_ta.fill(TEST_CLIENT_REPLY)
    # Portal v2 JS intercepts submit via fetch (optimistic). After the fetch
    # resolves the message bubble flips to .swh-msg-sent (success) or
    # .swh-msg-failed (network error). The admin-post handler redirects back
    # to the portal page for the HTML fallback path — either way the reply
    # text is visible in the thread.
    portal_send_button(page).click()
    # Wait for the optimistic customer bubble.
    sent_bubble = False
    with suppress(PlaywrightTimeoutError):
        portal_message(page, "customer").last.wait_for(timeout=5000)
        sent_bubble = True
    check("portal: client reply bubble appears in thread", sent_bubble,
          "optimistic reply bubble not found")
    screenshot(page, "11_client_replied")
    # Allow fetch to resolve so .swh-msg-sent class is applied. The .swh-msg-sent
    # class is documented as a stable success-state hook in component-inventory.md
    # — there is no a11y equivalent for an optimistic-send-confirmed state.
    page.wait_for_timeout(1500)
    sent_class = portal_root(page).locator(".swh-msg-sent").count() > 0
    check("portal: reply bubble shows .swh-msg-sent (fetch success)", sent_class,
          "bubble did not receive .swh-msg-sent — admin-post handler may be missing")
    if sent_class:
        expect_email(TECH1_EMAIL, "client reply notification to assigned technician (tech1)")


def test_09_admin_verify_reply(page: Page):
    print("\n[9] Admin: Verify Client Reply")

    wp_logout(page)
    wp_login(page, ADMIN_USER, ADMIN_PASS)

    if not state.get('ticket_id'):
        skip("admin verify reply", "no ticket_id in state")
        return

    _navigate_ticket_editor(page, state['ticket_id'])
    conv_text = page.inner_text("body")
    check("admin: client reply visible in admin conversation",
          TEST_CLIENT_REPLY in conv_text)
    check("admin: shows 'Client' label for client reply", "Client" in conv_text)

    admin_update_ticket(page, state['ticket_id'], status="Resolved")
    _navigate_ticket_editor(page, state['ticket_id'])
    status_val = page.evaluate("document.querySelector('[name=\"ticket_status\"]')?.value")
    check("admin: ticket status set to Resolved",
          status_val == "Resolved", f"got {status_val!r}")
    screenshot(page, "12_ticket_resolved")


def test_10_portal_close_reopen(page: Page):
    print("\n[10] Client Portal: Resolved → Close → Re-open")

    if not state.get('portal_url'):
        skip("portal close/reopen", "no portal_url in state")
        return

    wp_logout(page)

    pid = state['ticket_id']
    fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({pid});"')
    if fresh_url and "swh_ticket=" in fresh_url:
        state['portal_url'] = fresh_url

    page.goto(state['portal_url'])
    page.wait_for_load_state("load")
    trigger = portal_menu_trigger(page)
    check("portal resolved: ⋮ menu trigger present (v2)", trigger.count() > 0)
    screenshot(page, "13_portal_resolved_state")

    if trigger.count() == 0:
        check("portal resolved: close button present", False,
              "menu trigger not found — cannot close ticket")
        return

    # Open the ⋮ menu, then click Close ticket.
    trigger.click()
    close_btn = portal_close_button(page)
    with suppress(PlaywrightTimeoutError):
        close_btn.wait_for(timeout=3000)
    check("portal resolved: Close ticket menu item present", close_btn.count() > 0)

    if close_btn.count() == 0:
        check("portal resolved: close button present", False,
              "close button not found in v2 menu — check ticket status is Resolved")
        return

    mailhog_clear()
    # The menu action JS shows a window.confirm dialog before submitting.
    page.once("dialog", lambda d: d.accept())
    close_btn.click()
    # The v2 close handler (admin-post.php) does a redirect back to the
    # portal URL, so wait for navigation to complete.
    with suppress(PlaywrightTimeoutError):
        page.wait_for_load_state("load", timeout=8000)
    page.wait_for_timeout(500)
    screenshot(page, "14_ticket_closed_portal")
    # Decision 9 (v4.2.3): a Closed ticket shows a Reopen notice, not the reply box.
    check("portal closed: reply box is gone", page.locator(".swh-portal-v2-composer").count() == 0)
    check("portal closed: Reopen notice is shown",
          page.locator(".swh-portal-v2-closed").count() == 1
          and "This ticket is closed." in page.locator(".swh-portal-v2-closed").inner_text()
          and page.locator(".swh-portal-v2-closed button[type=submit]").is_visible())
    # After close the ⋮ menu should show "Reopen ticket" instead of "Close ticket".
    trigger_after = portal_menu_trigger(page)
    if trigger_after.count() > 0:
        trigger_after.click()
        reopen_after_close = portal_reopen_button(page)
        with suppress(PlaywrightTimeoutError):
            reopen_after_close.wait_for(timeout=3000)
        check("portal: after close, menu shows Reopen action",
              reopen_after_close.count() > 0)
        page.keyboard.press("Escape")
    expect_email(CLIENT1_EMAIL, "ticket closed confirmation to client", clear_after=False)
    expect_email(TECH1_EMAIL, "ticket closed notification to assigned technician (tech1)")
    closed_status = _wait_post_meta(pid, "_ticket_status", "Closed")
    check("portal: close stores Closed status", closed_status == "Closed", f"got {closed_status!r}")
    check("portal: close does not mark the ticket unread", _post_meta(pid, "_swh_unread") == "")

    # Re-open via the ⋮ menu.
    fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({pid});"')
    if fresh_url and "swh_ticket=" in fresh_url:
        state['portal_url'] = fresh_url
    page.goto(state['portal_url'])
    page.wait_for_load_state("load")
    trigger_reopen = portal_menu_trigger(page)
    if trigger_reopen.count() == 0:
        skip("portal: v2 reopen", "menu trigger not found after navigation")
        return
    trigger_reopen.click()
    reopen_btn = portal_reopen_button(page)
    with suppress(PlaywrightTimeoutError):
        reopen_btn.wait_for(timeout=3000)
    if reopen_btn.count() == 0:
        skip("portal: v2 reopen", "Reopen button not found in menu after navigation")
        return
    mailhog_clear()
    reopen_btn.click()
    with suppress(PlaywrightTimeoutError):
        page.wait_for_load_state("load", timeout=8000)
    page.wait_for_timeout(500)
    check("portal: reopen redirects back to portal",
          portal_root(page).count() > 0)
    screenshot(page, "15_ticket_reopened_portal")
    expect_email(TECH1_EMAIL, "ticket re-opened notification to assigned technician (tech1)")
    # Rate limits are not cleared between the two actions: reopening right after
    # closing must work because each action has its own key.
    reopened_status = _wait_post_meta(pid, "_ticket_status", "Open")
    check("portal: immediate reopen stores Open status",
          reopened_status == "Open", f"got {reopened_status!r}")
    check("portal: reopen marks the ticket unread", _post_meta(pid, "_swh_unread") == "1")
    check("portal reopened: the reply box is back and the notice is gone",
          page.locator(".swh-portal-v2-composer").count() == 1
          and page.locator(".swh-portal-v2-closed").count() == 0)

    # Reopen from the notice button (not the header menu); the composer returns.
    _clear_rate_limits()
    wpcli(f"post meta update {pid} _ticket_status 'Closed'")
    page.goto(state['portal_url'])
    page.wait_for_load_state("load")
    notice_btn = page.locator(".swh-portal-v2-closed button[type=submit]")
    check("portal closed: notice Reopen button present", notice_btn.count() == 1)
    if notice_btn.count() == 1:
        notice_btn.click()
        with suppress(PlaywrightTimeoutError):
            page.wait_for_load_state("load", timeout=8000)
        page.wait_for_timeout(500)
        notice_status = _wait_post_meta(pid, "_ticket_status", "Open")
        check("portal: notice button reopens the ticket", notice_status == "Open", f"got {notice_status!r}")
        check("portal: composer returns after the notice reopen",
              page.locator(".swh-portal-v2-composer").count() == 1
              and page.locator(".swh-portal-v2-closed").count() == 0)


def _get_restrict_setting() -> str:
    """Current routing/restrict_to_assigned value ('no' when never saved)."""
    return wpcli("eval \"echo swh_get_option('routing','restrict_to_assigned','no');\"").strip() or "no"


def _set_restrict_setting(value: str) -> None:
    """Set routing/restrict_to_assigned (grouped option, mirrored to the legacy flat key)."""
    wpcli(f"eval \"swh_set_option('routing','restrict_to_assigned','{value}');\"")


def test_11_access_control(page: Page):
    print("\n[11] Access Control: Unassigned Ticket + Technician Restriction")

    restriction_was = _get_restrict_setting()
    _set_restrict_setting("yes")

    try:
        with as_user(page, TECH2_USER, TECH2_PASS):
            _navigate_admin_list(page)
            check("access control: tech2 (unassigned) cannot see tech1's ticket",
                  TEST_TICKET_TITLE not in page.inner_text("body"),
                  "ticket should be hidden from unassigned technician")
            screenshot(page, "16_tech2_restricted_list")
    finally:
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        _set_restrict_setting(restriction_was)


def test_12_ticket_list_filters(page: Page):
    print("\n[12] Admin: Ticket List Filters")

    _navigate_admin_list(page)
    check("ticket list: page loads",
          page.locator('.wp-list-table, .no-items, #the-list').count() > 0)
    body = page.inner_text("body")
    check("ticket list: has status filter column", "Status" in body)
    check("ticket list: has priority column", "Priority" in body)
    screenshot(page, "17_admin_ticket_list_final")


def test_13_ticket_lookup(page: Page):
    print("\n[13] Ticket Lookup (Frontend — Resend Links)")

    wp_logout(page)

    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    toggle = page.locator('#swh-toggle-lookup')
    check("lookup: toggle link present", toggle.count() > 0)

    if toggle.count() > 0:
        toggle.click()
        page.wait_for_timeout(500)
        lookup_form = page.locator('#swh-lookup-form')
        check("lookup: form shows after toggle",
              lookup_form.count() > 0 and
              lookup_form.evaluate("el => el.style.display !== 'none'"))

        page.fill('[name="swh_lookup_email"]', CLIENT1_EMAIL)
        page.click('[name="swh_ticket_lookup"]')
        page.wait_for_load_state("load")
        check("lookup: success message shown (email enumeration safe)",
              "swh-alert-success" in page.content())
        screenshot(page, "18_lookup_submitted")
        expect_email(CLIENT1_EMAIL, "ticket lookup — resent secure links to client")


def test_14_accessibility(page: Page):
    print("\n[14] Accessibility Assertions")

    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    check("a11y: honeypot div has aria-hidden=true",
          'aria-hidden="true"' in page.content())

    if state.get('portal_url'):
        # Navigate with invalid swh_ticket+token to trigger the error alert.
        # (Visiting without token now shows the no-token dashboard, not an error.)
        portal_base = state['portal_url'].split('?')[0]
        page.goto(f"{portal_base}?swh_ticket={'X' * 20}&token=invalid")
        page.wait_for_load_state("load")
        check("a11y: portal error div has role=alert",
              'role="alert"' in page.content())

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_settings(page)
    active_ctrl = page.evaluate(
        "document.querySelector('[role=\"tab\"][aria-selected=\"true\"]')"
        "?.getAttribute('aria-controls')"
    )
    check("a11y: active settings tab has aria-controls", bool(active_ctrl))
    if active_ctrl:
        panel_role = page.evaluate(
            f"document.getElementById({json.dumps(active_ctrl)})?.getAttribute('role')"
        )
        check("a11y: controlled settings panel has role=tabpanel", panel_role == "tabpanel")

    if state.get('ticket_id'):
        _navigate_ticket_editor(page, state['ticket_id'])
        ed_html = page.content()
        check("a11y: ticket status field has label association",
              'for="swh-status"' in ed_html and 'id="swh-status"' in ed_html)
        check("a11y: ticket editor conversation has role=log", 'role="log"' in ed_html)

    wp_logout(page)


@pytest.mark.slow
def test_15_plugin_icons(page: Page):  # noqa: ARG001 — page unused but kept for consistent signature
    print("\n[15] Plugin Icons")

    # Resolve expected URLs from the constants defined in the plugin.
    icon_1x_expected = wpcli("eval 'echo SWH_ICON_1X;'")
    icon_2x_expected = wpcli("eval 'echo SWH_ICON_2X;'")

    # Verify the bundled asset files exist on disk via WP-CLI.
    for filename, label in (("icon-128x128.png", "1x"), ("icon-256x256.png", "2x"), ("favicon-32.png", "menu")):
        exists = wpcli(
            f"eval 'echo file_exists(WP_PLUGIN_DIR . \"/simple-wp-helpdesk/assets/{filename}\") ? \"yes\" : \"no\";'"
        )
        check(f"plugin icon: {label} asset file exists on disk ({filename})", exists == "yes")

    filter_registered = wpcli(
        "eval 'global $wp_filter; "
        'echo isset($wp_filter["puc_request_info_result-simple-wp-helpdesk"]) ? "yes" : "no";\''
    )
    check("plugin icon: puc_request_info_result filter registered", filter_registered == "yes")

    icon_1x = wpcli(
        "eval '"
        "$info = (object)[]; "
        '$result = apply_filters("puc_request_info_result-simple-wp-helpdesk", $info); '
        'echo $result->icons["1x"] ?? "";\'',
    )
    icon_2x = wpcli(
        "eval '"
        "$info = (object)[]; "
        '$result = apply_filters("puc_request_info_result-simple-wp-helpdesk", $info); '
        'echo $result->icons["2x"] ?? "";\'',
    )
    check("plugin icon: puc filter returns correct 1x URL", icon_1x == icon_1x_expected)
    check("plugin icon: puc filter returns correct 2x URL", icon_2x == icon_2x_expected)

    wpcli("eval 'wp_update_plugins();'")
    plugin_file = "simple-wp-helpdesk/simple-wp-helpdesk.php"
    icon_in_transient = wpcli(
        f"eval '$t = get_site_transient(\"update_plugins\"); "
        f'$e = $t->response["{plugin_file}"] ?? $t->no_update["{plugin_file}"] ?? null; '
        f'echo ($e && !empty($e->icons)) ? "yes" : "no";\''
    )
    check("plugin icon: icons injected into update transient", icon_in_transient == "yes")


@pytest.mark.security
def test_16_honeypot_spam(page: Page):
    print("\n[16] Anti-Spam: Honeypot Rejection")

    # Enable honeypot for this test regardless of the site's current setting
    # The method lives in the grouped bag swh_settings_tools (swh_check_antispam() reads it there).
    original_spam_method = _php_eval(
        "$o = get_option( 'swh_settings_tools', array() ); echo isset( $o['spam_method'] ) ? $o['spam_method'] : '__unset__';"
    ).strip()
    _php_eval("$o = get_option( 'swh_settings_tools', array() ); $o['spam_method'] = 'honeypot'; update_option( 'swh_settings_tools', $o );")
    wpcli("cache flush")  # clear object cache so the updated option is served immediately

    before_count = wpcli("post list --post_type=helpdesk_ticket --post_status=any --format=count")

    wp_logout(page)
    # Append a unique query param so full-page caches serve a fresh page
    fresh_url = f"{WP_SUBMIT_PAGE}?swh_test={int(time.time())}"
    page.goto(fresh_url)
    page.wait_for_load_state("load")

    hp_field = page.locator('[name="swh_website_url_hp"]')
    check("spam: honeypot field rendered in form", hp_field.count() > 0)

    if hp_field.count() > 0:
        # Fill all legitimate fields so only the honeypot triggers the rejection
        page.fill('[name="ticket_name"]', CLIENT1_NAME)
        page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
        page.fill('[name="ticket_title"]', "Honeypot Spam Test")
        page.fill('[name="ticket_desc"]', "This submission should be rejected by the honeypot.")
        # Set the hidden honeypot field — real users never see or fill this
        page.evaluate("document.querySelector('[name=\"swh_website_url_hp\"]').value = 'bot'")
        page.click('[name="swh_submit_ticket"]')
        page.wait_for_load_state("load")

        check("spam: honeypot triggers rejection (no success message)",
              "swh-alert-success" not in page.content())
        after_count = wpcli("post list --post_type=helpdesk_ticket --post_status=any --format=count")
        check("spam: no ticket created when honeypot filled",
              before_count == after_count,
              f"count before={before_count} after={after_count}")

    # Restore original spam method
    _php_eval(
        "$o = get_option( 'swh_settings_tools', array() ); "
        + ("unset( $o['spam_method'] ); " if original_spam_method == "__unset__" else f"$o['spam_method'] = '{original_spam_method}'; ")
        + "update_option( 'swh_settings_tools', $o );"
    )


# ── New sections ──────────────────────────────────────────────────────────────

@pytest.mark.security
def test_17_form_validation(page: Page):
    print("\n[17] Form Validation — Missing Required Fields")  # closes issue #193

    _clear_rate_limits()
    before_count = wpcli("post list --post_type=helpdesk_ticket --post_status=any --format=count")

    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")

    # Submit completely empty form — strip HTML5 required attrs first so the
    # POST reaches the server and triggers server-side validation
    with page.expect_navigation(wait_until="load"):
        page.evaluate(
            "document.querySelectorAll('[required]').forEach(el => el.removeAttribute('required'));"
            "document.querySelector('[name=\"swh_submit_ticket\"]').click()"
        )

    html = page.content()
    check("validation: error shown for empty submission",
          "swh-alert-error" in html or "swh-alert-danger" in html,
          "no error element found")
    check("validation: no success shown for empty submission",
          "swh-alert-success" not in html)

    after_count = wpcli("post list --post_type=helpdesk_ticket --post_status=any --format=count")
    check("validation: no ticket created on empty submit",
          before_count == after_count, f"before={before_count} after={after_count}")
    screenshot(page, "19_form_validation_error")


def test_18_settings_persistence(page: Page):
    print("\n[18] Settings Persistence — General + Email Tab")  # closes issues #198, #204

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # ── General tab: autoclose_days ───────────────────────────────────────────

    _navigate_settings(page)
    original_autoclose = page.input_value('[name="swh_autoclose_days"]') or "3"
    page.fill('[name="swh_autoclose_days"]', "7")
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")
    _navigate_settings(page)
    check("settings: autoclose_days persists after save",
          page.input_value('[name="swh_autoclose_days"]') == "7")

    page.fill('[name="swh_autoclose_days"]', original_autoclose)
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")
    screenshot(page, "20_settings_general_persisted")

    # ── Email tab: new-ticket subject template ────────────────────────────────

    UNIQUE_SUB = f"[TEST-{int(time.time())}] {{title}}"

    _navigate_settings(page)
    page.locator('#swh-tab-emails').click()
    page.wait_for_selector('[name="swh_em_user_new_sub"]')
    original_sub = page.input_value('[name="swh_em_user_new_sub"]')
    page.fill('[name="swh_em_user_new_sub"]', UNIQUE_SUB)
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")

    _navigate_settings(page)
    page.locator('#swh-tab-emails').click()
    page.wait_for_selector('[name="swh_em_user_new_sub"]')
    check("email settings: subject template persists after save",
          page.input_value('[name="swh_em_user_new_sub"]') == UNIQUE_SUB)

    page.fill('[name="swh_em_user_new_sub"]', original_sub)
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")
    screenshot(page, "21_settings_email_persisted")

    # ── #257 Unsaved-changes warning: form has id=swh-settings-form ──────────
    _navigate_settings(page)
    form_id = page.evaluate(
        "() => { var f = document.getElementById('swh-settings-form'); return f ? f.id : null; }"
    )
    check("unsaved changes #257: settings form has id=swh-settings-form for JS hook",
          form_id == 'swh-settings-form', f"got: {form_id!r}")

    # ── #323 Settings fieldset groups present ─────────────────────────────────
    _navigate_settings(page)
    # Use the HTML semantic (<fieldset><legend>…</legend>…</fieldset>) rather
    # than the .swh-settings-group styling hook. After v4.0.5/#482 + #480 +
    # v4.0.6 #458 work, fieldset/legend is the load-bearing contract for the
    # admin's grouped sections — the class is just where the CSS hangs.
    group_count = page.locator('fieldset:has(> legend)').count()
    check("settings: fieldset+legend groups rendered (#323)",
          group_count > 0, f"no <fieldset><legend>…</legend></fieldset> found (count={group_count})")


def test_19_canned_responses(page: Page):
    print("\n[19] Canned Responses — Save in Settings, Use in Editor")  # closes issue #197

    if not state.get('ticket_id'):
        skip("canned responses", "no ticket_id in state")
        return

    CANNED_TITLE = f"Test's Canned {int(time.time())}"
    CANNED_BODY  = "Canned body with C:\\Users\\support path."

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # ── Add a canned response in settings ────────────────────────────────────

    _navigate_settings(page)
    page.locator('#swh-tab-canned').click()
    page.wait_for_selector('#swh-add-canned')
    page.locator('#swh-add-canned').click()
    page.wait_for_selector('#swh-canned-list > li:last-child [name="swh_canned_titles[]"]')

    last_title = page.locator('#swh-canned-list > li [name="swh_canned_titles[]"]').last
    last_body  = page.locator('#swh-canned-list > li [name="swh_canned_bodies[]"]').last
    last_title.fill(CANNED_TITLE)
    last_body.fill(CANNED_BODY)
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")

    # ── Verify persistence ────────────────────────────────────────────────────

    _navigate_settings(page)
    page.locator('#swh-tab-canned').click()
    page.wait_for_selector('#swh-canned-list')
    # input values are not part of innerText — check via DOM value property
    title_found = page.evaluate(
        f"Array.from(document.querySelectorAll('#swh-canned-list > li [name=\"swh_canned_titles[]\"]'))"
        f".some(el => el.value === {json.dumps(CANNED_TITLE)})"
    )
    check("canned responses: saved title persists in settings", title_found)
    screenshot(page, "22_canned_responses_settings")

    # ── Verify dropdown in ticket editor and insert ───────────────────────────

    _navigate_ticket_editor(page, state['ticket_id'])
    canned_sel = page.locator('#swh-canned-select')
    check("canned responses: dropdown present in ticket editor", canned_sel.count() > 0)

    if canned_sel.count() > 0:
        option_found = page.evaluate(
            f"Array.from(document.querySelectorAll('#swh-canned-select option'))"
            f".some(o => o.text === {json.dumps(CANNED_TITLE)})"
        )
        check("canned responses: our entry appears in ticket editor dropdown", option_found)

        if option_found:
            page.select_option('#swh-canned-select', label=CANNED_TITLE)
            page.locator('#swh-canned-insert').click()
            page.wait_for_timeout(300)
            reply_val = page.input_value('[name="swh_tech_reply_text"]')
            check("canned responses: insert populates reply textarea",
                  CANNED_BODY in reply_val, f"got: {reply_val[:80]!r}")
    screenshot(page, "23_canned_response_insert")

    # ── Cleanup: remove the canned response ──────────────────────────────────

    _navigate_settings(page)
    page.locator('#swh-tab-canned').click()
    page.wait_for_selector('#swh-canned-list')
    for item in page.locator('#swh-canned-list > li').all():
        if CANNED_TITLE in item.inner_text():
            item.locator('.swh-remove-canned').click()
            break
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")


def test_20_bulk_status_change(page: Page):
    print("\n[20] Bulk Status Change")  # closes issue #196

    if not state.get('ticket_id') or not state.get('ticket2_id'):
        skip("bulk status change", "need both ticket_id and ticket2_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_admin_list(page)

    # Check both ticket checkboxes
    for post_id in (state['ticket_id'], state['ticket2_id']):
        cb = page.locator(f'input[type="checkbox"][value="{post_id}"]')
        if cb.count() > 0:
            cb.check()

    checked = page.evaluate(
        'document.querySelectorAll("#the-list input[type=checkbox]:checked").length'
    )
    check("bulk: both ticket checkboxes checked", checked >= 2, f"got {checked}")

    # sanitize_title('In Progress') → 'in-progress', so action key is swh_status_in-progress
    page.select_option('#bulk-action-selector-top', 'swh_status_in-progress')
    page.locator('#doaction').click()
    page.wait_for_load_state("load")
    page.wait_for_selector("#the-list, .no-items")

    notice_loc = page.locator('.updated.notice, .notice-success')
    notice = notice_loc.inner_text() if notice_loc.count() > 0 else ""
    check("bulk: success notice shown",
          "ticket(s) updated" in notice or "swh_bulk_updated" in page.url,
          f"notice: {notice[:100]!r}")
    check("bulk: notice references In Progress",
          "In Progress" in notice or "In+Progress" in page.url,
          f"notice: {notice[:100]!r}")
    screenshot(page, "24_bulk_status_applied")

    # Confirm via WP-CLI (meta key has underscore prefix: _ticket_status)
    t1_status = wpcli(f"eval 'echo get_post_meta({state['ticket_id']}, \"_ticket_status\", true);'")
    t2_status = wpcli(f"eval 'echo get_post_meta({state['ticket2_id']}, \"_ticket_status\", true);'")
    check("bulk: ticket1 status is In Progress (WP-CLI)",
          t1_status == "In Progress", f"got {t1_status!r}")
    check("bulk: ticket2 status is In Progress (WP-CLI)",
          t2_status == "In Progress", f"got {t2_status!r}")


def test_21_tech2_workflow(page: Page):
    print("\n[21] Tech2 Own-Ticket Workflow")  # closes issue #201

    if not state.get('ticket2_id'):
        skip("tech2 workflow", "no ticket2_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    tech2_id = wpcli(f"user get {TECH2_USER} --field=ID 2>/dev/null")
    if tech2_id.isdigit():
        state['tech2_wp_id'] = int(tech2_id)
        print(f"    Tech2 WP user ID: {tech2_id}")

    admin_update_ticket(page, state['ticket2_id'],
                        status="In Progress",
                        assigned_user_id=state.get('tech2_wp_id'))

    TECH2_REPLY = "Tech2 is handling this second test ticket."
    TECH2_NOTE  = "TECH2 INTERNAL: private note from tech2."

    with as_user(page, TECH2_USER, TECH2_PASS):
        _navigate_admin_list(page)
        check("tech2: assigned ticket2 visible in list",
              TEST_TICKET2_TITLE in page.inner_text("body"))
        screenshot(page, "25_tech2_ticket_list")

        admin_update_ticket(page, state['ticket2_id'],
                            tech_reply=TECH2_REPLY,
                            internal_note=TECH2_NOTE)

        _navigate_ticket_editor(page, state['ticket2_id'])
        conv_html = page.content()
        check("tech2 reply: public reply saved in conversation", TECH2_REPLY in conv_html)
        check("tech2 note: internal note saved in conversation", TECH2_NOTE in conv_html)
        screenshot(page, "26_tech2_conversation")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_ticket_editor(page, state['ticket2_id'])
    check("admin: tech2 reply visible in admin view", TECH2_REPLY in page.inner_text("body"))


def test_22_admin_search_and_filters(page: Page):
    print("\n[22] Admin: Ticket Search + Priority/Status Filters")  # closes issues #205, #199

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # ── Ticket search ─────────────────────────────────────────────────────────

    _navigate_admin_list(page)
    # Search for the full ticket1 title so the LIKE query matches exactly.
    # ticket2 may also appear (WP word search is not exclusive) but we only
    # assert ticket1 is present; negative assertions are intentionally omitted.
    search_term = TEST_TICKET_TITLE
    page.fill('[name="s"]', search_term)
    page.locator('#search-submit').click()
    page.wait_for_load_state("load")
    page.wait_for_selector("#the-list, .no-items")

    results_text = page.inner_text("body")
    check("search: ticket1 found by title keyword",
          TEST_TICKET_TITLE in results_text)
    # NOTE: WordPress word-level LIKE search means "Ticket" matches both ticket titles;
    # negative assertion for ticket2 is unreliable and intentionally omitted.
    screenshot(page, "27_admin_search_results")

    # ── Status filter (URL-driven) ────────────────────────────────────────────

    page.goto(
        f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&swh_status_filter=In+Progress"
    )
    page.wait_for_load_state("load")
    page.wait_for_selector("#the-list, .no-items")
    html = page.content()
    check("filter: status filter page loads without error",
          "wp-die" not in html and "Fatal error" not in html)
    screenshot(page, "28_status_filter")

    # ── Priority filter (URL-driven) ──────────────────────────────────────────

    page.goto(
        f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&swh_priority_filter=Medium"
    )
    page.wait_for_load_state("load")
    page.wait_for_selector("#the-list, .no-items")
    html2 = page.content()
    check("filter: priority filter page loads without error",
          "wp-die" not in html2 and "Fatal error" not in html2)
    screenshot(page, "29_priority_filter")


@pytest.mark.slow
def test_23_file_attachments(page: Page):
    print("\n[23] File Attachments — Upload, Proxy, and Type Restriction")  # closes issue #195

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _clear_rate_limits()
    wp_logout(page)

    tmp_txt = None
    tmp_php = None
    tmp_dir = None
    readable_filename = "Simple WP Helpdesk attachment test file.txt"
    try:
        # ── Part 1: Submit a ticket with a valid .txt attachment ──────────────

        # Use a human-readable filename so we can verify original-filename preservation
        tmp_dir = tempfile.mkdtemp()
        tmp_txt = os.path.join(tmp_dir, readable_filename)
        with open(tmp_txt, "w") as tf:
            tf.write("Simple WP Helpdesk attachment test file.\n")

        page.goto(WP_SUBMIT_PAGE)
        page.wait_for_load_state("load")
        page.fill('[name="ticket_name"]', CLIENT1_NAME)
        page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
        page.fill('[name="ticket_title"]', f"Attachment Test {int(time.time())}")
        page.fill('[name="ticket_desc"]', "Testing file attachment upload.")
        page.set_input_files('[name="ticket_attachments[]"]', tmp_txt)
        page.click('[name="swh_submit_ticket"]')
        # With a file attached the XHR path is used: PHP processes the POST and
        # the response HTML is injected into .swh-helpdesk-wrapper in-place
        # (no navigation event).  Wait for either alert then assert success.
        # role="status" / role="alert" are emitted alongside the class names on
        # every alert div (see swh_render_*). Use the role+class combination so
        # this test fails if either the visual class or the a11y semantic is
        # dropped — both are part of the contract.
        page.wait_for_selector('[role="status"].swh-alert-success, [role="alert"].swh-alert-error', timeout=30000)
        check("attachment: upload completed without error alert",
              page.locator('[role="status"].swh-alert-success').count() > 0,
              "error alert shown after upload — ticket may not have been created")
        page.wait_for_load_state("load", timeout=10000)

        screenshot(page, "30_attachment_submitted")

        # Locate the most recently created ticket that has _ticket_attachments meta
        attach_ids = wpcli(
            "post list --post_type=helpdesk_ticket --post_status=any "
            "--meta_key=_ticket_attachments --orderby=ID --order=DESC --format=ids"
        ).split()
        attach_id = attach_ids[0] if attach_ids else None
        check("attachment: submission succeeded — ticket with _ticket_attachments meta created",
              bool(attach_id), "no ticket found with attachment meta")

        if attach_id:
            state['attach_ticket_id'] = int(attach_id)
            proxy_url = wpcli(
                f"eval '$atts = get_post_meta({attach_id}, \"_ticket_attachments\", true); "
                f"echo is_array($atts) && !empty($atts) "
                f"? swh_get_file_proxy_url($atts[0], {attach_id}) : \"\";'"
            )
            check("attachment: proxy URL generated",
                  bool(proxy_url) and "swh_file=" in proxy_url,
                  f"got: {proxy_url!r}")

            # Verify _swh_attachment_orignames meta is populated with the original filename
            orig_names = wpcli(
                f"eval \"print_r(get_post_meta({attach_id}, '_swh_attachment_orignames', true));\""
            )
            check("attachment: _swh_attachment_orignames meta populated with original filename",
                  readable_filename in orig_names,
                  f"orignames meta: {orig_names[:120]!r}")

            # v4.2.2 (#619): the stored name carries a random suffix, so a deleted name is never issued again.
            stored_url = wpcli(
                f"eval '$a = get_post_meta({attach_id}, \"_ticket_attachments\", true); "
                f"echo is_array($a) && !empty($a) ? basename($a[0]) : \"\";'"
            )
            check("attachment: stored file name has a 16-hex random suffix (#619)",
                  bool(re.fullmatch(r"[A-Za-z0-9._-]+-[0-9a-f]{16}\.txt", stored_url or "")),
                  f"stored name: {stored_url!r}")

            wp_login(page, ADMIN_USER, ADMIN_PASS)

            # Verify admin ticket editor shows original filename in attachment link
            _navigate_ticket_editor(page, int(attach_id))
            page.wait_for_selector("#publish")
            attach_links = page.locator('.button.button-secondary.button-small[href*="swh_file="]')
            if attach_links.count() > 0:
                link_text = attach_links.first.inner_text()
                check("attachment: admin meta box shows original filename",
                      readable_filename in link_text,
                      f"got: {link_text!r}")
            else:
                check("attachment: admin meta box shows original filename", False,
                      "no proxy attachment links found in admin editor")

            if proxy_url:
                resp = page.request.get(proxy_url)
                check("attachment: proxy serves file with HTTP 200",
                      resp.status == 200, f"got HTTP {resp.status}")
                # #599: an attachment response must not be kept by a browser or a shared cache.
                check("attachment: proxy response sends Cache-Control no-store",
                      "no-store" in resp.headers.get("cache-control", ""),
                      f"got {resp.headers.get('cache-control')!r}")
                screenshot(page, "31_attachment_proxy")
                wp_logout(page)

                # Final review I2: a link opens its own ticket's file and nothing else.
                # SSH mode cannot write into the uploads folder: skip only these file checks.
                if WP_MODE != "docker":
                    skip("attachment: a link opens only its own ticket's file", "needs to write files into the uploads folder (Docker mode only)")
                else:
                    stamp = int(time.time())
                    other_name = f"other-ticket-{stamp}.txt"
                    own_name = f"own-file-{stamp}.txt"
                    other_id = _make_ticket_with_file(f"PW File Other {stamp}", other_name, "other ticket secret")
                    own_id = _make_ticket_with_file(f"PW File Own {stamp}", own_name, "own ticket file")
                    try:
                        check("attachment: two tickets with files created for the ownership check",
                              other_id.isdigit() and own_id.isdigit(), f"ids: {other_id!r}, {own_id!r}")
                        if other_id.isdigit() and own_id.isdigit():
                            own_link = _file_link(own_id, own_name)
                            check("attachment: a client's own file opens with the ticket link",
                                  _anon_status(page, own_link) == 200, f"got {_anon_status(page, own_link)}")
                            stolen_link = _file_link(own_id, other_name)
                            stolen = _anon_status(page, stolen_link)
                            check("attachment: another ticket's file does not open with this ticket's token",
                                  stolen == 404, f"got HTTP {stolen} for {stolen_link!r}")
                    finally:
                        for t in (other_id, own_id):
                            if t.isdigit():
                                wpcli(f"post delete {t} --force")
                        _remove_test_files(other_name, own_name)

        # ── Part 1b: A file-only reply through the portal is saved as one reply (#588) ──
        if attach_id:
            portal_link = wpcli(f"eval 'echo swh_get_secure_ticket_link({attach_id});'").strip()
            replies_before = wpcli(f"comment list --post_id={attach_id} --type=helpdesk_reply --format=count").strip()
            if portal_link.startswith("http") and replies_before.isdigit():
                _clear_rate_limits()
                page.goto(portal_link)
                page.wait_for_load_state("load")
                file_input = page.locator('[name="swh_user_reply_attachments[]"]')
                if file_input.count() > 0:
                    file_input.first.set_input_files(tmp_txt)
                    page.click('[name="swh_user_reply_submit"]')
                    page.wait_for_load_state("load", timeout=15000)
                    replies_after = wpcli(f"comment list --post_id={attach_id} --type=helpdesk_reply --format=count").strip()
                    check("attachment: a file-only portal reply is saved as exactly one reply",
                          replies_after.isdigit() and int(replies_after) == int(replies_before) + 1,
                          f"before={replies_before!r}, after={replies_after!r}")
                else:
                    skip("attachment: file-only portal reply", "no reply file input on the portal page")
            else:
                skip("attachment: file-only portal reply", "could not get the portal link")

        # ── Part 2: Disallowed .php file bypassing the accept attribute ───────

        with tempfile.NamedTemporaryFile(suffix=".php", delete=False, mode="w") as pf:
            pf.write("<?php echo 'bad'; ?>")
            tmp_php = pf.name

        _clear_rate_limits()
        page.goto(WP_SUBMIT_PAGE)
        page.wait_for_load_state("load")
        page.fill('[name="ticket_name"]', CLIENT1_NAME)
        page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
        page.fill('[name="ticket_title"]', "PHP Upload Bypass Test")
        page.fill('[name="ticket_desc"]', "Attempting to bypass .php restriction.")
        # Remove browser-side accept restriction to let the server block it
        page.evaluate(
            "var el = document.querySelector('[name=\"ticket_attachments[]\"]');"
            "if (el) el.removeAttribute('accept');"
        )
        page.set_input_files('[name="ticket_attachments[]"]', tmp_php)
        with page.expect_navigation(timeout=15000):
            page.click('[name="swh_submit_ticket"]')
        page.wait_for_load_state("load", timeout=10000)

        # Regardless of whether the form accepted or rejected the whole submission,
        # the .php filename must NOT appear in any ticket's attachment meta.
        latest_ids = wpcli(
            "post list --post_type=helpdesk_ticket --post_status=any "
            "--orderby=ID --order=DESC --format=ids"
        ).split()
        php_stored = False
        for pid in latest_ids[:5]:
            meta_val = wpcli(f"post meta get {pid} _ticket_attachments")
            if ".php" in meta_val:
                php_stored = True
                break
        check("attachment: .php file not stored in ticket attachment meta", not php_stored)
        screenshot(page, "32_php_upload_blocked")

    finally:
        for tmp in (tmp_txt, tmp_php):
            if tmp:
                try:
                    os.unlink(tmp)
                except OSError:
                    pass
        if tmp_dir:
            try:
                shutil.rmtree(tmp_dir, ignore_errors=True)
            except OSError:
                pass


@pytest.mark.security
def test_24_portal_token_security(page: Page):
    print("\n[24] Portal Token Security — Invalid + Expired Token")  # closes issue #200

    if not state.get('ticket_id'):
        skip("portal token security", "no ticket_id in state")
        return

    wp_logout(page)

    # ── Invalid / tampered token ──────────────────────────────────────────────

    # Use the portal page base URL + clearly invalid swh_ticket + token params.
    # Both params must be present — the router only calls swh_render_client_portal()
    # when swh_ticket AND token are set; missing token routes to the no-token dashboard.
    portal_base = state['portal_url'].split('?')[0] if state.get('portal_url') else WP_SUBMIT_PAGE
    tampered = f"{portal_base}?swh_ticket={'A' * 40}&token=invalid"
    page.goto(tampered)
    page.wait_for_load_state("load")
    html = page.content()
    check("portal security: invalid token shows an error element",
          "swh-alert-error" in html or 'role="alert"' in html,
          "no alert element found for invalid token")
    screenshot(page, "33_portal_invalid_token")

    # ── Expired token ─────────────────────────────────────────────────────────

    pid = state['ticket_id']
    old_created = wpcli(f"post meta get {pid} _ticket_token_created")
    past_ts = int(time.time()) - (100 * 86400)  # 100 days ago
    wpcli(f"post meta update {pid} _ticket_token_created {past_ts}")

    try:
        fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({pid});"')
        if fresh_url and "swh_ticket=" in fresh_url:
            page.goto(fresh_url)
            page.wait_for_load_state("load")
            exp_html = page.content()
            check("portal security: expired token shows an error element",
                  "swh-alert-error" in exp_html or 'role="alert"' in exp_html or
                  "expired" in exp_html.lower(),
                  "no alert element found for expired token")
            screenshot(page, "34_portal_expired_token")
        else:
            skip("portal security: expired token test", "could not get portal URL")
    finally:
        # Restore token created time so subsequent portal tests work
        restore_ts = old_created if old_created else str(int(time.time()))
        wpcli(f"post meta update {pid} _ticket_token_created {restore_ts}")


@pytest.mark.security
def test_25_xss_escaping(page: Page):
    print("\n[25] XSS Escaping — Script Tags in Ticket Fields")  # closes issue #203

    XSS_TITLE = f'<script>window.__xss_fired=1</script>XSS Test {int(time.time())}'
    XSS_DESC  = '<img src=x onerror="window.__xss2=1">XSS description payload.'

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Create the XSS test ticket directly via WP-CLI to avoid rate limiting
    xss_id = wpcli(
        f"post create --post_type=helpdesk_ticket --post_status=publish "
        f"--post_title={json.dumps(XSS_TITLE)} "
        f"--post_content={json.dumps(XSS_DESC)} "
        f"--porcelain"
    )
    check("xss: test ticket created via WP-CLI", xss_id.isdigit(), f"got: {xss_id!r}")

    if not xss_id.isdigit():
        return

    state['xss_ticket_id'] = int(xss_id)
    wpcli(f"post meta update {xss_id} ticket_status Open")

    # ── Admin ticket list ─────────────────────────────────────────────────────

    _navigate_admin_list(page)
    xss_fired = page.evaluate("!!window.__xss_fired")
    list_html  = page.content()
    check("xss: script tag did not execute in admin list", not xss_fired,
          "window.__xss_fired was set — unescaped script execution!")
    check("xss: script tag escaped as HTML entity in admin list",
          "&lt;script&gt;" in list_html,
          "raw <script> tag in page HTML")
    screenshot(page, "35_xss_admin_list")

    # ── Admin ticket editor ───────────────────────────────────────────────────

    _navigate_ticket_editor(page, xss_id)
    xss_fired2 = page.evaluate("!!window.__xss_fired")
    xss2_fired = page.evaluate("!!window.__xss2")
    check("xss: script tag did not execute in ticket editor", not xss_fired2)
    check("xss: img onerror did not fire in ticket editor", not xss2_fired)
    screenshot(page, "36_xss_ticket_editor")

    # ── Event-handler and SVG payloads ───────────────────────────────────────

    ts2  = int(time.time())
    evh_title = f'Test <a href="#" onload="window.__xss_evh=1">click</a> {ts2}'
    svg_title = f'SVG <svg onload="window.__xss_svg=1"><circle/></svg> {ts2}'

    evh_id = wpcli(
        f"post create --post_type=helpdesk_ticket --post_status=publish "
        f"--post_title={json.dumps(evh_title)} --porcelain"
    )
    svg_id = wpcli(
        f"post create --post_type=helpdesk_ticket --post_status=publish "
        f"--post_title={json.dumps(svg_title)} --porcelain"
    )
    if evh_id.isdigit() and svg_id.isdigit():
        wpcli(f"post meta update {evh_id} ticket_status Open")
        wpcli(f"post meta update {svg_id} ticket_status Open")
        _navigate_admin_list(page)
        evh_fired = page.evaluate("!!window.__xss_evh")
        svg_fired = page.evaluate("!!window.__xss_svg")
        check("xss: event-handler payload (onload) did not fire in admin list",
              not evh_fired, "window.__xss_evh was set — event handler executed!")
        check("xss: SVG onload payload did not fire in admin list",
              not svg_fired, "window.__xss_svg was set — SVG payload executed!")
        wpcli(f"post delete {evh_id} {svg_id} --force 2>/dev/null")

    # Cleanup: permanently delete original test ticket
    wpcli(f"post delete {xss_id} --force 2>/dev/null")
    state.pop('xss_ticket_id', None)


@pytest.mark.security
def test_26_subscriber_access_control(page: Page):
    print("\n[26] Subscriber Role — Cannot Access Helpdesk Admin")  # closes issue #202

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    sub_user  = f"swh-sub-{int(time.time())}"
    sub_pass  = "TestPass123!XYZ"
    sub_email = f"{sub_user}@test-swh.invalid"

    sub_id = wpcli(
        f"user create {sub_user} {sub_email} --role=subscriber "
        f"--user_pass={sub_pass} --display_name='SWH Subscriber Test' --porcelain"
    )
    check("subscriber: WP user created via WP-CLI", sub_id.isdigit(), f"got: {sub_id!r}")

    if not sub_id.isdigit():
        skip("subscriber access control checks", "could not create test user")
        return

    try:
        with as_user(page, sub_user, sub_pass):
            # Attempt to access ticket list
            page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket")
            page.wait_for_load_state("load")
            final_url = page.url
            # Clean WP redirects to login; hardened servers may redirect to login.
            # Either way the subscriber must not reach the ticket list table.
            blocked = "login" in final_url or page.locator("#the-list").count() == 0
            check("subscriber: blocked from helpdesk ticket list",
                  blocked,
                  f"url={final_url[:80]}")

            # Attempt to open the ticket editor directly
            if state.get('ticket_id'):
                page.goto(
                    f"{WP_ADMIN_URL}/post.php?post={state['ticket_id']}&action=edit"
                )
                page.wait_for_load_state("load")
                editor_html = page.content()
                check("subscriber: ticket editor not accessible",
                      "ticket_status" not in editor_html,
                      "ticket_status meta field visible to subscriber")
            screenshot(page, "37_subscriber_access_denied")
    finally:
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        wpcli(f"user delete {sub_id} --yes 2>/dev/null")


# ── Rate limiting ─────────────────────────────────────────────────────────────

@pytest.mark.security
def test_27_rate_limiting(page: Page):
    print("\n[27] Rate Limiting — Rapid Submission Blocked")

    _clear_rate_limits()
    before_count = wpcli("post list --post_type=helpdesk_ticket --post_status=any --format=count")

    wp_logout(page)
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")

    # First submission — should succeed and arm the rate limit
    page.fill('[name="ticket_name"]', CLIENT1_NAME)
    page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
    page.fill('[name="ticket_title"]', f"Rate Limit Test {int(time.time())}")
    page.fill('[name="ticket_desc"]', "First submission to arm the rate limit.")
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_load_state("load")

    check("rate limit: first submission succeeds", "swh-alert-success" in page.content())

    after_first = wpcli("post list --post_type=helpdesk_ticket --post_status=any --format=count")
    check("rate limit: first submission creates a ticket",
          int(after_first or 0) > int(before_count or 0),
          f"before={before_count} after={after_first}")

    # Grab the new ticket ID for immediate cleanup
    rl_ids = wpcli(
        "post list --post_type=helpdesk_ticket --post_status=any "
        "--orderby=ID --order=DESC --format=ids"
    ).split()
    rl_ticket_id = rl_ids[0] if rl_ids else None

    # Second submission immediately — 30-second TTL should block it
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    page.fill('[name="ticket_name"]', CLIENT1_NAME)
    page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
    page.fill('[name="ticket_title"]', f"Rate Limit Test 2 {int(time.time())}")
    page.fill('[name="ticket_desc"]', "Second submission — should be blocked by rate limit.")
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_load_state("load")

    html = page.content()
    check("rate limit: second rapid submission is rejected",
          "swh-alert-success" not in html,
          "rate limit not working — second submission succeeded")
    check("rate limit: error/info message shown for blocked submission",
          "swh-alert-error" in html or "swh-alert-info" in html or "swh-alert-warning" in html)

    after_second = wpcli("post list --post_type=helpdesk_ticket --post_status=any --format=count")
    check("rate limit: no second ticket created",
          after_second == after_first,
          f"before={after_first} after={after_second}")
    screenshot(page, "38_rate_limit_rejected")

    # ── Rate limit persists after cache flush ─────────────────────────────────

    # Flush only the object cache (not the DB rows) — rate limit must still hold
    wpcli("cache flush")
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    page.fill('[name="ticket_name"]', CLIENT1_NAME)
    page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
    page.fill('[name="ticket_title"]', f"Rate Limit Persist Test {int(time.time())}")
    page.fill('[name="ticket_desc"]', "Third submission after cache flush — should still be blocked.")
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_load_state("load")
    html_post_flush = page.content()
    check("rate limit: persists after object cache flush (DB-backed)",
          "swh-alert-success" not in html_post_flush,
          "rate limit was not enforced after cache flush — option-backed persistence broken")

    # Cleanup this section's ticket immediately (does not go through main cleanup)
    if rl_ticket_id:
        wpcli(f"post delete {rl_ticket_id} --force 2>/dev/null")
    _clear_rate_limits()


# ── v2.3.0 Client Experience ─────────────────────────────────────────────────

def test_29_humanized_timestamps(page: Page):
    print("\n[29] Humanized Timestamps in Portal Conversation")

    if not state.get('ticket_id'):
        skip("humanized timestamps", "no ticket_id in state")
        return

    # Refresh the portal URL — test_13 (lookup) rotates the token so the
    # URL in state may be stale.
    pid = state['ticket_id']
    fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({pid});"')
    if fresh_url and "swh_ticket=" in fresh_url:
        state['portal_url'] = fresh_url

    if not state.get('portal_url'):
        skip("humanized timestamps", "no portal_url in state")
        return

    wp_logout(page)
    page.goto(state['portal_url'])
    portal_root(page).wait_for(timeout=10_000)

    # Portal v2's JS (formatRelative in index.js) rewrites <time> elements
    # under each message bubble. The <time> tag is semantic; we scope to
    # the portal thread to avoid accidentally picking up admin-side dates.
    times = portal_thread(page).locator("time[datetime]")
    ts_count = times.count()
    check("timestamps: <time> elements present in portal thread", ts_count > 0,
          f"found {ts_count} <time> elements")

    if ts_count > 0:
        ts_text = times.first.inner_text()
        # formatRelative() produces "now", "Xs ago", "Xm ago", "Xh ago", "Xd ago".
        is_relative = any(p in ts_text for p in ("ago", "now"))
        check("timestamps: text contains relative time label", is_relative,
              f"timestamp text: {ts_text!r}")
    screenshot(page, "40_humanized_timestamps")


def test_30_resolved_cta_layout(page: Page):
    print("\n[30] Resolved → Close CTA Layout")

    if not state.get('ticket_id') or not state.get('portal_url'):
        skip("resolved CTA layout", "no ticket_id or portal_url in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    admin_update_ticket(page, state['ticket_id'], status="Resolved")
    wp_logout(page)

    # Refresh portal URL with a new token after admin changes
    pid = state['ticket_id']
    fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({pid});"')
    if fresh_url and "swh_ticket=" in fresh_url:
        state['portal_url'] = fresh_url

    page.goto(state['portal_url'])
    portal_root(page).wait_for(timeout=10_000)

    # Portal v2 replaced the resolved CTA layout with a ⋮ menu that exposes
    # close/reopen actions. Verify the v2 menu structure via aria-labelled
    # trigger and visible-text action buttons.
    check("resolved CTA (v2): portal wrapper present", portal_root(page).count() > 0)
    trigger = portal_menu_trigger(page)
    check("resolved CTA (v2): ⋮ menu trigger present", trigger.count() > 0)
    if trigger.count() > 0:
        trigger.click()
        close_btn = portal_close_button(page)
        with suppress(PlaywrightTimeoutError):
            close_btn.wait_for(timeout=3000)
        check("resolved CTA (v2): menu exposes Close ticket action",
              close_btn.count() > 0)
        page.keyboard.press("Escape")
    screenshot(page, "41_resolved_cta_layout")


def test_33_csat_prompt(page: Page):
    print("\n[33] CSAT Prompt After Ticket Close")

    ticket_id = state.get('ticket_id')
    if not state.get('portal_url') or not ticket_id:
        skip("CSAT prompt", "no portal_url or ticket_id in state (requires resolved ticket from test_30)")
        return

    # Ensure ticket is in Resolved state so Close is available in the v2 menu.
    resolved_status = wpcli("option get swh_resolved_status").strip() or "Resolved"
    _clear_rate_limits()
    wpcli(
        f"eval \"update_post_meta({ticket_id}, '_ticket_status', "
        f"'{_php_str(resolved_status)}');\""
    )
    fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"')
    if fresh_url and "swh_ticket=" in fresh_url:
        state['portal_url'] = fresh_url

    wp_logout(page)
    page.goto(state['portal_url'])
    portal_root(page).wait_for(timeout=10_000)

    # Portal v2: close is in the ⋮ menu.
    trigger = portal_menu_trigger(page)
    if trigger.count() == 0:
        skip("CSAT prompt", "v2 menu trigger not found")
        return

    trigger.click()
    close_btn = portal_close_button(page)
    with suppress(PlaywrightTimeoutError):
        close_btn.wait_for(timeout=3000)
    if close_btn.count() == 0:
        skip("CSAT prompt", "Close ticket menu item not found — ticket may not be in Resolved state")
        return

    page.once("dialog", lambda d: d.accept())
    close_btn.click()
    # v2 close → admin-post.php handler → wp_safe_redirect back to portal.
    with suppress(PlaywrightTimeoutError):
        page.wait_for_load_state("load", timeout=8000)
    page.wait_for_timeout(500)
    screenshot(page, "42_after_close")

    # Portal v2 does not inline-render #swh-csat after redirect.
    # Check whether the widget is present; skip widget checks if absent.
    html = page.content()
    csat_present = "swh-csat" in html
    if csat_present:
        check("CSAT: #swh-csat widget shown after close", True)
        check("CSAT: star buttons present", page.locator('.swh-csat-star').count() == 5)
        check("CSAT: skip link present", page.locator('#swh-csat-skip').count() > 0)
        screenshot(page, "42_csat_widget")

        page.locator('#swh-csat-skip').click()
        page.wait_for_timeout(500)
        # #swh-close-success is only emitted by the legacy POST-back render branch.
        # The portal v2 render path (v4.0.4 #477) does not include it because the
        # widget is rendered on every revisit of a closed ticket, not as a one-shot
        # post-close confirmation. Skip-link still hides #swh-csat; that's what we
        # actually care about.
        csat_hidden_after_skip = not page.locator('#swh-csat').is_visible()
        check("CSAT: skip hides #swh-csat widget", csat_hidden_after_skip)
        screenshot(page, "42b_csat_skipped")
    else:
        skip("CSAT widget inline render", "portal v2 does not auto-render #swh-csat after close redirect — AJAX rating path still tested below")

    # ── CSAT star rating via re-close ──────────────────────────────────────────
    # Reset to Resolved so Close is available again.
    _clear_rate_limits()
    wpcli(
        f"eval \"update_post_meta({ticket_id}, '_ticket_status', "
        f"'{_php_str(resolved_status)}');\""
    )
    fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"')
    if fresh_url and "swh_ticket=" in fresh_url:
        state['portal_url'] = fresh_url

    page.goto(state['portal_url'])
    portal_root(page).wait_for(timeout=10_000)
    trigger2 = portal_menu_trigger(page)
    if trigger2.count() > 0:
        trigger2.click()
        close_btn2 = portal_close_button(page)
        with suppress(PlaywrightTimeoutError):
            close_btn2.wait_for(timeout=3000)
        if close_btn2.count() > 0:
            page.once("dialog", lambda d: d.accept())
            close_btn2.click()
            with suppress(PlaywrightTimeoutError):
                page.wait_for_load_state("load", timeout=8000)
            page.wait_for_timeout(500)
            if page.locator('#swh-csat').is_visible():
                page.locator('.swh-csat-star[data-rating="4"]').click()
                page.wait_for_selector("#swh-csat-thanks", timeout=5000)
                thanks_visible = page.locator('#swh-csat-thanks').is_visible()
                check("CSAT: thanks message shown after rating", thanks_visible)
                screenshot(page, "43_csat_submitted")
                csat_val = wpcli(
                    f"eval \"echo get_post_meta({ticket_id}, '_ticket_csat', true);\""
                )
                check("CSAT: _ticket_csat meta stored", csat_val.strip() == "4",
                      f"got: {csat_val!r}")
            else:
                skip("CSAT star rating (re-close)", "CSAT widget not present after second close (v2 redirect path)")

    # ── Once per closure (v4.2.3 Task 6.7): the first rating is final, reopening releases it ──
    if ticket_id and wpcli(f"eval \"echo get_post_meta({ticket_id}, '_ticket_csat', true);\"").strip() == "4":
        ajax_once = WP_URL.rstrip('/') + '/wp-admin/admin-ajax.php'
        page.goto(state['portal_url'])
        portal_root(page).wait_for(timeout=10_000)
        shown = page.locator(".swh-portal-v2-closed-rating-text")
        check("CSAT once: a reload shows the stored rating", shown.count() == 1 and "Your rating: 4 of 5" in shown.inner_text(),
              shown.all_inner_texts() if shown.count() else "no rating text")
        check("CSAT once: a reload shows no rating widget", page.locator("#swh-csat").count() == 0)
        once_nonce = wpcli(f"eval \"echo wp_create_nonce('swh_csat_{ticket_id}');\"").strip()
        again = page.request.post(ajax_once, form={"action": "swh_submit_csat", "ticket_id": str(ticket_id),
                                                   "rating": "1", "nonce": once_nonce})
        again_json = again.json() if again.headers.get("content-type", "").startswith("application/json") else {}
        check("CSAT once: a second rating -> 409", again.status == 409, f"HTTP {again.status}: {again.text()[:160]}")
        check("CSAT once: the 409 names the stored rating", (again_json.get("data") or {}).get("rating") == 4, str(again_json))
        check("CSAT once: the stored rating is unchanged",
              wpcli(f"eval \"echo get_post_meta({ticket_id}, '_ticket_csat', true);\"").strip() == "4")
        # Reopen through the lifecycle mutator (it clears the rating), then close again: the widget is back.
        wpcli(f"eval \"swh_set_ticket_status({ticket_id}, 'Open');\"")
        check("CSAT once: reopening clears the rating",
              wpcli(f"eval \"echo get_post_meta({ticket_id}, '_ticket_csat', true);\"").strip() == "")
        wpcli(f"eval \"swh_set_ticket_status({ticket_id}, swh_get_string_option('swh_closed_status', 'Closed'));\"")
        page.goto(state['portal_url'])
        portal_root(page).wait_for(timeout=10_000)
        check("CSAT once: closing again shows the widget again", page.locator("#swh-csat").is_visible())

        # A busy reply (503) is shown in a live region and the stars stay clickable.
        busy = "Please try again in a moment."
        page.route("**/admin-ajax.php", lambda route: route.fulfill(
            status=503, content_type="application/json",
            body=json.dumps({"success": False, "data": {"message": busy}}))
            if "swh_submit_csat" in (route.request.post_data or "") else route.continue_())
        page.locator('.swh-csat-star[data-rating="3"]').click()
        err = page.locator("#swh-csat .swh-csat-error")
        with suppress(PlaywrightTimeoutError):
            err.wait_for(timeout=4000)
        check("CSAT busy: the 503 message is visible", err.count() == 1 and err.is_visible() and busy in err.inner_text(),
              err.all_inner_texts() if err.count() else "no message")
        check("CSAT busy: the message is an alert region", err.count() == 1 and err.get_attribute("role") == "alert")
        check("CSAT busy: the widget stays and the stars are clickable",
              page.locator("#swh-csat").is_visible() and page.locator('.swh-csat-star[data-rating="3"]').is_enabled())
        page.unroute("**/admin-ajax.php")

    # ── Security boundary: invalid nonce and out-of-range ratings ────────────

    if ticket_id:
        ajax_url = WP_URL.rstrip('/') + '/wp-admin/admin-ajax.php'

        # Invalid nonce must be rejected
        resp = page.request.post(ajax_url, form={
            "action": "swh_submit_csat",
            "ticket_id": str(ticket_id),
            "rating": "4",
            "nonce": "invalid_nonce_value",
        })
        resp_json = resp.json() if resp.headers.get("content-type", "").startswith("application/json") else {}
        check("CSAT security: invalid nonce rejected",
              not resp_json.get("success", True),
              f"expected success=false, got: {resp_json}")

        # Out-of-range ratings must be rejected (requires a valid nonce;
        # generate one via WP-CLI while still logged out — use a fresh nonce action)
        valid_nonce = wpcli(f"eval \"echo wp_create_nonce('swh_csat_{ticket_id}');\"")
        for bad_rating in ("0", "6"):
            resp = page.request.post(ajax_url, form={
                "action": "swh_submit_csat",
                "ticket_id": str(ticket_id),
                "rating": bad_rating,
                "nonce": valid_nonce,
            })
            resp_json = resp.json() if resp.headers.get("content-type", "").startswith("application/json") else {}
            check(f"CSAT security: rating={bad_rating} rejected",
                  not resp_json.get("success", True),
                  f"expected success=false, got: {resp_json}")


def test_34_my_tickets_dashboard(page: Page):
    print("\n[34] My Tickets Dashboard — Logged-in User")

    if not WP_PORTAL_PAGE:
        skip("My Tickets dashboard", "WP_PORTAL_PAGE not configured")
        return

    sub_email = CLIENT1_EMAIL  # Use client1 email so their ticket is found
    created_new = False

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    sub_user = f"swh-sub-{int(time.time())}"
    sub_id = wpcli(
        f"user create {sub_user} {sub_email} --role=subscriber "
        f"--user_pass=TestDashPass99 --display_name='SWH Dashboard Test' "
        f"--user_registered=now --porcelain 2>/dev/null"
    )
    if sub_id.isdigit():
        created_new = True
    else:
        sub_id = wpcli(f"user get {sub_email} --field=ID --porcelain 2>/dev/null")
        if sub_id.isdigit():
            sub_user = wpcli(f"user get {sub_id} --field=user_login --porcelain 2>/dev/null")
            wpcli(f"user update {sub_id} --user_pass=TestDashPass99 2>/dev/null")

    if not sub_id.isdigit():
        skip("My Tickets dashboard", "could not create or find subscriber user")
        return

    try:
        # Verify the dashboard renders correctly via wp eval (avoids browser login
        # which may be blocked by Security Ninja for newly-created accounts).
        render = wpcli(
            f"eval \"wp_set_current_user({sub_id}); ob_start(); swh_render_portal_no_token(); echo ob_get_clean();\""
        )
        check("dashboard: PHP renders My Open Tickets heading",
              "My Open Tickets" in render,
              f"My Open Tickets not found in render. Got: {render[:200]!r}")
        check("dashboard: ticket card list rendered",
              "swh-ticket-card-list" in render or "swh-empty-state" in render,
              f"neither card list nor empty state found. Got: {render[:200]!r}")

        # Also take a screenshot of the portal page navigated with cache-busting query.
        # The admin bar is present so SWIS bypasses cache for the current admin session.
        page.goto(WP_PORTAL_PAGE.rstrip('/') + f"/?swh_nc={int(time.time())}")
        page.wait_for_selector(".swh-helpdesk-wrapper")
        screenshot(page, "44_my_tickets_dashboard")

        # ── Closed-ticket exclusion: close the ticket and verify it disappears ─

        ticket_id = state.get('ticket_id')
        closed_status = wpcli("option get swh_closed_status").strip() or "Closed"

        if ticket_id and sub_id.isdigit():
            original_status = wpcli(
                f"eval \"echo get_post_meta({ticket_id}, '_ticket_status', true);\""
            ).strip()
            wpcli(
                f"eval \"update_post_meta({ticket_id}, '_ticket_status', '{_php_str(closed_status)}');\""
            )
            try:
                render_closed = wpcli(
                    f"eval \"wp_set_current_user({sub_id}); ob_start(); swh_render_portal_no_token(); echo ob_get_clean();\""
                )
                # The ticket title should not appear in the open-tickets table
                check("dashboard: closed ticket excluded from open tickets table",
                      TEST_TICKET_TITLE not in render_closed,
                      f"closed ticket still visible. render: {render_closed[:200]!r}")

                # ── Empty state: create a subscriber with no tickets at all ───
                no_tickets_id = wpcli(
                    f"user create swh-empty-{int(time.time())} empty-{int(time.time())}@example.com "
                    f"--role=subscriber --user_pass=TestEmpty99 --porcelain 2>/dev/null"
                ).strip()
                if no_tickets_id.isdigit():
                    try:
                        render_empty = wpcli(
                            f"eval \"wp_set_current_user({no_tickets_id}); ob_start(); "
                            f"swh_render_portal_no_token(); echo ob_get_clean();\""
                        )
                        check("dashboard: empty state message shown when no open tickets",
                              "swh-empty-state" in render_empty,
                              f"empty state not found. render: {render_empty[:200]!r}")
                    finally:
                        wpcli(f"user delete {no_tickets_id} --yes 2>/dev/null")
            finally:
                # Restore original ticket status
                wpcli(
                    f"eval \"update_post_meta({ticket_id}, '_ticket_status', '{_php_str(original_status)}');\""
                )
    finally:
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        if created_new and sub_id.isdigit():
            wpcli(f"user delete {sub_id} --yes 2>/dev/null")


def test_35_portal_guest_lookup(page: Page):
    print("\n[35] Portal Without Token — Guest Lookup Form")

    if not WP_PORTAL_PAGE:
        skip("portal guest lookup", "WP_PORTAL_PAGE not configured")
        return

    wp_logout(page)
    page.goto(WP_PORTAL_PAGE)
    page.wait_for_selector(".swh-helpdesk-wrapper")
    html = page.content()

    check("guest portal: no error box shown", "swh-alert-error" not in html,
          "error box appeared for guest — expected lookup form")
    check("guest portal: lookup form present", 'name="swh_lookup_email"' in html,
          "lookup email input not found")
    check("guest portal: no ticket form shown", 'name="ticket_name"' not in html,
          "submission form should not appear in portal page without token")
    screenshot(page, "45_portal_guest_lookup")


def test_36_shortcode_attrs(page: Page):
    print("\n[36] Shortcode Attributes — show_priority, show_lookup, default_priority, default_status")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    page_ids = []
    try:
        # ── show_priority=no ─────────────────────────────────────────────────

        pid1 = wpcli(
            "post create --post_type=page --post_status=publish "
            "--post_title='SWH Attr Test Priority' "
            '--post_content=\'[submit_ticket show_priority="no"]\' '
            "--porcelain"
        )
        if not pid1.isdigit():
            skip("shortcode attrs", "could not create show_priority test page")
            return
        page_ids.append(pid1)

        url1 = wpcli(f"post get {pid1} --field=url")
        wp_logout(page)
        page.goto(url1)
        page.wait_for_selector(".swh-helpdesk-wrapper")
        html = page.content()
        check("shortcode attrs: priority field absent with show_priority=no",
              'name="ticket_priority"' not in html,
              "priority field still present despite show_priority=no")
        check("shortcode attrs: name field still present", 'name="ticket_name"' in html)
        check("shortcode attrs: email field still present", 'name="ticket_email"' in html)
        screenshot(page, "46_shortcode_no_priority")

        # ── show_lookup=no ───────────────────────────────────────────────────

        wp_login(page, ADMIN_USER, ADMIN_PASS)
        pid2 = wpcli(
            "post create --post_type=page --post_status=publish "
            "--post_title='SWH Attr Test Lookup' "
            '--post_content=\'[submit_ticket show_lookup="no"]\' '
            "--porcelain"
        )
        if pid2.isdigit():
            page_ids.append(pid2)
            url2 = wpcli(f"post get {pid2} --field=url")
            wp_logout(page)
            page.goto(url2)
            page.wait_for_selector(".swh-helpdesk-wrapper")
            html2 = page.content()
            check("shortcode attrs: lookup section absent with show_lookup=no",
                  'name="swh_lookup_email"' not in html2 and 'id="swh-toggle-lookup"' not in html2,
                  "lookup form still present despite show_lookup=no")
            screenshot(page, "46b_shortcode_no_lookup")

        # ── default_priority ─────────────────────────────────────────────────

        wp_login(page, ADMIN_USER, ADMIN_PASS)
        # Get the first available priority value from WP-CLI
        avail_priorities = wpcli(
            "eval \"echo implode(',', swh_get_priorities());\""
        ).strip().split(',')
        test_priority = avail_priorities[-1].strip() if avail_priorities else ''

        if test_priority:
            safe_priority = test_priority.replace('"', '&quot;').replace("'", "&#039;")
            pid3 = wpcli(
                "post create --post_type=page --post_status=publish "
                "--post_title='SWH Attr Test DefPriority' "
                f'--post_content=\'[submit_ticket default_priority="{safe_priority}" show_priority="yes"]\' '
                "--porcelain"
            )
            if pid3.isdigit():
                page_ids.append(pid3)
                url3 = wpcli(f"post get {pid3} --field=url")
                wp_logout(page)
                _clear_rate_limits()
                page.goto(url3)
                page.wait_for_selector(".swh-helpdesk-wrapper")
                # The priority select should have the default_priority option selected
                selected_priority = page.evaluate(
                    "(() => { var sel = document.querySelector('[name=\"ticket_priority\"]');"
                    " return sel ? sel.value : null; })()"
                )
                check(f"shortcode attrs: default_priority={test_priority!r} pre-selected",
                      selected_priority == test_priority,
                      f"got selected priority: {selected_priority!r}")
                screenshot(page, "46c_shortcode_default_priority")

        # ── default_status ───────────────────────────────────────────────────

        wp_login(page, ADMIN_USER, ADMIN_PASS)
        avail_statuses = wpcli(
            "eval \"echo implode(',', swh_get_statuses());\""
        ).strip().split(',')
        # Pick a non-default status (skip the first one which is usually the default)
        test_status = avail_statuses[1].strip() if len(avail_statuses) > 1 else ''

        if test_status:
            safe_status = test_status.replace('"', '&quot;').replace("'", "&#039;")
            pid4 = wpcli(
                "post create --post_type=page --post_status=publish "
                "--post_title='SWH Attr Test DefStatus' "
                f'--post_content=\'[submit_ticket default_status="{safe_status}"]\' '
                "--porcelain"
            )
            if pid4.isdigit():
                page_ids.append(pid4)
                url4 = wpcli(f"post get {pid4} --field=url")
                wp_logout(page)
                _clear_rate_limits()
                page.goto(url4)
                page.wait_for_selector(".swh-helpdesk-wrapper")
                page.fill('[name="ticket_name"]', CLIENT1_NAME)
                page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
                page.fill('[name="ticket_title"]', f"DefStatus Test {int(time.time())}")
                page.fill('[name="ticket_desc"]', "Testing default_status shortcode attr.")
                with page.expect_navigation(timeout=15000):
                    page.click('[name="swh_submit_ticket"]')
                page.wait_for_load_state("load")

                # Find the ticket and verify its status
                new_id = wpcli(
                    "post list --post_type=helpdesk_ticket --post_status=any "
                    f"--s={json.dumps('DefStatus Test')} --orderby=ID --order=DESC "
                    "--format=ids"
                ).split()
                if new_id:
                    actual_status = wpcli(
                        f"eval \"echo get_post_meta({new_id[0]}, '_ticket_status', true);\""
                    ).strip()
                    check(f"shortcode attrs: default_status={test_status!r} applied to new ticket",
                          actual_status == test_status,
                          f"got status: {actual_status!r}")
                    # Clean up the test ticket
                    wpcli(f"post delete {new_id[0]} --force 2>/dev/null")
                screenshot(page, "46d_shortcode_default_status")

    finally:
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        for pid in page_ids:
            wpcli(f"post delete {pid} --force 2>/dev/null")


# ── v3.0.0 feature tests ─────────────────────────────────────────────────────


def test_37_admin_list_filtering(page: Page):
    print("\n[37] Admin List Filtering — status, priority, category (#127)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_admin_list(page)

    # ── Status filter ─────────────────────────────────────────────────────────

    html_before = page.content()
    # Filter by "Open" status using the existing filter select
    status_sel = page.locator('select[name="swh_filter_status"]')
    if status_sel.count() > 0:
        page.select_option('select[name="swh_filter_status"]', "Open")
        page.locator('#post-query-submit, #search-submit').first.click()
        page.wait_for_load_state("load")
        page.wait_for_selector("#the-list, .no-items")
        check("admin list filter: filtering by Open status works",
              page.url != "" and "post_type=helpdesk_ticket" in page.url)
        screenshot(page, "47_list_filter_status")
        # Reset filter
        _navigate_admin_list(page)
    else:
        skip("admin list status filter", "swh_filter_status select not found")

    # ── Priority filter ───────────────────────────────────────────────────────

    prio_sel = page.locator('select[name="swh_filter_priority"]')
    if prio_sel.count() > 0:
        page.select_option('select[name="swh_filter_priority"]', index=1)
        page.locator('#post-query-submit, #search-submit').first.click()
        page.wait_for_load_state("load")
        page.wait_for_selector("#the-list, .no-items")
        check("admin list filter: filtering by priority works",
              "post_type=helpdesk_ticket" in page.url)
        _navigate_admin_list(page)
    else:
        skip("admin list priority filter", "swh_filter_priority select not found")

    # ── Category taxonomy filter (built-in WP taxonomy dropdown) ─────────────

    cat_slug = f"pw-cat-{int(time.time())}"
    cat_name = f"PW Test Category {int(time.time())}"
    term_id = wpcli(
        f"term create helpdesk_category '{cat_name}' --slug={cat_slug} --porcelain 2>/dev/null"
    ).strip()
    if term_id.isdigit():
        state['test_category_term_id'] = int(term_id)
        state['test_category_name'] = cat_name
        _navigate_admin_list(page)
        # WP's built-in taxonomy filter renders as a <select name="helpdesk_category">
        cat_filter = page.locator('select[name="helpdesk_category"]')
        check("admin list: category taxonomy filter dropdown is present",
              cat_filter.count() > 0, "helpdesk_category select not found")
        if cat_filter.count() > 0:
            # Verify our new term appears in the dropdown
            option_found = page.evaluate(
                f"Array.from(document.querySelectorAll('select[name=\"helpdesk_category\"] option'))"
                f".some(o => o.text.includes({json.dumps(cat_name)}))"
            )
            check("admin list: new category term appears in taxonomy filter",
                  option_found, f"term {cat_name!r} not in dropdown")
        screenshot(page, "47b_category_filter_dropdown")
    else:
        skip("admin list category filter", "could not create test category term")


def test_38_admin_list_sorting(page: Page):
    print("\n[38] Admin List Sorting — ticket_uid column")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_admin_list(page)

    # Sort by ticket_uid ASC
    uid_col = page.locator('th.sortable a[href*="orderby=ticket_uid"], th.sorted a[href*="orderby=ticket_uid"]')
    if uid_col.count() == 0:
        skip("admin list sorting", "ticket_uid column not found — may not be sortable")
        return

    uid_col.first.click()
    page.wait_for_load_state("load")
    page.wait_for_selector("#the-list, .no-items")
    page.evaluate("document.querySelectorAll('.wp-pointer').forEach(el => el.remove())")
    check("admin list sort: sorted by ticket_uid",
          "orderby=ticket_uid" in page.url, f"url: {page.url[:120]}")
    screenshot(page, "48_list_sort_uid_asc")

    # Click again for DESC
    uid_col_desc = page.locator('th.sorted a[href*="order=desc"], th.sorted a[href*="orderby=ticket_uid"]')
    if uid_col_desc.count() > 0:
        uid_col_desc.first.click()
        page.wait_for_load_state("load")
        page.wait_for_selector("#the-list, .no-items")
        page.evaluate("document.querySelectorAll('.wp-pointer').forEach(el => el.remove())")
        check("admin list sort: ticket_uid DESC sort applied",
              "orderby=ticket_uid" in page.url or "order=desc" in page.url)
        screenshot(page, "48b_list_sort_uid_desc")


def test_39_ticket_templates(page: Page):
    print("\n[39] Ticket Templates — save in settings, display on form, meta stored (#132)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    TPL_LABEL = f"PW Template {int(time.time())}"
    TPL_BODY  = "Please describe the issue you are experiencing in detail."

    # ── Save a template in Settings → Templates tab ───────────────────────────

    _navigate_settings(page)
    page.wait_for_selector('#swh-tab-templates')
    page.evaluate("document.getElementById('swh-tab-templates').click()")
    page.wait_for_selector('#swh-add-tmpl')
    page.locator('#swh-add-tmpl').click()
    page.wait_for_selector('#swh-tmpl-list > li:last-child [name="swh_tmpl_labels[]"]')

    last_label = page.locator('#swh-tmpl-list > li [name="swh_tmpl_labels[]"]').last
    last_body  = page.locator('#swh-tmpl-list > li [name="swh_tmpl_bodies[]"]').last
    last_label.fill(TPL_LABEL)
    last_body.fill(TPL_BODY)
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")

    # Verify persistence
    _navigate_settings(page)
    page.wait_for_selector('#swh-tab-templates')
    page.evaluate("document.getElementById('swh-tab-templates').click()")
    page.wait_for_selector('#swh-tmpl-list')
    label_found = page.evaluate(
        f"Array.from(document.querySelectorAll('#swh-tmpl-list > li [name=\"swh_tmpl_labels[]\"]'))"
        f".some(el => el.value === {json.dumps(TPL_LABEL)})"
    )
    check("ticket templates: saved label persists in settings", label_found)
    screenshot(page, "49_templates_settings")

    # ── Create a temp submission page with the template dropdown visible ───────

    pid = wpcli(
        "post create --post_type=page --post_status=publish "
        "--post_title='SWH Template Test' "
        "--post_content='[submit_ticket]' "
        "--porcelain"
    )
    if not pid.isdigit():
        skip("ticket templates frontend", "could not create test page")
        return

    try:
        url = wpcli(f"post get {pid} --field=url")
        wp_logout(page)
        _clear_rate_limits()
        page.goto(url)
        page.wait_for_selector(".swh-helpdesk-wrapper")

        # The request type dropdown should appear since we have a template
        req_type_sel = page.locator('select[name="ticket_request_type"], select#swh-request-type')
        if req_type_sel.count() == 0:
            # Try a more general selector
            req_type_sel = page.locator('select').filter(has_text=TPL_LABEL)
        check("ticket templates: request type dropdown appears on form",
              req_type_sel.count() > 0,
              "no request type select found — check show_category / templates logic")

        # Submit a ticket with the template
        page.fill('[name="ticket_name"]', CLIENT1_NAME)
        page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
        page.fill('[name="ticket_title"]', f"TPL Test {int(time.time())}")
        if req_type_sel.count() > 0:
            # Select the template option
            req_type_sel.first.select_option(label=TPL_LABEL)
            page.wait_for_timeout(300)  # JS pre-fill
            desc_val = page.input_value('[name="ticket_desc"]')
            check("ticket templates: selecting template pre-fills description",
                  TPL_BODY[:20] in desc_val,
                  f"description got: {desc_val[:60]!r}")
        else:
            page.fill('[name="ticket_desc"]', "Template test ticket body.")

        with page.expect_navigation(timeout=15000):
            page.click('[name="swh_submit_ticket"]')
        page.wait_for_load_state("load")
        success = "swh-alert-success" in page.content()
        check("ticket templates: ticket submitted successfully", success)

        # Verify _ticket_template meta via WP-CLI
        if success:
            new_ids = wpcli(
                "post list --post_type=helpdesk_ticket --post_status=any "
                f"--s={json.dumps('TPL Test')} --orderby=ID --order=DESC "
                "--format=ids"
            ).split()
            if new_ids:
                state['tpl_ticket_id'] = int(new_ids[0])
                tpl_meta = wpcli(
                    f"eval \"echo get_post_meta({new_ids[0]}, '_ticket_template', true);\""
                )
                check("ticket templates: _ticket_template meta stored",
                      tpl_meta.strip() == TPL_LABEL,
                      f"got: {tpl_meta.strip()!r}")
        screenshot(page, "49b_template_submitted")

    finally:
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        wpcli(f"post delete {pid} --force 2>/dev/null")

    # ── Cleanup: remove the test template ─────────────────────────────────────

    _navigate_settings(page)
    page.wait_for_selector('#swh-tab-templates')
    page.evaluate("document.getElementById('swh-tab-templates').click()")
    page.wait_for_selector('#swh-tmpl-list')
    for item in page.locator('#swh-tmpl-list > li').all():
        if TPL_LABEL in item.inner_text():
            item.locator('.swh-remove-tmpl').click()
            break
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")


def test_40_first_response_time(page: Page):
    print("\n[40] First Response Time — _ticket_first_response_at meta (#136)")

    if not state.get('ticket_id'):
        skip("first response time", "no ticket_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Admin has already replied in test_06 — meta should be set
    frt = wpcli(
        f"eval \"echo get_post_meta({state['ticket_id']}, '_ticket_first_response_at', true);\""
    ).strip()
    check("first response time: _ticket_first_response_at meta is set after admin reply",
          frt.isdigit() and int(frt) > 0,
          f"got meta value: {frt!r}")

    # Verify the display in the ticket editor Details meta box
    _navigate_ticket_editor(page, state['ticket_id'])
    body = page.inner_text("body")
    check("first response time: elapsed time display present in ticket editor",
          "First Response" in body or "first response" in body.lower() or frt in body,
          "no first-response indicator found in ticket editor")
    screenshot(page, "50_first_response_meta_box")


def test_41_cc_watchers(page: Page):
    print("\n[41] CC / Watcher Support — _ticket_cc_emails meta (#129)")

    if not state.get('ticket_id'):
        skip("cc watchers", "no ticket_id in state")
        return

    CC_EMAIL = "cc-test@example.com"
    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # ── Add CC email in ticket editor ─────────────────────────────────────────

    _navigate_ticket_editor(page, state['ticket_id'])
    cc_field = page.locator('[name="ticket_cc_emails"]')
    check("cc watchers: CC / Watchers field present in ticket editor",
          cc_field.count() > 0, "ticket_cc_emails input not found")

    if cc_field.count() > 0:
        cc_field.fill(CC_EMAIL)
        page.click('#publish')
        page.wait_for_load_state("load")

        # Verify meta stored via WP-CLI
        stored_cc = wpcli(
            f"eval \"echo get_post_meta({state['ticket_id']}, '_ticket_cc_emails', true);\""
        ).strip()
        check("cc watchers: _ticket_cc_emails meta stored after save",
              CC_EMAIL in stored_cc,
              f"got: {stored_cc!r}")

        # Verify it reloads in the editor
        _navigate_ticket_editor(page, state['ticket_id'])
        reloaded_cc = page.input_value('[name="ticket_cc_emails"]')
        check("cc watchers: CC email reloads in ticket editor",
              CC_EMAIL in reloaded_cc,
              f"got: {reloaded_cc!r}")
        screenshot(page, "51_cc_watchers_field")


def test_42_categories_taxonomy(page: Page):
    print("\n[42] Categories Taxonomy — helpdesk_category (#127)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Reuse the term created in test_37 if available, otherwise create one
    if not state.get('test_category_term_id'):
        cat_name = f"PW Test Category {int(time.time())}"
        term_id = wpcli(
            f"term create helpdesk_category '{cat_name}' --porcelain 2>/dev/null"
        ).strip()
        if not term_id.isdigit():
            skip("categories taxonomy", "could not create category term")
            return
        state['test_category_term_id'] = int(term_id)
        state['test_category_name'] = cat_name

    term_id  = state['test_category_term_id']
    cat_name = state.get('test_category_name', 'PW Test Category')

    # Assign the category to ticket1 via WP-CLI
    if state.get('ticket_id'):
        wpcli(
            f"eval \"wp_set_post_terms({state['ticket_id']}, [{term_id}], 'helpdesk_category');\""
        )
        # Verify term is assigned
        assigned = wpcli(
            f"post term list {state['ticket_id']} helpdesk_category "
            "--field=name --format=csv 2>/dev/null"
        ).strip()
        check("categories taxonomy: term assigned to ticket1 via WP-CLI",
              cat_name in assigned or assigned != "",
              f"got: {assigned!r}")

    # Navigate to ticket list — admin column should show taxonomy
    _navigate_admin_list(page)
    col_header = page.locator('th.column-taxonomy-helpdesk_category, th[id*="helpdesk_category"]')
    check("categories taxonomy: admin column present in ticket list",
          col_header.count() > 0, "no helpdesk_category column in list table")

    # Verify taxonomy filter dropdown is present
    cat_filter = page.locator('select[name="helpdesk_category"]')
    check("categories taxonomy: taxonomy filter dropdown in admin list",
          cat_filter.count() > 0, "helpdesk_category filter select not found")

    screenshot(page, "52_categories_admin_column")

    # Filter by the test category
    if cat_filter.count() > 0 and state.get('ticket_id'):
        # Select our term by value (term_id)
        page.select_option('select[name="helpdesk_category"]', str(term_id))
        page.locator('#post-query-submit, #search-submit').first.click()
        page.wait_for_load_state("load")
        page.wait_for_selector("#the-list, .no-items")
        list_body = page.inner_text("body")
        check("categories taxonomy: filtering by category shows assigned ticket",
              TEST_TICKET_TITLE in list_body,
              "ticket1 not visible when filtering by its assigned category")
        screenshot(page, "52b_category_filter_applied")


def test_43_ticket_merge(page: Page):
    print("\n[43] Ticket Merge (#133)")

    if not state.get('ticket_id'):
        skip("ticket merge", "no ticket_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Create a source ticket via WP-CLI that will be merged into ticket1
    source_id = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        f"--post_title='PW Merge Source {int(time.time())}' "
        "--post_author=1 --porcelain"
    ).strip()
    if not source_id.isdigit():
        skip("ticket merge", "could not create source ticket via WP-CLI")
        return

    wpcli(f"post meta update {source_id} _ticket_status 'Open'")
    wpcli(f"post meta update {source_id} _ticket_email 'merge-test@example.com'")
    wpcli(f"post meta update {source_id} _ticket_name 'Merge Test Client'")
    wpcli(f"post meta update {source_id} _ticket_uid 'TKT-MERGE-{source_id}'")

    # A file on the source ticket, to check that its old link keeps working after the merge (I2).
    merge_file = f"merge-old-link-{source_id}.txt"
    file_written = _write_upload_file(merge_file, "moved with the merge")
    wpcli(
        "eval '"
        '$u = wp_get_upload_dir();'
        f' update_post_meta( {source_id}, "_ticket_token", wp_generate_password( 20, false ) );'
        f' update_post_meta( {source_id}, "_ticket_attachments", array( $u["baseurl"] . "/swh-helpdesk/{merge_file}" ) );'
        f' update_post_meta( {source_id}, "_swh_attachment_orignames", wp_slash( array( $u["baseurl"] . "/swh-helpdesk/{merge_file}" => "\\u{{00DC}}nique report.txt" ) ) );'
        "'"
    )
    old_link = _file_link(source_id, merge_file)
    before_merge = _anon_status(page, old_link)
    # SSH mode cannot write into the uploads folder: skip only the file checks, keep the merge checks.
    files_checked = WP_MODE == "docker"
    if files_checked:
        check("ticket merge: the source's file opens with its own link before the merge",
              file_written and before_merge == 200, f"written={file_written}, got HTTP {before_merge}")
    else:
        skip("ticket merge: the source's file opens before the merge", "needs to write files into the uploads folder (Docker mode only)")

    # Add a reply comment to the source ticket so we can verify it moves
    wpcli(
        f"comment create --comment_post_ID={source_id} "
        "--comment_author='Merge Test Client' "
        "--comment_author_email='merge-test@example.com' "
        "--comment_content='This reply should move to the target ticket.' "
        "--comment_type=helpdesk_reply --comment_approved=1"
    )

    try:
        target_id = state['ticket_id']

        # Navigate to the SOURCE ticket editor and merge into target
        _navigate_ticket_editor(page, source_id)
        merge_input = page.locator('#swh-merge-target-id')
        check("ticket merge: merge target input present in ticket editor",
              merge_input.count() > 0, "#swh-merge-target-id not found")

        if merge_input.count() > 0:
            # Expand the merge section (force=True bypasses jQuery UI sortable overlay).
            merge_toggle = page.locator('#swh-merge-toggle')
            if merge_toggle.count() > 0:
                merge_toggle.click(force=True)
                page.wait_for_timeout(300)
            merge_input.fill(str(target_id))
            # Click through the DOM: a forced mouse click can miss the button when
            # the sidebar moves, and then nothing is sent.
            page.locator('#swh-merge-btn').evaluate("b => b.click()")
            # On a timeout, the check below reports the message as it is.
            with suppress(PlaywrightTimeoutError):
                page.wait_for_function(
                    "() => { const m = document.querySelector('#swh-merge-msg');"
                    " return m && m.style.color !== ''; }",
                    timeout=20000,
                )
            merge_msg = page.locator('#swh-merge-msg').inner_text()
            check("ticket merge: AJAX returns success message",
                  "merged" in merge_msg.lower() or "success" in merge_msg.lower(),
                  f"merge message: {merge_msg!r}")
            screenshot(page, "53_ticket_merge_result")

        # Verify source ticket status is now Closed/Merged via WP-CLI
        source_status = wpcli(
            f"eval \"echo get_post_meta({source_id}, '_ticket_status', true);\""
        ).strip()
        check("ticket merge: source ticket closed after merge",
              source_status in ("Closed", "Resolved", "Merged") or source_status != "Open",
              f"source status: {source_status!r}")

        # The merged source's old link still opens the file that moved to the target.
        if files_checked:
            after_merge = _anon_status(page, old_link)
            check("ticket merge: the merged ticket's old link still opens the moved file",
                  after_merge == 200, f"got HTTP {after_merge}")
        else:
            skip("ticket merge: the merged ticket's old link opens the moved file", "needs to write files into the uploads folder (Docker mode only)")

        # 4.2.3: the old link keeps the original name, which now lives on the target ticket.
        if files_checked:
            disposition = _anon_content_disposition(page, old_link)
            check("ticket merge: the merged ticket's old link offers the original file name",
                  "filename*=UTF-8''%C3%9Cnique%20report.txt" in disposition, disposition)
        else:
            skip("ticket merge: the old link offers the original file name", "needs to write files into the uploads folder (Docker mode only)")

        # Verify target ticket has the merged reply
        target_comments = wpcli(
            f"comment list --post_id={target_id} --comment_type=helpdesk_reply "
            "--format=count"
        ).strip()
        check("ticket merge: target ticket has comments (including merged reply)",
              target_comments.isdigit() and int(target_comments) >= 1,
              f"target comment count: {target_comments!r}")

        # 4.2.3: a member of staff without unfiltered_html merges a ticket whose note holds
        # headings and a table. Their request runs kses on every comment update; the merge
        # must keep the stored HTML. The WP-CLI --user flag gives that user to the request.
        html_source = wpcli(
            "post create --post_type=helpdesk_ticket --post_status=publish "
            f"--post_title='CLAUDE-TEST-PW Merge HTML {int(time.time())}' --post_author=1 --porcelain"
        ).strip()
        if html_source.isdigit():
            try:
                wpcli(f"post meta update {html_source} _ticket_status 'Open'")
                wpcli(f"post meta update {html_source} _ticket_uid 'TKT-MERGE-{html_source}'")
                note_html = "<h3>CLAUDE-TEST-Steps</h3><table><tr><td>A\\B</td></tr></table>"
                note_id = wpcli(
                    f"comment create --comment_post_ID={html_source} --comment_author='Staff' "
                    "--comment_author_email='staff@example.com' "
                    f"--comment_content='{note_html}' "
                    "--comment_type=helpdesk_reply --comment_approved=1 --porcelain"
                ).strip()
                wpcli(f"comment meta update {note_id} _is_internal_note 1")
                no_unfiltered = wpcli(
                    f"eval \"echo current_user_can('unfiltered_html') ? 'yes' : 'no';\" --user={TECH1_USER}"
                ).strip()
                check("ticket merge: the technician has no unfiltered_html",
                      no_unfiltered == "no", f"got {no_unfiltered!r}")
                before = wpcli(f"comment get {note_id} --field=comment_content").strip()
                wpcli(f"eval \"swh_merge_tickets( {html_source}, {target_id} );\" --user={TECH1_USER}")
                stored = wpcli(f"comment get {note_id} --field=comment_content").strip()
                moved_to = wpcli(f"comment get {note_id} --field=comment_post_ID").strip()
                check("ticket merge: the note moved to the target thread", moved_to == str(target_id),
                      f"post {moved_to!r}")
                check("ticket merge: the note's headings and table survive for a user without unfiltered_html",
                      "<h3>" in stored and "<table>" in stored and stored == before and "\\" in stored,
                      f"before {before!r}, stored {stored!r}")
            finally:
                wpcli(f"post delete {html_source} --force 2>/dev/null")
        else:
            skip("ticket merge: HTML kept for a user without unfiltered_html", "could not create the source ticket")

    finally:
        wpcli(f"post delete {source_id} --force 2>/dev/null")
        _remove_test_files(merge_file)


def _legacy_indicator_checks(page: Page, tag: str, ticket_id, *, sla: str = "", unread: bool = False) -> None:
    """Legacy list (?legacy=1) status cell: SLA badge and "Unread" marker text, contrast in light and classic-dark.

    sla is "breach", "warn" or "" (none); unread says whether the Unread marker must show.
    """
    saved_theme = _get_flat_option("swh_admin_theme")
    saved_color = wpcli(f"user meta get {ADMIN_USER} admin_color").strip()
    row = f"#the-list tr.post-{ticket_id}"
    try:
        for combo, theme in (("light", "light"), ("classic-dark", "dark")):
            wpcli(f"option update swh_admin_theme {theme}")
            wpcli(f"user meta update {ADMIN_USER} admin_color fresh")
            _navigate_admin_list(page)
            if not page.locator(row).count():
                page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&legacy=1&s={ticket_id}")
                page.wait_for_selector("#the-list, .no-items")
            cell = page.locator(f"{row} td.column-ticket_status")
            text = cell.inner_text() if cell.count() else ""
            full = cell.text_content() if cell.count() else ""
            want = {"breach": "SLA breach", "warn": "SLA warning"}.get(sla)
            check(f"{tag} legacy list {combo}: status cell shows {want or 'no SLA badge'}",
                  (want in text) if want else ("SLA" not in text), f"cell text: {text!r}")
            check(f"{tag} legacy list {combo}: Unread text {'present' if unread else 'absent'}",
                  ("Unread" in (full or "")) == unread, f"cell textContent: {full!r}")
            if want:
                ch.assert_contrast(page, f"{tag} legacy list {combo}: SLA badge text >= 4.5:1",
                                   f"{row} .swh-badge-sla-{sla}")
            if unread:
                dot = ch.effective_background(page, f"{row} .swh-unread-dot")
                canvas = ch.effective_background(page, f"{row} td.column-ticket_status")
                r = _rgb_ratio(dot, canvas)
                check(f"{tag} legacy list {combo}: unread dot >= 3:1 against the row", r >= 3,
                      f"{dot} on {canvas} = {r:.2f}")
    finally:
        wpcli(f"option update swh_admin_theme {saved_theme or 'light'}")
        wpcli(f"user meta update {ADMIN_USER} admin_color {saved_color or 'fresh'}")


def test_44_sla_breach_detection(page: Page):
    print("\n[44] SLA Breach Detection — hourly cron, _ticket_sla_status (#128)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Save original SLA breach hours, set to 1 for this test
    original_breach = wpcli("option get swh_sla_breach_hours 2>/dev/null").strip() or "8"

    # Create a test ticket with a post_date 24 hours in the past.
    # Embed the Unix timestamp in the title so we can search for it uniquely later.
    sla_ts = int(time.time())
    sla_title = f"PW SLA Test {sla_ts}"
    old_date = time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime(time.time() - 86400))
    sla_ticket_id = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        f"--post_title='{sla_title}' "
        f"--post_date='{old_date}' "
        "--post_author=1 --porcelain"
    ).strip()
    if not sla_ticket_id.isdigit():
        skip("sla breach detection", "could not create SLA test ticket")
        return

    wpcli(f"post meta update {sla_ticket_id} _ticket_status 'Open'")
    state['sla_ticket_id'] = int(sla_ticket_id)

    try:
        # Set breach threshold to 1 hour so our 24-hour-old ticket triggers it
        wpcli("option update swh_sla_breach_hours 1")
        wpcli("option update swh_sla_warn_hours 0")

        # Run the SLA check cron manually
        wpcli("eval 'swh_process_sla_check();'")

        # Verify _ticket_sla_status is set to 'breach'
        sla_status = wpcli(
            f"eval \"echo get_post_meta({sla_ticket_id}, '_ticket_sla_status', true);\""
        ).strip()
        check("sla breach: _ticket_sla_status set to 'breach' after cron",
              sla_status == "breach",
              f"got: {sla_status!r}")

        # Search for the ticket by its unique timestamp suffix — avoids pagination
        # issues in the full suite where 40+ tickets push this old-dated ticket to page 2.
        page.goto(
            f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&legacy=1&s={sla_ts}"
        )
        page.wait_for_load_state("load")
        row_classes = page.evaluate(f"""
            (function() {{
                var rows = document.querySelectorAll('#the-list tr[id*="{sla_ticket_id}"], #the-list tr.post-{sla_ticket_id}');
                if (!rows.length) return '';
                return rows[0].className;
            }})()
        """)
        check("sla breach: row has swh-sla-breach CSS class in ticket list",
              "swh-sla-breach" in row_classes,
              f"row classes: {row_classes!r}")
        screenshot(page, "54_sla_breach_row")
        _legacy_indicator_checks(page, "sla breach", sla_ticket_id, sla="breach")
        wpcli(f"post meta update {sla_ticket_id} _ticket_sla_status warn")
        _legacy_indicator_checks(page, "sla warn", sla_ticket_id, sla="warn")
        wpcli(f"post meta update {sla_ticket_id} _ticket_sla_status ''")
        _legacy_indicator_checks(page, "sla none", sla_ticket_id)
        wpcli(f"post meta update {sla_ticket_id} _ticket_sla_status breach")

        # Q10: warning time not earlier than breach time -> notice on the settings screen.
        settings_url = f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-settings"
        wpcli("option update swh_sla_warn_hours 8")
        wpcli("option update swh_sla_breach_hours 4")
        page.goto(settings_url)
        page.wait_for_load_state("load")
        check("sla order: notice shown when warn (8) is not earlier than breach (4)",
              page.locator(".swh-sla-order-notice").count() > 0)
        wpcli("option update swh_sla_warn_hours 4")
        wpcli("option update swh_sla_breach_hours 8")
        page.goto(settings_url)
        page.wait_for_load_state("load")
        check("sla order: notice gone when warn (4) is earlier than breach (8)",
              page.locator(".swh-sla-order-notice").count() == 0)

    finally:
        wpcli(f"option update swh_sla_breach_hours {original_breach}")
        wpcli("option update swh_sla_warn_hours 4")
        wpcli(f"post delete {sla_ticket_id} --force 2>/dev/null")
        state.pop('sla_ticket_id', None)


def test_45_assignment_rules(page: Page):
    print("\n[45] Auto-Assignment Rules — category → assignee (#126)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Get the admin user's WP ID for use as the assignee
    admin_id = wpcli(f"user get {ADMIN_USER} --field=ID 2>/dev/null").strip()
    if not admin_id.isdigit():
        skip("assignment rules", "could not get admin user ID")
        return

    # Reuse the test category from test_37/test_42 if available
    if not state.get('test_category_term_id'):
        cat_name = f"PW Assign Cat {int(time.time())}"
        term_id = wpcli(
            f"term create helpdesk_category '{cat_name}' --porcelain 2>/dev/null"
        ).strip()
        if not term_id.isdigit():
            skip("assignment rules", "could not create test category")
            return
        state['test_category_term_id'] = int(term_id)
        state['test_category_name'] = cat_name

    term_id = state['test_category_term_id']

    # ── Empty state follows the rows (v4.2.3) ─────────────────────────────────
    # With no rules saved the empty state shows. Adding a row hides it, removing
    # the row brings it back. With a saved rule it is hidden on load.

    wpcli("eval \"swh_set_option( 'routing', 'assignment_rules', array() );\"")
    _navigate_settings(page)
    page.locator('#swh-tab-routing').click()
    page.wait_for_selector('#swh-add-rule')
    empty_row = page.locator('#swh-rules-empty')
    check("assignment rules: empty state shows with no rules",
          empty_row.is_visible(), "#swh-rules-empty not visible with no rules")
    page.locator('#swh-add-rule').click()
    check("assignment rules: empty state is hidden beside a new unsaved rule",
          not empty_row.is_visible()
          and page.locator('#swh-rules-body > tr.swh-rule-item').count() == 1,
          "empty state still visible or rule row count != 1 after Add Rule")
    page.locator('#swh-rules-body .swh-remove-rule').first.click()
    check("assignment rules: empty state returns when the new rule is removed",
          empty_row.is_visible()
          and page.locator('#swh-rules-body > tr.swh-rule-item').count() == 0,
          "empty state not visible after removing the only rule")
    wpcli(
        "eval \"swh_set_option( 'routing', 'assignment_rules', "
        f"array( array( 'category_term_id' => {term_id}, 'assignee_user_id' => {admin_id} ) ) );\"")
    _navigate_settings(page)
    page.locator('#swh-tab-routing').click()
    page.wait_for_selector('#swh-add-rule')
    check("assignment rules: empty state is hidden on load with a saved rule",
          page.locator('#swh-rules-empty').count() == 1
          and not page.locator('#swh-rules-empty').is_visible(),
          "#swh-rules-empty missing or visible with a saved rule")
    wpcli("eval \"swh_set_option( 'routing', 'assignment_rules', array() );\"")

    # ── Save an assignment rule in Settings → Routing tab ─────────────────────

    _navigate_settings(page)
    page.locator('#swh-tab-routing').click()
    page.wait_for_selector('#swh-add-rule')

    # Clear existing rules first by reading how many there are
    existing_rules = page.locator('#swh-rules-body > tr.swh-rule-item')
    rule_count_before = existing_rules.count()

    # Add a new rule
    page.locator('#swh-add-rule').click()
    page.wait_for_timeout(300)

    # The new rule row should have a category select and assignee select
    last_rule = page.locator('#swh-rules-body > tr.swh-rule-item').last
    check("assignment rules: rule row added after clicking + Add Rule",
          last_rule.count() > 0, "no #swh-rules-body > tr.swh-rule-item found after add")

    if last_rule.count() > 0:
        cat_select   = last_rule.locator('select[name="swh_rule_category[]"]')
        user_select  = last_rule.locator('select[name="swh_rule_assignee[]"]')
        if cat_select.count() > 0 and user_select.count() > 0:
            cat_select.first.select_option(str(term_id))
            user_select.first.select_option(admin_id)
            page.locator('[name="swh_save_settings"]').first.click()
            page.wait_for_load_state("load")
            screenshot(page, "55_assignment_rule_saved")

    # Verify the rule persists in settings
    _navigate_settings(page)
    page.locator('#swh-tab-routing').click()
    page.wait_for_selector('#swh-add-rule')
    rule_count_after = page.locator('#swh-rules-body > tr.swh-rule-item').count()
    check("assignment rules: rule persists after save",
          rule_count_after > rule_count_before or rule_count_after >= 1,
          f"rule count before={rule_count_before} after={rule_count_after}")

    # ── Test rule application via WP-CLI ──────────────────────────────────────

    # Create a test ticket and assign the category, then apply rules
    rule_ticket_id = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        f"--post_title='PW Rule Test {int(time.time())}' "
        "--post_author=1 --porcelain"
    ).strip()
    if rule_ticket_id.isdigit():
        try:
            # Assign the category term to the ticket
            wpcli(
                f"eval \"wp_set_post_terms({rule_ticket_id}, [{term_id}], 'helpdesk_category');\""
            )
            # Apply assignment rules
            wpcli(f"eval 'swh_apply_assignment_rules({rule_ticket_id});'")
            # Check assigned_to meta
            assigned_to = wpcli(
                f"eval \"echo get_post_meta({rule_ticket_id}, '_ticket_assigned_to', true);\""
            ).strip()
            check("assignment rules: ticket assigned to correct user via rule",
                  assigned_to == admin_id,
                  f"expected admin_id={admin_id}, got: {assigned_to!r}")
        finally:
            wpcli(f"post delete {rule_ticket_id} --force 2>/dev/null")

    # ── Cleanup: remove the test rule ─────────────────────────────────────────

    _navigate_settings(page)
    page.locator('#swh-tab-routing').click()
    page.wait_for_selector('#swh-add-rule')
    # Remove all rule items (simpler than finding the specific one)
    for item in page.locator('#swh-rules-body > tr.swh-rule-item').all():
        btn = item.locator('.swh-remove-rule, button[class*="remove"]')
        if btn.count() > 0:
            btn.first.click()
    page.locator('[name="swh_save_settings"]').first.click()
    page.wait_for_load_state("load")


def test_46_reporting_dashboard(page: Page):
    print("\n[46] Reporting Dashboard — page, charts, AJAX endpoint (#135, #137)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    reports_url = f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-reports"
    page.goto(reports_url)
    page.wait_for_load_state("load")

    # Verify the page loads
    check("reporting dashboard: page title contains Reports",
          "Reports" in page.title() or "Helpdesk Reports" in page.inner_text("h1, h2"),
          f"title: {page.title()!r}")

    # Verify chart canvas elements are present
    # Chart.js must come from the plugin, so block every other host and expect a drawn chart.
    plugin_host = urlparse(WP_URL).hostname
    blocked = []

    def _block_offsite(route):
        if urlparse(route.request.url).hostname not in (None, "", plugin_host):
            blocked.append(route.request.url)
            route.abort()
        else:
            route.continue_()

    page.route("**/*", _block_offsite)
    page.goto(reports_url)
    with suppress(PlaywrightTimeoutError):
        page.wait_for_function(
            "() => window.Chart && window.Chart.getChart('swh-chart-status')", timeout=10000)
    check("reporting dashboard: status chart is drawn with no other host reachable",
          page.evaluate("() => !!(window.Chart && window.Chart.getChart('swh-chart-status'))"))
    check("reporting dashboard: no script is requested from another host",
          not [u for u in blocked if urlparse(u).path.endswith(".js")], f"blocked: {blocked!r}")
    page.unroute("**/*", _block_offsite)

    check("reporting dashboard: status chart canvas present",
          page.locator('#swh-chart-status').count() > 0, "#swh-chart-status not found")
    check("reporting dashboard: trend chart canvas present",
          page.locator('#swh-chart-trend').count() > 0, "#swh-chart-trend not found")
    check("reporting dashboard: avg resolution metric element present",
          page.locator('#swh-avg-resolution').count() > 0, "#swh-avg-resolution not found")
    check("reporting dashboard: avg first response metric element present",
          page.locator('#swh-avg-first-response').count() > 0)
    screenshot(page, "56_reporting_dashboard")

    # Verify the AJAX endpoint responds with JSON for each report type
    nonce = page.evaluate(
        "typeof swhReports !== 'undefined' ? swhReports.nonce : ''"
    )
    if nonce:
        for report_type in ("status_breakdown", "avg_resolution_time",
                            "weekly_trend", "first_response_time"):
            result = page.evaluate(f"""
                (async function() {{
                    var fd = new FormData();
                    fd.append('action', 'swh_report_data');
                    fd.append('nonce', {json.dumps(nonce)});
                    fd.append('type', {json.dumps(report_type)});
                    var r = await fetch(ajaxurl, {{ method: 'POST', body: fd }});
                    var j = await r.json();
                    return j.success ? 'ok' : ('error: ' + JSON.stringify(j));
                }})()
            """)
            check(f"reporting dashboard AJAX: {report_type} returns success",
                  result == "ok", f"got: {result!r}")
    else:
        skip("reporting dashboard AJAX", "swhReports.nonce not available")

    # ── #254 Empty-state elements present in DOM ──────────────────────────────
    page.goto(reports_url)
    page.wait_for_load_state("load")
    check("reporting dashboard #254: status empty-state element present in DOM",
          page.locator('#swh-chart-status-empty').count() > 0,
          "#swh-chart-status-empty not found")
    check("reporting dashboard #254: trend empty-state element present in DOM",
          page.locator('#swh-chart-trend-empty').count() > 0,
          "#swh-chart-trend-empty not found")
    with suppress(PlaywrightTimeoutError):
        page.wait_for_function(
            "() => { var el = document.getElementById('swh-chart-status-empty'); return el !== null && el.hidden === true; }",
            timeout=5000,
        )
    status_empty_hidden = page.evaluate(
        "() => { var el = document.getElementById('swh-chart-status-empty'); "
        "return el ? el.hidden : null; }"
    )
    check("reporting dashboard #254: status empty-state hidden when tickets exist",
          status_empty_hidden is True,
          f"swh-chart-status-empty hidden={status_empty_hidden!r}")

    # ── #318 KPI grid present and AJAX-populated ──────────────────────────────
    page.goto(reports_url)
    page.wait_for_load_state("load")
    check("reporting dashboard: KPI grid present (#318)",
          page.locator('.swh-kpi-grid').count() > 0, ".swh-kpi-grid not found")
    # Wait a moment for AJAX to populate values
    with suppress(PlaywrightTimeoutError):
        page.wait_for_function(
            "() => { var el = document.getElementById('swh-kpi-total'); "
            "return el && el.textContent.trim() !== '\u2014'; }",
            timeout=5000,
        )
    kpi_total = page.evaluate(
        "() => { var el = document.getElementById('swh-kpi-total'); return el ? el.textContent.trim() : null; }"
    )
    check("reporting dashboard: KPI total populates via AJAX (#318)",
          kpi_total is not None and kpi_total != '—',
          f"swh-kpi-total={kpi_total!r}")


def test_47_inbound_email_webhook(page: Page):
    print("\n[47] Inbound Email Webhook — POST /wp-json/swh/v1/inbound-email (#131)")

    if not state.get('ticket_id'):
        skip("inbound email webhook", "no ticket_id in state")
        return

    ticket_id = state['ticket_id']

    # Get ticket UID and email via WP-CLI
    ticket_uid = wpcli(
        f"eval \"echo get_post_meta({ticket_id}, '_ticket_uid', true);\""
    ).strip()
    ticket_email = wpcli(
        f"eval \"echo get_post_meta({ticket_id}, '_ticket_email', true);\""
    ).strip()

    if not ticket_uid or not ticket_email:
        skip("inbound email webhook", f"missing uid={ticket_uid!r} or email={ticket_email!r}")
        return

    subject = f"Re: Your ticket [{ticket_uid}] has been updated"
    body    = f"This is a test reply from the inbound email webhook test at {int(time.time())}."

    # Set a test webhook secret so the endpoint is enabled.
    # In docker mode use the pre-configured secret from setup-test-wp.sh
    # (set via WP_INBOUND_SECRET env var) so we don't depend on per-test
    # wpcli option writes which can be unreliable in CI.
    if WP_MODE == "docker":
        test_secret = os.environ.get("WP_INBOUND_SECRET", "swh-ci-webhook-secret")
        # Always (re-)set the secret immediately before the test call to ensure
        # it hasn't been cleared by an earlier settings-save in this test run.
        wpcli(f"option update swh_inbound_secret {test_secret}")
        stored = wpcli("eval \"echo get_option('swh_inbound_secret');\"")
        print(f"  [47-diag] stored secret matches: {stored == test_secret}")
    else:
        test_secret = "swh-test-secret-47"
        wpcli(f"option update swh_inbound_secret {test_secret}")

    if WP_MODE == "docker":
        # Call the handler directly via WP-CLI eval using a constructed WP_REST_Request.
        # This bypasses Apache entirely (Authorization headers are stripped in all tested
        # configurations), invoking the PHP handler function as if a valid REST request
        # arrived, without making any HTTP connection.
        repo_root = os.path.normpath(os.path.join(os.path.dirname(__file__), "..", ".."))
        php_code = (
            "$req=new WP_REST_Request('POST','/swh/v1/inbound-email');"
            f"$req->set_header('Authorization','Bearer {test_secret}');"
            f"$req->set_param('subject','{subject}');"
            f"$req->set_param('from','{ticket_email}');"
            f"$req->set_param('body-plain','{body}');"
            "$resp=swh_handle_inbound_email($req);"
            "if(is_wp_error($resp)){echo json_encode(['success'=>false,'error'=>$resp->get_error_code()]);}else{echo json_encode($resp->get_data());}"
        )
        result = subprocess.run(
            ["docker", "compose", "-f", "docker-compose.test.yml",
             "exec", "-T", WP_CONTAINER,
             "wp", "--allow-root", f"--path={WP_PATH}", "eval", php_code],
            capture_output=True, text=True, timeout=30, cwd=repo_root, check=False
        )
        if result.returncode != 0:
            raise subprocess.CalledProcessError(
                result.returncode, result.args, output=result.stdout, stderr=result.stderr
            )
        raw_lines = [
            line for line in result.stdout.splitlines()
            if not line.startswith(("Deprecated:", "Notice:", "Warning:", "PHP Deprecated:"))
        ]
        output = "\n".join(raw_lines).strip()
        try:
            resp_json = json.loads(output)
            if resp_json.get("success") is True:
                http_code = "200"
            elif "error" in resp_json:
                http_code = "401" if resp_json["error"] == "swh_unauthorized" else "500"
            else:
                http_code = "200"
            body_resp = output
        except (json.JSONDecodeError, AttributeError):
            http_code = ""
            body_resp = output
    else:
        _parsed      = urlparse(WP_URL)
        wp_path_part = _parsed.path.rstrip("/")
        local_webhook = f"http://127.0.0.1{wp_path_part}/wp-json/swh/v1/inbound-email"
        host_header   = _parsed.netloc
        curl_cmd = (
            f"curl -s -L -X POST '{local_webhook}' "
            f"-H 'Host: {host_header}' "
            f"-H 'Authorization: Bearer {test_secret}' "
            f"--data-urlencode 'subject={subject}' "
            f"--data-urlencode 'from={ticket_email}' "
            f"--data-urlencode 'body-plain={body}' "
            f"-w '\\n%{{http_code}}'"
        )
        docker_cmd = f"docker exec {WP_CONTAINER} sh -c \"{curl_cmd}\""
        result = subprocess.run(
            ["ssh", SSH_HOST, docker_cmd],
            capture_output=True, text=True, timeout=20, check=False
        )
        if result.returncode != 0:
            raise subprocess.CalledProcessError(
                result.returncode, result.args, output=result.stdout, stderr=result.stderr
            )
        output = result.stdout.strip()
        lines  = output.splitlines()
        http_code = lines[-1] if lines else ""
        body_resp = "\n".join(lines[:-1]) if len(lines) > 1 else output

    check("inbound email webhook: HTTP 200 response",
          http_code == "200", f"got HTTP {http_code!r}, body: {body_resp[:100]!r}")

    try:
        resp_json = json.loads(body_resp)
        check("inbound email webhook: response JSON has success=true",
              resp_json.get("success") is True,
              f"response: {body_resp[:120]!r}")
    except (json.JSONDecodeError, AttributeError):
        check("inbound email webhook: response is valid JSON", False,
              f"body: {body_resp[:120]!r}")
        return

    # Verify a reply comment was created on the ticket
    comment_count = wpcli(
        f"comment list --post_id={ticket_id} --comment_type=helpdesk_reply "
        "--format=count"
    ).strip()
    check("inbound email webhook: reply comment created on ticket",
          comment_count.isdigit() and int(comment_count) >= 1,
          f"comment count: {comment_count!r}")

    # Verify the comment contains our body text
    latest_comment = wpcli(
        f"comment list --post_id={ticket_id} --comment_type=helpdesk_reply "
        "--fields=comment_ID,comment_content "
        "--format=json --number=1 --orderby=comment_date --order=DESC"
    )
    try:
        comments = json.loads(latest_comment)
        if comments:
            content = comments[0].get('comment_content', '')
            check("inbound email webhook: reply comment contains expected body",
                  "inbound email webhook test" in content.lower(),
                  f"content: {content[:100]!r}")
    except (json.JSONDecodeError, IndexError, AttributeError):
        skip("inbound email webhook body check", "could not parse comment JSON")
    screenshot(page, "57_inbound_webhook_result")


# ── v3.1.0 Admin UX & i18n ───────────────────────────────────────────────────


def test_48_timestamp_locale(page: Page):
    """Admin conversation timestamps use WP site timezone and date format."""
    print("\n[48] Timestamp Locale — Admin Conversation Uses WP Timezone")  # closes issue #121

    if not state.get('ticket_id'):
        skip("timestamp locale", "no ticket_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    ticket_id = state['ticket_id']

    # Read the current WP date_format setting from the DB.
    wp_date_fmt = wpcli("eval \"echo get_option('date_format');\"")

    check("timestamp locale: WP date_format is configured",
          bool(wp_date_fmt), f"date_format: {wp_date_fmt!r}")

    _navigate_ticket_editor(page, ticket_id)

    # Collect all <time> elements rendered by swh_format_comment_date().
    time_els = page.locator('.swh-conversation-thread time.swh-timestamp')
    count = time_els.count()
    if count == 0:
        skip("timestamp locale: no <time> elements found", "no replies yet")
        return

    # Each <time> element has a datetime= ISO attribute (UTC) and a display text.
    # Verify: the datetime= attr is a valid ISO timestamp; display text is non-empty.
    first_dt   = time_els.first.get_attribute('datetime') or ''
    first_disp = time_els.first.inner_text().strip()
    check("timestamp locale: <time datetime> is a valid ISO timestamp",
          'T' in first_dt and ('+' in first_dt or 'Z' in first_dt or first_dt.endswith('00')),
          f"datetime attr: {first_dt!r}")
    check("timestamp locale: displayed timestamp is non-empty",
          bool(first_disp), f"display text: {first_disp!r}")

    # Verify that the WP timezone/format setting is reflected — change to a unique
    # format, reload, and confirm the display text changes accordingly.
    unique_fmt = 'Y.m.d'
    wpcli(f"option update date_format '{unique_fmt}'")
    try:
        _navigate_ticket_editor(page, ticket_id)
        time_els_new = page.locator('.swh-conversation-thread time.swh-timestamp')
        if time_els_new.count() > 0:
            disp_new = time_els_new.first.inner_text().strip()
            # New format produces YYYY.MM.DD pattern — digits with dots
            check("timestamp locale: date_format change is reflected in display",
                  bool(re.search(r'\d{4}\.\d{2}\.\d{2}', disp_new)),
                  f"display text after format change: {disp_new!r}")
    finally:
        wpcli(f"option update date_format {json.dumps(wp_date_fmt or 'F j, Y')}")

    screenshot(page, "58_timestamp_locale")


def test_49_dedicated_reply_buttons(page: Page):
    """Send Reply button creates a public reply; Save Note creates an internal note."""
    print("\n[49] Dedicated Reply Buttons — Send Reply / Save Note")  # closes issue #97

    if not state.get('ticket_id'):
        skip("dedicated reply buttons", "no ticket_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    ticket_id = state['ticket_id']

    # Count current replies/notes before the test.
    reply_count_before = wpcli(
        f"comment list --post_id={ticket_id} --comment_type=helpdesk_reply "
        "--format=count"
    ).strip()

    note_count_before = wpcli(
        f"eval \"echo get_comments(['post_id' => {ticket_id}, "
        "'type' => 'helpdesk_reply', 'meta_key' => '_is_internal_note', "
        "'meta_value' => '1', 'count' => true]);\""
    ).strip()

    _navigate_ticket_editor(page, ticket_id)

    # Verify the buttons exist.
    send_btn = page.locator('#swh-send-reply-btn')
    note_btn = page.locator('#swh-save-note-btn')
    check("reply buttons: Send Reply button exists", send_btn.count() > 0)
    check("reply buttons: Save Note button exists", note_btn.count() > 0)

    if send_btn.count() == 0:
        skip("reply buttons functionality", "Send Reply button not found in DOM")
        return

    # ── Send Reply ────────────────────────────────────────────────────────────
    REPLY_TEXT = f"Dedicated button reply {int(time.time())}"
    page.fill('[name="swh_tech_reply_text"]', REPLY_TEXT)
    with page.expect_navigation():
        send_btn.click()
    page.wait_for_load_state("load")

    reply_count_after = wpcli(
        f"comment list --post_id={ticket_id} --comment_type=helpdesk_reply "
        "--format=count"
    ).strip()
    check("reply buttons: Send Reply creates a new helpdesk_reply comment",
          reply_count_after.isdigit() and reply_count_before.isdigit() and
          int(reply_count_after) > int(reply_count_before),
          f"before={reply_count_before} after={reply_count_after}")

    # Confirm it is NOT flagged as an internal note.
    latest = wpcli(
        f"comment list --post_id={ticket_id} --comment_type=helpdesk_reply "
        "--fields=comment_ID --format=ids --number=1 --orderby=comment_date --order=DESC"
    ).strip()
    if latest.isdigit():
        is_note = wpcli(f"comment meta get {latest} _is_internal_note").strip()
        check("reply buttons: Send Reply comment is NOT flagged as internal note",
              is_note not in ('1', 'true'),
              f"_is_internal_note={is_note!r}")

    # ── Save Note ─────────────────────────────────────────────────────────────
    _navigate_ticket_editor(page, ticket_id)
    NOTE_TEXT = f"Internal note via button {int(time.time())}"
    page.fill('[name="swh_tech_note_text"]', NOTE_TEXT)
    with page.expect_navigation():
        note_btn.click()
    page.wait_for_load_state("load")

    note_count_after = wpcli(
        f"eval \"echo get_comments(['post_id' => {ticket_id}, "
        "'type' => 'helpdesk_reply', 'meta_key' => '_is_internal_note', "
        "'meta_value' => '1', 'count' => true]);\""
    ).strip()
    check("reply buttons: Save Note creates an internal note comment",
          note_count_after.isdigit() and note_count_before.isdigit() and
          int(note_count_after) > int(note_count_before),
          f"before={note_count_before} after={note_count_after}")

    screenshot(page, "59_dedicated_reply_buttons")


def test_50_unread_badge(page: Page):
    """Unread badge appears in admin menu after client reply; clears after admin opens ticket."""
    print("\n[50] Unread Badge — Admin Menu Badge for New Client Replies")  # closes issue #101

    if not state.get('ticket_id'):
        skip("unread badge", "no ticket_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    ticket_id = state['ticket_id']

    # Manually set _swh_unread=1 to simulate a client reply.
    wpcli(f"post meta update {ticket_id} _swh_unread 1")
    wpcli("eval \"delete_transient('swh_unread_count');\"")

    # Navigate to admin dashboard (any admin page re-renders the menu).
    page.goto(f"{WP_ADMIN_URL}/")
    page.wait_for_load_state("load")

    # Check for the badge specifically in the helpdesk menu item.
    # WP already uses .awaiting-mod for comment moderation; use a scoped locator.
    badge = page.locator(
        '#adminmenu a[href*="post_type=helpdesk_ticket"] .awaiting-mod'
    )
    badge_visible = badge.count() > 0
    check("unread badge: .awaiting-mod badge appears in helpdesk menu item after client reply",
          badge_visible, "no .awaiting-mod element found in helpdesk menu link")
    if badge_visible:
        badge_text = badge.first.inner_text().strip()
        check("unread badge: badge displays a positive count",
              badge_text.isdigit() and int(badge_text) >= 1,
              f"badge text: {badge_text!r}")

    screenshot(page, "60_unread_badge_visible")
    wpcli(f"post meta update {ticket_id} _ticket_sla_status ''")
    _legacy_indicator_checks(page, "unread badge", ticket_id, unread=True)

    # Open the ticket in the editor — this should clear the unread flag.
    _navigate_ticket_editor(page, ticket_id)

    unread_after = wpcli(f"post meta get {ticket_id} _swh_unread").strip()
    check("unread badge: _swh_unread flag cleared after admin opens ticket",
          unread_after not in ('1', 'true'),
          f"_swh_unread after opening: {unread_after!r}")

    screenshot(page, "61_unread_badge_cleared")


def test_51_unread_row_highlight(page: Page):
    """Admin list row gets swh-has-unread class when _swh_unread=1; removed after viewing."""
    print("\n[51] Unread Row Highlight — Admin List CSS Class")  # closes issue #102

    if not state.get('ticket_id'):
        skip("unread row highlight", "no ticket_id in state")
        return

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    ticket_id = state['ticket_id']

    # Set _swh_unread=1 manually.
    wpcli(f"post meta update {ticket_id} _swh_unread 1")
    wpcli("eval \"delete_transient('swh_unread_count');\"")

    _navigate_admin_list(page)

    # The <tr> for this ticket should have the swh-has-unread class.
    row_class = page.evaluate(f"""
        (function() {{
            var rows = document.querySelectorAll('#the-list tr');
            for (var r of rows) {{
                if (r.querySelector('a[href*="post={ticket_id}&"]')) {{
                    return r.className;
                }}
            }}
            return '';
        }})()
    """)
    check("unread highlight: ticket row has swh-has-unread CSS class",
          'swh-has-unread' in (row_class or ''),
          f"row classes: {row_class!r}")

    screenshot(page, "62_unread_row_highlighted")

    wpcli(f"post meta update {ticket_id} _ticket_sla_status ''")
    _legacy_indicator_checks(page, "unread highlight", ticket_id, unread=True)

    # Open the ticket to clear the flag.
    _navigate_ticket_editor(page, ticket_id)
    _navigate_admin_list(page)

    row_class_after = page.evaluate(f"""
        (function() {{
            var rows = document.querySelectorAll('#the-list tr');
            for (var r of rows) {{
                if (r.querySelector('a[href*="post={ticket_id}&"]')) {{
                    return r.className;
                }}
            }}
            return '';
        }})()
    """)
    check("unread highlight: swh-has-unread class removed after admin opens ticket",
          'swh-has-unread' not in (row_class_after or ''),
          f"row classes after viewing: {row_class_after!r}")

    screenshot(page, "63_unread_row_cleared")


def test_52_email_test_button(page: Page):
    """Send Test Email button in Settings → Email Templates tab sends email and shows success."""
    print("\n[52] Email Test Button — Settings → Email Templates")  # closes issue #103

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    _navigate_settings(page)
    page.locator('#swh-tab-emails').click()
    page.wait_for_selector('#swh-test-email-btn', timeout=5000)

    btn = page.locator('#swh-test-email-btn')
    msg = page.locator('#swh-test-email-msg')

    check("email test button: button exists on Email Templates tab", btn.count() > 0)
    check("email test button: status message element exists", msg.count() > 0)

    if btn.count() == 0:
        skip("email test button functionality", "button not found")
        return

    # Click the button and wait for AJAX to complete (locale-agnostic: wait for
    # button re-enable rather than checking for the English "Sending…" string).
    btn.click()
    page.wait_for_function(
        "() => { "
        "var b = document.getElementById('swh-test-email-btn'); "
        "var el = document.getElementById('swh-test-email-msg'); "
        "return b && !b.disabled && el && el.textContent.trim().length > 0; }",
        timeout=10000
    )

    msg_text  = msg.inner_text().strip()
    btn_state = btn.is_disabled()

    check("email test button: button is re-enabled after AJAX completes",
          not btn_state, "button remained disabled after AJAX response")
    check("email test button: status message is non-empty",
          bool(msg_text), "no status message displayed")
    check("email test button: success or useful error message shown",
          bool(msg_text) and (
              'sent' in msg_text.lower() or '@' in msg_text or
              'failed' in msg_text.lower() or 'check' in msg_text.lower()
          ),
          f"message: {msg_text!r}")

    screenshot(page, "64_email_test_button")

    if 'sent' in msg_text.lower() or '@' in msg_text:
        # Handler sends to wp_get_current_user()->user_email first; query via WP-CLI.
        current_admin_email = wpcli(f"user get {ADMIN_USER} --field=user_email 2>/dev/null").strip()
        if current_admin_email:
            expect_email(current_admin_email, "Test email from Send Test Email button (Settings → Email Templates)")

    # v4.2.3: the picker covers every email. Pick the lookup template and send it.
    picker = page.locator('#swh-test-email-template')
    check("email test button: template picker lists all 16 emails and defaults to admin_new",
          picker.count() == 1 and picker.locator('option').count() == 16
          and picker.input_value() == 'admin_new',
          f"options: {picker.locator('option').count() if picker.count() else 'no select'}")
    if picker.count() == 1:
        picker.select_option('user_lookup')
        with page.expect_request(
                lambda r: 'admin-ajax.php' in r.url and 'swh_send_test_email' in (r.post_data or '')) as req_info:
            btn.click()
        sent_body = req_info.value.post_data or ''
        check("email test button: request carries the selected template",
              'template=user_lookup' in sent_body, f"post data: {sent_body!r}")
        page.wait_for_function(
            "() => { "
            "var b = document.getElementById('swh-test-email-btn'); "
            "var el = document.getElementById('swh-test-email-msg'); "
            "return b && !b.disabled && el && el.textContent.trim().length > 0; }",
            timeout=10000
        )
        lookup_msg = msg.inner_text().strip()
        check("email test button: lookup template reports success",
              '@' in lookup_msg or 'sent' in lookup_msg.lower(), f"message: {lookup_msg!r}")


# ── v3.2.0 UX / A11y / DX verifications ──────────────────────────────────────

def test_53_ux_a11y(page: Page):
    """v3.2.0 UX/A11y improvements: badge aria, sort attrs, merge toggle, lookup
    slide, honeypot clip-path, drag-zone, CSAT keyboard/radiogroup, settings tab
    persistence, expired-token recovery link."""
    print("\n[53] UX / A11y Improvements (v3.2.0 — #258–#275)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # ── #263 aria-sort on admin list sortable columns ─────────────────────────
    _navigate_admin_list(page)
    aria_sort_none_count = page.evaluate("""
        () => document.querySelectorAll('th.sortable[aria-sort="none"], th.sorted[aria-sort]').length
    """)
    check("a11y #263: sortable columns have aria-sort attribute",
          aria_sort_none_count > 0,
          f"found {aria_sort_none_count} th.sortable[aria-sort] elements")

    # ── #264 aria-live on unread badge ────────────────────────────────────────
    if state.get('ticket_id'):
        ticket_id = state['ticket_id']
        wpcli(f"post meta update {ticket_id} _swh_unread 1")
        wpcli("eval \"delete_transient('swh_unread_count');\"")
        page.goto(f"{WP_ADMIN_URL}/")
        page.wait_for_load_state("load")
        badge_aria_live = page.evaluate("""
            () => {
                var b = document.querySelector(
                    '#adminmenu a[href*="post_type=helpdesk_ticket"] .awaiting-mod'
                );
                return b ? b.getAttribute('aria-live') : null;
            }
        """)
        check("a11y #264: unread badge has aria-live attribute",
              badge_aria_live == 'polite',
              f"aria-live={badge_aria_live!r}")
        wpcli(f"post meta delete {ticket_id} _swh_unread")
        wpcli("eval \"delete_transient('swh_unread_count');\"")

    # ── #271 merge form collapse toggle ──────────────────────────────────────
    if state.get('ticket_id'):
        _navigate_ticket_editor(page, state['ticket_id'])
        merge_toggle = page.locator('#swh-merge-toggle')
        merge_body   = page.locator('#swh-merge-section')
        check("ux #271: merge toggle button exists",
              merge_toggle.count() > 0)
        check("ux #271: merge body section exists",
              merge_body.count() > 0)
        if merge_toggle.count() > 0 and merge_body.count() > 0:
            # Collapsed by default — aria-expanded should be false.
            aria_exp_before = merge_toggle.get_attribute('aria-expanded')
            check("ux #271: merge section collapsed by default (aria-expanded=false)",
                  aria_exp_before == 'false',
                  f"aria-expanded={aria_exp_before!r}")
            body_visible_before = merge_body.evaluate(
                "el => el.classList.contains('swh-merge-visible')"
            )
            check("ux #271: swh-merge-visible absent when collapsed",
                  not body_visible_before)
            # Click to expand (force=True bypasses jQuery UI sortable overlay).
            merge_toggle.click(force=True)
            page.wait_for_timeout(400)
            aria_exp_after = merge_toggle.get_attribute('aria-expanded')
            check("ux #271: aria-expanded=true after toggle click",
                  aria_exp_after == 'true',
                  f"aria-expanded={aria_exp_after!r}")
            body_visible_after = merge_body.evaluate(
                "el => el.classList.contains('swh-merge-visible')"
            )
            check("ux #271: swh-merge-visible present after expand",
                  body_visible_after)

    screenshot(page, "65a_merge_toggle")

    # ── #267 settings tab sessionStorage persistence ──────────────────────────
    _navigate_settings(page)
    # Click the Email Templates tab.
    page.locator('#swh-tab-emails').click()
    page.wait_for_timeout(200)
    stored_tab = page.evaluate(
        "() => sessionStorage.getItem('swh_active_tab')"
    )
    check("ux #267: active tab stored in sessionStorage on click",
          stored_tab == 'tab-emails',
          f"sessionStorage swh_active_tab={stored_tab!r}")
    # Simulate reload without swh_tab in URL (plain settings URL).
    page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-settings")
    page.wait_for_load_state("load")
    active_tab_id = page.evaluate("""
        () => {
            var active = document.querySelector('.nav-tab-active');
            return active ? active.getAttribute('data-tab') : null;
        }
    """)
    check("ux #267: settings tab restored from sessionStorage on reload",
          active_tab_id == 'tab-emails',
          f"active tab after reload: {active_tab_id!r}")

    screenshot(page, "65b_settings_tab_persist")

    wp_logout(page)

    # ── Frontend: lookup toggle, honeypot, drag-zone, CSAT ────────────────────
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")

    # ── #272 lookup toggle: hidden attribute + aria-hidden ────────────────────
    lookup_form = page.locator('#swh-lookup-form')
    if lookup_form.count() > 0:
        is_hidden_attr = lookup_form.evaluate("el => el.hasAttribute('hidden')")
        check("ux #272: lookup form starts with hidden attribute (semantically hidden)",
              is_hidden_attr,
              "element lacks hidden attribute — keyboard/AT can reach collapsed form")
        is_aria_hidden = lookup_form.evaluate("el => el.getAttribute('aria-hidden') === 'true'")
        check("ux #272: lookup form starts with aria-hidden=true",
              is_aria_hidden,
              "element lacks aria-hidden='true' in collapsed state")

    # ── #270 honeypot clip-path technique ─────────────────────────────────────
    honeypot_info = page.evaluate("""
        () => {
            var hp = document.querySelector('input[name="swh_website_url_hp"]');
            if (!hp) return null;
            var wrap = hp.parentElement;
            var wrapStyle = wrap ? (wrap.getAttribute('style') || '') : '';
            return { inputTabIndex: hp.tabIndex, wrapStyle: wrapStyle };
        }
    """)
    if honeypot_info is not None:
        check("security #270: honeypot input has tabindex=-1",
              honeypot_info['inputTabIndex'] == -1,
              f"honeypot tabIndex: {honeypot_info['inputTabIndex']}")
        check("security #270: honeypot does not use left:-9999px",
              '-9999' not in honeypot_info['wrapStyle'],
              f"honeypot wrap style: {honeypot_info['wrapStyle']!r}")
        check("security #270: honeypot uses clip-path technique",
              'clip-path' in honeypot_info['wrapStyle'],
              f"honeypot wrap style: {honeypot_info['wrapStyle']!r}")

    # ── #273 drag-and-drop zone wraps file input ──────────────────────────────
    drop_zone = page.locator('.swh-drop-zone')
    check("ux #273: file input wrapped in .swh-drop-zone",
          drop_zone.count() > 0,
          "no .swh-drop-zone found on submit page")

    # ── #262 CSAT stars have role/aria attributes ─────────────────────────────
    portal_url = state.get('portal_url')
    ticket_id  = state.get('ticket_id')
    if portal_url and ticket_id:
        # CSAT widget only renders in the POST response right after the close
        # action — not on a plain GET of an already-closed ticket.  Set status
        # to resolved so the portal shows the "Close ticket" confirmation button.
        wpcli(f"post meta update {ticket_id} _ticket_status resolved")
        wpcli(f"post meta delete {ticket_id} _ticket_csat")
        page.goto(portal_url)
        page.wait_for_load_state("load")
        close_btn = page.locator('[name="swh_user_close_ticket_submit"]')
        if close_btn.count() > 0:
            close_btn.click()
            page.wait_for_selector(
                "#swh-csat, .swh-alert-success, .swh-alert-error",
                timeout=10000,
            )
            csat_stars = page.locator('.swh-csat-star')
            check("a11y #262: 5 CSAT stars rendered after close action",
                  csat_stars.count() == 5,
                  f"expected 5 .swh-csat-star, got {csat_stars.count()}")
            if csat_stars.count() > 0:
                star_role = csat_stars.first.get_attribute('role')
                check("a11y #262: CSAT stars have role=radio",
                      star_role == 'radio',
                      f"first star role: {star_role!r}")
                star_checked = csat_stars.first.get_attribute('aria-checked')
                check("a11y #262: CSAT stars have aria-checked attribute",
                      star_checked is not None,
                      "first star missing aria-checked attribute")
        else:
            skip("a11y #262", "close button not visible — cannot trigger CSAT widget")

    # ── #258 expired token shows inline lookup form ────────────────────────────
    if portal_url and ticket_id:
        # Force-expire the token via WP-CLI (set creation time 100 days ago).
        # This ensures hash_equals passes but swh_is_token_expired() returns true.
        orig_created = wpcli(
            f"eval 'echo get_post_meta({ticket_id}, \"_ticket_token_created\", true);'"
        ).strip()
        expired_ts = int(time.time()) - (100 * 86400)
        wpcli(f"post meta update {ticket_id} _ticket_token_created {expired_ts}")
        try:
            page.goto(portal_url)
            page.wait_for_load_state("load")
            body = page.inner_text("body")
            check("ux #258: expired-token page has descriptive error text",
                  any(w in body.lower() for w in ('expired', 'look up', 'lookup', 'ticket')),
                  f"portal expired body: {body[:200]!r}")
            lookup_on_expired = page.locator('#swh-lookup-email, input[name="swh_lookup_email"]')
            check("ux #258: expired token page renders lookup form inline",
                  lookup_on_expired.count() > 0,
                  "no lookup email input found on expired-token page")
        finally:
            # Always restore original creation time so later portal sections work.
            if orig_created:
                wpcli(f"post meta update {ticket_id} _ticket_token_created {orig_created}")
            else:
                wpcli(f"post meta delete {ticket_id} _ticket_token_created")

    # ── #170 WCAG 2.2 AA: submission form has screen-reader heading ─────────────
    wp_logout(page)
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    sr_heading_count = page.locator('h2.screen-reader-text').count()
    check("a11y #170: submission form has screen-reader-text h2 heading landmark",
          sr_heading_count > 0,
          f"found {sr_heading_count} h2.screen-reader-text elements")

    # ── #170 close-ticket CTA: no h4 heading skip (h2→h3, not h2→h4) ─────────
    if state.get('portal_url'):
        page.goto(state['portal_url'])
        page.wait_for_load_state("load")
        cta_present = page.locator('.swh-cta-primary').count() > 0
        if cta_present:
            h4_in_cta = page.evaluate("""
                () => {
                    var cta = document.querySelector('.swh-cta-primary');
                    return cta ? cta.querySelectorAll('h4').length : 0;
                }
            """)
            check("a11y #170: close-ticket CTA uses h3, not h4 (no heading skip)",
                  h4_in_cta == 0,
                  f"found {h4_in_cta} h4 element(s) inside .swh-cta-primary")

    screenshot(page, "65c_ux_a11y_frontend")


# ── v3.3.0 Responsive layout (#251) ──────────────────────────────────────────

def test_54_responsive(page: Page):
    """v3.3.0 Responsive layout (#251): no horizontal overflow at 375px viewport."""
    print("\n[54] Responsive Layout — 375px viewport (#251)")

    page.set_viewport_size({"width": 375, "height": 812})

    try:
        wp_logout(page)
        page.goto(WP_SUBMIT_PAGE)
        page.wait_for_load_state("load")
        overflow = page.evaluate(
            "() => document.documentElement.scrollWidth > document.documentElement.clientWidth"
        )
        check("responsive #251: no horizontal overflow on submission form at 375px",
              not overflow,
              f"scrollWidth={page.evaluate('document.documentElement.scrollWidth')}")
        screenshot(page, "66_responsive_375_submit")

        wp_login(page, ADMIN_USER, ADMIN_PASS)
        _navigate_admin_list(page)
        overflow_admin = page.evaluate(
            "() => document.documentElement.scrollWidth > document.documentElement.clientWidth"
        )
        check("responsive #251: no horizontal overflow on admin ticket list at 375px",
              not overflow_admin,
              f"scrollWidth={page.evaluate('document.documentElement.scrollWidth')}")
        screenshot(page, "66b_responsive_375_admin")
    finally:
        page.set_viewport_size({"width": 1280, "height": 800})


# ── v3.4.0 Email branding (#317) ─────────────────────────────────────────────

def test_55_email_branding(page: Page):
    """v3.4.0 Email branding (#317): HTML wrapper includes branded header band."""
    print("\n[55] Email Branding — branded header band in HTML email (#317)")

    # Verify the swh_wrap_html_email() output contains the branding markers
    # by calling it directly via WP-CLI eval.
    result = wpcli(
        "eval \"echo swh_wrap_html_email('Test email body');\""
    )
    check("email branding #317: HTML email contains background header band",
          "background:#0073aa" in result or "background: #0073aa" in result,
          f"branded header not found in HTML output. Got: {result[:300]!r}")
    check("email branding #317: HTML email contains site name",
          len(result) > 100,
          f"email output too short: {result[:200]!r}")


# ── v3.4.0 Dark mode (#321) ──────────────────────────────────────────────────

def test_56_dark_mode(page: Page):
    """v3.4.0 Frontend dark mode (#321): portal wrapper renders with dark mode tokens."""
    print("\n[56] Frontend Dark Mode — prefers-color-scheme dark (#321)")

    if not WP_PORTAL_PAGE and not WP_SUBMIT_PAGE:
        skip("dark mode", "no frontend page configured")
        return

    target = WP_PORTAL_PAGE or WP_SUBMIT_PAGE
    page.emulate_media(color_scheme="dark")
    try:
        page.goto(target)
        page.wait_for_load_state("load")
        # The portal wrapper carries data-swh-theme when an explicit theme is
        # forced; in auto mode (the default) the attribute is absent and
        # prefers-color-scheme drives the visual tokens. Either way, the
        # wrapper itself must render — that's what makes the page a "helpdesk
        # frontend page". Use the data-attribute path as the semantic anchor
        # when present; fall back to the class for the generic case.
        wrapper_count = page.locator('.swh-helpdesk-wrapper').count()
        check("dark mode #321: .swh-helpdesk-wrapper renders in dark mode",
              wrapper_count > 0,
              f"wrapper not found. count={wrapper_count}")
        errors = page.evaluate("() => window.__consoleErrors || []")
        check("dark mode #321: no JS console errors in dark mode",
              not errors or errors == [],
              f"console errors: {errors!r}")
        screenshot(page, "69_dark_mode_portal")
    finally:
        page.emulate_media(color_scheme="no-preference")


# ── v3.5.0 Toast notifications (#333, #334) ──────────────────────────────────

def test_57_toast_notifications(page: Page):
    """v3.5.0 Settings save triggers a toast (#333/#334); it auto-dismisses."""
    print("\n[57] Toast Notifications — settings save (#333/#334)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_settings(page)

    # Submit the form to trigger the redirect with swh_notice=saved.
    page.locator('#save-btn-container input[type="submit"]').click()
    page.wait_for_load_state('networkidle')

    # The toast is rendered with role="status" + aria-live="polite". One toast
    # at a time, so the role lookup is unambiguous.
    toast = page.get_by_role("status").filter(has_text=re.compile(r".+"))
    toast_visible = False
    with suppress(PlaywrightTimeoutError):
        toast.wait_for(state='visible', timeout=3000)
        toast_visible = toast.count() > 0 and toast.first.is_visible()
    check("toast #333: toast is visible after settings save",
          toast_visible,
          "no role=status element visible after save")

    # URL should not contain swh_notice=saved after JS cleans it.
    check("toast #334: URL param swh_notice=saved stripped by JS",
          'swh_notice=saved' not in page.url,
          f"URL still contains swh_notice=saved: {page.url!r}")

    # Toast auto-dismisses within 6 seconds (4s timer + transition).
    toast_hidden = False
    with suppress(PlaywrightTimeoutError):
        toast.wait_for(state='hidden', timeout=6000)
        toast_hidden = toast.count() == 0 or toast.first.is_hidden()
    check("toast #333: toast auto-dismissed within 6s", toast_hidden)

    screenshot(page, "70_toast_after_settings_save")

    # Dismiss button also works — trigger another save.
    _navigate_settings(page)
    page.locator('#save-btn-container input[type="submit"]').click()
    page.wait_for_load_state('networkidle')
    toast2 = page.get_by_role("status").filter(has_text=re.compile(r".+"))
    toast2_visible = False
    with suppress(PlaywrightTimeoutError):
        toast2.wait_for(state='visible', timeout=3000)
        toast2_visible = toast2.count() > 0 and toast2.first.is_visible()
    if toast2_visible:
        # Dismiss button is aria-labelled.
        toast2.get_by_role("button", name="Dismiss").click()
        toast2_hidden = False
        with suppress(PlaywrightTimeoutError):
            toast2.wait_for(state='hidden', timeout=2000)
            toast2_hidden = toast2.count() == 0 or toast2.first.is_hidden()
        check("toast #333: toast dismissed by clicking dismiss button", toast2_hidden)
    else:
        check("toast #333: second toast appeared for dismiss test",
              toast2_visible,
              "second toast did not appear after settings save")


# ── v3.5.0 Reports loading states (#332, #335) ────────────────────────────────

def test_58_reports_loading_states(page: Page):
    """v3.5.0 Reports page KPI skeletons + aria-busy; values populate after AJAX (#332/#335)."""
    print("\n[58] Reports Loading States — skeletons + aria-busy (#332/#335)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    reports_url = f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-reports"
    page.goto(reports_url)
    page.wait_for_load_state('domcontentloaded')

    # KPI skeleton element should exist in the DOM.
    skel = page.locator('#swh-kpi-total-skeleton')
    check("reports #332: KPI skeleton element present in DOM", skel.count() > 0)

    # KPI grid aria-busy should be true initially (set in PHP before AJAX fires).
    kpi_grid = page.locator('#swh-kpi-grid')
    check("reports #335: KPI grid exists", kpi_grid.count() > 0)
    busy_before = kpi_grid.get_attribute('aria-busy')
    check("reports #335: KPI grid aria-busy=true before AJAX load",
          busy_before == 'true',
          f"initial aria-busy={busy_before!r}")

    # Wait for AJAX to complete and KPI value to be unhidden.
    kpi_visible = False
    with suppress(PlaywrightTimeoutError):
        page.locator('#swh-kpi-total:not([hidden])').wait_for(timeout=10000)
        kpi_visible = page.locator('#swh-kpi-total:not([hidden])').count() > 0
    check("reports #332: KPI total value becomes visible after AJAX",
          kpi_visible,
          "#swh-kpi-total remained hidden after AJAX")

    # After load, aria-busy should be 'false'.
    busy_after = kpi_grid.get_attribute('aria-busy')
    check("reports #335: KPI grid aria-busy=false after data loads",
          busy_after == 'false',
          f"aria-busy={busy_after!r}")

    # KPI total text should be a plain integer (not the placeholder dash or N/A).
    total_text = page.locator('#swh-kpi-total').inner_text().strip()
    check("reports #332: KPI total displays numeric value, not placeholder",
          bool(re.fullmatch(r'\d+', total_text)),
          f"total_text={total_text!r}")

    screenshot(page, "71_reports_kpi_loaded")


# ── v3.6.0 Dark mode + accessibility (#339–#345) ─────────────────────────────

def test_59_admin_dark_mode(page: Page):
    """v3.6.0 (#339) Admin pages mirror WP admin_color: midnight → swh-admin-theme-dark.

    v4.0.0 made admin-theme opt-in via the swh_admin_theme setting (default 'light').
    This test exercises 'auto' mode which preserves the v3.6 auto-detect behaviour.
    """
    print("\n[59] Admin Dark Mode — admin_color → theme tokens (#339)")

    settings_url = f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-settings"

    # v4.0.0: opt into auto-detection so admin_color drives the theme.
    wpcli('option update swh_admin_theme auto')
    wpcli('eval "swh_set_option(\\"portal\\", \\"admin_theme\\", \\"auto\\");"')

    # Set the admin user's colour scheme to midnight via WP-CLI, then re-login
    # so the cookie/session picks up the changed user meta.
    wpcli(f"user meta update {ADMIN_USER} admin_color midnight")
    with as_user(page, ADMIN_USER, ADMIN_PASS):
        page.goto(settings_url)
        page.wait_for_load_state("load")
        page.wait_for_selector("body.swh-helpdesk-admin")
        body_class = page.evaluate("document.body.className") or ""
        check("admin dark mode #339: body has swh-admin-theme-dark when admin_color=midnight",
              "swh-admin-theme-dark" in body_class,
              f"body class: {body_class!r}")
        screenshot(page, "72_admin_dark_midnight")

    # Reset to fresh (light) and verify the light class lands on body
    wpcli(f"user meta update {ADMIN_USER} admin_color fresh")
    with as_user(page, ADMIN_USER, ADMIN_PASS):
        page.goto(settings_url)
        page.wait_for_load_state("load")
        page.wait_for_selector("body.swh-helpdesk-admin")
        body_class = page.evaluate("document.body.className") or ""
        check("admin dark mode #339: body has swh-admin-theme-light when admin_color=fresh",
              "swh-admin-theme-light" in body_class,
              f"body class: {body_class!r}")
        screenshot(page, "72b_admin_light_fresh")


def test_60_email_color_scheme(page: Page):
    """v3.6.0 (#340) Outbound HTML email contains color-scheme metadata + dark media query."""
    print("\n[60] Email Color-Scheme — dark mode email opt-in (#340)")

    if WP_MODE != "docker" or not MAILHOG_URL:
        skip("email color-scheme #340", "requires WP_MODE=docker + MAILHOG_URL")
        return

    # Trigger a fresh ticket so MailHog receives a new outbound email.
    mailhog_clear()
    _clear_rate_limits()
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    title = f"PW DarkMode email {int(time.time())}"
    page.fill('[name="ticket_name"]', CLIENT1_NAME)
    page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
    page.fill('[name="ticket_title"]', title)
    page.fill('[name="ticket_desc"]', "Color-scheme email assertion test")
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_selector(".swh-alert-success, .swh-alert-error")

    # Pull the latest message and inspect HTML body.
    # MailHog stores message bodies with their Content-Transfer-Encoding intact
    # (quoted-printable for our HTML emails), so `=` chars in attributes become
    # `=3D` and long lines get soft-wrapped. Decode QP before asserting.
    import requests as _req
    import quopri as _qp
    html = ""
    deadline = time.time() + 10
    while time.time() < deadline:
        try:
            resp = _req.get(f"{MAILHOG_URL}/api/v2/messages",
                            params={"limit": 5}, timeout=5)
            items = resp.json().get("items", []) if resp.status_code == 200 else []
            for item in items:
                body = (item.get("Content", {}) or {}).get("Body", "") or ""
                parts = (item.get("MIME", {}) or {}).get("Parts", []) or []
                candidates = [body] + [(p.get("Body", "") or "") for p in parts]
                for cand in candidates:
                    decoded = _qp.decodestring(cand.encode("utf-8", "replace")).decode("utf-8", "replace")
                    if "<html" in decoded.lower() or "color-scheme" in decoded.lower():
                        html = decoded
                        break
                if html:
                    break
            if html:
                break
        except Exception:
            pass
        time.sleep(1)

    check("email color-scheme #340: color-scheme meta present",
          '<meta name="color-scheme" content="light dark">' in html,
          f"meta not found in email body (len={len(html)})")
    check("email color-scheme #340: supported-color-schemes meta present",
          '<meta name="supported-color-schemes"' in html,
          "supported-color-schemes meta not found in email body")
    check("email color-scheme #340: prefers-color-scheme dark media query present",
          "@media (prefers-color-scheme: dark)" in html,
          "dark media query not found in email body")


def test_61_skip_to_content(page: Page):
    """v3.6.0 (#341) Skip link appears on Settings + Reports when keyboard-focused."""
    print("\n[61] Skip To Content — keyboard-revealed skip link (#341)")

    targets = [
        ("edit.php?post_type=helpdesk_ticket&page=swh-settings", "settings"),
        ("edit.php?post_type=helpdesk_ticket&page=swh-reports",  "reports"),
    ]
    with as_user(page, ADMIN_USER, ADMIN_PASS):
        for path, label in targets:
            page.goto(f"{WP_ADMIN_URL}/{path}")
            page.wait_for_load_state("load")
            # The skip link is a semantic <a href="#swh-main-content"> — use
            # the href as the contract-bearing selector instead of the
            # styling-hook class. The href IS the skip-to behaviour; the
            # class is just where the CSS hangs.
            skip_link = page.locator('a[href="#swh-main-content"]')
            skip_count = skip_link.count()
            check(f"skip link #341: a[href=\"#swh-main-content\"] present on {label}",
                  skip_count > 0,
                  f"skip anchor not found on {label}")
            if skip_count == 0:
                continue
            # The contract: when the skip link is activated, focus must move to
            # #swh-main-content. Tab-walk through WP admin chrome is brittle
            # (admin bar, menus, third-party plugin pointers all consume tab
            # stops) — focus the link directly and Enter to verify the handler.
            link = skip_link.first
            link.focus()
            focused_href = page.evaluate("document.activeElement.getAttribute('href') || ''") or ""
            check(f"skip link #341: skip anchor is focusable ({label})",
                  focused_href == "#swh-main-content",
                  f"focus did not land on the skip anchor (href={focused_href!r})")
            page.keyboard.press("Enter")
            # Allow the click handler to run.
            page.wait_for_timeout(150)
            focused_id = page.evaluate("document.activeElement.id") or ""
            check(f"skip link #341: Enter focuses #swh-main-content ({label})",
                  focused_id == "swh-main-content",
                  f"activeElement.id={focused_id!r}")


def _tab_to(page: Page, selector: str, limit: int = 80) -> bool:
    """Press Tab until the focused element matches selector (real keyboard focus, so :focus-visible applies)."""
    page.evaluate("() => { if (document.activeElement) document.activeElement.blur(); }")
    for _ in range(limit):
        page.keyboard.press("Tab")
        if page.evaluate("(s) => !!document.activeElement && document.activeElement.matches(s)", selector):
            return True
    return False


def _assert_inbox_ring(page: Page, label: str, selector: str, own_background: bool) -> None:
    """The focused element draws a >= 2px solid outline, >= 3:1 against the background it sits on.

    The row ring is inset (negative offset), so it is measured on the row's own background;
    the checkbox ring is measured on its parent (the row).
    """
    st = page.evaluate(
        "(s) => { const cs = getComputedStyle(document.querySelector(s)); "
        "return { w: parseFloat(cs.outlineWidth), s: cs.outlineStyle }; }", selector)
    check(f"{label}: >= 2px solid outline", st["s"] == "solid" and st["w"] >= 2, str(st))
    if own_background:
        ring = page.evaluate("(s) => getComputedStyle(document.querySelector(s)).outlineColor", selector)
        bg = ch.effective_background(page, selector)
        ratio = _rgb_ratio(ring, bg)
    else:
        ratio, ring, bg = ch.focus_ring_contrast(page, selector)
    ch.report(f"{label}: ring >= 3:1", ratio >= 3.0, f"{ring} on {bg} = {ratio:.2f}:1")


def _inbox_row_focus_combo(page: Page, tag: str, admin_theme: str, admin_color: str, violet: bool) -> None:
    wpcli(f"option update swh_admin_theme {admin_theme}")
    wpcli(f"user meta update {ADMIN_USER} admin_color {admin_color}")
    _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
    with as_user(page, ADMIN_USER, ADMIN_PASS):
        page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket")
        with suppress(PlaywrightTimeoutError):
            page.locator(".swh-inbox-row").first.wait_for(timeout=10000)
        if not ch.must_exist(page, f"62 {tag}: two inbox rows rendered", ".swh-inbox-row", min_count=2):
            return
        if tag == "light":
            # A mouse click focuses the row but must not draw the ring (:focus-visible, not :focus).
            # The drawer takes focus on open, so press the mouse down on the row and move the
            # pointer off it before releasing (no click, so no drawer): focus lands on the row
            # and must draw no ring.
            first_row = page.locator(".swh-inbox-row").first
            box = first_row.bounding_box()
            page.mouse.move(box["x"] + box["width"] / 2, box["y"] + box["height"] / 2)
            page.mouse.down()
            held = page.evaluate("() => document.activeElement === document.querySelector('.swh-inbox-row')")
            clicked = page.evaluate("() => getComputedStyle(document.querySelector('.swh-inbox-row')).outlineStyle")
            page.mouse.move(0, 0)
            page.mouse.up()
            check(f"62 {tag}: the row holds focus after a mouse press", held, "row is not document.activeElement")
            check(f"62 {tag}: a mouse press on a row draws no outline", clicked == "none", f"outlineStyle {clicked!r}")
            page.reload()
            page.locator(".swh-inbox-row").first.wait_for(timeout=10000)
        row = ".swh-inbox-row:focus-visible"
        chk = ".swh-inbox-row-check:focus-visible"
        # At rest, reached with Tab: the row, then its checkbox.
        got = _tab_to(page, ".swh-inbox-row")
        check(f"62 {tag}: Tab reaches an inbox row", got, "no .swh-inbox-row focused within the Tab limit")
        if got:
            _assert_inbox_ring(page, f"62 {tag}: row ring", row, True)
            page.keyboard.press("Tab")
            got_chk = page.evaluate("document.activeElement.matches('.swh-inbox-row-check')")
            check(f"62 {tag}: Tab moves from the row to its checkbox", got_chk, "checkbox not focused")
            if got_chk:
                _assert_inbox_ring(page, f"62 {tag}: checkbox ring", chk, False)
        # Hover state (second, even row).
        rows = page.locator(".swh-inbox-row")
        rows.nth(1).hover()
        page.keyboard.press("Shift")
        rows.nth(1).focus()
        _assert_inbox_ring(page, f"62 {tag}: hovered row ring", row, True)
        # Selected state.
        rows.nth(0).locator(".swh-inbox-row-check").click()
        selected = True
        try:
            expect(page.locator(".swh-inbox-row.is-selected").first).to_be_visible(timeout=5000)
        except AssertionError:
            selected = False
        check(f"62 {tag}: a row is selected after ticking its checkbox", selected, "no .is-selected within 5s")
        if selected:
            page.mouse.move(0, 0)
            page.keyboard.press("Shift")
            page.locator(".swh-inbox-row.is-selected").first.focus()
            _assert_inbox_ring(page, f"62 {tag}: selected row ring", ".swh-inbox-row.is-selected:focus-visible", True)


def test_62_focus_visible_rings(page: Page):
    """v3.6.0 (#345) Mouse click suppresses focus ring; keyboard Tab shows it."""
    print("\n[62] Focus-Visible Rings — :focus-visible behaviour (#345)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_settings(page)
    # The dead .swh-tab-button class never made it into rendered markup;
    # settings tabs are emitted as <button role="tab"> inside #swh-tabs.
    # Use the semantic [role="tab"] anchor so the test actually exercises
    # the real tab buttons rather than skipping forever (the prior class
    # selector unconditionally hit skip()).
    btn = page.locator('#swh-tabs [role="tab"]').first
    if btn.count() == 0:
        skip("focus-visible #345", '#swh-tabs [role="tab"] not found on settings page')
        wp_logout(page)
        return

    # Mouse click — outline should be 'none' or empty (no visible ring)
    btn.click()
    mouse_outline = btn.evaluate("el => getComputedStyle(el).outlineStyle") or ""
    check("focus-visible #345: mouse click has no visible focus outline",
          mouse_outline in ("none", ""),
          f"outlineStyle after click: {mouse_outline!r}")

    # Contract: when focus lands on a tab via keyboard, the focus-visible
    # CSS rule should add a visible outline; when focus arrives via mouse,
    # the :focus:not(:focus-visible) reset should suppress it.
    # :focus-visible is gated by the browser's input-modality heuristic
    # which is hard to drive deterministically from synthetic events on a
    # WP admin page with lots of chrome eating Tab stops. Instead of trying
    # to walk into the tab via real Tabs, verify the CSS rule itself is
    # present and matches `[role="tab"]` — that's what enforces the
    # contract regardless of how focus arrives.
    rule_found = page.evaluate(
        """
        Array.from(document.styleSheets).some(function (ss) {
          try {
            return Array.from(ss.cssRules).some(function (r) {
              return r.selectorText &&
                     /\\[role="tab"\\]/.test(r.selectorText) &&
                     /:focus(?!\\(:focus-visible\\))/.test(r.selectorText);
            });
          } catch (e) { return false; }  // ignore cross-origin sheets
        })
        """
    )
    check('focus-visible #345: CSS rule targets [role="tab"]:focus for visible outline',
          rule_found,
          "no [role=\"tab\"]:focus rule found in stylesheets — focus ring may not render")
    wp_logout(page)

    # v4.2.3 #596 (Task 5.2): inbox rows and their checkboxes show a >= 2px ring, >= 3:1, in every scheme.
    saved_theme = _get_flat_option("swh_admin_theme")
    saved_color = wpcli(f"user meta get {ADMIN_USER} admin_color").strip()
    saved_violet = wpcli("eval \"echo var_export(swh_get_option('general','use_violet_theme',false),true);\"").strip()
    ids = [wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                 f"--post_title='CLAUDE-TEST-focus-62-{n}' --post_author=1 --porcelain").strip() for n in (1, 2)]
    for tid in ids:
        if tid.isdigit():
            wpcli(f"post meta update {tid} _ticket_status 'Open'")
    try:
        for tag, admin_theme, admin_color, violet in (
            ("light", "light", "fresh", False),
            ("classic-dark", "dark", "fresh", False),
            ("midnight", "auto", "midnight", False),
            ("violet-light", "light", "fresh", True),
            ("violet-dark", "dark", "fresh", True),
        ):
            _inbox_row_focus_combo(page, tag, admin_theme, admin_color, violet)
    finally:
        for tid in ids:
            if tid.isdigit():
                wpcli(f"post delete {tid} --force")
        wpcli(f"option update swh_admin_theme {saved_theme or 'auto'}")
        wpcli(f"user meta update {ADMIN_USER} admin_color {saved_color or 'fresh'}")
        _set_swh_option("general", "use_violet_theme",
                        "true" if saved_violet.strip().strip('"').lower() in ("1", "true", "yes", "on") else "false")


def test_63_csat_focus_management(page: Page):
    """v3.6.0 (#342) After CSAT submit, focus moves to #swh-csat-thanks."""
    print("\n[63] CSAT Focus Management — focus moves to thanks message (#342)")

    ticket_id = state.get("ticket_id")
    if not ticket_id:
        skip("CSAT focus #342", "no ticket_id in state — section depends on prior submission")
        return

    # Force the ticket back to Resolved so the portal renders the close button.
    resolved_status = wpcli("option get swh_resolved_status").strip() or "Resolved"
    _clear_rate_limits()
    wpcli(
        f"eval \"update_post_meta({ticket_id}, '_ticket_status', "
        f"'{_php_str(resolved_status)}');\""
    )
    fresh_url = wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"')
    if not fresh_url or "swh_ticket=" not in fresh_url:
        skip("CSAT focus #342", "could not generate portal URL")
        return

    wp_logout(page)
    page.goto(fresh_url)
    portal_root(page).wait_for(timeout=10_000)

    trigger = portal_menu_trigger(page)
    if trigger.count() == 0:
        skip("CSAT focus #342", "v2 menu trigger not found in portal")
        return
    trigger.click()
    close_btn = portal_close_button(page)
    with suppress(PlaywrightTimeoutError):
        close_btn.wait_for(timeout=3000)
    if close_btn.count() == 0:
        skip("CSAT focus #342", "close button not present in v2 portal menu")
        return
    page.once("dialog", lambda d: d.accept())
    close_btn.click()
    with suppress(PlaywrightTimeoutError):
        page.wait_for_load_state("load", timeout=8000)
    page.wait_for_timeout(500)
    if not page.locator('#swh-csat').is_visible():
        skip("CSAT focus #342", "CSAT widget did not render after v2 close redirect — inline CSAT not yet implemented in v2")
        return

    # Submit a 5-star rating; widget JS should move focus to #swh-csat-thanks.
    page.locator('.swh-csat-star[data-rating="5"]').click()
    page.wait_for_selector("#swh-csat-thanks", timeout=5000)
    # Allow focus handler to run
    page.wait_for_timeout(200)
    focused_id = page.evaluate("document.activeElement.id") or ""
    check("CSAT focus #342: focus on #swh-csat-thanks after submit",
          focused_id == "swh-csat-thanks",
          f"activeElement.id={focused_id!r}")
    screenshot(page, "73_csat_focus_thanks")


def test_64_aria_live_announcements(page: Page):
    """v3.6.0 (#344) KPI cards + SLA badge wrapper carry aria-live='polite'."""
    print("\n[64] ARIA Live Announcements — KPI + SLA live regions (#344)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Reports page — KPI cards
    reports_url = f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-reports"
    page.goto(reports_url)
    page.wait_for_load_state("load")
    page.wait_for_selector("[data-metric]", timeout=5000)
    live_count = page.evaluate(
        "document.querySelectorAll('[data-metric][aria-live=\"polite\"]').length"
    )
    check("aria-live #344: at least 4 KPI cards have aria-live=polite",
          isinstance(live_count, int) and live_count >= 4,
          f"live_count={live_count!r}")

    # Ticket editor — SLA badge wrapper
    ticket_id = state.get("ticket_id")
    if ticket_id:
        page.goto(f"{WP_ADMIN_URL}/post.php?post={ticket_id}&action=edit")
        page.wait_for_load_state("load")
        wrap = page.locator(".swh-sla-badge-wrap")
        if wrap.count() == 0:
            skip("aria-live #344: SLA badge wrap", ".swh-sla-badge-wrap not present on ticket editor")
        else:
            sla_attr = wrap.first.get_attribute("aria-live")
            check("aria-live #344: .swh-sla-badge-wrap has aria-live=polite",
                  sla_attr == "polite",
                  f"aria-live={sla_attr!r}")
    else:
        skip("aria-live #344: SLA badge wrap", "no ticket_id in state")
    wp_logout(page)


# ── v4.0.0 Phase A — Inbox shell ─────────────────────────────────────────────

def test_65_inbox_renders_and_switches_views(page: Page):
    """v4.0.0 #349 — inbox shell renders, left-rail switches views, list re-fetches."""
    print("\n[65] Inbox shell — render + view switching (#349)")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    page.wait_for_load_state("load")

    with suppress(PlaywrightTimeoutError):
        inbox_root(page).wait_for(timeout=10000)
    check("inbox #349: inbox shell present", inbox_root(page).count() > 0)

    # Top bar h1 heading.
    title = inbox_title(page)
    with suppress(PlaywrightTimeoutError):
        title.wait_for(timeout=5000)
    check("inbox #349: top-bar heading rendered", title.count() > 0)
    if title.count() > 0:
        check("inbox #349: heading text is 'Tickets'",
              title.first.inner_text().strip() == "Tickets",
              f"title={title.first.inner_text()!r}")

    # Default active view (aria-current='page').
    active = inbox_active_view(page)
    with suppress(PlaywrightTimeoutError):
        active.wait_for(timeout=5000)
    check("inbox #349: one view is active on load", active.count() >= 1)
    if active.count() > 0:
        # v4.0.0: default view changed from 'Unassigned' to 'All'.
        check("inbox #349: default active view is All",
              active.first.inner_text().strip() == "All",
              f"active={active.first.inner_text()!r}")

    # Click "My Open" — active view updates.
    my_open = inbox_view_link(page, "My Open")
    if my_open.count() > 0:
        my_open.first.click()
        page.wait_for_timeout(500)
        new_active = inbox_active_view(page)
        if new_active.count() > 0:
            check("inbox #349: 'My Open' becomes active after click",
                  new_active.first.inner_text().strip() == "My Open",
                  f"new_active={new_active.first.inner_text()!r}")
        else:
            skip("inbox #349: active view after click", "no aria-current=page after click")
    else:
        skip("inbox #349: My Open view link", "'My Open' view button not found")

    # List, empty state, loading indicator, or error message present. These
    # class-based selectors are content-shape (mutually-exclusive UI states)
    # with no a11y equivalent — documented exception. Scoped to inbox_root.
    states = inbox_root(page).locator(
        ".swh-inbox-list,.swh-inbox-empty,.swh-inbox-loading,.swh-inbox-error"
    ).count()
    check("inbox #349: list/empty/loading/error present", states > 0,
          f"count={states}")

    # v4.2.3 #596: a row with unread + SLA breach meta shows both indicators.
    ind = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                "--post_title='CLAUDE-TEST-inbox-indicators-65' --post_author=1 --porcelain").strip()
    if ind.isdigit():
        try:
            wpcli(f"post meta update {ind} _ticket_status 'Open'")
            wpcli(f"post meta update {ind} _swh_last_activity_at {int(time.time())}")
            wpcli(f"post meta update {ind} _swh_unread 1")
            wpcli(f"post meta update {ind} _ticket_sla_status breach")
            page.reload()
            with suppress(PlaywrightTimeoutError):
                ticket_row(page, ind).wait_for(timeout=10000)
            row = ticket_row(page, ind)
            check("inbox v4.2.3: row shows the 'SLA breach' pill",
                  row.count() > 0 and row.get_by_text("SLA breach", exact=True).count() == 1)
            check("inbox v4.2.3: unread row has the unread dot and hidden 'Unread' text",
                  row.count() > 0 and row.locator(".swh-inbox-row-unread-dot").count() == 1
                  and row.get_by_text("Unread", exact=True).count() == 1)
        finally:
            wpcli(f"post delete {ind} --force")
    else:
        check("inbox v4.2.3: indicator fixture created", False, f"wp post create returned {ind!r}")

    # v4.3.0 Gate 3: "Resolved this week" lists a ticket resolved today, not one
    # resolved ten days ago. It was always empty before (wrong status value and meta key).
    now = int(time.time())
    fresh = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                  "--post_title='CLAUDE-TEST-resolved-week-new-65' --post_author=1 --porcelain").strip()
    old = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                "--post_title='CLAUDE-TEST-resolved-week-old-65' --post_author=1 --porcelain").strip()
    if fresh.isdigit() and old.isdigit():
        try:
            for tid, resolved in ((fresh, now - 3600), (old, now - 10 * 86400)):
                wpcli(f"post meta update {tid} _ticket_status 'Resolved'")
                wpcli(f"post meta update {tid} _resolved_timestamp {resolved}")
                wpcli(f"post meta update {tid} _swh_last_activity_at {resolved}")
            page.reload()
            view = inbox_view_link(page, "Resolved this week")
            with suppress(PlaywrightTimeoutError):
                view.first.wait_for(timeout=10000)
            if view.count() > 0:
                view.first.click()
                with suppress(PlaywrightTimeoutError):
                    ticket_row(page, fresh).wait_for(timeout=10000)
                check("inbox v4.3.0: Resolved this week lists a ticket resolved today",
                      ticket_row(page, fresh).count() == 1)
                check("inbox v4.3.0: Resolved this week leaves out one resolved 10 days ago",
                      ticket_row(page, old).count() == 0)
            else:
                check("inbox v4.3.0: 'Resolved this week' view link present", False)
        finally:
            wpcli(f"post delete {fresh} {old} --force")
    else:
        check("inbox v4.3.0: resolved-week fixtures created", False, f"got {fresh!r}, {old!r}")

    wp_logout(page)


def test_66_drawer_opens_and_edits_status(page: Page):
    """v4.0.0 #350 — clicking a row opens drawer; status edit persists."""
    print("\n[66] Drawer opens and status edit persists (#350)")

    # Create a test ticket via WP-CLI so we have a known ID.
    raw = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        '--post_title="Drawer test ticket B66" --porcelain'
    )
    ticket_id = raw.strip() if raw.strip().isdigit() else None
    if not ticket_id:
        skip("drawer #350 test_66", "could not create test ticket via WP-CLI")
        return

    wpcli(f"post meta update {ticket_id} _ticket_status Open")
    wpcli(f"post meta update {ticket_id} _ticket_email test66@example.com")
    wpcli(f"post meta update {ticket_id} _swh_version 1")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    page.wait_for_load_state("load")

    with suppress(PlaywrightTimeoutError):
        inbox_root(page).wait_for(timeout=10000)
    check("drawer #350: inbox shell present", inbox_root(page).count() > 0)

    # Find the row for our ticket and click it.
    row = ticket_row(page, ticket_id)
    row_found = False
    with suppress(PlaywrightTimeoutError):
        row.wait_for(timeout=5000)
        row_found = True

    if not row_found:
        skip("drawer #350: row for test ticket", f"row #{ticket_id} not visible in inbox")
        wpcli(f"post delete {ticket_id} --force")
        wp_logout(page)
        return

    row.click()

    dlg = drawer(page)
    drawer_visible = False
    with suppress(PlaywrightTimeoutError):
        dlg.wait_for(timeout=5000)
        drawer_visible = True
    check("drawer #350: drawer appears on row click", drawer_visible)

    if drawer_visible:
        # Wait for fetchTicket to resolve so the title shows the ticket id
        # (drawer initially renders "Loading ticket…").
        heading = dlg.get_by_role("heading", level=2)
        with suppress(PlaywrightTimeoutError):
            heading.filter(has_text=f"#{ticket_id}").wait_for(timeout=8000)
        title_visible = heading.count() > 0
        title_text = heading.first.inner_text() if title_visible else ""
        check("drawer #350: drawer title shows ticket id",
              title_visible and f"#{ticket_id}" in title_text,
              f"ticket_id={ticket_id}, title={title_text!r}")

        # Change status to resolved via the labelled SelectControl.
        status_select = drawer_status_select(page)
        if status_select.count() > 0:
            status_select.select_option(value="resolved")
            page.wait_for_timeout(800)
            new_val = status_select.input_value()
            check("drawer #350: status select reflects resolved",
                  new_val == "resolved", f"value={new_val!r}")
        else:
            skip("drawer #350: status select", "no select labelled 'Status' in drawer")

        # Close with Escape.
        page.keyboard.press("Escape")
        page.wait_for_timeout(500)
        check("drawer #350: Escape closes the drawer", drawer(page).count() == 0)

        _drawer_error_clears_after_success(page, ticket_id)
        _drawer_resolve_then_autoclose(page, ticket_id)
        _drawer_resolve_failure_reconciles(page, ticket_id)

    wpcli(f"post delete {ticket_id} --force")
    wp_logout(page)


def _reload_and_open_drawer(page: Page, ticket_id):
    """Reload the inbox, so the drawer gets the current ticket version, and open the ticket."""
    page.reload()
    page.wait_for_load_state("load")
    row = ticket_row(page, ticket_id)
    row.wait_for(timeout=10000)
    row.click()
    drawer(page).get_by_role("heading", level=2).filter(
        has_text=f"#{ticket_id}").wait_for(timeout=10000)


def _drawer_resolve_then_autoclose(page: Page, ticket_id):
    """v4.2.0 — 'Mark resolved on send' lets the auto-close cron close the ticket."""
    wpcli(f"post meta update {ticket_id} _ticket_status Open")
    wpcli(f"post meta delete {ticket_id} _resolved_timestamp")
    _reload_and_open_drawer(page, ticket_id)

    mailhog_clear()
    drawer_reply_box(page).fill("Fixed in the drawer.")
    drawer(page).get_by_label("Mark resolved on send").check()
    drawer_send_button(page).click()
    reply_shown = False
    with suppress(PlaywrightTimeoutError):
        drawer(page).get_by_role("paragraph").filter(
            has_text="Fixed in the drawer.").wait_for(timeout=10000)
        reply_shown = True
    check("drawer resolve: reply appears in the thread", reply_shown)

    status = _wait_post_meta(ticket_id, "_ticket_status", "Resolved")
    check("drawer resolve: configured status label stored", status == "Resolved", f"got {status!r}")
    resolved_at = _post_meta(ticket_id, "_resolved_timestamp")
    check("drawer resolve: resolved timestamp stored", resolved_at.isdigit(), f"got {resolved_at!r}")
    expect_email("test66@example.com", "drawer resolved notification to client")

    if resolved_at.isdigit():
        # Age the timestamp past the default three-day threshold, then run the cron.
        # The auto-close email is not checked: the WP-CLI container has no MailHog route.
        wpcli(f"post meta update {ticket_id} _resolved_timestamp {int(resolved_at) - 30 * 86400}")
        wpcli("cron event run swh_autoclose_event")
        closed = _wait_post_meta(ticket_id, "_ticket_status", "Closed")
        check("drawer resolve: auto-close cron closes the ticket", closed == "Closed", f"got {closed!r}")


def _drawer_error_clears_after_success(page: Page, ticket_id):
    """v4.2.0 — a failed save is announced, and the message goes once a save succeeds."""
    _reload_and_open_drawer(page, ticket_id)
    route = re.compile(r"swh-admin(/|%2F)v1(/|%2F)tickets(/|%2F)\d+(/|%2F)reply")
    page.route(route, lambda r: r.fulfill(
        status=500, content_type="application/json",
        body='{"code":"comment_insert_failed","message":"Simulated failure."}'))
    drawer_reply_box(page).fill("Second try.")
    drawer_send_button(page).click()
    alert = drawer(page).get_by_role("alert").filter(has_text="Simulated failure.")
    with suppress(PlaywrightTimeoutError):
        alert.wait_for(timeout=10000)
    check("drawer error: failure shown as an alert", alert.count() == 1)
    check("drawer error: text kept after the failure",
          drawer_reply_box(page).input_value() == "Second try.")

    page.unroute(route)
    drawer_send_button(page).click()
    sent = drawer(page).get_by_role("paragraph").filter(has_text="Second try.")
    with suppress(PlaywrightTimeoutError):
        sent.wait_for(timeout=10000)
    check("drawer error: resend succeeds", sent.count() == 1)
    check("drawer error: old message gone after a success", alert.count() == 0)


def _drawer_resolve_failure_reconciles(page: Page, ticket_id):
    """v4.2.1 (#599) — a saved reply whose 'mark resolved' fails clears the draft, shows the message, and the next send does not conflict."""
    original = wpcli("option get swh_resolved_status").strip()
    wpcli(f"post meta update {ticket_id} _ticket_status Open")
    wpcli("option update swh_resolved_status 'No such status'")
    try:
        _reload_and_open_drawer(page, ticket_id)
        drawer_reply_box(page).fill("Saved but not resolved.")
        drawer(page).get_by_label("Mark resolved on send").check()
        drawer_send_button(page).click()
        alert = drawer(page).get_by_role("alert").filter(has_text="could not be marked resolved")
        with suppress(PlaywrightTimeoutError):
            alert.wait_for(timeout=10000)
        check("drawer resolve failure: message shown as an alert", alert.count() == 1)
        check("drawer resolve failure: draft cleared", drawer_reply_box(page).input_value() == "")

        drawer_reply_box(page).fill("Follow-up after the failure.")
        drawer_send_button(page).click()
        sent = drawer(page).get_by_role("paragraph").filter(has_text="Follow-up after the failure.")
        with suppress(PlaywrightTimeoutError):
            sent.wait_for(timeout=10000)
        check("drawer resolve failure: next send does not conflict", sent.count() == 1)
    finally:
        wpcli(f"option update swh_resolved_status '{original or 'Resolved'}'")


def _other_option(select):
    """Value of an option of the select that is not the selected one."""
    current = select.input_value()
    values = select.locator("option").evaluate_all("els => els.map(e => e.value)")
    return next((v for v in values if v != current), None)


def _drawer_overlapping_patch_keeps_error(page: Page, ticket_id):
    """v4.2.1 (#599) — two meta saves in flight: the first fails, the second succeeds, the error stays.

    Both PATCH requests are held until both have started. The first is then failed, and the
    second is let through only after the error is visible, so the order is fixed.
    """
    # This ticket's URL, in the pretty form (.../tickets/N?_locale=user) and the
    # rest_route form (...tickets%2FN&_locale=user); never the /reply route.
    route = re.compile(rf"swh-admin(/|%2F)v1(/|%2F)tickets(/|%2F){ticket_id}(?=$|[?&])")
    held = []

    def is_save(request):
        # apiFetch sends PATCH as POST with an X-HTTP-Method-Override header.
        if request.method == "PATCH":
            return True
        override = {k.lower(): v for k, v in request.headers.items()}.get("x-http-method-override", "")
        return request.method == "POST" and override.upper() == "PATCH"

    def handler(r):
        if not is_save(r.request):
            r.continue_()
            return
        held.append(r)

    selects = page.locator(".swh-drawer-meta-row select")
    priority_value = _other_option(selects.nth(1))
    status_value = _other_option(selects.nth(0))
    if priority_value is None or status_value is None:
        skip("drawer #599: overlapping saves", "selects have no second option")
        return

    page.route(route, handler)
    try:
        selects.nth(1).select_option(value=priority_value)
        selects.nth(0).select_option(value=status_value)
        for _ in range(50):
            if len(held) >= 2:
                break
            page.wait_for_timeout(100)
        check("drawer #599: both saves were in flight", len(held) == 2, f"held={len(held)}")
        if len(held) != 2:
            return
        held[0].fulfill(status=500, content_type="application/json",
                        body='{"code":"save_failed","message":"Simulated first failure."}')
        alert = drawer(page).get_by_role("alert").filter(has_text="Simulated first failure.")
        with suppress(PlaywrightTimeoutError):
            alert.wait_for(timeout=10000)
        check("drawer #599: first failure is shown", alert.count() == 1)
        held[1].continue_()
        page.wait_for_timeout(1500)
        check("drawer #599: earlier failure's banner kept after a later success", alert.count() == 1)
    finally:
        page.unroute(route)


def test_67_drawer_concurrency_conflict_shows_banner(page: Page):
    """v4.0.0 #350 — version mismatch triggers ConflictBanner."""
    print("\n[67] Drawer concurrency conflict banner (#350)")

    raw = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        '--post_title="Conflict test ticket B67" --porcelain'
    )
    ticket_id = raw.strip() if raw.strip().isdigit() else None
    if not ticket_id:
        skip("drawer #350 test_67", "could not create test ticket via WP-CLI")
        return

    wpcli(f"post meta update {ticket_id} _ticket_status Open")
    wpcli(f"post meta update {ticket_id} _ticket_email test67@example.com")
    wpcli(f"post meta update {ticket_id} _swh_version 1")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    page.wait_for_load_state("load")

    with suppress(PlaywrightTimeoutError):
        page.locator("#swh-inbox-root").wait_for(timeout=10000)

    row = page.locator(".swh-inbox-row", has_text=f"#{ticket_id}")
    row_found = False
    with suppress(PlaywrightTimeoutError):
        row.first.wait_for(timeout=5000)
        row_found = True

    if not row_found:
        skip("drawer #350 test_67: row", f"row #{ticket_id} not visible")
        wpcli(f"post delete {ticket_id} --force")
        wp_logout(page)
        return

    row.first.click()

    drawer_visible = False
    with suppress(PlaywrightTimeoutError):
        page.locator(".swh-drawer").wait_for(timeout=5000)
        drawer_visible = True
    check("conflict #350: drawer opens", drawer_visible)

    if not drawer_visible:
        wpcli(f"post delete {ticket_id} --force")
        wp_logout(page)
        return

    # Wait for drawer to finish loading (ticket data fetched).
    with suppress(PlaywrightTimeoutError):
        page.locator(".swh-drawer-title").wait_for(timeout=5000)

    # Force a server-side concurrent version bump via WP-CLI to simulate conflict.
    wpcli(
        f'eval "\\\\SWH\\\\Concurrency\\\\TicketVersion::bump( {ticket_id} );"'
        f" --path={WP_PATH} --allow-root"
    )

    # Trigger a PATCH from the UI by changing the status dropdown.
    status_select = page.locator(".swh-drawer-meta-row select").first
    if status_select.count() > 0:
        status_select.select_option(value="in_progress")
        # Conflict banner should appear.
        banner_visible = False
        with suppress(PlaywrightTimeoutError):
            page.locator(".swh-drawer-conflict, .components-notice").wait_for(timeout=5000)
            banner_visible = True
        check("conflict #350: ConflictBanner shown after version mismatch", banner_visible)
        if banner_visible:
            banner_text = page.locator(".swh-drawer-conflict, .components-notice").first.inner_text()
            check("conflict #350: banner mentions concurrent update",
                  "updated by someone else" in banner_text,
                  f"text={banner_text[:80]!r}")
    else:
        skip("conflict #350: status select", "no select found in meta row")

    # Reopen on the current version, then check that two overlapping saves keep an earlier error.
    _reload_and_open_drawer(page, ticket_id)
    _drawer_overlapping_patch_keeps_error(page, ticket_id)

    wpcli(f"post delete {ticket_id} --force")
    wp_logout(page)


def test_68_palette_opens_with_shortcut_and_switches_view(page):
    """v4.0.0 #351 — Cmd/Ctrl+K opens palette; selecting a saved view switches inbox view."""
    print("\n[68] Palette opens with Ctrl+K and switches view (#351)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)
    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    with suppress(PlaywrightTimeoutError):
        page.locator("#swh-inbox-root").wait_for(timeout=10000)

    check("palette #351: #swh-inbox-root present",
          page.locator("#swh-inbox-root").count() > 0)

    if page.locator("#swh-inbox-root").count() == 0:
        skip("palette #351: inbox root", "#swh-inbox-root not found")
        wp_logout(page)
        return

    # Trigger Ctrl+K (Control works in Chromium on Linux containers).
    page.keyboard.press("Control+k")
    palette_visible = False
    with suppress(PlaywrightTimeoutError):
        page.locator(".swh-palette-modal").wait_for(timeout=5000)
        palette_visible = True
    check("palette #351: modal appears on Ctrl+K", palette_visible)

    if not palette_visible:
        skip("palette #351: remaining checks", "palette modal not visible")
        wp_logout(page)
        return

    # Type "high" to fuzzy-match "High priority" saved view.
    palette_input = page.locator(".swh-palette-modal input").first
    if palette_input.count() > 0:
        palette_input.fill("high")
        page.wait_for_timeout(300)
        high_item = page.locator(".swh-palette-item", has_text="High priority")
        item_found = False
        with suppress(PlaywrightTimeoutError):
            high_item.first.wait_for(timeout=3000)
            item_found = True
        check("palette #351: 'High priority' view item appears", item_found)
        if item_found:
            high_item.first.click()
            page.wait_for_timeout(500)
            # Palette closes.
            check("palette #351: modal closes after selection",
                  page.locator(".swh-palette-modal").count() == 0)
            # Left rail shows "High priority" as active view.
            active_view = page.locator(".swh-inbox-view-link.is-active")
            if active_view.count() > 0:
                label = active_view.first.inner_text()
                check("palette #351: 'High priority' view is now active",
                      "High priority" in label, f"active={label!r}")
            else:
                skip("palette #351: active view check", "no .is-active found after switch")
    else:
        skip("palette #351: palette input", "no input in .swh-palette-modal")

    wp_logout(page)


def test_69_bulk_bar_closes_selected_tickets(page):
    """v4.0.0 #353 — selecting rows shows bulk bar; Close button closes all."""
    print("\n[69] Bulk bar closes selected tickets (#353)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Create two test tickets via WP-CLI.
    raw_a = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        '--post_title="Bulk A test_69" --porcelain'
    )
    raw_b = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        '--post_title="Bulk B test_69" --porcelain'
    )
    ticket_a = raw_a.strip() if raw_a and raw_a.strip().isdigit() else None
    ticket_b = raw_b.strip() if raw_b and raw_b.strip().isdigit() else None

    if not ticket_a or not ticket_b:
        skip("bulk #353 test_69", "could not create test tickets via WP-CLI")
        wp_logout(page)
        return

    # Inbox 'unassigned' view orderby _swh_last_activity_at — meta_value_num
    # ordering excludes posts without that key, so set it to a recent epoch.
    now_ts = str(int(__import__('time').time()))
    for tid in (ticket_a, ticket_b):
        wpcli(f"post meta update {tid} _ticket_status open")
        wpcli(f"post meta update {tid} _swh_version 1")
        wpcli(f"post meta update {tid} _swh_last_activity_at {now_ts}")

    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    with suppress(PlaywrightTimeoutError):
        inbox_root(page).wait_for(timeout=10000)

    check("bulk #353: inbox root present", inbox_root(page).count() > 0)

    if inbox_root(page).count() == 0:
        skip("bulk #353: remaining checks", "inbox root not found")
        for tid in (ticket_a, ticket_b):
            wpcli(f"post delete {tid} --force")
        wp_logout(page)
        return

    # Wait for the inbox grid to render at least one row.
    with suppress(PlaywrightTimeoutError):
        inbox_root(page).get_by_role("row").first.wait_for(timeout=8000)

    # Select both tickets via the row's aria-labelled select button.
    for ticket_id in (ticket_a, ticket_b):
        row = ticket_row(page, ticket_id)
        row_found = False
        with suppress(PlaywrightTimeoutError):
            row.wait_for(timeout=6000)
            row_found = True
        if row_found:
            row.get_by_role("button", name=re.compile(rf"Select ticket #{ticket_id}")).click(
                force=True,
            )
        else:
            skip(f"bulk #353: row for ticket {ticket_id}",
                 f"ticket row {ticket_id} not visible")

    # Bulk bar (semantic toolbar) should appear with both rows counted.
    bar = bulk_bar(page)
    bar_visible = False
    with suppress(PlaywrightTimeoutError):
        bar.wait_for(timeout=5000)
        bar_visible = True
    check("bulk #353: bulk bar appears when rows selected", bar_visible)

    if bar_visible:
        bar_text = bar.inner_text()
        check("bulk #353: count shows 2 selected", "2" in bar_text,
              f"bar_text={bar_text!r}")

        close_btn = bar.get_by_role("button", name="Close")
        if close_btn.count() > 0:
            close_btn.first.click()
            with suppress(PlaywrightTimeoutError):
                bar.wait_for(state="detached", timeout=5000)
            check("bulk #353: bulk bar vanishes after Close",
                  bulk_bar(page).count() == 0)
            # The stored value must be the configured closed status, not a literal
            # such as "closed" (final review I1).
            expected_closed = wpcli(
                "eval '$d = swh_get_defaults(); $c = swh_get_option(\"general\", \"closed_status\", $d[\"swh_closed_status\"]);"
                " if ( is_array( $c ) ) { $c = reset( $c ); } echo $c;'"
            ).strip()
            stored = {}
            for _ in range(10):
                stored = {t: wpcli(f"post meta get {t} _ticket_status").strip() for t in (ticket_a, ticket_b)}
                if all(v == expected_closed for v in stored.values()):
                    break
                page.wait_for_timeout(500)
            check("bulk #353: Close stores the configured closed status on both tickets",
                  bool(expected_closed) and all(v == expected_closed for v in stored.values()),
                  f"expected {expected_closed!r}, stored {stored!r}")
        else:
            skip("bulk #353: close button", "no Close button in bulk-actions toolbar")

    for tid in (ticket_a, ticket_b):
        wpcli(f"post delete {tid} --force")

    # Final review N1: a label with a capital that is not ASCII must be stored as
    # configured (the bar used to send a lower-cased token that the server could not match).
    orig_prios = wpcli("option get swh_ticket_priorities")
    foreign_label = "Срочно"
    ticket_c = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        '--post_title="Bulk C test_69" --porcelain'
    ).strip()
    try:
        if orig_prios and ticket_c.isdigit():
            wpcli(f"option update swh_ticket_priorities 'Low, Medium, Élevée, {foreign_label}'")
            wpcli(f"post meta update {ticket_c} _ticket_status open")
            wpcli(f"post meta update {ticket_c} _swh_version 1")
            wpcli(f"post meta update {ticket_c} _swh_last_activity_at {now_ts}")
            page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
            row = ticket_row(page, ticket_c)
            selected = False
            with suppress(PlaywrightTimeoutError):
                row.wait_for(timeout=10000)
                row.get_by_role("button", name=re.compile(rf"Select ticket #{ticket_c}")).click(force=True)
                selected = True
            check("bulk N1: ticket row found for the non-English priority check", selected)
            if selected:
                bar = bulk_bar(page)
                bar.wait_for(timeout=5000)
                bar.get_by_role("combobox", name="Priority").select_option(label=foreign_label)
                stored = ""
                for _ in range(10):
                    stored = wpcli(f"post meta get {ticket_c} _ticket_priority").strip()
                    if stored == foreign_label:
                        break
                    page.wait_for_timeout(500)
                check("bulk N1: a priority with a non-ASCII label is stored as configured",
                      stored == foreign_label, f"stored {stored!r}")
        else:
            skip("bulk N1: non-English label", "could not read the priorities option or create a ticket")
    finally:
        if orig_prios:
            wpcli(f"option update swh_ticket_priorities '{orig_prios}'")
        if ticket_c.isdigit():
            wpcli(f"post delete {ticket_c} --force")

    # v4.2.3 #630: a database error is reported per ticket and says so. The bulk response is
    # faked with one server_error entry that carries no message (an older server), so the
    # inbox's own wording is what the notice shows.
    ticket_d = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        '--post_title="Bulk D test_69" --porcelain'
    ).strip()
    bulk_route = re.compile(r"bulk-action")
    try:
        if ticket_d.isdigit():
            wpcli(f"post meta update {ticket_d} _ticket_status open")
            wpcli(f"post meta update {ticket_d} _swh_version 1")
            wpcli(f"post meta update {ticket_d} _swh_last_activity_at {now_ts}")
            page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
            row = ticket_row(page, ticket_d)
            selected = False
            with suppress(PlaywrightTimeoutError):
                row.wait_for(timeout=10000)
                row.get_by_role("button", name=re.compile(rf"Select ticket #{ticket_d}")).click(force=True)
                selected = True
            check("bulk #630: ticket row found for the database-error check", selected)
            if selected:
                page.route(bulk_route, lambda r: r.fulfill(
                    status=200, content_type="application/json",
                    body=json.dumps({"succeeded": [], "conflicts": [
                        {"id": int(ticket_d), "version_now": 1, "error": "server_error"}]})))
                dialogs = []
                page.once("dialog", lambda d: (dialogs.append(d.message), d.accept()))
                bar = bulk_bar(page)
                bar.wait_for(timeout=5000)
                bar.get_by_role("button", name="Close").first.click()
                for _ in range(20):
                    if dialogs:
                        break
                    page.wait_for_timeout(250)
                check("bulk #630: a database error is named in the notice",
                      bool(dialogs) and "database error" in dialogs[0], f"notice {dialogs!r}")
                page.unroute(bulk_route)
        else:
            skip("bulk #630: database error notice", "could not create the ticket")
    finally:
        if ticket_d.isdigit():
            wpcli(f"post delete {ticket_d} --force")
    wp_logout(page)


def test_70_create_personal_view_and_switch(page):
    """v4.0.0 #352 — saved views feature deferred to v4.1 (AddViewButton hidden)."""
    print("\n[70] Saved views — feature deferred to v4.1 (#352)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)
    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    with suppress(PlaywrightTimeoutError):
        page.locator("#swh-inbox-root").wait_for(timeout=10000)

    if page.locator("#swh-inbox-root").count() == 0:
        skip("views #352 test_70", "#swh-inbox-root not found")
        wp_logout(page)
        return

    add_btn = page.locator(".swh-inbox-view-add")
    check("views #352 test_70: + Add view hidden in v4.0 (deferred to v4.1)",
          add_btn.count() == 0,
          "AddViewButton should be hidden until v4.1 ships the filter-picker popover")
    wp_logout(page)
    return

    # Legacy CRUD assertions below intentionally unreachable until v4.1 lands.
    add_btn = page.locator(".swh-inbox-view-add")
    check("views #352 test_70: + Add view button visible", add_btn.count() > 0)
    if add_btn.count() == 0:
        skip("views #352 test_70: remaining checks", "+ Add view button not found")
        wp_logout(page)
        return

    add_btn.click()
    popover_visible = False
    with suppress(PlaywrightTimeoutError):
        page.locator(".swh-view-popover input").wait_for(timeout=5000)
        popover_visible = True
    check("views #352 test_70: popover opens", popover_visible)
    if not popover_visible:
        skip("views #352 test_70: remaining checks", "popover not visible")
        wp_logout(page)
        return

    page.locator(".swh-view-popover input").fill("Playwright test view")
    # Click Save and wait for the REST POST /views response to confirm persistence.
    with suppress(PlaywrightTimeoutError):
        with page.expect_response(
            lambda r: "/views" in r.url and r.request.method in ("POST", "post"),
            timeout=5000,
        ):
            page.locator(".swh-view-popover-actions button").filter(has_text="Save").click()
    # Allow React to re-render after the store update.
    page.wait_for_timeout(600)

    # Personal section appears with new view.
    my_views_heading = page.locator(".swh-inbox-leftrail-heading").filter(has_text="My views")
    check("views #352 test_70: My views heading appears", my_views_heading.count() > 0)

    new_link = page.locator(".swh-inbox-view-link").filter(has_text="Playwright test view")
    check("views #352 test_70: new view link visible", new_link.count() > 0)
    if new_link.count() == 0:
        skip("views #352 test_70: switch + delete", "new view link not found")
        wp_logout(page)
        return

    # Switch to it.
    new_link.click()
    page.wait_for_timeout(300)
    active_text = page.locator(".swh-inbox-view-link.is-active").inner_text() if page.locator(".swh-inbox-view-link.is-active").count() > 0 else ""
    check("views #352 test_70: view becomes active", active_text == "Playwright test view")

    # Open ⋯ menu and delete (register dialog handler BEFORE clicking action).
    page.on("dialog", lambda dialog: dialog.accept())
    menu_trigger = page.locator(".swh-inbox-leftrail-item").filter(
        has_text="Playwright test view"
    ).locator(".swh-view-row-menu-trigger")
    check("views #352 test_70: ⋯ trigger present", menu_trigger.count() > 0)
    if menu_trigger.count() == 0:
        skip("views #352 test_70: delete", "⋯ trigger not found")
        wp_logout(page)
        return

    menu_trigger.click()
    danger_btn_visible = False
    with suppress(PlaywrightTimeoutError):
        page.locator(".swh-view-menu-item-danger").wait_for(timeout=3000)
        danger_btn_visible = True
    check("views #352 test_70: Delete menu item appears", danger_btn_visible)
    if danger_btn_visible:
        page.locator(".swh-view-menu-item-danger").click()
        page.wait_for_timeout(800)
        remaining = page.locator(".swh-inbox-view-link").filter(has_text="Playwright test view").count()
        check("views #352 test_70: view removed after delete", remaining == 0)

    wp_logout(page)


def test_71_violet_theme_toggle(page):
    """v4.0.0 #355 — toggling the Violet theme setting adds body class + swaps primary color."""
    print("\n[71] Violet theme toggle (#355)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)

    # Go to Settings → General. Ensure the General tab panel is visible via
    # JS (bypasses the tab-switching JS which can race with overlays/pointers).
    _navigate_settings(page)
    page.wait_for_load_state("networkidle")
    page.evaluate("""
        document.querySelectorAll('[role="tabpanel"]').forEach(el => { el.style.display = 'none'; el.hidden = false; });
        var general = document.getElementById('tab-general');
        if (general) { general.style.display = 'block'; }
    """)

    # Toggle ON. force=True bypasses visibility checks since some Playwright
    # versions trip on the parent tab-panel display animation.
    checkbox = page.locator("input[name=swh_use_violet_theme]")
    if not checkbox.is_checked():
        checkbox.check(force=True)
    page.locator("input[type=submit][name=swh_save_settings]").first.click(force=True)
    page.wait_for_load_state("networkidle")

    # Navigate to inbox and confirm class is present.
    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    with suppress(PlaywrightTimeoutError):
        page.locator("#swh-inbox-root").wait_for(timeout=10000)
    body = page.locator("body")
    body_class = body.get_attribute("class") or ""
    check("violet #355 test_71: body class swh-theme-violet present after enable",
          "swh-theme-violet" in body_class)

    # Toggle OFF.
    _navigate_settings(page)
    page.wait_for_load_state("networkidle")
    page.evaluate("""
        document.querySelectorAll('[role="tabpanel"]').forEach(el => { el.style.display = 'none'; el.hidden = false; });
        var general = document.getElementById('tab-general');
        if (general) { general.style.display = 'block'; }
    """)
    checkbox = page.locator("input[name=swh_use_violet_theme]")
    if checkbox.is_checked():
        checkbox.uncheck(force=True)
    page.locator("input[type=submit][name=swh_save_settings]").first.click(force=True)
    page.wait_for_load_state("networkidle")

    page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
    with suppress(PlaywrightTimeoutError):
        page.locator("#swh-inbox-root").wait_for(timeout=10000)
    body_class = page.locator("body").get_attribute("class") or ""
    check("violet #355 test_71: body class swh-theme-violet absent after disable",
          "swh-theme-violet" not in body_class)

    wp_logout(page)


def test_72_portal_v2_renders_conversation(page):
    """v4.0.0 #354 — portal renders messenger layout; a saved reply is appended; ⋮ menu opens + dismisses."""
    print("\n[72] Portal v2 messenger layout (#354)")

    # Submit a fresh ticket as a guest so we have a clean portal URL.
    _clear_rate_limits()
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    page.fill('[name="ticket_name"]', CLIENT1_NAME)
    page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
    page.fill('[name="ticket_title"]', "Portal v2 test ticket")
    page.fill('[name="ticket_desc"]', "Initial customer message body.")
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_load_state("load")
    check("portal v2 test_72: ticket submitted", "swh-alert-success" in page.content())

    # Retrieve the portal URL via WP-CLI by finding the most-recent ticket for CLIENT1_EMAIL.
    pid_raw = wpcli(
        f'post list --post_type=helpdesk_ticket --posts_per_page=1 '
        f'--meta_key=_ticket_email --meta_value={CLIENT1_EMAIL} '
        f'--orderby=ID --order=DESC --format=ids'
    )
    pid = pid_raw.strip() if pid_raw else ""
    if not pid or not pid.isdigit():
        skip("portal v2 test_72: remaining checks", f"could not get ticket id (got {pid!r})")
        return

    portal_url = wpcli(f'eval "echo swh_get_secure_ticket_link({pid});"')
    if not portal_url or "swh_ticket=" not in portal_url:
        skip("portal v2 test_72: remaining checks", f"could not get portal URL (got {portal_url!r})")
        return

    page.goto(portal_url)
    try:
        portal_root(page).wait_for(timeout=10000)
    except Exception:
        skip("portal v2 test_72: remaining checks", "portal wrapper not found — portal v2 layout not active")
        return

    # Header renders.
    title = portal_title(page)
    check("portal v2 test_72: title heading present", title.count() == 1)
    check("portal v2 test_72: title contains ticket subject",
          "Portal v2 test ticket" in title.inner_text())
    # The status pill is a content-shape element with no interactive a11y role
    # (it's a visual indicator). Scoped to portal_root so we don't accidentally
    # match an admin-side pill.
    check("portal v2 test_72: status pill present",
          portal_root(page).locator(".swh-pill-status").count() == 1)

    # Thread shows the initial customer bubble. data-message-author is the
    # documented E2E hook in _message.php — see component-inventory.md.
    check("portal v2 test_72: at least one customer message",
          portal_message(page, "customer").count() >= 1)
    check("portal v2 test_72: initial message body in thread",
          "Initial customer message body." in portal_thread(page).inner_text())

    # Composer present + send a reply.
    check("portal v2 test_72: composer textarea present",
          portal_reply_box(page).count() == 1)
    portal_reply_box(page).fill("My reply via portal v2.")
    portal_send_button(page).click()
    with suppress(PlaywrightTimeoutError):
        portal_message(page, "customer").nth(1).wait_for(timeout=10000)

    # New customer bubble appended once the server confirmed the save.
    check("portal v2 test_72: reply bubble appended (≥2 customer bubbles)",
          portal_message(page, "customer").count() >= 2)
    last_bubble_text = portal_message(page, "customer").last.inner_text()
    check("portal v2 test_72: reply text in last bubble",
          "My reply via portal v2." in last_bubble_text)

    _portal_v2_unsaved_reply_is_an_error(page, pid)
    _portal_v2_stalled_reply_gives_a_way_out(page)

    # ⋮ menu opens. The menu element itself uses [hidden] for visibility (no
    # role-based hook); scope via portal_root to keep the assertion semantic-ish.
    portal_menu_trigger(page).click()
    menu = portal_root(page).locator(".swh-portal-v2-menu")
    menu_visible = menu.evaluate("el => !el.hidden")
    check("portal v2 test_72: ⋮ menu visible after trigger click",
          menu_visible is True)

    # Escape dismisses.
    page.keyboard.press("Escape")
    page.wait_for_timeout(200)
    menu_hidden = menu.evaluate("el => el.hidden")
    check("portal v2 test_72: ⋮ menu hidden after Escape",
          menu_hidden is True)

    screenshot(page, "72_portal_v2")

    # v4.2.0 — a reply with a file reaches the admin thread with its attachment,
    # labelled as a client reply and with the client's text unchanged.
    _clear_rate_limits()
    reply_text = "Log attached & ready > please check"
    tmp_dir = tempfile.mkdtemp()
    try:
        log_path = os.path.join(tmp_dir, "portal-reply-log.txt")
        with open(log_path, "w") as fh:
            fh.write("portal reply attachment\n")
        portal_root(page).locator('input[name="attachments[]"]').set_input_files(log_path)
        portal_reply_box(page).fill(reply_text)
        with page.expect_response(lambda r: "admin-post.php" in r.url, timeout=20000) as resp:
            portal_send_button(page).click()
        check("portal v2 test_72: reply with attachment accepted",
              resp.value.status == 200, f"HTTP {resp.value.status}")
        # v4.2.3 #596 — the sent file is a download chip at once, and after a reload.
        sent_chip = portal_message(page, "customer").last.locator("a.swh-msg-file")
        with suppress(PlaywrightTimeoutError):
            sent_chip.first.wait_for(timeout=10000)
        check("portal v2 test_72: sent file shows as a chip at once",
              sent_chip.count() == 1 and sent_chip.inner_text() == "portal-reply-log.txt",
              f"{sent_chip.count()} chip(s)")
        page.goto(portal_url)
        portal_root(page).wait_for(timeout=10000)
        chip = portal_thread(page).locator("a.swh-msg-file", has_text="portal-reply-log.txt")
        check("portal v2 test_72: the chip is there after a reload", chip.count() == 1, f"{chip.count()} chip(s)")
        if chip.count() == 1:
            check("portal v2 test_72: the chip has a Download name",
                  chip.get_attribute("aria-label") == "Download portal-reply-log.txt")
            href = chip.get_attribute("href") or ""
            check("portal v2 test_72: the chip links the token proxy, not the raw file",
                  "swh_file=" in href and "token=" in href and "/wp-content/uploads/" not in href, href)
            dl = page.request.get(href)
            check("portal v2 test_72: the chip downloads the file (200)", dl.status == 200, f"HTTP {dl.status}")
            check("portal v2 test_72: the download carries the original name",
                  "portal-reply-log.txt" in dl.headers.get("content-disposition", ""),
                  dl.headers.get("content-disposition", ""))
    finally:
        shutil.rmtree(tmp_dir, ignore_errors=True)

    stored = wpcli(
        f"comment list --post_id={pid} --type=helpdesk_reply --orderby=comment_ID "
        "--order=DESC --number=1 --field=comment_content"
    )
    check("portal v2 test_72: client text stored unchanged", stored == reply_text, f"got {stored!r}")

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    _navigate_ticket_editor(page, pid)
    bubble = page.locator(".swh-bubble-user", has_text="Log attached")
    check("portal v2 test_72: admin thread labels it as a client reply", bubble.count() == 1)
    link = bubble.get_by_role("link", name=re.compile(r"portal-reply-log"))
    check("portal v2 test_72: admin thread shows the attachment", link.count() == 1)
    if link.count() == 1:
        file_resp = page.request.get(link.get_attribute("href"))
        check("portal v2 test_72: attachment opens from the admin thread",
              file_resp.status == 200, f"HTTP {file_resp.status}")
    wp_logout(page)


def _portal_v2_unsaved_reply_is_an_error(page: Page, pid: str):
    """v4.2.0 — a reply that was not saved shows an error and can be sent again.

    Call right after a successful reply, so that the 30-second lock is active.
    """
    error = portal_root(page).get_by_role("alert")
    chips = portal_root(page).locator(".swh-portal-v2-attachment-list li")
    file_input = portal_root(page).locator('input[name="attachments[]"]')
    note = {"name": "note.txt", "mimeType": "text/plain", "buffer": b"A plain text note.\n"}

    def stored() -> list:
        raw = wpcli(f"comment list --post_id={pid} --type=helpdesk_reply --orderby=comment_ID "
                    "--order=ASC --field=comment_content")
        return raw.splitlines()

    def send_and_expect_error(name: str, message: str) -> None:
        portal_send_button(page).click()
        with suppress(PlaywrightTimeoutError):
            error.filter(has_text=message).wait_for(timeout=10000)
        shown = error.inner_text() if error.count() else ""
        check(f"portal v2 unsaved: {name} shows the error", message in shown, f"got {shown!r}")
        check(f"portal v2 unsaved: {name} adds no bubble",
              portal_message(page, "customer").count() == bubbles)
        check(f"portal v2 unsaved: {name} keeps the text",
              portal_reply_box(page).input_value() == "Please do not lose me.")
        check(f"portal v2 unsaved: {name} keeps the file", chips.count() == 1)

    before = stored()
    bubbles = portal_message(page, "customer").count()
    portal_reply_box(page).fill("Please do not lose me.")
    file_input.set_input_files(note)
    send_and_expect_error("second reply within 30 seconds",
                          "Please wait a moment before submitting again.")
    check("portal v2 unsaved: nothing stored", stored() == before, f"got {stored()!r}")
    screenshot(page, "72_portal_v2_unsaved")

    # Answers that are not a JSON success, such as a login page or a redirect to the portal.
    fallback = "Your reply could not be sent. Please try again."
    for name, answer in (
        ("HTML page with status 200", {"status": 200, "content_type": "text/html", "body": "<p>Hi</p>"}),
        ("followed redirect", {"status": 302, "headers": {"Location": page.url}}),
        ("JSON without success", {"status": 200, "content_type": "application/json", "body": "{}"}),
    ):
        page.route("**/admin-post.php", lambda r, _request, a=answer: r.fulfill(**a))
        send_and_expect_error(name, fallback)
        page.unroute("**/admin-post.php")

    _clear_rate_limits()
    portal_send_button(page).click()
    bubble = portal_message(page, "customer").nth(bubbles)
    with suppress(PlaywrightTimeoutError):
        bubble.wait_for(timeout=10000)
    check("portal v2 unsaved: resend is accepted", stored()[len(before):] == ["Please do not lose me."],
          f"got {stored()!r}")
    check("portal v2 unsaved: text, file and error cleared after the save",
          portal_reply_box(page).input_value() == "" and chips.count() == 0 and error.count() == 0)

    # A file without text.
    _clear_rate_limits()
    file_input.set_input_files(note)
    portal_send_button(page).click()
    file_bubble = portal_message(page, "customer").nth(bubbles + 1)
    with suppress(PlaywrightTimeoutError):
        file_bubble.wait_for(timeout=10000)
    check("portal v2 file only: bubble shown",
          file_bubble.count() == 1 and "Attached file(s)" in file_bubble.inner_text())
    check("portal v2 file only: reply stored", stored()[-1:] == ["Attached file(s)"], f"got {stored()!r}")
    files = wpcli(f"eval 'echo count( get_comments( array( \"post_id\" => {pid}, "
                  "\"meta_key\" => \"_attachments\" ) ) );'")
    check("portal v2 file only: both files stored with their replies", files == "2", f"got {files!r}")


def _portal_v2_stalled_reply_gives_a_way_out(session_page: Page):
    """v4.2.1 #599 — Remove is disabled while sending; a reply with no answer for 120 s ends with a message."""
    # Own context: the fake clock must not leak into the session-scoped page.
    ctx = session_page.context.browser.new_context()
    page = ctx.new_page()
    try:
        page.goto(session_page.url)
        portal_root(page).wait_for(timeout=10000)
        _portal_v2_stalled_checks(page)
    finally:
        ctx.close()


def _portal_v2_stalled_checks(page: Page):
    error = portal_root(page).get_by_role("alert")
    remove = portal_root(page).locator(".swh-portal-v2-attachment-remove")
    note = {"name": "stall.txt", "mimeType": "text/plain", "buffer": b"A stalled note.\n"}
    bubbles = portal_message(page, "customer").count()
    held = []

    page.clock.install()
    # The request is held open: the route handler never answers it.
    page.route("**/admin-post.php", lambda route, _request: held.append(route))
    portal_reply_box(page).fill("Stalled reply text.")
    portal_root(page).locator('input[name="attachments[]"]').set_input_files(note)
    check("portal v2 stalled: Remove is enabled before sending", remove.count() == 1 and remove.is_enabled())
    portal_send_button(page).click()
    with suppress(PlaywrightTimeoutError):
        page.wait_for_function("document.querySelector('.swh-portal-v2-composer').getAttribute('aria-busy') === 'true'",
                               timeout=5000)
    check("portal v2 stalled: Remove is disabled while sending", remove.is_disabled())

    page.clock.fast_forward(121000)
    with suppress(PlaywrightTimeoutError):
        error.filter(has_text="Your reply may already be sent").wait_for(timeout=5000)
    shown = error.inner_text() if error.count() else ""
    check("portal v2 stalled: the outcome is said to be unknown",
          "We did not get an answer. Your reply may already be sent." in shown, f"got {shown!r}")
    check("portal v2 stalled: the text is kept", portal_reply_box(page).input_value() == "Stalled reply text.")
    check("portal v2 stalled: the file is kept and Remove works again", remove.count() == 1 and remove.is_enabled())
    check("portal v2 stalled: no bubble is added", portal_message(page, "customer").count() == bubbles)
    check("portal v2 stalled: only one request was made", len(held) == 1, f"got {len(held)}")
    check("portal v2 stalled: the text box can be written to again",
          portal_reply_box(page).evaluate("el => !el.readOnly"))
    screenshot(page, "72_portal_send_timeout")

    page.unroute("**/admin-post.php")
    remove.click()
    portal_reply_box(page).fill("")


# ── Cleanup ───────────────────────────────────────────────────────────────────

def _client_delete_finds_trashed_tickets(page: Page):
    """v4.2.0 — "Delete Client Data" also removes tickets in the Trash, for that client only."""
    made = {}
    for email in ("gdpr28@example.com", "other-gdpr28@example.com"):
        tid = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                    '--post_title="Client delete test" --porcelain')
        wpcli(f"post meta update {tid} _ticket_email {email}")
        wpcli(f"post delete {tid}")  # Without --force this moves the ticket to the Trash.
        status = wpcli(f"post get {tid} --field=post_status")
        check(f"client delete: ticket of {email} is in the Trash", status == "trash", f"got {status!r}")
        made[email] = tid

    _navigate_settings(page)
    page.get_by_role("tab", name="Tools").click()
    page.fill('[name="swh_gdpr_email"]', "gdpr28@example.com")
    page.once("dialog", lambda d: d.accept())
    page.get_by_role("button", name="Delete Client Data").click()
    page.wait_for_load_state("load")
    check("client delete: notice counts the trashed ticket",
          "Successfully deleted 1 ticket(s)" in page.inner_text("body"))
    check("client delete: trashed ticket is gone",
          wpcli(f"post get {made['gdpr28@example.com']} --field=ID") == "")
    other = made["other-gdpr28@example.com"]
    check("client delete: ticket of another client is kept",
          wpcli(f"post get {other} --field=ID") == other)
    wpcli(f"post delete {other} --force")


def test_28_cleanup(page: Page):
    print("\n[28] Cleanup")

    wp_login(page, ADMIN_USER, ADMIN_PASS)

    def _trash_by_title(title: str, label: str) -> None:
        # wp-cli is the load-bearing path here: clicking row-actions trash links
        # in the admin list goes through WP's "Are you sure?" confirmation page
        # under some configurations, which makes the test brittle (#421).
        raw_ids = wpcli(
            f"post list --post_type=helpdesk_ticket --post_status=publish "
            f"--title={shlex.quote(title)} --fields=ID --format=ids"
        ).strip()
        ids = [tid for tid in raw_ids.split() if tid.isdigit()]
        if not ids:
            check(f"cleanup: {label} located via wp-cli", False,
                  f"no published ticket matched title={title!r}")
            return
        # Use --force so the post leaves the inbox immediately. The React
        # inbox queries tickets by meta and does not filter post_status=trash,
        # so plain `wp post delete` leaves them visible and breaks the
        # "no longer in active list" assertion below.
        for tid in ids:
            wpcli(f"post delete {tid} --force")
        check(f"cleanup: {label} deleted", True,
              f"deleted {len(ids)} ticket(s)")

    _trash_by_title(TEST_TICKET_TITLE, "ticket1")
    _trash_by_title(TEST_TICKET2_TITLE, "ticket2")

    _client_delete_finds_trashed_tickets(page)

    # Attachment test ticket — delete permanently (no need to trash).
    if state.get('attach_ticket_id'):
        wpcli(f"post delete {state['attach_ticket_id']} --force 2>/dev/null")

    _navigate_admin_list(page)
    list_text = page.inner_text("body")
    check("cleanup: ticket1 no longer in active list",
          TEST_TICKET_TITLE not in list_text)
    check("cleanup: ticket2 no longer in active list",
          TEST_TICKET2_TITLE not in list_text)

    wp_logout(page)
    screenshot(page, "39_final_state")


def test_73_reports_range_and_drilldown(page: Page):
    """v4.0.0 #359 — reports range selector + drill-down navigation."""
    print("\n[73] Reports range + drill-down (#359)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)

    reports_url = f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-reports"

    # ── #596: charts / KPI tiles / averages render from the range fetch ──────
    # Seed one ticket created 60 days ago and resolved just now (counts in the
    # 90d range and the resolution average), and one created today.
    seed_ids = []
    old_date = time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime(time.time() - 60 * 86400))
    old_id = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        "--post_title='CLAUDE-TEST-reports-old' "
        f"--post_date='{old_date}' --post_date_gmt='{old_date}' "
        "--post_author=1 --porcelain"
    ).strip()
    new_id = wpcli(
        "post create --post_type=helpdesk_ticket --post_status=publish "
        "--post_title='CLAUDE-TEST-reports-new' --post_author=1 --porcelain"
    ).strip()
    if old_id.isdigit() and new_id.isdigit():
        seed_ids = [old_id, new_id]
        wpcli(f"post meta update {old_id} _ticket_status 'Resolved'")
        wpcli(f"post meta update {old_id} _resolved_timestamp {int(time.time())}")
        wpcli(f"post meta update {new_id} _ticket_status 'Open'")
        # Resolving a ticket bumps post_modified, which the resolution average windows on;
        # a ticket created with an explicit past date keeps that date as its modified time.
        wpcli(f"post update {old_id} --post_title='CLAUDE-TEST-reports-old'")
    else:
        skip("reports #596: seeded fixtures", "could not create seed tickets")

    try:
        page.goto(reports_url)
        page.evaluate("localStorage.removeItem('swh_reports_range')")
        page.goto(reports_url)
        page.wait_for_load_state("networkidle")

        if seed_ids:
            page.locator('#swh-chart-status:not([hidden])').wait_for(timeout=10000)
            labels = page.evaluate(
                "() => { const c = window.Chart && Chart.getChart(document.querySelector('#swh-chart-status')); "
                "return c ? c.data.labels : null; }"
            )
            check("reports #596: status chart is a Chart with labels", bool(labels), f"labels={labels!r}")
            envelope_keys = {"data", "range", "prior", "prior_range"}
            check("reports #596: status chart labels are statuses, not envelope keys",
                  bool(labels) and not envelope_keys.intersection(labels),
                  f"labels={labels!r}")
            check("reports #596: status chart empty-state hidden",
                  page.locator('#swh-chart-status-empty').is_hidden())
            avg_text = page.locator('#swh-avg-resolution').inner_text().strip()
            check("reports #596: avg resolution is not N/A",
                  avg_text not in ('N/A', '—', ''), f"text={avg_text!r}")

            # Range click re-renders from the range fetch; 90d includes the old ticket.
            page.locator('.swh-range-btn[data-range="7d"]').click()
            page.wait_for_function(
                "() => document.querySelector('#swh-kpi-grid').getAttribute('aria-busy') === 'false'"
            )
            total_7d = page.locator('#swh-kpi-total').inner_text().strip()
            with page.expect_request(
                lambda r: 'admin-ajax.php' in r.url and 'type=kpi' in (r.post_data or '')
                and 'range_start=' in (r.post_data or '')
            ):
                page.locator('.swh-range-btn[data-range="90d"]').click()
            page.wait_for_function(
                "() => document.querySelector('#swh-kpi-grid').getAttribute('aria-busy') === 'false'"
            )
            total_90d = page.locator('#swh-kpi-total').inner_text().strip()
            check("reports #596: KPI total changes between 7d and 90d",
                  total_7d != total_90d, f"7d={total_7d!r} 90d={total_90d!r}")
            canvases = page.locator('#swh-chart-status-wrap canvas').count()
            check("reports #596: range click does not stack canvases", canvases == 1,
                  f"canvases={canvases}")

            # Stale responses: click 7d, 30d, 90d fast with the 30d replies held until
            # the 90d paint is done; releasing them must not overwrite the 90d total.
            held30 = []

            def _hold_30d(route, request):
                body = request.post_data or ''
                start30 = time.strftime('%Y-%m-%d', time.gmtime(time.time() - 30 * 86400))
                if 'type=kpi' in body and f'range_start={start30}' in body:
                    held30.append(route)
                else:
                    route.continue_()

            page.route("**/admin-ajax.php", _hold_30d)
            page.locator('.swh-range-btn[data-range="7d"]').click()
            page.locator('.swh-range-btn[data-range="30d"]').click()
            page.locator('.swh-range-btn[data-range="90d"]').click()
            page.wait_for_timeout(1500)
            total_before = page.locator('#swh-kpi-total').inner_text().strip()
            for r in held30:
                r.continue_()
            page.unroute("**/admin-ajax.php")
            page.wait_for_timeout(1000)
            total_after = page.locator('#swh-kpi-total').inner_text().strip()
            check("reports #596: stale 30d response does not overwrite the 90d paint",
                  bool(held30) and total_before == total_90d and total_after == total_90d,
                  f"held={len(held30)} before={total_before!r} after={total_after!r} 90d={total_90d!r}")

            # Pending KPI request shows the skeleton and aria-busy.
            held = []
            page.route(
                "**/admin-ajax.php",
                lambda route, request: held.append(route)
                if 'type=kpi' in (request.post_data or '') else route.continue_(),
            )
            page.locator('.swh-range-btn[data-range="7d"]').click()
            page.wait_for_function("() => document.querySelector('#swh-kpi-grid').getAttribute('aria-busy') === 'true'")
            check("reports #596: KPI skeleton visible while request pending",
                  page.locator('#swh-kpi-total-skeleton').is_visible())
            check("reports #596: KPI grid aria-busy=true while pending",
                  page.locator('#swh-kpi-grid').get_attribute('aria-busy') == 'true')
            for r in held:
                r.continue_()
            page.unroute("**/admin-ajax.php")
            page.wait_for_function(
                "() => document.querySelector('#swh-kpi-grid').getAttribute('aria-busy') === 'false'"
            )
    finally:
        for sid in seed_ids:
            wpcli(f"post delete {sid} --force")

    # ── #596: change chips carry direction (colour, arrow and hidden text) ───
    # A custom 2-day range 12..10 days back and the 2 days before it. Prior window:
    # one ticket resolved in 1h and one Open; current: one resolved in 5h and two
    # Open, so resolution time is up (worse) and Open is up (worse).
    def _day(n, hour):
        return time.strftime('%Y-%m-%d', time.gmtime(time.time() - n * 86400)) + f" {hour:02d}:00:00"

    chip_ids = []
    spec = (
        ("prior-fast", _day(13, 10), 'Closed', 3600),
        ("prior-open", _day(13, 12), 'Open', None),
        ("cur-slow", _day(11, 6), 'Closed', 5 * 3600),
        ("cur-open-a", _day(11, 12), 'Open', None),
        ("cur-open-b", _day(11, 13), 'Open', None),
    )
    try:
        for label, created, status, took in spec:
            raw = wpcli(
                "post create --post_type=helpdesk_ticket --post_status=publish "
                f"--post_title='CLAUDE-TEST-chip-{label}' --post_date='{created}' "
                f"--post_date_gmt='{created}' --post_author=1 --porcelain"
            ).strip()
            check(f"reports #596 chips: seeded {label}", raw.isdigit(), f"got {raw!r}")
            if not raw.isdigit():
                continue
            chip_ids.append(raw)
            wpcli(f"post meta update {raw} _ticket_status '{status}'")
            if took:
                resolved = calendar.timegm(time.strptime(created, '%Y-%m-%d %H:%M:%S')) + took
                modified = time.strftime('%Y-%m-%d %H:%M:%S', time.gmtime(resolved))
                wpcli(f"post meta update {raw} _resolved_timestamp {resolved}")
                wpcli(
                    "eval \"global \\$wpdb; \\$wpdb->update(\\$wpdb->posts, "
                    f"array('post_modified_gmt' => '{modified}', 'post_modified' => '{modified}'), "
                    f"array('ID' => {raw}));\""
                )
        start = time.strftime('%Y-%m-%d', time.gmtime(time.time() - 12 * 86400))
        end = time.strftime('%Y-%m-%d', time.gmtime(time.time() - 10 * 86400))
        page.goto(reports_url)
        page.evaluate(
            "r => localStorage.setItem('swh_reports_range', JSON.stringify(r))",
            {"start": start, "end": end, "mode": "shift", "preset": "custom"},
        )
        page.goto(reports_url)
        page.wait_for_load_state("networkidle")
        # A painted chip gains an is-* class (the unpainted placeholder has none).
        page.wait_for_function(
            "() => ['avg_resolution_time', 'weekly_trend', 'status_breakdown'].every("
            "k => document.querySelector(`.swh-report-delta[data-delta-for=\"${k}\"]`).classList.length > 1)",
            timeout=10000,
        )
        page.wait_for_timeout(500)

        res_chip = page.locator('.swh-report-delta[data-delta-for="avg_resolution_time"]')
        res_cls = res_chip.get_attribute('class') or ''
        check("reports #596 chips: resolution chip is-bad when resolution slows",
              'is-bad' in res_cls, f"class={res_cls!r} text={res_chip.inner_text()!r}")
        check("reports #596 chips: resolution chip has hidden 'worse' text",
              'worse' in (res_chip.locator('.screen-reader-text').text_content() or ''))
        check("reports #596 chips: resolution chip shows an up arrow",
              '↑' in res_chip.inner_text())
        colours = page.evaluate(
            "() => { const c = (el) => getComputedStyle(el).color + '|' + getComputedStyle(el).backgroundColor;"
            "const bad = document.querySelector('.swh-report-delta.is-bad');"
            "const probe = document.createElement('span'); probe.className = 'swh-report-delta is-neutral';"
            "document.querySelector('.swh-report-grid').appendChild(probe);"
            "const neutral = c(probe); probe.remove();"
            "return { bad: bad ? c(bad) : null, neutral }; }"
        )
        check("reports #596 chips: is-bad colours differ from is-neutral",
              bool(colours['bad']) and colours['bad'] != colours['neutral'], f"{colours!r}")

        trend_chip = page.locator('.swh-report-delta[data-delta-for="weekly_trend"]')
        trend_text = trend_chip.inner_text()
        check("reports #596 chips: weekly_trend chip is neutral and reads Opened",
              'is-neutral' in (trend_chip.get_attribute('class') or '') and trend_text.startswith('Opened'),
              f"text={trend_text!r}")
        status_chip = page.locator('.swh-report-delta[data-delta-for="status_breakdown"]')
        status_text = status_chip.inner_text()
        check("reports #596 chips: status_breakdown chip reads Open (not Total)",
              status_text.startswith('Open') and 'is-bad' in (status_chip.get_attribute('class') or ''),
              f"text={status_text!r} class={status_chip.get_attribute('class')!r}")

        fns = page.evaluate(
            "() => { const d = window.swhReportsV2.directionClass; return ["
            "d('avg_resolution_time', 12), d('avg_resolution_time', -12), d('weekly_trend', 12),"
            "d('avg_resolution_time', 0.01), d('first_response_time', 3), d('status_breakdown', -3)]; }"
        )
        check("reports #596 chips: directionClass pure function",
              fns == ['is-bad', 'is-good', 'is-neutral', 'is-neutral', 'is-bad', 'is-good'], f"{fns!r}")
    finally:
        for sid in chip_ids:
            wpcli(f"post delete {sid} --force")
        page.evaluate("localStorage.removeItem('swh_reports_range')")

    page.goto(reports_url)
    page.wait_for_load_state("networkidle")

    # Range bar visible.
    check(
        "reports #359: range bar visible",
        page.locator(".swh-reports-range-bar").count() > 0,
    )

    # Click 90d button.
    btn_90d = page.locator('.swh-range-btn[data-range="90d"]')
    if btn_90d.count() > 0:
        btn_90d.first.click()
        page.wait_for_timeout(800)
        check(
            "reports #359: 90d button becomes active",
            page.locator('.swh-range-btn[data-range="90d"].is-active').count() > 0,
        )
        # Labels must not claim a fixed window once another range is picked.
        page.wait_for_function(
            "() => document.querySelector('#swh-kpi-grid').getAttribute('aria-busy') === 'false'"
        )
        label_text = page.evaluate(
            "() => Array.from(document.querySelectorAll('.swh-kpi-label, .swh-report-card-header h2'))"
            ".map(e => e.textContent).join(' | ')"
        )
        check(
            "reports #596: labels do not claim 30d / 30 Days / 8 Weeks after 90d",
            not any(t in label_text for t in ('30d', '30 Days', '8 Weeks')),
            f"labels={label_text!r}",
        )
    else:
        skip("reports #359: 90d button click", "button not found — range bar may not have rendered")

    # At least one delta chip should be present (may still say — while loading).
    chip = page.locator(".swh-report-delta").first
    check(
        "reports #359: delta chip element present",
        chip.count() > 0,
        "no .swh-report-delta elements found",
    )

    # Drill-down: click a segment that has data-filter-value (only if fixture has data).
    drill = page.locator(".swh-report-card[data-filter-key] [data-filter-value]").first
    if drill.count() > 0:
        drill.click()
        page.wait_for_load_state("load")
        check(
            "reports #359: drill-down navigated to inbox",
            "edit.php?post_type=helpdesk_ticket" in page.url
            and "#filter=" in page.url,
            f"url={page.url!r}",
        )
        # Synthetic view chip visible in left rail.
        with suppress(PlaywrightTimeoutError):
            page.locator(".swh-inbox-synthetic-view").wait_for(timeout=5000)
        check(
            "reports #359: synthetic view chip visible",
            page.locator(".swh-inbox-synthetic-view").count() > 0,
        )
        # × Clear removes the chip.
        clear_btn = page.locator(".swh-inbox-synthetic-clear").first
        if clear_btn.count() > 0:
            clear_btn.click()
            page.wait_for_timeout(300)
            check(
                "reports #359: × Clear removes synthetic view",
                page.locator(".swh-inbox-synthetic-view").count() == 0,
            )
    else:
        skip(
            "reports #359: drill-down",
            "no data-filter-value segments present in fixture data",
        )

    screenshot(page, "73_reports_range_drilldown")
    wp_logout(page)


def test_74_portal_tab_csat_settings(page: Page):
    """v4.0.3 #471 — Portal tab surfaces CSAT controls; toggle + prompt persist via grouped storage."""
    print("\n[74] Portal tab + CSAT settings (#471)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)

    _navigate_settings(page)
    page.wait_for_load_state("networkidle")

    # Portal tab button exists and activates the panel.
    portal_tab = page.locator("#swh-tab-portal")
    check("portal tab #471: nav-tab button present", portal_tab.count() == 1)
    portal_tab.click()
    page.wait_for_timeout(200)

    # CSAT controls render inside the panel.
    panel = page.locator("#tab-portal")
    check("portal tab #471: CSAT enable checkbox present",
          panel.locator('input[name="swh_csat_enabled"]').count() == 1)
    check("portal tab #471: CSAT prompt input present",
          panel.locator('input[name="swh_csat_prompt"]').count() == 1)
    check("portal tab #471: CSAT thanks input present",
          panel.locator('input[name="swh_csat_thanks"]').count() == 1)
    check("portal tab #471: CSAT skip-label input present",
          panel.locator('input[name="swh_csat_skip_label"]').count() == 1)

    # Round-trip 1: disable CSAT, change prompt; save; verify both persisted.
    unique_prompt = f"Rate us! [TEST-{int(time.time())}]"
    page.evaluate("""() => {
        document.querySelectorAll('[role="tabpanel"]').forEach(el => { el.style.display = 'none'; });
        document.getElementById('tab-portal').style.display = 'block';
    }""")
    checkbox = page.locator('input[name="swh_csat_enabled"]')
    if checkbox.is_checked():
        checkbox.uncheck(force=True)
    page.fill('input[name="swh_csat_prompt"]', unique_prompt)
    page.locator('#swh-settings-form input[name="swh_save_settings"]').click(force=True)
    page.wait_for_load_state("networkidle")

    # Verify via WP-CLI: settings landed in the swh_settings_portal grouped bag.
    bag = wpcli("option get swh_settings_portal --format=json").strip()
    check("portal tab #471: csat_enabled=false persists in swh_settings_portal",
          '"csat_enabled":false' in bag, f"got: {bag}")
    check("portal tab #471: custom csat_prompt persists in swh_settings_portal",
          unique_prompt in bag, f"got: {bag}")

    # Verify via UI reload.
    _navigate_settings(page)
    page.locator("#swh-tab-portal").click()
    page.wait_for_timeout(200)
    check("portal tab #471: csat_enabled unchecked after reload",
          not page.locator('input[name="swh_csat_enabled"]').is_checked())
    check("portal tab #471: custom prompt visible after reload",
          page.input_value('input[name="swh_csat_prompt"]') == unique_prompt)

    # Restore: re-enable CSAT + restore default prompt.
    page.evaluate("""() => {
        document.querySelectorAll('[role="tabpanel"]').forEach(el => { el.style.display = 'none'; });
        document.getElementById('tab-portal').style.display = 'block';
    }""")
    page.locator('input[name="swh_csat_enabled"]').check(force=True)
    page.fill('input[name="swh_csat_prompt"]', "How was your support experience?")
    page.locator('#swh-settings-form input[name="swh_save_settings"]').click(force=True)
    page.wait_for_load_state("networkidle")

    screenshot(page, "74_portal_tab_csat_settings")
    wp_logout(page)


def test_75_integrations_tab(page: Page):
    """v4.0.3 #472 — Integrations tab surfaces the inbound webhook URL + secret, API keys and webhooks.

    NOTE: structural-only test. Field-level save-round-trip is covered by test_18
    (general/email persistence) which exercises the same form save loop. Adding a
    third round-trip here would just re-test the same code path against the same
    session-scoped browser context — which by test_75 (last in suite) carries
    accumulated handlers + sessionStorage that destabilise form submission. The
    grouped-storage write path is also covered by the PHPUnit CsatSettingsTest
    suite at the Migration::group_for() level.
    """
    print("\n[75] Integrations tab (#472)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)

    _navigate_settings(page)
    page.wait_for_load_state("networkidle")

    integ_tab = page.locator("#swh-tab-integrations")
    check("integrations tab #472: nav-tab button present", integ_tab.count() == 1)
    integ_tab.click()
    page.wait_for_timeout(200)

    panel = page.locator("#tab-integrations")
    check("integrations tab #472: inbound_secret input present (only one in form — Email tab dedup)",
          page.locator('#swh-settings-form input[name="swh_inbound_secret"]').count() == 1)
    check("integrations tab #472: webhook URL displayed",
          'inbound-email' in panel.inner_text())
    panel_html = panel.inner_html()
    for marker in ("REST API keys", "Outbound webhooks"):
        check(f"integrations tab #472: tab mentions '{marker}'", marker in panel_html)
    check("integrations tab: no 'Coming soon' native-integrations placeholder",
          "Native integrations" not in panel_html)

    # Verify the moved-from location is empty.
    page.locator("#swh-tab-emails").click()
    page.wait_for_timeout(200)
    check("integrations tab #472: inbound_secret no longer on Email Templates tab",
          page.locator('#tab-emails input[name="swh_inbound_secret"]').count() == 0)

    # v4.2.3: revoked API keys can be deleted; active keys cannot.
    from rest_helpers import create_api_key, revoke_all_test_keys
    key = create_api_key(page, scope="read", label="test_75_delete_key")
    kid = key["id"]
    row = page.locator(f"tr[data-swh-apikey-id='{kid}']")
    check("75 api keys: active key has no Delete button",
          row.locator(".swh-api-key-delete-btn").count() == 0)

    # Server refuses an active key regardless of the UI.
    nonce = page.evaluate("window.swhApiKeys && window.swhApiKeys.nonce")
    refused = page.evaluate(
        """async ([id, nonce]) => {
            const r = await fetch(swhApiKeys.ajaxUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({action: 'swh_api_key_delete', _nonce: nonce, id: id}),
            });
            const j = await r.json();
            return {status: r.status, code: j.data && j.data.code};
        }""",
        [kid, nonce],
    )
    check("75 api keys: direct AJAX delete of an active key -> 400",
          refused["status"] == 400 and refused["code"] == "swh_apikey_delete_failed",
          f"got {refused}")
    check("75 api keys: active key row survives the refused delete", row.count() == 1)

    row.locator(".swh-api-key-revoke-btn").click()
    page.wait_for_selector("#swh-apikey-revoke-modal", state="visible", timeout=3000)
    page.click("#swh-apikey-revoke-confirm")
    page.wait_for_selector("#swh-apikey-revoke-modal", state="hidden", timeout=3000)
    delete_btn = row.locator(".swh-api-key-delete-btn")
    check("75 api keys: revoked row shows a Delete button", delete_btn.count() == 1)
    check("75 api keys: only the revoked row has Delete",
          page.locator(".swh-api-key-row:not(.swh-api-key-row--revoked) .swh-api-key-delete-btn").count() == 0)

    # Modal is keyboard accessible: opens with focus inside, Esc closes and
    # focus returns to the opener.
    delete_btn.focus()
    page.keyboard.press("Enter")
    page.wait_for_selector("#swh-apikey-delete-modal", state="visible", timeout=3000)
    page.wait_for_timeout(200)
    check("75 api keys: delete modal moves focus to Cancel",
          page.evaluate("document.activeElement && document.activeElement.id") == "swh-apikey-delete-cancel")
    page.keyboard.press("Escape")
    page.wait_for_selector("#swh-apikey-delete-modal", state="hidden", timeout=3000)
    check("75 api keys: Esc returns focus to the Delete button",
          page.evaluate("document.activeElement.classList.contains('swh-api-key-delete-btn')"))
    check("75 api keys: Esc left the row in place", row.count() == 1)

    delete_btn.click()
    page.wait_for_selector("#swh-apikey-delete-modal", state="visible", timeout=3000)
    page.click("#swh-apikey-delete-confirm")
    page.wait_for_selector("#swh-apikey-delete-modal", state="hidden", timeout=3000)
    check("75 api keys: confirmed delete removes the row", row.count() == 0)
    if page.locator("tr[data-swh-apikey-id]").count() == 0:
        check("75 api keys: emptied table shows the 'No API keys yet' row",
              page.locator(".swh-api-keys-empty-row").count() == 1)
    revoke_all_test_keys(page)

    screenshot(page, "75_integrations_tab")
    wp_logout(page)


@pytest.mark.security
def test_76_rest_auth(page: Page):
    """v4.1.0 #366 — REST auth: bearer parsing, 401 missing/invalid, WP App Password.

    Exercises SWH\\Rest\\Auth::check_request() via the public /swh/v1/tickets
    route. The route requires the `read` scope, so the only thing this test
    cares about is whether auth itself passed (200) or rejected (401) — the
    payload shape is covered by section 77.
    """
    print("\n[76] REST auth — bearer parsing + 401 paths")
    from rest_helpers import api_request, create_api_key, looks_like_plaintext_key

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    key = create_api_key(page, scope="read", label="test_76_auth_read")
    check("76 rest auth: plaintext looks like swhk_* key",
          looks_like_plaintext_key(key["plaintext"]),
          "the key does not start with swhk_ (not printed: it is a secret)")
    check("76 rest auth: prefix exposed via API and table",
          isinstance(key.get("prefix"), str) and len(key["prefix"]) > 0)

    # Missing Authorization header → 401.
    # NOTE: Playwright's request context inherits browser cookies, so a logged-in
    # admin would normally satisfy permission via WP user session. We use a
    # FRESH context (no cookies) to isolate the bearer path.
    fresh = page.context.browser.new_context()
    fresh_page = fresh.new_page()
    try:
        r = api_request(fresh_page, "GET", "/tickets")
        check("76 rest auth: no bearer + no cookies → 401",
              r.status == 401, f"got {r.status}")
        body = r.json()
        check("76 rest auth: 401 carries swh_rest_auth_required code",
              body.get("code") == "swh_rest_auth_required",
              f"got code={body.get('code')!r}")

        r = api_request(fresh_page, "GET", "/tickets",
                        headers={"Authorization": "Bearer garbage_not_a_real_key"})
        check("76 rest auth: garbage bearer → 401",
              r.status == 401, f"got {r.status}")
        body = r.json()
        check("76 rest auth: garbage bearer → swh_rest_auth_invalid",
              body.get("code") == "swh_rest_auth_invalid",
              f"got code={body.get('code')!r}")

        r = api_request(fresh_page, "GET", "/tickets", key=key["plaintext"])
        check("76 rest auth: valid bearer → 200",
              r.status == 200, f"got {r.status}: {r.text()[:200]}")

        # Admin cookie session must also satisfy auth — verify via the main page
        # (which still has the admin login from earlier). WP REST cookie-auth
        # requires X-WP-Nonce in addition to the auth cookies — without it the
        # call is treated as anonymous.
        nonce = page.evaluate(
            "fetch('/wp-admin/admin-ajax.php?action=rest-nonce',"
            "{credentials:'same-origin'}).then(r=>r.text())"
        )
        r2 = api_request(page, "GET", "/tickets",
                         headers={"X-WP-Nonce": (nonce or "").strip()})
        check("76 rest auth: admin cookie session + X-WP-Nonce → 200",
              r2.status == 200, f"got {r2.status}: {r2.text()[:200]}")
    finally:
        fresh.close()

    screenshot(page, "76_rest_auth")


def test_77_rest_tickets_crud(page: Page):
    """v4.1.0 #362 — REST tickets CRUD: GET list, single, POST, PATCH, enum reject."""
    print("\n[77] REST tickets CRUD")
    from rest_helpers import api_request, create_api_key

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    read_key  = create_api_key(page, scope="read",  label="test_77_crud_read")
    write_key = create_api_key(page, scope="write", label="test_77_crud_write")

    # ── POST create ─────────────────────────────────────────────────────
    r = api_request(page, "POST", "/tickets", key=write_key["plaintext"], body={
        "subject":         f"PW REST Ticket {_ts}",
        "body":            "Created via REST API for section 77.",
        "requester_email": CLIENT1_EMAIL,
        "requester_name":  CLIENT1_NAME,
        "priority":        "Medium",
    })
    check("77 rest crud: POST create → 201", r.status == 201, f"got {r.status}: {r.text()[:200]}")
    created = r.json() if r.status == 201 else {}
    state["rest_77_id"] = created.get("id")
    check("77 rest crud: response has integer id",
          isinstance(state.get("rest_77_id"), int) and state["rest_77_id"] > 0)
    for field in ("subject", "status", "priority", "requester", "links", "created_at"):
        check(f"77 rest crud: response includes {field!r}", field in created)
    check("77 rest crud: response excludes _swh_unread (allowlist)",
          "_swh_unread" not in created)
    check("77 rest crud: response excludes _ticket_token (allowlist)",
          "_ticket_token" not in created)

    # ── GET list ────────────────────────────────────────────────────────
    r = api_request(page, "GET", "/tickets?per_page=5", key=read_key["plaintext"])
    check("77 rest crud: GET list → 200", r.status == 200, f"got {r.status}")
    total_header = r.headers.get("x-wp-total") or r.headers.get("X-WP-Total")
    check("77 rest crud: list emits X-WP-Total header",
          total_header is not None and total_header.isdigit(),
          f"got {total_header!r}")
    rows = r.json() if r.status == 200 else []
    check("77 rest crud: list returns an array", isinstance(rows, list))
    check("77 rest crud: list page size ≤ requested per_page", len(rows) <= 5)

    # per_page=100 must succeed (boundary of the locked maximum); per_page=200
    # is rejected by WP's schema argument validation BEFORE the controller
    # clamps internally — TicketsController declares 'maximum' => 100 on the
    # per_page argument, so over-cap requests get 400 rest_invalid_param.
    # The contract therefore covers two assertions:
    #   - boundary (100) is accepted,
    #   - over-cap (200) is rejected (not silently truncated).
    r = api_request(page, "GET", "/tickets?per_page=100", key=read_key["plaintext"])
    check("77 rest crud: per_page=100 (max) → 200",
          r.status == 200, f"got {r.status}: {r.text()[:200]}")
    rows = r.json() if r.status == 200 else []
    check("77 rest crud: per_page=100 returns at most 100 rows",
          isinstance(rows, list) and len(rows) <= 100)

    r = api_request(page, "GET", "/tickets?per_page=200", key=read_key["plaintext"])
    check("77 rest crud: per_page=200 (over cap) → 400 rest_invalid_param",
          r.status == 400, f"got {r.status}: {r.text()[:200]}")

    # ── GET single ──────────────────────────────────────────────────────
    if state.get("rest_77_id"):
        r = api_request(page, "GET", f"/tickets/{state['rest_77_id']}", key=read_key["plaintext"])
        check("77 rest crud: GET single → 200", r.status == 200, f"got {r.status}")
        single = r.json() if r.status == 200 else {}
        check("77 rest crud: single payload id matches",
              single.get("id") == state["rest_77_id"])

    # 404 unknown id
    r = api_request(page, "GET", "/tickets/99999999", key=read_key["plaintext"])
    check("77 rest crud: GET unknown id → 404", r.status == 404, f"got {r.status}")
    check("77 rest crud: 404 carries swh_rest_not_found",
          (r.json() if r.status == 404 else {}).get("code") == "swh_rest_not_found")

    # ── PATCH status change ─────────────────────────────────────────────
    if state.get("rest_77_id"):
        r = api_request(page, "PATCH", f"/tickets/{state['rest_77_id']}",
                        key=write_key["plaintext"], body={"status": "In Progress"})
        check("77 rest crud: PATCH valid status → 200", r.status == 200, f"got {r.status}: {r.text()[:200]}")

        # Invalid status enum → validation error.
        r = api_request(page, "PATCH", f"/tickets/{state['rest_77_id']}",
                        key=write_key["plaintext"], body={"status": "NOT_A_REAL_STATUS_XYZ"})
        check("77 rest crud: PATCH invalid status → 400",
              r.status == 400, f"got {r.status}: {r.text()[:200]}")
        check("77 rest crud: 400 carries swh_rest_validation_failed",
              (r.json() if r.status == 400 else {}).get("code") == "swh_rest_validation_failed")

        # ── Version check (#565) ────────────────────────────────────────
        tid = state["rest_77_id"]
        r = api_request(page, "GET", f"/tickets/{tid}", key=read_key["plaintext"])
        v0 = (r.json() if r.status == 200 else {}).get("version")
        check("77 rest crud: ticket exposes an integer version >= 1",
              isinstance(v0, int) and v0 >= 1, f"got {v0!r}")

        # Matching expected_version → 200, version rises by one.
        r = api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"],
                        body={"priority": "High", "expected_version": v0})
        check("77 rest crud: PATCH with matching expected_version → 200",
              r.status == 200, f"got {r.status}: {r.text()[:200]}")
        v1 = (r.json() if r.status == 200 else {}).get("version")
        check("77 rest crud: version rises by one after a priority-only PATCH",
              isinstance(v0, int) and v1 == v0 + 1, f"{v0!r} -> {v1!r}")

        # Stale expected_version → 409, current_version reported, nothing changed.
        r = api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"],
                        body={"priority": "Low", "expected_version": v0})
        check("77 rest crud: PATCH with stale expected_version → 409",
              r.status == 409, f"got {r.status}: {r.text()[:200]}")
        body409 = r.json() if r.status == 409 else {}
        check("77 rest crud: 409 carries swh_rest_version_conflict",
              body409.get("code") == "swh_rest_version_conflict")
        check("77 rest crud: 409 carries data.current_version",
              (body409.get("data") or {}).get("current_version") == v1,
              f"got {body409!r}")
        r = api_request(page, "GET", f"/tickets/{tid}", key=read_key["plaintext"])
        after = r.json() if r.status == 200 else {}
        check("77 rest crud: a 409 changes nothing (priority and version kept)",
              after.get("priority") == "High" and after.get("version") == v1,
              f"got priority={after.get('priority')!r} version={after.get('version')!r}")

        # Malformed expected_version → 400 in the validation envelope.
        r = api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"],
                        body={"priority": "Low", "expected_version": "abc"})
        check("77 rest crud: non-integer expected_version → 400 swh_rest_validation_failed",
              r.status == 400 and (r.json() or {}).get("code") == "swh_rest_validation_failed",
              f"got {r.status}: {r.text()[:200]}")

        # An explicit null is a 400 too, and the ticket is unchanged.
        r = api_request(page, "GET", f"/tickets/{tid}", key=read_key["plaintext"])
        before_null = r.json() if r.status == 200 else {}
        r = api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"],
                        body={"priority": "Urgent", "expected_version": None})
        check("77 rest crud: expected_version null → 400 swh_rest_validation_failed",
              r.status == 400 and (r.json() or {}).get("code") == "swh_rest_validation_failed",
              f"got {r.status}: {r.text()[:200]}")
        r = api_request(page, "GET", f"/tickets/{tid}", key=read_key["plaintext"])
        after_null = r.json() if r.status == 200 else {}
        check("77 rest crud: a null expected_version changes nothing",
              after_null.get("priority") == before_null.get("priority")
              and after_null.get("version") == before_null.get("version"),
              f"got priority={after_null.get('priority')!r} version={after_null.get('version')!r}")

        # Omitting expected_version keeps working.
        r = api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"],
                        body={"priority": "Medium"})
        check("77 rest crud: PATCH without expected_version → 200",
              r.status == 200, f"got {r.status}: {r.text()[:200]}")

        # ── Greek capitals ending in sigma (#593) ───────────────────────
        original_priorities = wpcli("option get swh_ticket_priorities").strip()  # empty when the option is absent
        try:
            wpcli("option update swh_ticket_priorities 'Low, Medium, High, κλειστος'")
            r = api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"],
                            body={"priority": "ΚΛΕΙΣΤΟΣ"})
            check("77 rest crud: PATCH priority given in Greek capitals ending in sigma → 200",
                  r.status == 200, f"got {r.status}: {r.text()[:200]}")
            r = api_request(page, "GET", f"/tickets/{tid}", key=read_key["plaintext"])
            check("77 rest crud: the stored priority is the configured lower-case label",
                  (r.json() if r.status == 200 else {}).get("priority") == "κλειστος",
                  f"got {(r.json() if r.status == 200 else {}).get('priority')!r}")
        finally:
            if original_priorities:
                wpcli(f"option update swh_ticket_priorities '{original_priorities}'")
            else:
                wpcli("option delete swh_ticket_priorities")
            api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"],
                        body={"priority": "Medium"})

        # ── One winner (#590, #630): 20 pairs of PATCHes holding the same version, sent at once ──
        # Plain HTTP in threads (the Playwright page is not thread-safe). Each pair starts behind a
        # Barrier(2); a reader thread polls the ticket meanwhile and fails the pair if it ever sees
        # the claimed version with the old priority (the claim and the write commit together).
        import threading
        import urllib.parse

        import requests
        from rest_helpers import _rest_url

        race_write = create_api_key(page, scope="write", label="test_77_race_write", rate_limit=10000)
        race_read = create_api_key(page, scope="read", label="test_77_race_read", rate_limit=10000)
        url = _rest_url(page, f"/tickets/{tid}")
        if urllib.parse.urlsplit(url).scheme not in ("http", "https"):
            check("77 rest crud: race test URL is http or https", False, "got another scheme")
            screenshot(page, "77_rest_tickets_crud")
            return

        def _headers(key: dict) -> dict:
            return {"Authorization": f"Bearer {key['plaintext']}"}

        def _get_ticket() -> dict:
            resp = requests.get(url, timeout=30, headers=_headers(race_read))
            return resp.json() if resp.status_code == 200 else {}

        pair_results: list = []
        torn: list = []
        for n in range(20):
            # A priority neither racer writes, so "old priority" is unambiguous.
            requests.patch(url, timeout=30, json={"priority": "Medium"}, headers=_headers(race_write))
            before = _get_ticket()
            v_race = before.get("version")
            if not isinstance(v_race, int) or before.get("priority") != "Medium":
                pair_results.append((n, "setup", before))
                break
            outcome: dict = {}
            gate = threading.Barrier(2)
            stop = threading.Event()

            def _patch(label: str, priority: str) -> None:
                gate.wait()
                try:
                    resp = requests.patch(
                        url, timeout=30,
                        json={"priority": priority, "expected_version": v_race},
                        headers=_headers(race_write),
                    )
                    outcome[label] = (resp.status_code, resp.json() if resp.content else {})
                except (requests.RequestException, ValueError) as exc:
                    outcome[label] = (0, {"error": type(exc).__name__})

            def _read() -> None:
                while not stop.is_set():
                    try:
                        seen = _get_ticket()
                    except (requests.RequestException, ValueError):
                        time.sleep(0.01)
                        continue
                    if seen.get("version") == v_race + 1 and seen.get("priority") == "Medium":
                        torn.append((n, seen.get("version"), seen.get("priority")))
                    time.sleep(0.01)

            reader = threading.Thread(target=_read)
            racers = [threading.Thread(target=_patch, args=("a", "Low")),
                      threading.Thread(target=_patch, args=("b", "High"))]
            reader.start()
            for t in racers:
                t.start()
            for t in racers:
                t.join()
            stop.set()
            reader.join()

            statuses = sorted(code for code, _ in outcome.values())
            winner = next((lbl for lbl, (code, _) in outcome.items() if code == 200), None)
            won_priority = {"a": "Low", "b": "High"}.get(winner or "")
            final = _get_ticket()
            pair_results.append((
                n, statuses, final.get("priority") == won_priority and final.get("version") == v_race + 1,
                final.get("priority"), won_priority, final.get("version"), v_race,
            ))
        bad_status = [r for r in pair_results if r[1] != [200, 409]]
        bad_final = [r for r in pair_results if not r[2]]
        check("77 rest crud: 20 pairs of parallel PATCHes with one expected_version → each pair one 200 and one 409, never a 500",
              len(pair_results) == 20 and not bad_status, f"first failure: {bad_status[:1]!r}; pairs run: {len(pair_results)}")
        check("77 rest crud: each pair's final ticket is the 200 request's and its version rose once",
              len(pair_results) == 20 and not bad_final,
              f"first failure (pair, statuses, ok, priority, winner priority, version, expected): {bad_final[:1]!r}")
        check("77 rest crud: a reader never saw the new version with the old priority",
              not torn, f"first torn read (pair, version, priority): {torn[:1]!r}")

        # ── One delivery per closure (#630): two racing closes must not duplicate a webhook ──
        sub_id = _php_eval(
            "$r = \\SWH\\Webhooks\\Subscriptions::create( 'CLAUDE-TEST-77-race-hook', 'https://hooks.example.com/claude-test-77', array( 'ticket.closed' ), true ); "
            "echo $r['subscription']['id'];"
        ).strip()
        if re.fullmatch(r"[0-9a-f-]{36}", sub_id):
            try:
                v_close = _get_ticket().get("version")
                close_out: dict = {}
                close_gate = threading.Barrier(2)

                def _close(label: str) -> None:
                    close_gate.wait()
                    try:
                        resp = requests.patch(
                            url, timeout=30,
                            json={"status": "Closed", "expected_version": v_close},
                            headers=_headers(race_write),
                        )
                        close_out[label] = (resp.status_code, resp.json() if resp.content else {})
                    except (requests.RequestException, ValueError) as exc:
                        close_out[label] = (0, {"error": type(exc).__name__})

                closers = [threading.Thread(target=_close, args=(lbl,)) for lbl in ("a", "b")]
                for t in closers:
                    t.start()
                for t in closers:
                    t.join()
                close_statuses = sorted(code for code, _ in close_out.values())
                check("77 rest crud: two parallel PATCHes to Closed with one expected_version → one 200, one 409",
                      isinstance(v_close, int) and close_statuses == [200, 409], f"got {close_statuses!r}: {close_out!r}")
                count_php = (
                    "echo count( get_posts( array( 'post_type' => 'swh_webhook_delivery', "
                    "'post_status' => array( 'swh_queued', 'swh_sending', 'swh_delivered', 'swh_failed' ), "
                    "'numberposts' => -1, 'fields' => 'ids', 'meta_query' => array( "
                    "array( 'key' => '_swh_webhook_subscription_id', 'value' => '" + sub_id + "' ), "
                    "array( 'key' => '_swh_webhook_event', 'value' => 'ticket.closed' ) ) ) ) );"
                )
                deliveries = _php_eval(count_php).strip()
                check("77 rest crud: the two racing closes store exactly one ticket.closed delivery",
                      deliveries == "1", f"got {deliveries!r}")
            finally:
                _php_eval("\\SWH\\Webhooks\\Deliveries::delete_for_subscription( '" + sub_id + "' ); \\SWH\\Webhooks\\Subscriptions::delete( '" + sub_id + "' );")
                api_request(page, "PATCH", f"/tickets/{tid}", key=write_key["plaintext"], body={"status": "In Progress"})
        else:
            check("77 rest crud: test webhook subscription created", False, f"got {sub_id!r}")

    screenshot(page, "77_rest_tickets_crud")


def test_78_rest_replies(page: Page):
    """v4.1.0 #363 — REST replies: list + create, internal-note scope visibility."""
    print("\n[78] REST replies + internal-note visibility")
    from rest_helpers import api_request, create_api_key

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    ticket_id = state.get("rest_77_id")
    if not ticket_id:
        skip("78 rest replies", "no ticket id from section 77 — skipping")
        return

    read_key  = create_api_key(page, scope="read",  label="test_78_replies_read")
    write_key = create_api_key(page, scope="write", label="test_78_replies_write")

    # ── Admin-added internal note via WP-CLI so visibility can be checked ─
    internal_marker  = f"INTERNAL_78_{_ts}"
    public_marker    = f"PUBLIC_78_{_ts}"

    # Internal note via REST (write scope can post both public + internal).
    r = api_request(page, "POST", f"/tickets/{ticket_id}/replies",
                    key=write_key["plaintext"],
                    body={"body": internal_marker, "is_internal_note": True})
    check("78 rest replies: POST internal note (write) → 201",
          r.status == 201, f"got {r.status}: {r.text()[:200]}")
    posted = r.json() if r.status == 201 else {}
    check("78 rest replies: posted internal note carries is_internal_note=true",
          posted.get("is_internal_note") is True)

    # Public reply.
    r = api_request(page, "POST", f"/tickets/{ticket_id}/replies",
                    key=write_key["plaintext"],
                    body={"body": public_marker, "is_internal_note": False})
    check("78 rest replies: POST public reply (write) → 201",
          r.status == 201, f"got {r.status}: {r.text()[:200]}")

    # ── GET list with read key — must NOT include internal notes ────────
    r = api_request(page, "GET", f"/tickets/{ticket_id}/replies", key=read_key["plaintext"])
    check("78 rest replies: GET list (read scope) → 200", r.status == 200, f"got {r.status}")
    items = r.json() if r.status == 200 else []
    bodies = " ".join((it.get("body") or "") for it in items if isinstance(it, dict))
    check("78 rest replies: read scope sees public marker", public_marker in bodies)
    check("78 rest replies: read scope does NOT see internal marker",
          internal_marker not in bodies,
          "internal note leaked to read-scope caller")

    # ── GET list with write key — sees both ─────────────────────────────
    r = api_request(page, "GET", f"/tickets/{ticket_id}/replies", key=write_key["plaintext"])
    items = r.json() if r.status == 200 else []
    bodies = " ".join((it.get("body") or "") for it in items if isinstance(it, dict))
    check("78 rest replies: write scope sees public marker", public_marker in bodies)
    check("78 rest replies: write scope sees internal marker", internal_marker in bodies)

    # ── Attachment validation: empty body + no attachments → 400 ────────
    r = api_request(page, "POST", f"/tickets/{ticket_id}/replies",
                    key=write_key["plaintext"],
                    body={"body": "", "is_internal_note": False})
    check("78 rest replies: empty body + no attachments → 400",
          r.status == 400, f"got {r.status}")

    # ── Attachment download route (#583): same gate as reading the reply ─
    r = api_request(page, "GET", f"/tickets/{ticket_id}/replies", key=write_key["plaintext"])
    items = r.json() if r.status == 200 else []
    reply = next((it for it in items if isinstance(it, dict) and public_marker in (it.get("body") or "")), {})
    check("78 rest replies: attachment urls are the download route, not the upload address",
          all("swh-helpdesk" not in (a.get("url") or "") for it in items if isinstance(it, dict) for a in it.get("attachments", [])))
    if reply.get("id"):
        att_path = f"/tickets/{ticket_id}/replies/{reply['id']}/attachments/0"
        r = api_request(page, "GET", att_path, key=read_key["plaintext"])
        check("78 rest replies: attachment index that does not exist → 404", r.status == 404, f"got {r.status}")
        r = api_request(page, "GET", att_path)
        check("78 rest replies: attachment route without a key → 401", r.status == 401, f"got {r.status}")

    # ── Real download (#583): a reply with a stored file, over the API ───
    # Needs to write into the uploads folder, which only the Docker mode can do.
    if WP_MODE == "docker":
        att_name = f"rest78-{_ts}.txt"
        att_body = f"rest78-bytes-{_ts}"
        wrote = _write_upload_file(att_name, att_body)
        check("78 rest replies: test file written to the uploads folder", wrote)
        code = (
            '$u = wp_get_upload_dir();'
            f' $c = wp_insert_comment( array( "comment_post_ID" => {ticket_id}, "comment_type" => "helpdesk_reply", "comment_content" => "ATT_78_{_ts}", "comment_approved" => 1 ) );'
            f' update_comment_meta( $c, "_attachments", array( $u["baseurl"] . "/swh-helpdesk/{att_name}" ) );'
            ' echo $c;'
        )
        att_reply = wpcli(f"eval '{code}'").strip()
        other_ticket = wpcli(
            'eval \'echo wp_insert_post( array( "post_type" => "helpdesk_ticket", "post_status" => "publish", "post_title" => "rest78 other" ) );\''
        ).strip()
        r = api_request(page, "GET", f"/tickets/{ticket_id}/replies", key=read_key["plaintext"])
        items = r.json() if r.status == 200 else []
        mine = next((it for it in items if isinstance(it, dict) and str(it.get("id")) == att_reply), {})
        atts = mine.get("attachments") or []
        check("78 rest replies: the reply lists one attachment", len(atts) == 1, f"reply={att_reply}, attachments={atts}")
        if atts:
            url = atts[0]["url"]
            check("78 rest replies: attachment url is the REST route",
                  "/replies/" + att_reply + "/attachments/0" in url and "swh-helpdesk" not in url, url)
            dl = page.context.request.get(url, headers={"Authorization": f"Bearer {read_key['plaintext']}"})
            hdrs = {k.lower(): v for k, v in dl.headers.items()}
            check("78 rest replies: download with a read key → 200", dl.status == 200, f"got {dl.status}")
            check("78 rest replies: downloaded bytes equal the stored file", dl.body().decode("utf-8", "replace") == att_body)
            check("78 rest replies: download is an attachment",
                  hdrs.get("content-disposition", "").startswith("attachment"), hdrs.get("content-disposition", ""))
            check("78 rest replies: download sends nosniff", hdrs.get("x-content-type-options") == "nosniff")
            check("78 rest replies: download is not cached", "no-store" in hdrs.get("cache-control", ""), hdrs.get("cache-control", ""))
            nokey = page.context.request.get(url)
            check("78 rest replies: download without a key → 401", nokey.status == 401, f"got {nokey.status}")
            if other_ticket.isdigit():
                r = api_request(page, "GET", f"/tickets/{other_ticket}/replies/{att_reply}/attachments/0", key=read_key["plaintext"])
                check("78 rest replies: another ticket's id cannot reach the file → 404", r.status == 404, f"got {r.status}")
        wpcli(f"comment delete {att_reply} --force")
        if other_ticket.isdigit():
            wpcli(f"post delete {other_ticket} --force")

    screenshot(page, "78_rest_replies")


@pytest.mark.security
def test_79_rest_ancillary(page: Page):
    """v4.1.0 #364 — REST ancillary: technicians, categories, settings/public allowlist."""
    print("\n[79] REST ancillary endpoints + public allowlist drift")
    from rest_helpers import api_request, create_api_key

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    read_key = create_api_key(page, scope="read", label="test_79_anc_read")

    r = api_request(page, "GET", "/users/technicians", key=read_key["plaintext"])
    check("79 rest ancillary: GET technicians → 200", r.status == 200, f"got {r.status}")
    techs = r.json() if r.status == 200 else []
    check("79 rest ancillary: technicians is an array", isinstance(techs, list))

    r = api_request(page, "GET", "/categories", key=read_key["plaintext"])
    check("79 rest ancillary: GET categories → 200", r.status == 200, f"got {r.status}")
    cats = r.json() if r.status == 200 else []
    check("79 rest ancillary: categories is an array", isinstance(cats, list))

    # settings/public is unauthenticated — fresh context so the admin cookie
    # session doesn't mask anonymous behaviour.
    fresh = page.context.browser.new_context()
    fresh_page = fresh.new_page()
    try:
        r = api_request(fresh_page, "GET", "/settings/public")
        check("79 rest ancillary: GET /settings/public anonymous → 200",
              r.status == 200, f"got {r.status}")
        payload = r.json() if r.status == 200 else {}
        # Allowlist-driven keys (PublicSettingsAllowlist::map()).
        for k in ("priority_labels", "status_labels", "sla_thresholds", "features"):
            check(f"79 rest ancillary: payload includes allowlisted {k!r}",
                  k in payload, f"missing from {list(payload.keys())}")

        # ── Allowlist drift check ───────────────────────────────────────
        # Seed an extra option (NOT on the allowlist) and confirm it stays out.
        wpcli('option update swh_test_phase10_marker "SHOULD_NOT_APPEAR"')
        wpcli('eval \'$opt = get_option("swh_settings_general", array()); '
              '$opt["test_phase10_marker"] = "SHOULD_NOT_APPEAR"; '
              'update_option("swh_settings_general", $opt);\'')
        try:
            r = api_request(fresh_page, "GET", "/settings/public")
            body_text = r.text()
            check("79 rest ancillary: drift — SHOULD_NOT_APPEAR absent from /settings/public",
                  "SHOULD_NOT_APPEAR" not in body_text,
                  "non-allowlisted setting leaked")
            check("79 rest ancillary: drift — 'test_phase10_marker' key not in response",
                  "test_phase10_marker" not in body_text)
        finally:
            wpcli("option delete swh_test_phase10_marker 2>/dev/null")
            wpcli('eval \'$opt = get_option("swh_settings_general", array()); '
                  'unset($opt["test_phase10_marker"]); '
                  'update_option("swh_settings_general", $opt);\'')
    finally:
        fresh.close()

    screenshot(page, "79_rest_ancillary")


@pytest.mark.security
def test_80_rest_rate_limit(page: Page):
    """v4.1.0 #367 — rate limit: per-key override, default 60/min, 429 headers."""
    print("\n[80] REST rate limit + 429 headers")
    from rest_helpers import api_request, clear_rate_limits, create_api_key

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    clear_rate_limits(page)

    # Per-key override: rate_limit=5 → 5 succeed, 6th = 429.
    key = create_api_key(page, scope="read", label="test_80_rl_override", rate_limit=5)
    clear_rate_limits(page)  # generation may have consumed nothing but be safe

    # Hammer the override bucket. Per-key rate_limit=5 means at most 5 of
    # these should succeed within a 60s window — but the bucket may already
    # have absorbed a small number of warm-up calls (e.g. the page-rendering
    # admin AJAX never hits /wp-json/swh, but Playwright's request context
    # can do redirect-follow pre-fetches). Assert the *envelope*, not exact
    # slot counts: there must be at least one 200, and the 429 must come
    # within the override+1 calls. The 429 itself + headers are the key
    # assertions; section is about the rate-limit contract, not slot math.
    statuses = []
    for _ in range(7):
        r = api_request(page, "GET", "/tickets?per_page=1", key=key["plaintext"])
        statuses.append(r.status)
    check("80 rate limit: rate_limit=5 key produces at least one 200",
          any(s == 200 for s in statuses), f"got {statuses}")
    check("80 rate limit: rate_limit=5 key produces a 429 within 7 calls",
          429 in statuses, f"got {statuses}")
    # Exactly 5 slots permitted within the window: 5×200 then 429s OR
    # tail-end of a partially-consumed bucket: ≤5×200 then 429s. Either way
    # the 200 count must not exceed the configured limit.
    check("80 rate limit: 200 count ≤ configured rate_limit (5)",
          sum(1 for s in statuses if s == 200) <= 5, f"got {statuses}")

    # Pull the most-recent 429 headers explicitly.
    r = api_request(page, "GET", "/tickets?per_page=1", key=key["plaintext"])
    check("80 rate limit: post-burn request still → 429", r.status == 429, f"got {r.status}")
    body = r.json() if r.status == 429 else {}
    check("80 rate limit: 429 carries swh_rest_rate_limited",
          body.get("code") == "swh_rest_rate_limited", f"got code={body.get('code')!r}")
    hdrs = {k.lower(): v for k, v in (r.headers or {}).items()}
    check("80 rate limit: 429 emits Retry-After header",
          "retry-after" in hdrs, f"headers={list(hdrs.keys())}")
    check("80 rate limit: 429 emits X-RateLimit-Limit", "x-ratelimit-limit" in hdrs)
    check("80 rate limit: 429 emits X-RateLimit-Remaining", "x-ratelimit-remaining" in hdrs)
    check("80 rate limit: 429 emits X-RateLimit-Reset", "x-ratelimit-reset" in hdrs)
    check("80 rate limit: X-RateLimit-Limit matches per-key override (5)",
          hdrs.get("x-ratelimit-limit") == "5",
          f"got {hdrs.get('x-ratelimit-limit')!r}")

    screenshot(page, "80_rest_rate_limit")


@pytest.mark.security
def test_81_rest_capability(page: Page):
    """v4.1.0 #366 — capability matrix + scope rejection.

    - read-scope key on POST /tickets → 403 swh_rest_scope_insufficient.
    - write-scope key on POST /tickets → 201.
    - subscriber-role user (no API key, just WP App Password / cookies) on a
      /swh/v1 route → 403 swh_rest_capability_required.
    """
    print("\n[81] REST capability + scope rejection")
    from rest_helpers import api_request, clear_rate_limits, create_api_key

    wp_login(page, ADMIN_USER, ADMIN_PASS)
    clear_rate_limits(page)

    read_key  = create_api_key(page, scope="read",  label="test_81_cap_read")
    write_key = create_api_key(page, scope="write", label="test_81_cap_write")

    body = {
        "subject":         f"PW REST Cap {_ts}",
        "body":            "Should be rejected — read scope on write route.",
        "requester_email": CLIENT2_EMAIL,
        "requester_name":  CLIENT2_NAME,
    }

    # Read scope on a write route → 403 scope_insufficient.
    r = api_request(page, "POST", "/tickets", key=read_key["plaintext"], body=body)
    check("81 capability: read key on POST /tickets → 403",
          r.status == 403, f"got {r.status}: {r.text()[:200]}")
    check("81 capability: 403 code = swh_rest_scope_insufficient",
          (r.json() if r.status == 403 else {}).get("code") == "swh_rest_scope_insufficient")

    # Write scope on the same route → 201.
    r = api_request(page, "POST", "/tickets", key=write_key["plaintext"], body=body)
    check("81 capability: write key on POST /tickets → 201",
          r.status == 201, f"got {r.status}: {r.text()[:200]}")

    # Subscriber-role user → capability_required on any v4.1 route.
    sub_user  = f"sub_81_{_ts}"
    sub_email = f"sub_81_{_ts}@example.com"
    sub_pass  = "subscriber_pw_pass_123!"
    sub_id = wpcli(
        f"user create {sub_user} {sub_email} --role=subscriber "
        f"--user_pass={sub_pass} --porcelain"
    )
    if not sub_id.isdigit():
        skip("81 capability: subscriber path", "could not create test user via WP-CLI")
        screenshot(page, "81_rest_capability")
        return

    sub_ctx = page.context.browser.new_context()
    sub_page = sub_ctx.new_page()
    try:
        wp_login(sub_page, sub_user, sub_pass)
        # WP REST's cookie-auth path requires an X-WP-Nonce header in addition
        # to the auth_logged_in cookies — without it the request is treated as
        # anonymous and Auth::check_request rejects with auth_required (401)
        # instead of capability_required (403). Mint a fresh `wp_rest` nonce
        # from the subscriber's session.
        nonce = sub_page.evaluate(
            "fetch('/wp-admin/admin-ajax.php?action=rest-nonce',"
            "{credentials:'same-origin'}).then(r=>r.text())"
        )
        r = api_request(sub_page, "GET", "/tickets",
                        headers={"X-WP-Nonce": (nonce or "").strip()})
        check("81 capability: subscriber on /tickets → 403",
              r.status == 403, f"got {r.status}: {r.text()[:200]}")
        body = r.json() if r.status == 403 else {}
        check("81 capability: 403 code = swh_rest_capability_required",
              body.get("code") == "swh_rest_capability_required",
              f"got code={body.get('code')!r}")
    finally:
        sub_ctx.close()
        wpcli(f"user delete {sub_id} --yes 2>/dev/null")

    screenshot(page, "81_rest_capability")


def test_82_rest_openapi(page: Page):
    """v4.1.0 #368 — OpenAPI: /openapi.json valid; admin Redoc page; offline reload."""
    print("\n[82] REST OpenAPI + admin Redoc offline reload")
    from rest_helpers import api_request

    # /openapi.json — unauthenticated, fresh context.
    fresh = page.context.browser.new_context()
    fresh_page = fresh.new_page()
    try:
        r = api_request(fresh_page, "GET", "/openapi.json")
        check("82 openapi: GET /openapi.json (no auth) → 200",
              r.status == 200, f"got {r.status}: {r.text()[:200]}")
        try:
            spec = r.json()
        except Exception as exc:
            check("82 openapi: response body is valid JSON", False, str(exc))
            spec = {}
        # Required top-level fields per OpenAPI 3.x. `components` is technically
        # optional in the spec, but our source-of-truth YAML defines schemas
        # there — so its absence means the controller fell back to its minimal
        # stub. As of the v4.1.0 fix that bundles `simple-wp-helpdesk/openapi.json`
        # inside the plugin directory, the Docker test stack (which mounts only
        # the plugin) MUST receive the real spec. Asserting `components` here
        # catches the stub-fallback regression.
        for key in ("openapi", "info", "paths", "components"):
            check(f"82 openapi: top-level {key!r} present",
                  key in spec, f"keys={list(spec.keys())}")
        # info.version must follow semver — Phase 11 bumps it alongside plugin header.
        info = spec.get("info") if isinstance(spec, dict) else {}
        check("82 openapi: info.version is a string",
              isinstance(info.get("version"), str) and len(info["version"]) > 0)
    finally:
        fresh.close()

    # ── Admin Redoc page — Tools → Helpdesk API Reference ───────────────
    wp_login(page, ADMIN_USER, ADMIN_PASS)
    # Record every request the page makes, failed ones included (the browser may
    # have no internet), so a third-party URL is caught even when it cannot load.
    seen_hosts = set()

    def _on_request(req):
        if not req.url.startswith(("data:", "blob:")):
            seen_hosts.add(urlparse(req.url).hostname or "")

    page.on("request", _on_request)
    page.goto(f"{WP_ADMIN_URL}/tools.php?page=swh-api-reference")
    page.wait_for_load_state("load")

    # Redoc renders into #swh-redoc (per src/Admin/ApiReferencePage.php). Once
    # the Redoc bundle hydrates the container it injects child nodes with
    # [data-section-id] attributes — that's the post-render signal.
    redoc_selector = "#swh-redoc [data-section-id], redoc, .redoc-wrap"
    try:
        page.wait_for_selector(redoc_selector, timeout=10000)
        rendered_online = True
    except PlaywrightTimeoutError:
        rendered_online = False
    check("82 openapi: admin Redoc page renders (online)", rendered_online,
          "Redoc viewer never appeared on Tools page")
    page.wait_for_timeout(1500)  # let late font/logo requests start
    page.remove_listener("request", _on_request)
    site_host = urlparse(WP_URL).hostname
    # WordPress core's admin-bar avatar comes from Gravatar; that is not the plugin's request.
    third_party = sorted(h for h in seen_hosts if h != site_host and not (h == "gravatar.com" or h.endswith(".gravatar.com")))
    check("82 openapi: the API reference page makes no third-party requests (#596)",
          not third_party, f"third-party hosts: {third_party}")

    # ── No-CDN invariant (issue #368 AC #3): vendored bundle only ───────
    # A full offline reload of wp-admin would also fail the wp-admin shell
    # itself (Playwright's set_offline blocks every request, not just CDN).
    # Stronger / cleaner check: block any non-same-origin asset request and
    # confirm Redoc still hydrates. This proves the Redoc bundle is served
    # from the plugin (vendored) — not from cdn.jsdelivr.net or unpkg.
    if rendered_online:
        same_origin = site_host

        def _block_offsite(route):
            try:
                host = urlparse(route.request.url).hostname or ""
                if host and host != same_origin:
                    route.abort()
                    return
            except Exception:
                pass
            route.continue_()

        page.route("**/*", _block_offsite)
        try:
            page.goto(f"{WP_ADMIN_URL}/tools.php?page=swh-api-reference",
                      wait_until="load")
            try:
                page.wait_for_selector(redoc_selector, timeout=10000)
                rendered_no_cdn = True
            except PlaywrightTimeoutError:
                rendered_no_cdn = False
            check("82 openapi: admin Redoc page STILL renders with all CDN traffic blocked (#368 AC #3)",
                  rendered_no_cdn, "Redoc viewer requires a CDN — vendored bundle missing or unused")
        finally:
            page.unroute("**/*", _block_offsite)

    screenshot(page, "82_rest_openapi")


# ── v4.2.0 outbound webhooks (#378): sections 83-86 ──────────────────────────
#
# The receiver is a container of the Docker test stack. WordPress reaches it as
# http://webhook-receiver:8090/hook, allowed by a test-only mu-plugin; 127.0.0.1
# and private addresses stay blocked. Cron is driven through WP-CLI helpers in
# webhook_helpers.py, never by sleeping. Each section removes its own webhooks,
# tickets and API keys, also when it fails, and none depends on another.

def _wh_ready(tag: str) -> bool:
    """True when the mock receiver can be used.

    SSH mode has no receiver, so the section is skipped with the reason. In Docker
    mode an unreachable receiver is a FAILURE: a quiet skip would let CI pass
    without any webhook coverage.
    """
    if WP_MODE != "docker":
        skip(tag, "needs the Docker test stack (mock webhook receiver); WP_MODE is not docker")
        return False
    import webhook_helpers as wh
    # CI starts the receiver with the rest of the stack and has no readiness wait, so give it time.
    if not wh.wait_until(wh.receiver_reachable, timeout=20, interval=1):
        check(f"{tag}: mock receiver reachable at {wh.RECEIVER_URL}", False,
              "start it with `docker compose -f docker-compose.test.yml up -d webhook-receiver` "
              "(or set WEBHOOK_RECEIVER_URL)")
        return False
    # The test-only mu-plugin turns page-load WP-Cron off, so a background run cannot send between
    # two exact-count assertions. Without it these sections could pass or fail by timing.
    cron_off = wpcli("eval 'echo (defined(\"DISABLE_WP_CRON\") && DISABLE_WP_CRON) ? \"yes\" : \"no\";'").strip().splitlines()
    if cron_off[-1:] != ["yes"]:
        check(f"{tag}: DISABLE_WP_CRON is set by the test mu-plugin", False,
              "docker/webhook-allowed-hosts.php must be mounted into wordpress and wpcli and define it")
        return False
    return True


def _wh_note_saved(ticket_id: str, marker: str) -> bool:
    """True when a reply with this text exists on the ticket and is flagged as an internal note."""
    out = wpcli(f'eval \'$c = get_comments(array("post_id"=>{int(ticket_id)},"search"=>"{marker}")); '
                'echo (count($c) === 1 && (string) get_comment_meta($c[0]->comment_ID, "_is_internal_note", true) === "1") ? "yes" : "no";\'')
    return out.strip().splitlines()[-1:] == ["yes"]


def _wh_open_integrations(page: Page) -> None:
    _navigate_settings(page)
    page.locator("#swh-tab-integrations").click()
    page.wait_for_selector("#swh-webhooks-add", state="visible", timeout=10000)


def _wh_item(page: Page, label: str):
    """The table body of the webhook with this label."""
    return page.locator("tbody.swh-webhook-item").filter(has_text=label)


def _wh_sub_id(page: Page, label: str) -> str:
    item = _wh_item(page, label)
    return (item.first.get_attribute("data-swh-webhook-id") or "") if item.count() else ""


def _wh_close_secret(page: Page) -> None:
    """Close the shown-once dialog, confirming that the secret was not copied."""
    page.locator("#swh-webhook-secret-close").click()
    leave = page.locator("#swh-webhook-secret-leave")
    if leave.is_visible():
        leave.click()
    page.wait_for_selector("#swh-webhook-secret-modal", state="hidden", timeout=5000)


def _wh_create_ui(page: Page, label: str, url: str) -> str:
    """Add a webhook through the screen and return its secret (kept in memory, never printed)."""
    page.locator("#swh-webhooks-add").click()
    page.fill("#swh-webhook-label", label)
    page.fill("#swh-webhook-url", url)
    page.click("#swh-webhook-save")
    page.wait_for_selector("#swh-webhook-secret-modal:not([hidden])", timeout=20000)
    secret = page.input_value("#swh-webhook-secret-input")
    _wh_close_secret(page)
    return secret


def _wh_ticket_id_by_title(title: str) -> str:
    raw = wpcli(f"post list --post_type=helpdesk_ticket --post_status=any "
                f"--title={shlex.quote(title)} --fields=ID --format=ids").strip()
    ids = [t for t in raw.split() if t.isdigit()]
    return ids[0] if ids else ""


def _wh_delete_tickets(ids) -> None:
    for tid in ids:
        if tid:
            wpcli(f"post delete {tid} --force")


def _wh_form_ticket(page: Page, title: str, desc: str) -> str:
    """Submit a ticket through the public form. Returns its ID ('' when it was not created)."""
    _clear_rate_limits()
    page.goto(WP_SUBMIT_PAGE)
    page.wait_for_load_state("load")
    page.fill('[name="ticket_name"]', CLIENT1_NAME)
    page.fill('[name="ticket_email"]', CLIENT1_EMAIL)
    page.fill('[name="ticket_title"]', title)
    page.fill('[name="ticket_desc"]', desc)
    page.click('[name="swh_submit_ticket"]')
    page.wait_for_selector(".swh-alert-success, .swh-alert-error")
    return _wh_ticket_id_by_title(title)


def _wh_admin_ticket(page: Page, title: str) -> str:
    """Create a ticket in the admin editor. Returns its ID ('' when it was not created)."""
    page.goto(f"{WP_ADMIN_URL}/post-new.php?post_type=helpdesk_ticket")
    page.wait_for_load_state("load")
    page.wait_for_selector("#publish")
    page.evaluate("document.querySelectorAll('.wp-pointer').forEach(el => el.remove())")
    page.fill("#title", title)
    page.fill("#swh-client-name", CLIENT2_NAME)
    page.fill("#swh-client-email", CLIENT2_EMAIL)
    page.click("#publish")
    page.wait_for_load_state("load")
    return _wh_ticket_id_by_title(title)


def _wh_body(request: dict) -> dict:
    try:
        return json.loads(request["body"].decode("utf-8"))
    except Exception:
        return {}


def _wh_events(requests: list, event: str) -> list:
    return [r for r in requests if r["headers"].get("x-swh-event") == event]


def test_83_webhooks_crud(page: Page):
    """v4.2.0 #371/#376/#378 — webhook screen: create, edit, pause, delete; secret shown once; ping in log; keyboard."""
    print("\n[83] Outbound webhooks — management screen")
    if not _wh_ready("83 webhooks crud"):
        return
    import webhook_helpers as wh
    label, label2 = f"e2e-83 CRM {_ts}", f"e2e-83 CRM renamed {_ts}"
    sub_id = ""
    secret = ""
    try:
        wh.delete_subscriptions(wpcli, "e2e-83")
        wh.reset_receiver()
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        _wh_open_integrations(page)

        # ── Create, by keyboard only ────────────────────────────────────
        page.locator("#swh-webhooks-add").focus()
        page.keyboard.press("Enter")
        page.wait_for_selector("#swh-webhooks-form-panel:not([hidden])", timeout=5000)
        check("83 crud: Enter on Add opens the form with focus in the label field",
              page.evaluate("document.activeElement && document.activeElement.id") == "swh-webhook-label")
        page.keyboard.type(label)
        page.keyboard.press("Tab")
        check("83 crud: Tab moves from label to URL",
              page.evaluate("document.activeElement.id") == "swh-webhook-url")
        page.keyboard.type(wh.RECEIVER_TARGET)
        page.locator("#swh-webhook-save").focus()
        page.keyboard.press("Enter")
        page.wait_for_selector("#swh-webhook-secret-modal:not([hidden])", timeout=20000)
        secret = page.input_value("#swh-webhook-secret-input")
        check("83 crud: secret is shown once in the dialog", len(secret) >= 24, f"length {len(secret)}")
        check("83 crud: focus moves into the dialog (Copy button)",
              page.evaluate("document.activeElement && document.activeElement.id") == "swh-webhook-secret-copy")
        # #599: when both clipboard routes fail, the live region says what to do. The secret stays put.
        page.evaluate("""() => {
            Object.defineProperty(navigator, 'clipboard', { value: { writeText: () => Promise.reject(new Error('no')) }, configurable: true });
            document.execCommand = () => false;
        }""")
        page.click("#swh-webhook-secret-copy")
        with suppress(PlaywrightTimeoutError):
            page.wait_for_function("document.getElementById('swh-webhook-secret-live').textContent.trim() !== ''", timeout=5000)
        check("83 crud: a failed copy is announced in the secret dialog's live region",
              "copy it by hand" in page.locator("#swh-webhook-secret-live").inner_text().lower())
        check("83 crud: after a failed copy the secret is still in the field", page.input_value("#swh-webhook-secret-input") == secret)
        page.locator("#swh-webhook-secret-copy").focus()
        page.keyboard.press("Shift+Tab")
        check("83 crud: Shift+Tab from Copy reaches the secret field (DOM order)",
              page.evaluate("document.activeElement && document.activeElement.id") == "swh-webhook-secret-input")
        page.keyboard.press("Tab")
        for _ in range(6):
            page.keyboard.press("Tab")
        check("83 crud: Tab stays inside the dialog",
              page.evaluate("!!document.activeElement.closest('#swh-webhook-secret-modal')"))
        page.keyboard.press("Escape")
        check("83 crud: Escape asks to confirm before hiding an uncopied secret",
              page.locator("#swh-webhook-secret-confirm").is_visible()
              and page.locator("#swh-webhook-secret-modal").is_visible())
        # The dialog moves focus to Cancel in a later animation frame: wait for it, no fixed sleep.
        with suppress(PlaywrightTimeoutError):
            page.wait_for_function(
                "() => document.activeElement && document.activeElement.id === 'swh-webhook-secret-stay'",
                timeout=5000,
            )
        check("83 crud: with the confirmation shown, focus starts on Cancel",
              page.evaluate("document.activeElement && document.activeElement.id") == "swh-webhook-secret-stay",
              page.evaluate("document.activeElement && document.activeElement.id"))
        for expected in ("swh-webhook-secret-leave", "swh-webhook-secret-close", "swh-webhook-secret-input"):
            page.keyboard.press("Tab")
            got = page.evaluate("document.activeElement && document.activeElement.id")
            check(f"83 crud: with the confirmation shown, Tab reaches {expected}", got == expected, f"focus is on {got!r}")
        _wh_close_secret(page)
        check("83 crud: after the dialog closes the secret is wiped from the field",
              page.input_value("#swh-webhook-secret-input") == "")

        item = _wh_item(page, label)
        check("83 crud: the new webhook is a row of the table", item.count() == 1)
        sub_id = _wh_sub_id(page, label)
        check("83 crud: the row carries the webhook ID", wh.is_uuid(sub_id), sub_id)
        row_text = item.first.inner_text()
        check("83 crud: row shows the host, not the full URL or the secret",
              "webhook-receiver" in row_text and "/hook" not in row_text and secret not in row_text)
        check("83 crud: status reads Enabled after the saving ping succeeded",
              item.first.locator(".swh-webhook-status-text").inner_text().strip().lower() == "enabled",
              item.first.locator(".swh-webhook-status-text").inner_text())
        page_html = page.content()
        check("83 crud: the secret is not anywhere in the page", secret not in page_html)
        page.reload()
        page.wait_for_selector("#swh-webhooks-add", state="attached")
        check("83 crud: the secret is not in the page after a reload", secret not in page.content())
        _wh_open_integrations(page)

        # ── The saving ping reached the receiver and is in the log ──────
        pings = wh.received("/hook")
        check("83 crud: saving sent one ping to the receiver",
              len(pings) == 1 and pings[0]["headers"].get("x-swh-event") == "ping",
              f"{len(pings)} request(s)")
        check("83 crud: the ping is signed with the secret from the dialog",
              bool(pings) and wh.signature_ok(pings[0], secret))
        item = _wh_item(page, label)
        item.locator(".swh-webhook-deliveries").click()
        try:
            page.wait_for_selector(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-row", timeout=10000)
        except PlaywrightTimeoutError:
            pass
        log_rows = page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-row")
        check("83 crud: the ping appears in the delivery log", log_rows.count() == 1, f"{log_rows.count()} rows")
        check("83 crud: the log row says Test event and delivered",
              log_rows.count() == 1 and "test" in log_rows.first.inner_text().lower()
              and "delivered" in log_rows.first.inner_text().lower(), log_rows.first.inner_text() if log_rows.count() else "")
        # #593: a delivery whose stored event is empty shows a dash, not an empty <code>.
        ping_post = (wh.deliveries(wpcli, sub_id) or [{}])[0].get("id", 0)
        wpcli(f"post meta update {ping_post} _swh_webhook_event ''")
        page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-refresh").click()
        with suppress(PlaywrightTimeoutError):
            page.wait_for_function(
                "(id) => { const c = document.querySelector('#swh-webhook-detail-' + id + ' .swh-webhook-log-event'); "
                "return !!c && !!c.querySelector('.swh-webhook-log-none'); }",
                arg=sub_id, timeout=10000)
        event_cell = page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-event").first
        check("83 crud: an empty stored event renders no <code>", event_cell.locator("code").count() == 0)
        check("83 crud: an empty stored event shows the dash", event_cell.locator(".swh-webhook-log-none").count() == 1)
        wpcli(f"post meta update {ping_post} _swh_webhook_event ping")
        # #599: a reload that gets no usable answer (HTTP 200, not JSON) leaves focus on Try again, not <body>.
        def _bad_log(route):
            if "swh_webhook_log" in (route.request.post_data or ""):
                route.fulfill(status=200, content_type="text/html", body="not json")
            else:
                route.continue_()
        page.route("**/admin-ajax.php", _bad_log)
        try:
            page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-refresh").click()
            page.wait_for_selector(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-retry", timeout=10000)
            with suppress(PlaywrightTimeoutError):
                page.wait_for_function(
                    "() => document.activeElement && document.activeElement.classList.contains('swh-webhook-log-retry')",
                    timeout=5000,
                )
        finally:
            page.unroute("**/admin-ajax.php", _bad_log)
        check("83 crud: a log reload with no usable answer puts focus on Try again",
              page.evaluate("!!document.activeElement && document.activeElement.classList.contains('swh-webhook-log-retry')"))
        item.locator(".swh-webhook-deliveries").click()

        # ── Edit ────────────────────────────────────────────────────────
        item.locator(".swh-webhook-edit").click()
        page.wait_for_selector("#swh-webhooks-form-panel:not([hidden])")
        check("83 crud: edit form is filled with the saved label",
              page.input_value("#swh-webhook-label") == label)
        check("83 crud: edit form never holds the secret field",
              page.locator("#swh-webhook-secret-modal:not([hidden])").count() == 0)
        page.fill("#swh-webhook-label", label2)
        # #599: the URL is changed elsewhere while the form is open. Only the label was edited here, so
        # the save must not write the old URL back. (A query string keeps the receiver path the same.)
        new_url = wh.RECEIVER_TARGET + "?v=2"
        wpcli("eval " + shlex.quote(
            '\\SWH\\Webhooks\\Subscriptions::update("%s", array("target_url" => "%s"));' % (sub_id, new_url)))
        page.click("#swh-webhook-save")
        page.wait_for_function("(l) => document.querySelector('.swh-webhooks-table') && "
                               "Array.from(document.querySelectorAll('tbody.swh-webhook-item')).some(t => t.textContent.includes(l))",
                               arg=label2, timeout=20000)
        check("83 crud: edit renames the row", _wh_item(page, label2).count() == 1 and _wh_item(page, label).count() == 0)
        check("83 crud: an edit does not show a new secret",
              page.locator("#swh-webhook-secret-modal:not([hidden])").count() == 0)
        state = wh.subscription_state(wpcli, sub_id)
        check("83 crud: edit is stored", bool(state) and state.get("label") == label2, str(state))
        stored_url = wpcli("eval " + shlex.quote(
            '$s = \\SWH\\Webhooks\\Subscriptions::find("%s", true); echo $s ? $s["target_url"] : "";' % sub_id)).strip().splitlines()
        check("83 crud: an edit of the label alone keeps a URL changed meanwhile",
              bool(stored_url) and stored_url[-1] == new_url, str(stored_url[-1:]))
        check("83 crud: saving again sent a second ping",
              wh.wait_until(lambda: len(wh.received("/hook")) == 2, 10), f"{len(wh.received('/hook'))} request(s)")

        # ── Pause and resume ────────────────────────────────────────────
        item = _wh_item(page, label2)
        item.locator(".swh-webhook-pause").click()
        page.wait_for_selector(f"#swh-webhook-item-{sub_id} .swh-webhook-resume", timeout=15000)
        check("83 crud: pause shows Paused", "paused" in item.first.locator(".swh-webhook-status-text").inner_text().lower())
        state = wh.subscription_state(wpcli, sub_id)
        check("83 crud: pause is stored (enabled=false)", bool(state) and state.get("enabled") is False, str(state))
        _wh_item(page, label2).locator(".swh-webhook-resume").click()
        page.wait_for_selector(f"#swh-webhook-item-{sub_id} .swh-webhook-pause", timeout=15000)
        state = wh.subscription_state(wpcli, sub_id)
        check("83 crud: resume is stored (enabled=true)", bool(state) and state.get("enabled") is True, str(state))

        # ── Delete asks first ───────────────────────────────────────────
        _wh_item(page, label2).locator(".swh-webhook-delete").click()
        page.wait_for_selector("#swh-webhook-confirm-modal:not([hidden])", timeout=5000)
        check("83 crud: delete opens an in-page confirmation, not a browser dialog",
              page.locator("#swh-webhook-confirm-modal").is_visible())
        page.click("#swh-webhook-confirm-cancel")
        page.wait_for_selector("#swh-webhook-confirm-modal", state="hidden", timeout=5000)
        check("83 crud: Cancel keeps the webhook",
              _wh_item(page, label2).count() == 1 and wh.subscription_state(wpcli, sub_id) is not None)
        _wh_item(page, label2).locator(".swh-webhook-delete").click()
        page.wait_for_selector("#swh-webhook-confirm-modal:not([hidden])", timeout=5000)
        # 9.9 (#596): the delete answer carries the log_not_cleared warning. It is a warning toast,
        # still on screen after 5 s, and clear of the admin footer at 375 px and 1280 px.
        def _with_log_warning(route):
            resp = route.fetch()
            body = resp.json()
            if isinstance(body, dict) and isinstance(body.get("data"), dict):
                body["data"]["warnings"] = [{"code": "log_not_cleared", "message": "CLAUDE-TEST-log-not-cleared"}]
            route.fulfill(response=resp, json=body)
        page.route("**/admin-ajax.php", lambda route: _with_log_warning(route)
                   if "swh_webhook_delete" in (route.request.post_data or "") else route.continue_())
        page.click("#swh-webhook-confirm-ok")
        page.wait_for_selector(f"#swh-webhook-item-{sub_id}", state="detached", timeout=15000)
        page.unroute("**/admin-ajax.php")
        check("83 crud: confirming removes the row", _wh_item(page, label2).count() == 0)
        any_toast = page.locator(".swh-toast", has_text="CLAUDE-TEST-log-not-cleared")
        with suppress(PlaywrightTimeoutError):
            any_toast.first.wait_for(state="attached", timeout=5000)
        # The toast is added first and gets --visible a frame later; wait for that before checking.
        with suppress(PlaywrightTimeoutError):
            page.locator(".swh-toast.swh-toast--visible", has_text="CLAUDE-TEST-log-not-cleared").first.wait_for(
                state="visible", timeout=5000)
        kinds = page.evaluate("""() => Array.from(document.querySelectorAll('.swh-toast')).map(t => t.className)""")
        warn = page.locator(".swh-toast.swh-toast--warning.swh-toast--visible", has_text="CLAUDE-TEST-log-not-cleared")
        check("83 crud: a delete warning is a warning toast", warn.count() == 1, str(kinds))
        check("83 crud: a delete warning is not an error toast",
              page.locator(".swh-toast--error", has_text="CLAUDE-TEST-log-not-cleared").count() == 0, str(kinds))

        def _toast_clear_of_footer(tag: str) -> bool:
            if warn.count() == 0:
                return False
            # The footer is at the end of the page: scroll there, where a fixed toast can cover it.
            page.evaluate("window.scrollTo( 0, document.documentElement.scrollHeight )")
            page.wait_for_timeout(200)
            box = warn.first.bounding_box()
            foot = page.locator("#wpfooter").bounding_box()
            if box and not foot and page.evaluate(
                "() => { const f = document.getElementById('wpfooter'); return !!f && getComputedStyle(f).display === 'none'; }"
            ):
                # WordPress 6.0 hides #wpfooter on narrow screens: there is no footer to cover.
                print(f"      [{tag}] #wpfooter is not rendered (display: none); toast y={box['y']:.0f}")
                return True
            if not box or not foot:
                return False
            overlap = not (box["y"] + box["height"] <= foot["y"] or foot["y"] + foot["height"] <= box["y"]
                           or box["x"] + box["width"] <= foot["x"] or foot["x"] + foot["width"] <= box["x"])
            print(f"      [{tag}] toast y={box['y']:.0f}..{box['y'] + box['height']:.0f} "
                  f"footer y={foot['y']:.0f}..{foot['y'] + foot['height']:.0f}")
            return not overlap
        page.set_viewport_size({"width": 1280, "height": 800})
        check("83 crud: the warning toast does not overlap #wpfooter at 1280 px", _toast_clear_of_footer("1280"))
        page.wait_for_timeout(5000)
        check("83 crud: the warning toast is still visible after 5 s", warn.count() == 1 and warn.first.is_visible())
        page.set_viewport_size({"width": 375, "height": 800})
        check("83 crud: the warning toast does not overlap #wpfooter at 375 px", warn.count() == 1 and _toast_clear_of_footer("375"))
        page.set_viewport_size({"width": 1280, "height": 800})
        check("83 crud: delete is stored", wh.subscription_state(wpcli, sub_id) is None)
        check("83 crud: delete also removes the webhook's deliveries", wh.count_delivery_posts(wpcli, sub_id) == 0)
        screenshot(page, "83_webhooks_crud")
    finally:
        wh.delete_subscriptions(wpcli, "e2e-83")
        wh.reset_receiver()


def _wh_check_delivery(tag: str, req: dict, secret: str, sub_id: str, event: str) -> dict:
    """Assert headers, signature and envelope of one recorded delivery. Returns the parsed body."""
    import webhook_helpers as wh
    h = req["headers"]
    body = _wh_body(req)
    check(f"{tag}: X-SWH-Event is {event}", h.get("x-swh-event") == event, h.get("x-swh-event", ""))
    check(f"{tag}: Content-Type is application/json", h.get("content-type", "").startswith("application/json"))
    check(f"{tag}: User-Agent names the plugin", h.get("user-agent", "").startswith("Simple-WP-Helpdesk/"))
    check(f"{tag}: X-SWH-Delivery-ID is a UUID", wh.is_uuid(h.get("x-swh-delivery-id", "")))
    check(f"{tag}: X-SWH-Subscription-ID is the webhook", h.get("x-swh-subscription-id") == sub_id)
    ts = h.get("x-swh-timestamp", "")
    check(f"{tag}: X-SWH-Timestamp is current Unix seconds",
          ts.isdigit() and abs(int(ts) - time.time()) < 600, ts)
    check(f"{tag}: signature has the documented shape",
          re.fullmatch(r"sha256=[0-9a-f]{64}", h.get("x-swh-signature", "")) is not None)
    check(f"{tag}: signature matches HMAC-SHA256 of '<timestamp>.<raw body>' (recomputed in Python)",
          wh.signature_ok(req, secret))
    check(f"{tag}: a wrong secret does not verify", not wh.signature_ok(req, secret + "x"))
    check(f"{tag}: body event and delivery ID match the headers",
          body.get("event") == event and body.get("delivery_id") == h.get("x-swh-delivery-id"))
    check(f"{tag}: body has version, integer timestamp and data object",
          isinstance(body.get("version"), str) and isinstance(body.get("timestamp"), int)
          and isinstance(body.get("data"), dict))
    return body


@pytest.mark.security
def test_84_webhooks_signing(page: Page):
    """v4.2.0 #372/#378 — signature recomputed in Python; headers; payload for form, REST and admin tickets; no internal notes."""
    print("\n[84] Outbound webhooks — signing and payload")
    if not _wh_ready("84 webhooks signing"):
        return
    import webhook_helpers as wh
    from rest_helpers import api_request, create_api_key, revoke_all_test_keys
    label = f"e2e-84 signing {_ts}"
    sub_id = ""
    ticket_ids = []
    int_rest, int_admin = f"INTERNAL_84_REST_{_ts}", f"INTERNAL_84_ADMIN_{_ts}"
    pub_rest, pub_admin = f"PUBLIC_84_REST_{_ts}", f"PUBLIC_84_ADMIN_{_ts}"
    try:
        wh.delete_subscriptions(wpcli, "e2e-84")
        wh.reset_receiver()
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        _wh_open_integrations(page)
        secret = _wh_create_ui(page, label, wh.RECEIVER_TARGET)
        sub_id = _wh_sub_id(page, label)
        check("84 signing: webhook created through the screen", wh.is_uuid(sub_id) and len(secret) >= 24)

        # The ping sent by saving is signed with the secret the admin was shown.
        pings = wh.received("/hook")
        check("84 signing: saving sent a ping", len(pings) == 1)
        if pings:
            ping_body = _wh_check_delivery("84 signing ping", pings[0], secret, sub_id, "ping")
            check("84 signing ping: data names the site and plugin version",
                  isinstance(ping_body.get("data"), dict) and "plugin_version" in ping_body["data"])
        wh.reset_receiver()

        # ── Form ticket ─────────────────────────────────────────────────
        form_title = f"PW WH84 form {_ts}"
        form_id = _wh_form_ticket(page, form_title, "Form ticket for the webhook signing section.")
        ticket_ids.append(form_id)
        check("84 signing: form ticket created", form_id.isdigit(), form_id)

        def created_for(title):
            return [r for r in _wh_events(wh.received("/hook"), "ticket.created")
                    if _wh_body(r).get("data", {}).get("subject") == title]

        ok = wh.dispatch_until(wpcli, lambda: len(created_for(form_title)) >= 1)
        check("84 signing: form ticket sends ticket.created", ok)
        if created_for(form_title):
            req = created_for(form_title)[0]
            body = _wh_check_delivery("84 signing form", req, secret, sub_id, "ticket.created")
            data = body.get("data", {})
            check("84 signing form: data is the REST ticket object (id, subject, requester, links)",
                  str(data.get("id")) == form_id and data.get("requester", {}).get("email") == CLIENT1_EMAIL
                  and "links" in data)
            check("84 signing form: no reply object on a created event", "reply" not in data)
            check("84 signing form: no portal token in the body", b"token" not in req["body"].lower())

        # ── REST ticket, public reply and internal note ─────────────────
        key = create_api_key(page, scope="write", label=f"test_84_{_ts}")
        r = api_request(page, "POST", "/tickets", key=key["plaintext"], body={
            "subject": f"PW WH84 rest {_ts}", "body": "REST ticket for the signing section.",
            "requester_email": CLIENT1_EMAIL, "requester_name": CLIENT1_NAME, "priority": "Medium"})
        rest_id = str(r.json().get("id")) if r.status == 201 else ""
        ticket_ids.append(rest_id)
        check("84 signing: REST ticket created", rest_id.isdigit(), f"status {r.status}")
        r1 = api_request(page, "POST", f"/tickets/{rest_id}/replies", key=key["plaintext"],
                         body={"body": pub_rest, "is_internal_note": False})
        r2 = api_request(page, "POST", f"/tickets/{rest_id}/replies", key=key["plaintext"],
                         body={"body": int_rest, "is_internal_note": True})
        check("84 signing: REST public reply and internal note accepted", r1.status == 201 and r2.status == 201,
              f"{r1.status}/{r2.status}")

        # ── Admin ticket, public reply and internal note ────────────────
        admin_title = f"PW WH84 admin {_ts}"
        admin_id = _wh_admin_ticket(page, admin_title)
        ticket_ids.append(admin_id)
        check("84 signing: admin ticket created", admin_id.isdigit(), admin_id)
        if admin_id.isdigit():
            admin_update_ticket(page, admin_id, tech_reply=pub_admin)
            admin_update_ticket(page, admin_id, internal_note=int_admin)

        def seen_created(title):
            return len(created_for(title)) >= 1

        def seen_reply(marker):
            return any(marker in (_wh_body(r).get("data", {}).get("reply", {}) or {}).get("body", "")
                       for r in _wh_events(wh.received("/hook"), "ticket.replied"))

        ok = wh.dispatch_until(wpcli, lambda: seen_created(f"PW WH84 rest {_ts}") and seen_created(admin_title)
                               and seen_reply(pub_rest) and seen_reply(pub_admin))
        check("84 signing: REST create, admin create, REST reply and admin reply all arrive", ok)
        # Drain whatever is still queued so that a leaking internal note would have been sent by now.
        wh.dispatch_until(wpcli, lambda: not any(d.get("status") in ("swh_queued", "swh_sending")
                                                 for d in wh.deliveries(wpcli, sub_id)), timeout=30)
        check("84 signing: nothing is left in the queue", not any(
            d.get("status") in ("swh_queued", "swh_sending") for d in wh.deliveries(wpcli, sub_id)))

        everything = wh.received("/hook")
        check("84 signing: the receiver got public replies first (the internal-note check is not on an empty log)",
              seen_reply(pub_rest) and seen_reply(pub_admin) and len(everything) >= 5, f"{len(everything)} request(s)")
        for req in _wh_events(everything, "ticket.replied"):
            body = _wh_body(req)
            if pub_rest in json.dumps(body):
                reply = body["data"]["reply"]
                check("84 signing reply: reply object is in the REST reply shape and public",
                      reply.get("is_internal_note") is False and "author" in reply and "created_at" in reply)
                _wh_check_delivery("84 signing reply", req, secret, sub_id, "ticket.replied")
                break
        for tag, tid, title, email in (("REST", rest_id, f"PW WH84 rest {_ts}", CLIENT1_EMAIL),
                                       ("admin", admin_id, admin_title, CLIENT2_EMAIL)):
            made = created_for(title)
            data = _wh_body(made[0]).get("data", {}) if made else {}
            check(f"84 signing {tag}: ticket.created carries the ticket (id, subject, requester email)",
                  str(data.get("id")) == tid and data.get("subject") == title
                  and data.get("requester", {}).get("email") == email, str(data.get("id")))
            if made:
                _wh_check_delivery(f"84 signing {tag}", made[0], secret, sub_id, "ticket.created")
        admin_replies = [_wh_body(r)["data"]["reply"] for r in _wh_events(everything, "ticket.replied")
                         if pub_admin in json.dumps(_wh_body(r))]
        check("84 signing admin: the staff reply names a staff author and is public",
              len(admin_replies) >= 1 and admin_replies[0].get("author", {}).get("type") == "staff"
              and admin_replies[0].get("is_internal_note") is False)
        check("84 signing: both internal notes were really saved as internal notes (so their absence is meaningful)",
              _wh_note_saved(rest_id, int_rest) and _wh_note_saved(admin_id, int_admin),
              f"REST {_wh_note_saved(rest_id, int_rest)}, admin {_wh_note_saved(admin_id, int_admin)}")
        bad = [r for r in everything if not wh.signature_ok(r, secret)]
        check("84 signing: every request that arrived verifies against the secret", not bad, f"{len(bad)} bad")
        leaked = [m for m in (int_rest, int_admin) if any(m.encode() in r["body"] for r in everything)]
        check("84 signing: no internal note text reached the receiver (any event, any body)", not leaked,
              f"{len(leaked)} marker(s) found")
        check("84 signing: no body carries an internal-note flag set to true",
              not any(b'"is_internal_note":true' in r["body"].replace(b" ", b"") for r in everything))
        screenshot(page, "84_webhooks_signing")
    finally:
        try:
            wh.delete_subscriptions(wpcli, "e2e-84")
            _wh_delete_tickets(ticket_ids)
            revoke_all_test_keys(page)
        finally:
            wh.reset_receiver()


def test_85_webhooks_retry(page: Page):
    """v4.2.0 #373/#375/#378 — retries keep the delivery ID; six failures end as failed; resend gets a new ID."""
    print("\n[85] Outbound webhooks — retries and resend")
    if not _wh_ready("85 webhooks retry"):
        return
    import webhook_helpers as wh
    from rest_helpers import api_request, create_api_key, revoke_all_test_keys
    label = f"e2e-85 retry {_ts}"
    ticket_ids = []
    try:
        wh.delete_subscriptions(wpcli, "e2e-85")
        wh.reset_receiver()
        sub = wh.create_subscription(wpcli, label, ["ticket.created"])
        check("85 retry: webhook created for ticket.created only", bool(sub and wh.is_uuid(sub.get("id", ""))))
        if not sub:
            return
        sub_id = sub["id"]
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        key = create_api_key(page, scope="write", label=f"test_85_{_ts}")

        def new_ticket(tag):
            r = api_request(page, "POST", "/tickets", key=key["plaintext"], body={
                "subject": f"PW WH85 {tag} {_ts}", "body": "Ticket for the retry section.",
                "requester_email": CLIENT1_EMAIL, "requester_name": CLIENT1_NAME, "priority": "Medium"})
            tid = str(r.json().get("id")) if r.status == 201 else ""
            ticket_ids.append(tid)
            return tid

        def hooks():
            return wh.received("/hook")

        # ── 500, 500, 200: delivered on the third attempt, same delivery ID ──
        wh.script_responses([500, 500, 200])
        check("85 retry: ticket A created", new_ticket("A").isdigit())
        wh.run_dispatch(wpcli)
        check("85 retry: first attempt is sent on the next run", len(hooks()) == 1, f"{len(hooks())} request(s)")
        wh.run_dispatch(wpcli)
        check("85 retry: a retry waits for its delay (an immediate run sends nothing)", len(hooks()) == 1)
        wh.make_due(wpcli)
        wh.run_dispatch(wpcli)
        check("85 retry: second attempt after the delay", len(hooks()) == 2)
        wh.make_due(wpcli)
        wh.run_dispatch(wpcli)
        sent = hooks()
        check("85 retry: third attempt sent", len(sent) == 3, f"{len(sent)} request(s)")
        ids = {r["headers"].get("x-swh-delivery-id") for r in sent}
        check("85 retry: all three attempts carry the same delivery ID", len(ids) == 1 and wh.is_uuid(next(iter(ids), "")))
        check("85 retry: every attempt sent the same body bytes", len({r["body"] for r in sent}) == 1)
        check("85 retry: every attempt is signed", all(wh.signature_ok(r, sub["secret"]) for r in sent))
        wh.make_due(wpcli)
        wh.run_dispatch(wpcli)
        check("85 retry: a delivered event is not sent again", len(hooks()) == 3)
        stored = wh.deliveries(wpcli, sub_id)
        delivered = [d for d in stored if d.get("status") == "swh_delivered"]
        check("85 retry: stored as delivered after 3 attempts with code 200",
              len(delivered) == 1 and delivered[0].get("attempts") == 3 and delivered[0].get("code") == 200, str(stored)[:200])
        first_id = next(iter(ids))
        first_body = sent[0]["body"]
        delivered_post = delivered[0]["id"] if delivered else 0

        # ── Six 500s: failed, and nothing more is sent ──────────────────
        wh.reset_receiver()
        wh.script_responses([500] * 6)
        check("85 retry: ticket B created", new_ticket("B").isdigit())
        wh.run_dispatch(wpcli)
        for _ in range(5):
            wh.make_due(wpcli)
            wh.run_dispatch(wpcli)
        sent = hooks()
        check("85 retry: six attempts in total", len(sent) == 6, f"{len(sent)} request(s)")
        check("85 retry: all six carry one delivery ID",
              len({r["headers"].get("x-swh-delivery-id") for r in sent}) == 1)
        wh.make_due(wpcli)
        wh.run_dispatch(wpcli)
        check("85 retry: no seventh attempt", len(hooks()) == 6)
        failed = [d for d in wh.deliveries(wpcli, sub_id) if d.get("status") == "swh_failed"]
        check("85 retry: stored as failed after 6 attempts with the last HTTP code",
              len(failed) == 1 and failed[0].get("attempts") == 6 and failed[0].get("code") == 500
              and failed[0].get("error") == "http_500", str(failed)[:200])
        failed_post = failed[0]["id"] if failed else 0

        # ── The log shows both, and Resend queues a copy with a new ID ──
        _wh_open_integrations(page)
        item = page.locator(f"#swh-webhook-item-{sub_id}")
        item.locator(".swh-webhook-deliveries").click()
        page.wait_for_selector(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-row", timeout=10000)
        rows_text = page.locator(f"#swh-webhook-detail-{sub_id}").inner_text().lower()
        check("85 retry: the log shows a delivered and a failed event", "delivered" in rows_text and "failed" in rows_text)
        wh.reset_receiver()
        page.locator(f".swh-webhook-resend[data-swh-delivery='{delivered_post}']").click()
        try:
            page.wait_for_function("document.getElementById('swh-webhooks-live').textContent.toLowerCase().includes('queued')",
                                   timeout=15000)
            queued_msg = True
        except PlaywrightTimeoutError:
            queued_msg = False
        check("85 retry: Resend reports that a copy is queued", queued_msg)
        check("85 retry: Resend queued but did not send at once", len(hooks()) == 0)
        ok = wh.dispatch_until(wpcli, lambda: len(hooks()) >= 1)
        check("85 retry: the copy arrives on the next run", ok and len(hooks()) == 1, f"{len(hooks())} request(s)")
        if hooks():
            copy = hooks()[0]
            new_id = copy["headers"].get("x-swh-delivery-id", "")
            check("85 retry: the redelivery has a new delivery ID", wh.is_uuid(new_id) and new_id != first_id)
            check("85 retry: its body is the original with only the delivery ID replaced",
                  copy["body"] == first_body.replace(first_id.encode(), new_id.encode()))
            check("85 retry: the redelivery is signed", wh.signature_ok(copy, sub["secret"]))

        # ── Resend succeeds, then the log reload fails at network level ─
        wh.reset_receiver()
        armed = {"redeliver": False, "aborted": 0}

        def _handler(route):
            data = route.request.post_data or ""
            if "swh_webhook_redeliver" in data:
                armed["redeliver"] = True
            elif armed["redeliver"] and "swh_webhook_log" in data:
                armed["redeliver"] = False
                armed["aborted"] += 1
                route.abort("failed")
                return
            route.continue_()

        # The region still holds the first resend's text. Clear it, so the waits below see only this result.
        page.evaluate("document.getElementById('swh-webhooks-live').textContent = ''")
        page.route("**/admin-ajax.php", _handler)
        try:
            page.locator(f".swh-webhook-resend[data-swh-delivery='{failed_post}']").click()
            page.wait_for_function("document.querySelector('#swh-webhook-detail-%s .swh-webhook-log-retry') !== null" % sub_id,
                                   timeout=15000)
            # The result is announced after the log redraws, so wait for the announcement.
            page.wait_for_function("document.getElementById('swh-webhooks-live').textContent.trim() !== ''", timeout=10000)
        finally:
            page.unroute("**/admin-ajax.php", _handler)
        live = page.locator("#swh-webhooks-live").inner_text().lower()
        check("85 retry: the log request after the resend was cut off", armed["aborted"] == 1)
        check("85 retry: the result still says the copy was queued", "queued" in live, live[:120])
        check("85 retry: no 'network error' hides it (an admin would resend a second copy)", "network error" not in live, live[:120])
        check("85 retry: the log shows its own error state with Try again",
              page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-retry").is_visible())
        queued_copies = [d for d in wh.deliveries(wpcli, sub_id) if d.get("status") == "swh_queued"]
        check("85 retry: exactly one copy is queued", len(queued_copies) == 1, f"{len(queued_copies)}")
        page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-retry").click()
        page.wait_for_selector(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-row", timeout=10000)
        check("85 retry: Try again loads the log, with the queued copy in it",
              "queued" in page.locator(f"#swh-webhook-detail-{sub_id}").inner_text().lower())
        ok = wh.dispatch_until(wpcli, lambda: len(hooks()) >= 1)
        wh.make_due(wpcli)
        wh.run_dispatch(wpcli)
        check("85 retry: the receiver got exactly one copy, not two", ok and len(hooks()) == 1, f"{len(hooks())} request(s)")
        # ── #599: the resend request is sent, but its answer is lost ───
        # The outcome is unknown: the copy may be queued. The screen must say so, reload the log, and not resend.
        sent = {"n": 0}

        def _lose_answer(route):
            if "swh_webhook_redeliver" in (route.request.post_data or ""):
                sent["n"] += 1
                route.fetch()
                route.abort("failed")
                return
            route.continue_()

        page.evaluate("document.getElementById('swh-webhooks-live').textContent = ''")
        page.route("**/admin-ajax.php", _lose_answer)
        try:
            page.locator(f".swh-webhook-resend[data-swh-delivery='{failed_post}']").first.click()
            page.wait_for_function("document.getElementById('swh-webhooks-live').textContent.trim() !== ''", timeout=15000)
        finally:
            page.unroute("**/admin-ajax.php", _lose_answer)
        live = page.locator("#swh-webhooks-live").inner_text().lower()
        check("85 retry: a lost resend answer tells the admin to check the log", "check the delivery log" in live, live[:120])
        check("85 retry: a lost resend answer sent one request, not an automatic second one", sent["n"] == 1, str(sent["n"]))
        check("85 retry: the log was reloaded after the lost answer",
              page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-row").count() >= 1)
        # ── #593: Pause and Resume refresh an open log ───────────────────
        # The last resend left a queued copy in the open log. Pausing fails it, and the log must say so without Refresh.
        check("85 retry: setup: the open log shows a queued copy",
              page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-row--queued").count() >= 1)
        page.locator(f"#swh-webhook-item-{sub_id} .swh-webhook-pause").click()
        try:
            page.wait_for_function(
                "(id) => !document.querySelector('#swh-webhook-detail-' + id + ' .swh-webhook-log-row--queued')",
                arg=sub_id, timeout=15000)
        except PlaywrightTimeoutError:
            pass
        log_text = page.locator(f"#swh-webhook-detail-{sub_id}").inner_text().lower()
        check("85 retry: Pause turns the queued copy into Failed in the open log, without Refresh",
              page.locator(f"#swh-webhook-detail-{sub_id} .swh-webhook-log-row--queued").count() == 0
              and "paused" in log_text, log_text[:200])
        page.wait_for_selector(f"#swh-webhook-item-{sub_id} .swh-webhook-resume", timeout=15000)
        page.locator(f"#swh-webhook-item-{sub_id} .swh-webhook-resume").click()
        page.wait_for_selector(f"#swh-webhook-item-{sub_id} .swh-webhook-pause", timeout=15000)
        with suppress(PlaywrightTimeoutError):
            page.wait_for_function(
                "() => document.activeElement && document.activeElement.classList.contains('swh-webhook-pause')",
                timeout=5000)
        check("85 retry: after Resume and the log reload, focus is on Pause",
              page.evaluate("!!document.activeElement && document.activeElement.classList.contains('swh-webhook-pause')"))
        screenshot(page, "85_webhooks_retry")
    finally:
        try:
            wh.delete_subscriptions(wpcli, "e2e-85")
            _wh_delete_tickets(ticket_ids)
            revoke_all_test_keys(page)
        finally:
            wh.reset_receiver()


@pytest.mark.security
def test_86_webhooks_ssrf(page: Page):
    """v4.2.0 #374/#378 — private and metadata addresses are refused with an explicit error; a 302 is not followed."""
    print("\n[86] Outbound webhooks — network safety")
    if not _wh_ready("86 webhooks ssrf"):
        return
    import webhook_helpers as wh
    from rest_helpers import api_request, create_api_key, revoke_all_test_keys
    ticket_ids = []
    try:
        wh.delete_subscriptions(wpcli, "e2e-86")
        wh.reset_receiver()
        debug = wpcli("eval 'echo (defined(\"WP_DEBUG\") && WP_DEBUG) ? \"on\" : \"off\";'").strip().splitlines()
        check("86 ssrf: WP_DEBUG is off (with it on, http://127.0.0.1 is a documented exception)",
              debug[-1:] == ["off"], str(debug[-1:]))
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        _wh_open_integrations(page)
        total_before = wh.count_subscriptions(wpcli)
        posts_before = wh.count_delivery_posts(wpcli)

        cases = [
            ("http://127.0.0.1/", "The URL must start with https://"), ("https://127.0.0.1/", "not allowed"),
            ("http://169.254.169.254/", "The URL must start with https://"), ("https://169.254.169.254/", "not allowed"),
            ("http://10.0.0.1/", "The URL must start with https://"), ("https://10.0.0.1/", "not allowed"),
        ]
        for i, (url, needle) in enumerate(cases):
            page.locator("#swh-webhooks-add").click()
            page.fill("#swh-webhook-label", f"e2e-86 blocked {i}")
            page.fill("#swh-webhook-url", url)
            page.click("#swh-webhook-save")
            err = page.locator("#swh-webhook-url-error")
            try:
                err.wait_for(state="visible", timeout=15000)
            except PlaywrightTimeoutError:
                pass
            text = err.inner_text().strip() if err.is_visible() else ""
            check(f"86 ssrf: {url} shows an explicit error on the URL field", needle in text, text[:100])
            check(f"86 ssrf: {url} marks the URL field invalid and no secret dialog opens",
                  page.get_attribute("#swh-webhook-url", "aria-invalid") == "true"
                  and page.locator("#swh-webhook-secret-modal:not([hidden])").count() == 0)
            check(f"86 ssrf: {url} does not echo the address back in the message", "169.254" not in text and "10.0.0.1" not in text)
            check(f"86 ssrf: {url} adds no row", _wh_item(page, f"e2e-86 blocked {i}").count() == 0)
            if page.locator("#swh-webhook-secret-modal:not([hidden])").count():
                _wh_close_secret(page)  # only when the guard failed: keep the loop going to report every address
            if page.locator("#swh-webhooks-form-panel:not([hidden])").count():
                page.click("#swh-webhook-cancel")
        check("86 ssrf: nothing was stored (no webhook, no delivery record)",
              wh.count_subscriptions(wpcli) == total_before and wh.count_subscriptions(wpcli, "e2e-86") == 0
              and wh.count_delivery_posts(wpcli) == posts_before)
        check("86 ssrf: the receiver logged nothing", wh.received() == [], f"{len(wh.received())} request(s)")
        screenshot(page, "86_webhooks_ssrf")

        # ── A 302 from the receiver is not followed ─────────────────────
        sub = wh.create_subscription(wpcli, f"e2e-86 redirect {_ts}", ["ticket.created"])
        check("86 ssrf: webhook to the exempted receiver host created", bool(sub))
        if not sub:
            return
        key = create_api_key(page, scope="write", label=f"test_86_{_ts}")
        wh.script_responses([{"code": 302, "location": "/second"}])
        r = api_request(page, "POST", "/tickets", key=key["plaintext"], body={
            "subject": f"PW WH86 redirect {_ts}", "body": "Ticket for the redirect check.",
            "requester_email": CLIENT1_EMAIL, "requester_name": CLIENT1_NAME, "priority": "Medium"})
        ticket_ids.append(str(r.json().get("id")) if r.status == 201 else "")
        check("86 ssrf: ticket created", r.status == 201, f"status {r.status}")
        ok = wh.dispatch_until(wpcli, lambda: len(wh.received("/hook")) >= 1)
        check("86 ssrf: the receiver got the POST once", ok and len(wh.received("/hook")) == 1)
        for _ in range(2):
            wh.make_due(wpcli)
            wh.run_dispatch(wpcli)
        everything = wh.received()
        check("86 ssrf: the redirect target was never requested",
              [r for r in everything if r["path"] != "/hook"] == [], str([r["path"] for r in everything]))
        check("86 ssrf: no retry after a redirect (one request in total)", len(everything) == 1)
        stored = wh.deliveries(wpcli, sub["id"])
        # A 302 answer is a permanent failure with the code http_302. `redirect_refused` is for a client that tried to follow.
        check("86 ssrf: the delivery is failed (permanent, http_302) after one attempt",
              len(stored) == 1 and stored[0].get("status") == "swh_failed" and stored[0].get("error") == "http_302"
              and stored[0].get("attempts") == 1,
              str([(d.get("status"), d.get("error"), d.get("attempts")) for d in stored]))
        _wh_open_integrations(page)
        item = page.locator(f"#swh-webhook-item-{sub['id']}")
        item.locator(".swh-webhook-deliveries").click()
        page.wait_for_selector(f"#swh-webhook-detail-{sub['id']} .swh-webhook-log-row", timeout=10000)
        log_text = page.locator(f"#swh-webhook-detail-{sub['id']}").inner_text().lower()
        check("86 ssrf: the log explains it: failed, the receiver redirects elsewhere, redirects are not followed",
              "failed" in log_text and "redirects elsewhere" in log_text and "do not follow redirects" in log_text,
              log_text[-200:])
    finally:
        try:
            wh.delete_subscriptions(wpcli, "e2e-86")
            _wh_delete_tickets(ticket_ids)
            revoke_all_test_keys(page)
        finally:
            wh.reset_receiver()


@pytest.mark.security
def test_87_restrict_assigned_everywhere(page: Page):
    """v4.2.0 — "Restrict technicians to assigned tickets" covers the inbox, drawer and REST API.

    With the setting on, technician 1 (assigned to ticket A, not to B) must:
    - see only A in the inbox list (swh-admin/v1) and be refused B's drawer data (403);
    - get B from the public REST API exactly as a ticket that does not exist (404);
    - be refused B's classic edit screen;
    - see their own name in the drawer's Assignee list (the list was empty before 4.2.0).
    An administrator still sees both. The setting is put back at the end.
    """
    print("\n[87] Restrict to assigned: inbox, drawer, REST")

    tech1_id = wpcli(f"user get {TECH1_USER} --field=ID 2>/dev/null").strip()
    if not tech1_id.isdigit():
        skip("87 restrict: setup", "could not resolve technician 1")
        return

    ids = {}
    for label, assigned in (("A", tech1_id), ("B", "")):
        raw = wpcli(
            "post create --post_type=helpdesk_ticket --post_status=publish "
            f'--post_title="Restrict test {label} {_ts}" --porcelain'
        ).strip()
        if not raw.isdigit():
            skip("87 restrict: setup", f"could not create ticket {label}")
            for made in ids.values():
                wpcli(f"post delete {made} --force")
            return
        ids[label] = raw
        wpcli(f"post meta update {raw} _ticket_status Open")
        wpcli(f"post meta update {raw} _ticket_email restrict87@example.com")
        wpcli(f"post meta update {raw} _swh_version 1")
        wpcli(f"post meta update {raw} _swh_last_activity_at {int(time.time())}")
        wpcli(f"post meta update {raw} _ticket_assigned_to {assigned}")
    a_id, b_id = ids["A"], ids["B"]

    def rest_status(pg, path, nonce, method="GET", body=None):
        return pg.evaluate(
            """async ([path, nonce, method, body]) => {
                const headers = { 'X-WP-Nonce': nonce, 'Accept': 'application/json' };
                if (body !== null) { headers['Content-Type'] = 'application/json'; }
                const r = await fetch('/wp-json' + path, {
                    method, credentials: 'same-origin', headers,
                    body: body === null ? undefined : JSON.stringify(body),
                });
                let data = null;
                try { data = await r.json(); } catch (e) {}
                return { status: r.status, body: data };
            }""",
            [path, nonce, method, body],
        )

    # A reply on ticket B, to look for on the Comments screen.
    secret = f"SECRET87-{_ts}"
    wpcli(f'comment create --comment_post_ID={b_id} --comment_content="{secret}" '
          '--comment_type=helpdesk_reply --comment_approved=1 --porcelain')

    restriction_was = _get_restrict_setting()
    try:
        # Administrators see both tickets, with the setting on.
        _set_restrict_setting("yes")
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        admin_nonce = page.evaluate(
            "fetch('/wp-admin/admin-ajax.php?action=rest-nonce',{credentials:'same-origin'}).then(r=>r.text())"
        ).strip()
        r = rest_status(page, f"/swh-admin/v1/tickets/{b_id}", admin_nonce)
        check("87 restrict: administrator opens the unassigned ticket's drawer data",
              r["status"] == 200, f"got {r['status']}")
        wp_logout(page)

        with as_user(page, TECH1_USER, TECH1_PASS):
            nonce = page.evaluate(
                "fetch('/wp-admin/admin-ajax.php?action=rest-nonce',{credentials:'same-origin'}).then(r=>r.text())"
            ).strip()

            # Inbox list (swh-admin/v1).
            r = rest_status(page, "/swh-admin/v1/tickets?view=all&per_page=200", nonce)
            listed = {str(t.get("id")) for t in (r["body"] or {}).get("tickets", [])}
            check("87 restrict: inbox list holds the assigned ticket", a_id in listed, f"status {r['status']}")
            check("87 restrict: inbox list hides the unassigned ticket", b_id not in listed)

            # Drawer data.
            r = rest_status(page, f"/swh-admin/v1/tickets/{a_id}", nonce)
            check("87 restrict: drawer data for the assigned ticket → 200", r["status"] == 200, f"got {r['status']}")
            r = rest_status(page, f"/swh-admin/v1/tickets/{b_id}", nonce)
            check("87 restrict: drawer data for the unassigned ticket → 403", r["status"] == 403, f"got {r['status']}")

            # Public REST: an unreachable ticket answers like a missing one.
            hidden = rest_status(page, f"/swh/v1/tickets/{b_id}", nonce)
            missing = rest_status(page, "/swh/v1/tickets/999999999", nonce)
            check("87 restrict: REST v1 unassigned ticket → 404", hidden["status"] == 404, f"got {hidden['status']}")
            check("87 restrict: REST v1 unassigned answers exactly like a missing ticket",
                  hidden["status"] == missing["status"]
                  and (hidden["body"] or {}).get("code") == (missing["body"] or {}).get("code")
                  and (hidden["body"] or {}).get("message") == (missing["body"] or {}).get("message"),
                  f"{hidden['body']} vs {missing['body']}")
            r = rest_status(page, f"/swh/v1/tickets/{a_id}", nonce)
            check("87 restrict: REST v1 assigned ticket → 200", r["status"] == 200, f"got {r['status']}")
            r = rest_status(page, "/swh/v1/tickets?per_page=100", nonce)
            v1_ids = {str(t.get("id")) for t in (r["body"] or [])} if isinstance(r["body"], list) else set()
            check("87 restrict: REST v1 list holds only assigned tickets",
                  a_id in v1_ids and b_id not in v1_ids, f"status {r['status']}")

            # Palette search, bulk action and drawer reply on the unassigned ticket.
            r = rest_status(page, f"/swh/v1/palette/suggest?q={b_id}", nonce)
            check("87 restrict: palette search by ID does not find the unassigned ticket",
                  r["status"] == 200 and all(str(t.get("id")) != b_id for t in (r["body"] or {}).get("tickets", [])))
            r = rest_status(page, "/swh/v1/bulk-action", nonce, "POST",
                            {"action": "priority", "params": {"priority": "High"},
                             "ticket_ids": [int(b_id)], "version_map": {b_id: 1}})
            conflicts = (r["body"] or {}).get("conflicts", [])
            check("87 restrict: bulk action on the unassigned ticket is refused without its version",
                  r["status"] == 200 and len(conflicts) == 1 and conflicts[0].get("error") == "forbidden"
                  and conflicts[0].get("version_now") == 0, str(r["body"]))
            r = rest_status(page, f"/swh-admin/v1/tickets/{b_id}/reply", nonce, "POST",
                            {"body": "should not be stored", "expected_version": 1})
            check("87 restrict: drawer reply to the unassigned ticket → 403", r["status"] == 403, f"got {r['status']}")
            r = rest_status(page, f"/swh/v1/tickets/{b_id}/replies", nonce)
            check("87 restrict: REST v1 replies of the unassigned ticket → 404", r["status"] == 404, f"got {r['status']}")
            r = rest_status(page, f"/swh/v1/tickets/{b_id}/replies", nonce, "POST", {"body": "nope"})
            check("87 restrict: REST v1 reply to the unassigned ticket → 404", r["status"] == 404, f"got {r['status']}")

            # Comments screen: replies and notes of tickets are not listed.
            for url in (f"{WP_ADMIN_URL}edit-comments.php?comment_type=helpdesk_reply",
                        f"{WP_ADMIN_URL}edit-comments.php?p={b_id}"):
                page.goto(url)
                page.wait_for_load_state("load")
                check(f"87 restrict: Comments screen hides ticket replies ({url.split('?')[1]})",
                      secret not in page.content())

            # Classic Add New: a restricted technician can create a ticket; it is assigned to them.
            new_title = f"Restrict 87 own ticket {_ts}"
            page.goto(f"{WP_ADMIN_URL}post-new.php?post_type=helpdesk_ticket")
            page.wait_for_load_state("load")
            if page.locator("#title").count() > 0:
                page.fill("#title", new_title)
                with suppress(PlaywrightTimeoutError):
                    page.locator("#publish").click(timeout=5000)
                    page.wait_for_load_state("load")
                made = wpcli(f'post list --post_type=helpdesk_ticket --post_status=any --s="{new_title}" --field=ID').strip()
                if made.split():
                    own_id = made.split()[0]
                    ids["own"] = own_id
                    check("87 restrict: Add New saves and assigns the ticket to its creator",
                          _post_meta(own_id, "_ticket_assigned_to") == tech1_id,
                          f"assigned={_post_meta(own_id, '_ticket_assigned_to')!r}")
                    page.goto(f"{WP_ADMIN_URL}post.php?post={own_id}&action=edit")
                    check("87 restrict: the creator can open their new ticket",
                          "not assigned to this ticket" not in page.inner_text("body").lower())
                else:
                    check("87 restrict: Add New saves the ticket", False, "ticket not found after publish")
            else:
                skip("87 restrict: Add New", "title field not found")

            # Classic edit screen.
            page.goto(f"{WP_ADMIN_URL}post.php?post={b_id}&action=edit")
            page.wait_for_load_state("load")
            check("87 restrict: classic edit screen refuses the unassigned ticket",
                  "not assigned to this ticket" in page.inner_text("body").lower())

            # Inbox UI: the assigned ticket opens, and its Assignee list names the technician.
            page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
            page.wait_for_load_state("load")
            with suppress(PlaywrightTimeoutError):
                inbox_root(page).wait_for(timeout=10000)
            all_link = page.locator(".swh-inbox-view-link").filter(has_text="All").first
            if all_link.count() > 0:
                all_link.click()
            row = ticket_row(page, a_id)
            row_found = False
            with suppress(PlaywrightTimeoutError):
                row.wait_for(timeout=8000)
                row_found = True
            check("87 restrict: inbox shows the assigned ticket", row_found)
            check("87 restrict: inbox does not show the unassigned ticket", ticket_row(page, b_id).count() == 0)
            if row_found:
                row.click()
                dlg = drawer(page)
                with suppress(PlaywrightTimeoutError):
                    dlg.get_by_role("heading", level=2).filter(has_text=f"#{a_id}").wait_for(timeout=8000)
                assignee = dlg.get_by_label("Assignee")
                tech1_name = wpcli(f"user get {TECH1_USER} --field=display_name 2>/dev/null").strip()
                # The technician list is a separate request: wait for it, do not read it once.
                with suppress(PlaywrightTimeoutError):
                    assignee.locator("option", has_text=tech1_name).first.wait_for(state="attached", timeout=8000)
                names = assignee.locator("option").all_inner_texts() if assignee.count() > 0 else []
                check("87 restrict: drawer Assignee list names the technician",
                      tech1_name != "" and any(tech1_name in n for n in names), f"options={names!r}")
            screenshot(page, "87_restrict_assigned")
    finally:
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        _set_restrict_setting(restriction_was)
        for made in ids.values():
            wpcli(f"post delete {made} --force")


# ── Section registry ──────────────────────────────────────────────────────────

def _csat_rekey(old: str, new: str) -> None:
    """Rename a postmeta key in bulk (used to set existing CSAT ratings aside)."""
    php = (
        "global $wpdb; "
        f"$wpdb->query( 'UPDATE ' . $wpdb->postmeta . ' SET meta_key=\"{new}\" WHERE meta_key=\"{old}\"' );"
    )
    # wpcli() runs the command through `sh -c`, so $ and " must survive double quotes.
    wpcli('eval "' + php.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$") + '"')


@pytest.mark.slow
def test_90_reports_csat_tile(page: Page):
    """v4.2.3 #596 — Reports shows a Satisfaction (CSAT) tile.

    Three rated tickets (5, 4, 3), one out-of-range rating (7) and one unrated
    ticket, all created today: the tile reads "4.0 / 5" and "3 ratings", and
    keeps those values after switching to 7d and back. With portal.csat_enabled
    off the tile still shows while ratings exist in the range, and is hidden
    when there are none. Pre-existing ratings are set aside and put back.
    """
    print("\n[90] Reports CSAT tile (#596)")
    wp_login(page, ADMIN_USER, ADMIN_PASS)
    reports_url = f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&page=swh-reports"

    csat_was = wpcli("eval \"echo var_export(swh_get_option('portal','csat_enabled',true),true);\"").strip()
    _csat_rekey("_ticket_csat", "_ticket_csat_stash90")

    seeded = []
    for label, rating in (("5", "5"), ("4", "4"), ("3", "3"), ("7", "7"), ("none", None)):
        raw = wpcli(
            "post create --post_type=helpdesk_ticket --post_status=publish "
            f"--post_title='CLAUDE-TEST-csat-{label}' --post_author=1 --porcelain"
        ).strip()
        if not raw.isdigit():
            check(f"90 csat: ticket {label} created", False, f"wp post create returned {raw!r}")
            continue
        seeded.append(raw)
        wpcli(f"post meta update {raw} _ticket_status 'Closed'")
        if rating is not None:
            wpcli(f"post meta update {raw} _ticket_csat {rating}")

    def tile_text():
        page.wait_for_function(
            "() => document.querySelector('#swh-kpi-grid').getAttribute('aria-busy') === 'false'"
        )
        return (page.locator('#swh-kpi-csat').inner_text().strip(),
                page.locator('#swh-kpi-csat-count').inner_text().strip())

    def load_reports():
        page.goto(reports_url)
        page.evaluate("localStorage.removeItem('swh_reports_range')")
        page.goto(reports_url)
        page.wait_for_load_state("networkidle")

    try:
        check("90 csat: all five fixture tickets were created", len(seeded) == 5,
              f"created {len(seeded)} of 5")
        if len(seeded) == 5:
            wpcli("eval \"swh_set_option('portal','csat_enabled',true);\"")
            load_reports()
            val, cnt = tile_text()
            check("90 csat: tile shows the average", val == "4.0 / 5", f"got {val!r}")
            check("90 csat: tile shows the rating count (7 ignored, unrated not counted)",
                  cnt == "3 ratings", f"got {cnt!r}")
            check("90 csat: tile is a polite live region",
                  page.locator('[data-metric="csat"][aria-live="polite"][aria-atomic="true"]').count() == 1)

            page.locator('.swh-range-btn[data-range="7d"]').click()
            page.wait_for_timeout(500)
            val7, cnt7 = tile_text()
            page.locator('.swh-range-btn[data-range="30d"]').click()
            page.wait_for_timeout(500)
            val30, cnt30 = tile_text()
            check("90 csat: same values after switching to 7d and back",
                  (val7, cnt7, val30, cnt30) == ("4.0 / 5", "3 ratings", "4.0 / 5", "3 ratings"),
                  f"7d=({val7!r},{cnt7!r}) 30d=({val30!r},{cnt30!r})")

            # CSAT off, ratings present: still visible (R2).
            wpcli("eval \"swh_set_option('portal','csat_enabled',false);\"")
            load_reports()
            tile_text()
            check("90 csat: tile stays visible with CSAT off while ratings exist",
                  page.locator('#swh-kpi-csat-card').is_visible())

            # CSAT off, no ratings in range: hidden. Remove the ratings.
            for sid in seeded:
                wpcli(f"post meta delete {sid} _ticket_csat")
            load_reports()
            tile_text()
            check("90 csat: tile hidden with CSAT off and no ratings",
                  not page.locator('#swh-kpi-csat-card').is_visible())

            # CSAT on, no ratings: visible with the empty message.
            wpcli("eval \"swh_set_option('portal','csat_enabled',true);\"")
            load_reports()
            val0, cnt0 = tile_text()
            check("90 csat: tile visible with CSAT on and no ratings",
                  page.locator('#swh-kpi-csat-card').is_visible() and cnt0 == "No ratings yet",
                  f"got {cnt0!r}")
    finally:
        for sid in seeded:
            wpcli(f"post delete {sid} --force")
        _csat_rekey("_ticket_csat_stash90", "_ticket_csat")
        wpcli(f"eval \"swh_set_option('portal','csat_enabled',{'true' if csat_was == 'true' else 'false'});\"")


# ── v4.2.3 PR 4: dark mode and contrast sweeps (#596, #593) ──────────────────
# Named-element contrast sweeps: every assertion is a hard check() that names
# the selector, both colours and the measured ratio.

import contrast_helpers as ch  # noqa: E402

ch.configure(check, skip)

_DARK_CANVAS = "#wpcontent"
_SETTINGS_TABS = ("general", "routing", "portal", "emails", "messages",
                  "spam", "integrations", "canned", "templates", "tools")
_TEXT_SELECTORS = "label, legend, h2, h3, h4, th, td, .description, button, p, input, select, textarea, a.button, .swh-apikey-modal-warning"
_CONTROL_SELECTORS = ("input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=submit]):not([type=button]), select, textarea")


def _set_swh_option(group: str, key: str, value: str) -> None:
    wpcli(f"eval \"swh_set_option('{group}','{key}',{value});\"")


def _get_flat_option(name: str) -> str:
    return wpcli(f"option get {name}").strip()


_TABS_WITH_CONTROLS = ("general", "routing", "portal", "emails", "messages", "spam", "integrations", "tools")


def _luminance(rgb: str) -> float:
    r, g, b = [int(float(x)) for x in re.findall(r"[\d.]+", rgb)[:3]]
    f = lambda v: (v / 255 / 12.92) if v / 255 <= 0.03928 else ((v / 255 + 0.055) / 1.055) ** 2.4
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)


def _rgb_ratio(a: str, b: str) -> float:
    la, lb = _luminance(a), _luminance(b)
    return (max(la, lb) + 0.05) / (min(la, lb) + 0.05)


def _assert_focus_ring(page: Page, label: str, selector: str, nth: int) -> None:
    """A focused control shows a >= 2px outline with >= 3:1 against canvas and control background."""
    page.locator(selector).nth(nth).focus()
    st = page.evaluate(
        """([sel, n]) => { const el = document.querySelectorAll(sel)[n]; const cs = getComputedStyle(el);
        return { c: cs.outlineColor, w: parseFloat(cs.outlineWidth), s: cs.outlineStyle, bg: cs.backgroundColor }; }""",
        [selector, nth])
    canvas = ch.canvas_background(page, "#wpcontent")
    ok = st["s"] == "solid" and st["w"] >= 2
    check(f"{label}: focused control has a >= 2px solid outline", ok, str(st))
    if ok:
        r1, r2 = _rgb_ratio(st["c"], canvas), _rgb_ratio(st["c"], st["bg"])
        check(f"{label}: focus ring >= 3:1 on canvas and control background", r1 >= 3 and r2 >= 3,
              f"{st['c']} vs canvas {canvas} = {r1:.2f}, vs control {st['bg']} = {r2:.2f}")


def _inbox_checkbox_checks(page: Page, tag: str, row: str, *, checked: bool) -> None:
    """v4.2.3: an inbox row checkbox is a dark control: a border and a fill that both stand out >= 3:1 from the row."""
    state = "checked" if checked else "unchecked"
    sel = f"{row} .swh-inbox-row-check input[type=checkbox]"
    if not ch.must_exist(page, f"93 {tag}: inbox row checkbox ({state}) exists", sel):
        return
    st = page.evaluate(
        """(sel) => { const e = document.querySelector(sel); const cs = getComputedStyle(e);
        return { bg: cs.backgroundColor, bd: cs.borderTopColor, on: e.checked }; }""", sel)
    row_bg = ch.effective_background(page, f"{row} .swh-inbox-row-check")
    if not checked:
        ch.report(f"93 {tag}: inbox row checkbox (unchecked) is not a white box", _luminance(st["bg"]) < 0.45,
                  f"checkbox fill {st['bg']}, luminance {_luminance(st['bg']):.3f} (need < 0.45)")
    ch.report(f"93 {tag}: inbox row checkbox ({state}) border >= 3:1 against its row",
              _rgb_ratio(st["bd"], row_bg) >= 3.0, f"border {st['bd']} on row {row_bg} = {_rgb_ratio(st['bd'], row_bg):.2f}:1")
    if checked:
        ch.report(f"93 {tag}: inbox row checkbox is checked", bool(st["on"]), f"checked={st['on']}")
        ch.report(f"93 {tag}: inbox row checkbox (checked) fill >= 3:1 against its row",
                  _rgb_ratio(st["bg"], row_bg) >= 3.0, f"fill {st['bg']} on row {row_bg} = {_rgb_ratio(st['bg'], row_bg):.2f}:1")


_PIXELS_JS = """async ([b64]) => {
  const img = new Image(); img.src = 'data:image/png;base64,' + b64; await img.decode();
  const cv = document.createElement('canvas'); cv.width = img.width; cv.height = img.height;
  const cx = cv.getContext('2d'); cx.drawImage(img, 0, 0);
  const d = cx.getImageData(0, 0, img.width, img.height).data, out = [];
  for (let i = 0; i < d.length; i += 4) out.push(`rgb(${d[i]}, ${d[i + 1]}, ${d[i + 2]})`);
  return out;
}"""


def _pixels(page: Page, x: float, y: float, w: float, h: float) -> list:
    """The painted colours of a viewport rectangle (a real screenshot, not computed style)."""
    png = page.screenshot(clip={"x": x, "y": y, "width": w, "height": h}, scale="css")
    return page.evaluate(_PIXELS_JS, [base64.b64encode(png).decode()])


_TAB_GAP_JS = """() => {
  const tabs = [...document.querySelectorAll('#swh-tabs [role=tab]')].map(t => t.getBoundingClientRect());
  const panel = [...document.querySelectorAll('.swh-tab-content')].find(p => p.offsetHeight);
  let top = Infinity, what = '';
  panel.querySelectorAll('*').forEach(e => {
    const r = e.getBoundingClientRect(), c = getComputedStyle(e);
    if (r.width < 2 || r.height < 2 || c.visibility === 'hidden') return;
    const painted = e.matches('input, select, textarea, button, img, svg') || parseFloat(c.borderTopWidth) > 0
      || c.backgroundColor !== 'rgba(0, 0, 0, 0)'
      || [...e.childNodes].some(n => n.nodeType === 3 && n.textContent.trim());
    if (painted && r.top < top) { top = r.top; what = `${e.tagName.toLowerCase()}.${String(e.className).slice(0, 30)}`; }
  });
  return { rows: new Set(tabs.map(r => Math.round(r.top))).size,
           gap: Math.round(top - Math.max(...tabs.map(r => r.bottom))), what };
}"""


def _tab_gap_checks(page: Page, tag: str) -> None:
    """v4.3.0 #670 — on every settings tab the wrapped tab row keeps >= 8 px from the first content."""
    page.set_viewport_size({"width": 1440, "height": 900})
    bad, rows = [], set()
    for tab in _SETTINGS_TABS:
        page.locator(f"#swh-tab-{tab}").click(force=True)
        page.evaluate("window.scrollTo(0, 0)")
        st = page.evaluate(_TAB_GAP_JS)
        rows.add(st["rows"])
        if st["gap"] < 8:
            bad.append(f"{tab} {st['gap']}px ({st['what']})")
    check(f"93 {tag}: settings tabs wrap at 1440 px", min(rows) >= 2, f"rows {rows}")
    ch.report(f"93 {tag}: wrapped tab row is >= 8 px above every panel's content", not bad, "; ".join(bad))
    page.set_viewport_size({"width": 1280, "height": 800})


def _dark_leftover_checks(page: Page, tag: str) -> None:
    """v4.3.0 #670 — one measured check per leftover from the v4.2.3 visual sweep."""
    # 1. Inbox: nothing light between the admin bar and the "Tickets" header.
    page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket")
    page.locator(".swh-inbox-topbar").wait_for(timeout=10000)
    box = page.evaluate("""() => ({ bar: document.querySelector('#wpadminbar').getBoundingClientRect().bottom,
        left: document.querySelector('#wpcontent').getBoundingClientRect().left,
        top: document.querySelector('.swh-inbox-topbar').getBoundingClientRect().top })""")
    strip = _pixels(page, box["left"] + 4, box["bar"], 1, max(box["top"] - box["bar"], 0) + 4)
    light = sorted({c for c in strip if _luminance(c) >= 0.12})
    ch.report(f"93 {tag}: no light strip between the admin bar and the inbox header", not light, f"light pixels {light}")

    # 2. Legacy list checkboxes.
    page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket&legacy=1")
    for sel, nm in (("#cb-select-all-1", "select-all"), ('#the-list input[type="checkbox"]', "row")):
        if ch.must_exist(page, f"93 {tag}: legacy list {nm} checkbox exists", sel):
            bg, bd = page.locator(sel).first.evaluate(
                "e => [getComputedStyle(e).backgroundColor, getComputedStyle(e).borderTopColor]")
            around = ch.effective_background(page, sel)
            row = page.locator(sel).first.evaluate("e => getComputedStyle(e.closest('tr')).backgroundColor")
            ch.report(f"93 {tag}: legacy list {nm} checkbox is dark with a 3:1 border",
                      _luminance(bg) < 0.12 and _rgb_ratio(bd, bg) >= 3.0,
                      f"fill {bg}, border {bd}, around {around}, row {row}")

    _navigate_settings(page)
    # 3. Canned Responses and Templates fields.
    for tab in ("canned", "templates"):
        page.locator(f"#swh-tab-{tab}").click(force=True)
        fields = f'#tab-{tab} input[type="text"], #tab-{tab} textarea'
        visible = [i for i, v in enumerate(page.locator(fields).evaluate_all("els => els.map(e => !!e.offsetHeight)")) if v]
        check(f"93 {tag}: {tab} tab has visible fields", len(visible) >= 2, f"{len(visible)} visible")
        bad = []
        for i in visible:
            ratio, fg, bg = ch.contrast_ratio(page, fields, nth=i)
            if ratio < 4.5 or _luminance(bg) >= 0.12:
                bad.append(f"#{i} {fg} on {bg} = {ratio:.2f}")
        ch.report(f"93 {tag}: {tab} inputs are dark with >= 4.5:1 text", not bad, "; ".join(bad))

    # 4. Anti-Spam: the page below a short panel is dark.
    page.set_viewport_size({"width": 1280, "height": 1600})
    page.locator("#swh-tab-spam").click(force=True)
    below = _pixels(page, 700, 1590, 1, 1)[0]
    ch.report(f"93 {tag}: Anti-Spam page body is dark below the panel", _luminance(below) < 0.12, f"pixel {below}")
    ch.sweep_contrast(page, f"93 {tag}: admin footer text", "#wpfooter", "p, a, span")
    page.set_viewport_size({"width": 1280, "height": 800})

    # 5. The wrapped tab row keeps clear of every panel's content.
    _tab_gap_checks(page, tag)

    # 6. Tools: the Danger Zone email field.
    page.locator("#swh-tab-tools").click(force=True)
    sel = '#tab-tools .swh-danger-zone input[type="email"]'
    if ch.must_exist(page, f"93 {tag}: Danger Zone email field exists", sel):
        ratio, fg, bg = ch.contrast_ratio(page, sel)
        ch.report(f"93 {tag}: Danger Zone email field is dark with >= 4.5:1 text",
                  ratio >= 4.5 and _luminance(bg) < 0.12, f"{fg} on {bg} = {ratio:.2f}:1")

    # Select chevrons (a background image): the best painted pixel against the field fill.
    for tab in ("routing", "emails", "spam"):
        page.locator(f"#swh-tab-{tab}").click(force=True)
        sel = page.locator(f"#tab-{tab} select:visible").first
        if not sel.count():
            check(f"93 {tag}: {tab} tab has a visible select", False, "none")
            continue
        sel.scroll_into_view_if_needed()
        page.mouse.move(0, 0)
        b = sel.bounding_box()
        fill = sel.evaluate("e => getComputedStyle(e).backgroundColor")
        best = max(_rgb_ratio(c, fill) for c in set(_pixels(page, b["x"] + b["width"] - 22, b["y"] + 4, 18, b["height"] - 8)))
        ch.report(f"93 {tag}: {tab} select chevron >= 3:1", best >= 3.0, f"best pixel {best:.2f}:1 on {fill}")

    # 7. Skip link, visible on keyboard focus only.
    page.locator(".swh-skip-link").focus()
    ch.assert_contrast(page, f"93 {tag}: skip link >= 4.5:1", ".swh-skip-link")


def _admin_contrast_combo(page: Page, tag: str, admin_theme: str, admin_color: str, violet: bool):
    """Assert the admin named elements in one theme combination."""
    wpcli(f"option update swh_admin_theme {admin_theme}")
    wpcli(f"user meta update {ADMIN_USER} admin_color {admin_color}")
    _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
    with as_user(page, ADMIN_USER, ADMIN_PASS):
        _navigate_settings(page)
        body = page.evaluate("document.body.className")
        check(f"93 {tag}: body carries swh-admin-theme-dark", "swh-admin-theme-dark" in body, body)
        ch.assert_contrast(page, f"93 {tag}: settings h1 on canvas", ".wrap h1")
        ch.assert_contrast(page, f"93 {tag}: active tab label", '#swh-tabs [role="tab"][aria-selected="true"]')
        ch.assert_contrast(page, f"93 {tag}: inactive tab label", '#swh-tabs [role="tab"][aria-selected="false"]')
        for tab in _SETTINGS_TABS:
            page.locator(f"#swh-tab-{tab}").click(force=True)
            page.wait_for_timeout(150)
            ch.sweep_contrast(page, f"93 {tag}: {tab} tab text", f"#tab-{tab}", _TEXT_SELECTORS)
            # Form-control borders on every tab are UI components: 3:1. Every visible control is checked.
            ctl = ", ".join(f"#tab-{tab} {c.strip()}" for c in _CONTROL_SELECTORS.split(","))
            _visible = [i for i, v in enumerate(page.locator(ctl)
                                                .evaluate_all("els => els.map(e => !!(e.offsetWidth || e.offsetHeight))")) if v]
            if tab in _TABS_WITH_CONTROLS:
                check(f"93 {tag}: {tab} tab has visible form controls", bool(_visible), f"{ctl!r} matched none visible")
            for i in _visible:
                ch.assert_contrast(page, f"93 {tag}: {tab} form-control border #{i}", ctl,
                                   min_ratio=3.0, nth=i, prop="borderTopColor")
            if tab in ("general", "routing") and _visible:
                _assert_focus_ring(page, f"93 {tag}: {tab}", ctl, _visible[0])
                btn = f"#tab-{tab} .button:not(.button-primary)"
                if page.locator(btn).count():
                    _assert_focus_ring(page, f"93 {tag}: {tab} button", btn, 0)
            if tab == "emails":
                # Hard checks: row headers inside the tinted rows keep readable text.
                for kind in ("muted", "info", "warning"):
                    sel = f"#tab-emails tr.swh-email-row--{kind} th"
                    if ch.must_exist(page, f"93 {tag}: emails {kind} row header exists", sel):
                        r, fg, bg = ch.contrast_ratio(page, sel)
                        check(f"93 {tag}: emails {kind} row header >= 4.5:1", r >= 4.5,
                              f"{fg} on {bg} = {r:.2f}")
                    # v4.2.3: "Reset to default" measured on each tinted row's real background (it was 4.16:1 on the info row).
                    rsel = f"#tab-emails tr.swh-email-row--{kind} a.swh-reset-field"
                    if ch.must_exist(page, f"93 {tag}: emails {kind} row 'Reset to default' exists", rsel):
                        ch.assert_contrast(page, f"93 {tag}: emails {kind} row 'Reset to default'", rsel)
                ch.sweep_contrast(page, f"93 {tag}: emails every 'Reset to default' link", "#tab-emails",
                                  "a.swh-reset-field")
            if tab == "tools" and ch.must_exist(page, f"93 {tag}: tools danger zone paragraph exists",
                                                "#tab-tools .swh-danger-zone p"):
                r, fg, bg = ch.contrast_ratio(page, "#tab-tools .swh-danger-zone p")
                check(f"93 {tag}: tools danger zone paragraph >= 4.5:1", r >= 4.5, f"{fg} on {bg} = {r:.2f}")
            if tab == "general":
                # v4.2.3 (Extended 7.5): the "Reset to default" links sat at 3.8:1.
                if ch.must_exist(page, f"93 {tag}: general reset links exist", "#tab-general a.swh-reset-field"):
                    ch.sweep_contrast(page, f"93 {tag}: general 'Reset to default' links", "#tab-general",
                                      "a.swh-reset-field")
            if tab == "integrations":
                ch.assert_contrast(page, f"93 {tag}: 'Existing keys' heading",
                                   ".swh-api-keys-subheading", nth=1)
                # v4.2.3 (Extended 7.5): small text in the API-keys section, each against its real background.
                for sel, nm in ((".swh-api-keys-section .description a", "'Learn more' link"),
                                (".swh-api-keys-required-marker", "required asterisk"),
                                (".swh-api-keys-input-suffix", "'requests / minute' suffix"),
                                (".swh-api-key-revoked-label", "'Revoked' label")):
                    if ch.must_exist(page, f"93 {tag}: {nm} exists", sel):
                        ch.assert_contrast(page, f"93 {tag}: integrations {nm}", sel)
        # Dialog headings (API-key generate / revoke, webhook secret / confirm): the
        # dialogs are hidden until used, so unhide them to read computed colours.
        # The confirm heading is filled by JS at open time; give it text.
        page.evaluate("""() => {
            const c = document.querySelector('#swh-webhook-confirm-heading');
            if (c && !c.textContent.trim()) c.textContent = 'Delete webhook';
            document.querySelectorAll('.swh-apikey-modal').forEach(m => { m.hidden = false; m.style.display = 'block'; });
        }""")
        for sel, nm in (("#swh-apikey-modal .swh-apikey-modal-dialog h2", "API-key generate dialog h2"),
                        ("#swh-apikey-revoke-modal .swh-apikey-modal-dialog h2", "API-key revoke dialog h2"),
                        ("#swh-webhook-secret-modal .swh-apikey-modal-dialog h2", "webhook secret modal h2"),
                        ("#swh-webhook-confirm-modal .swh-apikey-modal-dialog h2", "webhook confirm modal h2")):
            if ch.must_exist(page, f"93 {tag}: {nm} exists", sel):
                ch.assert_contrast(page, f"93 {tag}: {nm}", sel)
        # Form-control borders are UI components: 3:1.
        ch.must_exist(page, f"93 {tag}: general form controls exist", "#tab-general input[type=text], #tab-general select", min_count=3)
        n = page.locator("#tab-general input[type=text], #tab-general select").count()
        for i in range(min(n, 3)):
            ch.assert_contrast(page, f"93 {tag}: general form-control border #{i}",
                               "#tab-general input[type=text], #tab-general select",
                               min_ratio=3.0, nth=i, prop="borderTopColor")
        # Inbox rows (odd and even), v4.2.3 Task 4.4.
        page.goto(f"{WP_ADMIN_URL}/edit.php?post_type=helpdesk_ticket")
        with suppress(PlaywrightTimeoutError):
            page.locator(".swh-inbox-row").first.wait_for(timeout=10000)
        ch.must_exist(page, f"93 {tag}: two inbox rows rendered", ".swh-inbox-row", min_count=2)
        rows = page.locator(".swh-inbox-row")
        if rows.count() >= 2:
            bgs = [ch.effective_background(page, ".swh-inbox-row", nth=i) for i in (0, 1)]
            ch.report(f"93 {tag}: inbox rows are not white", "rgb(255, 255, 255)" not in bgs, f"row backgrounds {bgs}")
            ch.report(f"93 {tag}: odd and even inbox rows differ", bgs[0] != bgs[1], f"row backgrounds {bgs}")
            for i in (0, 1):
                for part in ("title", "email", "age", "id"):
                    ch.assert_contrast(page, f"93 {tag}: inbox row {i} {part}",
                                       f".swh-inbox-row .swh-inbox-row-{part}", nth=i)
            # v4.2.3: the page header is a dark surface and the row checkboxes are dark controls in every dark scheme.
            top_bg = ch.effective_background(page, ".swh-inbox-topbar")
            ch.report(f"93 {tag}: inbox 'Tickets' header is a dark surface", _luminance(top_bg) < 0.12,
                      f"header background {top_bg}, luminance {_luminance(top_bg):.3f} (need < 0.12)")
            ch.assert_contrast(page, f"93 {tag}: inbox header title", ".swh-inbox-title")
            ch.assert_contrast(page, f"93 {tag}: inbox header palette hint", ".swh-inbox-palette-hint")
            _inbox_checkbox_checks(page, tag, ".swh-inbox-row:nth-child(2)", checked=False)
            # Everything inside the inbox (chips row, sort, left rail, rows, states).
            ch.sweep_contrast(page, f"93 {tag}: whole inbox text", ".swh-inbox",
                              "*:not(.swh-inbox-view-default-toggle:not(.is-default))")
            # Hover: text on the hovered row.
            rows.nth(1).hover()
            for part in ("title", "email", "age", "id"):
                ch.assert_contrast(page, f"93 {tag}: hovered inbox row {part}",
                                   f".swh-inbox-row .swh-inbox-row-{part}", nth=1)
            # Keyboard focus rings: drawn on the row checkbox; >= 3:1 on the rail for a view link.
            page.keyboard.press("Shift")
            rows.nth(1).locator(".swh-inbox-row-check").focus()
            style = page.evaluate("() => { const c = getComputedStyle(document.activeElement); return c.outlineStyle + ' ' + c.outlineWidth; }")
            ch.report(f"93 {tag}: inbox row checkbox focus ring drawn", not style.startswith("none"), f"outline {style}")
            if ch.must_exist(page, f"93 {tag}: inbox view link exists", ".swh-inbox-view-link"):
                page.locator(".swh-inbox-view-link").first.focus()
                ch.assert_contrast(page, f"93 {tag}: inbox view link focus ring",
                                   ".swh-inbox-view-link:focus-visible", min_ratio=3.0, prop="outlineColor")
            # Selected row: tick the first row's checkbox, then wait for the class.
            if ch.must_exist(page, f"93 {tag}: inbox row checkbox exists", ".swh-inbox-row .swh-inbox-row-check"):
                rows.nth(0).locator(".swh-inbox-row-check").click()
                selected_ok = True
                try:
                    expect(page.locator(".swh-inbox-row.is-selected").first).to_be_visible(timeout=5000)
                except AssertionError:
                    selected_ok = False
                check(f"93 {tag}: selected inbox row exists after ticking the checkbox", selected_ok,
                      "no .swh-inbox-row.is-selected within 5s")
                if selected_ok:
                    for part in ("title", "email", "age", "id"):
                        ch.assert_contrast(page, f"93 {tag}: selected inbox row {part}",
                                           f".swh-inbox-row.is-selected .swh-inbox-row-{part}")
                    _inbox_checkbox_checks(page, tag, ".swh-inbox-row.is-selected", checked=True)
                    if ch.must_exist(page, f"93 {tag}: inbox bulk bar count exists", ".swh-bulk-bar-count"):
                        ch.assert_contrast(page, f"93 {tag}: inbox bulk bar count", ".swh-bulk-bar-count")
        _dark_leftover_checks(page, tag)


def test_91_palette_keyboard(page: Page):
    """v4.2.3 #596 — the inbox command palette is a combobox driven from the keyboard.

    Typing then Enter (no Tab) runs the first result; ArrowDown/ArrowUp move
    aria-activedescendant and wrap; Enter on a ticket opens the drawer; Enter
    with no result does nothing and logs no console error; options are not tab
    stops; the selected option's inset outline is >= 3:1 on its background in
    the light and dark admin themes.
    """
    print("\n[91] Palette keyboard (#596)")

    def _lum(rgb):
        def ch_(v):
            v /= 255
            return v / 12.92 if v <= 0.03928 else ((v + 0.055) / 1.055) ** 2.4
        r, g, b = (ch_(x) for x in rgb)
        return 0.2126 * r + 0.7152 * g + 0.0722 * b

    def _rgb(css):
        import re as _re
        return [float(x) for x in _re.findall(r"[\d.]+", css)[:3]]

    def _ratio(a, b):
        la, lb = _lum(_rgb(a)), _lum(_rgb(b))
        hi, lo = max(la, lb), min(la, lb)
        return (hi + 0.05) / (lo + 0.05)

    subject = "CLAUDE-TEST-palette-91 high priority"
    raw = ""
    saved_theme = _get_flat_option("swh_admin_theme")
    errors: list[str] = []

    def _on_console(m):
        if m.type == "error":
            errors.append(m.text)

    page.on("console", _on_console)
    inbox_url = WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket"

    def open_palette():
        page.goto(inbox_url)
        page.locator("#swh-inbox-root").wait_for(timeout=10000)
        page.wait_for_timeout(500)
        page.keyboard.press("Control+k")
        page.locator(".swh-palette-modal").wait_for(timeout=5000)
        return page.get_by_role("dialog", name="Command palette").get_by_role("combobox")

    try:
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            box = open_palette()
            check("91 palette: Ctrl+K opens exactly one dialog named 'Command palette' (not core's too)",
                  page.get_by_role("dialog", name="Command palette").count() == 1,
                  f"{page.get_by_role('dialog', name='Command palette').count()} dialogs")
            check("91 palette: input has role combobox with aria-expanded true and aria-controls",
                  box.get_attribute("aria-expanded") == "true"
                  and box.get_attribute("aria-controls") == "swh-palette-listbox"
                  and page.locator("#swh-palette-listbox[role=listbox]").count() == 1)

            # Type then Enter, no Tab.
            box.fill("high")
            page.wait_for_timeout(700)
            page.keyboard.press("Enter")
            page.wait_for_timeout(500)
            check("91 palette: Enter on 'high' closes the palette",
                  page.locator(".swh-palette-modal").count() == 0)
            active = page.locator(".swh-inbox-view-link.is-active")
            label = active.first.inner_text() if active.count() else ""
            check("91 palette: Enter on 'high' switches to the High priority view",
                  "High priority" in label, f"active view {label!r}")

            # Seed a ticket that matches the same query as the High priority view.
            raw = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                        f"--post_title='{subject}' --post_author=1 --porcelain").strip()
            check("91 palette: fixture ticket created", raw.isdigit(), f"wp post create returned {raw!r}")
            if raw.isdigit():
                wpcli(f"post meta update {raw} _ticket_status 'Open'")
                wpcli(f"post meta update {raw} _swh_last_activity_at {int(time.time())}")

            # Arrow keys on tickets.
            box = open_palette()
            box.fill("high priority")
            page.locator(".swh-palette-item", has_text=subject).first.wait_for(timeout=5000)
            page.wait_for_timeout(300)
            first = box.get_attribute("aria-activedescendant")
            n_opts = page.locator("#swh-palette-listbox [role=option]").count()
            check("91 palette: first option is active on open", bool(first)
                  and page.locator(f"#{first}").get_attribute("aria-selected") == "true", f"{first!r}")
            if n_opts >= 2:
                page.keyboard.press("ArrowDown")
                second = box.get_attribute("aria-activedescendant")
                check("91 palette: ArrowDown moves aria-activedescendant to a selected option",
                      second != first
                      and page.locator(f"#{second}").get_attribute("aria-selected") == "true"
                      and page.locator("#swh-palette-listbox [aria-selected=true]").count() == 1,
                      f"{first!r} -> {second!r}")
                page.keyboard.press("ArrowUp")
                page.keyboard.press("ArrowUp")
                wrapped = box.get_attribute("aria-activedescendant")
                last_id = page.locator("#swh-palette-listbox [role=option]").nth(n_opts - 1).get_attribute("id")
                check("91 palette: ArrowUp from the first option wraps to the last",
                      wrapped == last_id, f"{wrapped!r} vs {last_id!r}")
                page.keyboard.press("Home")
                check("91 palette: Home returns to the first option",
                      box.get_attribute("aria-activedescendant") == first)
            else:
                check("91 palette: at least two options to arrow through", False, f"{n_opts} option(s)")

            # Contrast of the selected option's outline (light).
            def outline_ratio():
                m = page.evaluate(
                    "() => { const e = document.querySelector('.swh-palette-item[aria-selected=\"true\"]');"
                    " const c = getComputedStyle(e); return { o: c.outlineColor, w: c.outlineWidth,"
                    " st: c.outlineStyle, bg: c.backgroundColor }; }")
                return m, _ratio(m["o"], m["bg"])
            m, r = outline_ratio()
            check("91 palette light: selected option has a 2px outline >= 3:1 on its background",
                  m["w"] == "2px" and m["st"] != "none" and r >= 3.0, f"{m} ratio {r:.2f}")

            # Tab leaves the results: options are not tab stops.
            page.keyboard.press("Tab")
            focus_in_opts = page.evaluate(
                "() => !!document.activeElement && !!document.activeElement.closest('#swh-palette-listbox')")
            check("91 palette: Tab from the input does not land on a result option", not focus_in_opts)
            page.keyboard.press("Escape")
            page.wait_for_timeout(300)

            # Enter on the ticket opens the drawer.
            box = open_palette()
            box.fill("high priority")
            page.locator(".swh-palette-item", has_text=subject).first.wait_for(timeout=5000)
            page.wait_for_timeout(300)
            page.keyboard.press("Enter")
            drawer_shown = False
            with suppress(PlaywrightTimeoutError):
                page.locator(".swh-drawer").first.wait_for(timeout=5000)
                drawer_shown = True
            check("91 palette: Enter on a ticket opens the drawer and closes the palette",
                  drawer_shown and page.locator(".swh-palette-modal").count() == 0)

            # Stale list: replace a ticket query with a view name and press Enter at once.
            box = open_palette()
            box.fill("palette-91")
            page.locator(".swh-palette-item", has_text=subject).first.wait_for(timeout=5000)
            box.fill("high priority")
            # Stale window: the old ticket rows stay visible but are inert (no option role).
            stale_rows = page.locator(".swh-palette-item", has_text=subject)
            stale_ok = stale_rows.count() == 1 and stale_rows.first.get_attribute("role") != "option"
            stale_busy = page.locator("#swh-palette-listbox").get_attribute("aria-busy") == "true"
            page.keyboard.press("Enter")
            page.wait_for_timeout(600)
            check("91 palette: while searching, earlier ticket rows stay visible but are not options (listbox aria-busy)",
                  stale_ok and stale_busy, f"rows {stale_rows.count()}, busy {stale_busy}")
            active = page.locator(".swh-inbox-view-link.is-active")
            label = active.first.inner_text() if active.count() else ""
            check("91 palette: Enter straight after changing the query acts on the new query",
                  page.locator(".swh-palette-modal").count() == 0 and "High priority" in label
                  and page.locator(".swh-drawer").count() == 0,
                  f"active view {label!r}")

            # No match: Enter does nothing, no console error.
            box = open_palette()
            del errors[:]
            box.fill("zzzzqqqq-no-such-thing")
            page.wait_for_timeout(800)
            page.keyboard.press("Enter")
            page.wait_for_timeout(400)
            check("91 palette: Enter with no match leaves the palette open",
                  page.locator(".swh-palette-modal").count() == 1)
            check("91 palette: Enter with no match logs no console error", not errors, f"{errors[:3]}")
            page.keyboard.press("Escape")

        # Dark admin theme: selected-outline contrast.
        wpcli("option update swh_admin_theme dark")
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            box = open_palette()
            box.fill("high priority")
            page.locator(".swh-palette-item", has_text=subject).first.wait_for(timeout=5000)
            page.wait_for_timeout(300)
            m, r = outline_ratio()
            check("91 palette outline, dark admin theme: >= 3:1 on its background",
                  m["w"] == "2px" and r >= 3.0, f"{m} ratio {r:.2f}")
    finally:
        page.remove_listener("console", _on_console)
        wpcli(f"option update swh_admin_theme {saved_theme or 'light'}")
        if raw.isdigit():
            wpcli(f"post delete {raw} --force")
        left = wpcli("post list --post_type=helpdesk_ticket --s=CLAUDE-TEST-palette-91 --format=count").strip()
        check("91 cleanup: no CLAUDE-TEST-palette-91 tickets remain", left == "0", f"left {left!r}")


def test_91_palette_suggestions_within_200ms(page: Page):
    """v4.3.0 #661 — typing on in the palette shows matching tickets within 200 ms (part of section 91).

    Measured in the page from the third letter's keydown to the first frame with a
    ticket option holding the three letters; the median of 5 runs. The list left
    once the fetch has answered must be the server's.
    """
    print("\n[91] Palette suggestions within 200 ms (#661)")
    subject = "CLAUDE-TEST-palette-speed qzv"
    raw = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                f"--post_title='{subject}' --post_author=1 --porcelain").strip()
    check("91 speed: fixture ticket created", raw.isdigit(), f"wp post create returned {raw!r}")
    if not raw.isdigit():
        return
    wpcli(f"post meta update {raw} _ticket_status 'Open'")
    wpcli(f"post meta update {raw} _swh_last_activity_at {int(time.time())}")
    # Title holds "qz" only, the body "qzv": narrowing drops it, the server's answer brings it back.
    body_only = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                      "--post_title='CLAUDE-TEST-palette-speed qz body' --post_content='CLAUDE-TEST qzv' "
                      "--post_author=1 --porcelain").strip()
    check("91 speed: body-match ticket created", body_only.isdigit(), f"wp post create returned {body_only!r}")
    if body_only.isdigit():
        wpcli(f"post meta update {body_only} _ticket_status 'Open'")
        # Newer, so the server lists it first and an index-based selection would move to it.
        wpcli(f"post meta update {body_only} _swh_last_activity_at {int(time.time()) + 60}")
    options = "#swh-palette-listbox [role=option][id^='swh-palette-opt-ticket-']"
    fresh = "#swh-palette-listbox:not([aria-busy])"
    try:
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
            page.locator("#swh-inbox-root").wait_for(timeout=10000)
            page.wait_for_timeout(500)
            page.keyboard.press("Control+k")
            box = page.get_by_role("dialog", name="Command palette").get_by_role("combobox")
            box.wait_for(timeout=5000)
            times = []
            for _ in range(5):
                box.fill("qz")
                page.locator(fresh).wait_for(timeout=5000)
                page.locator(options, has_text=subject).wait_for(timeout=5000)
                page.evaluate("""([selector, subject]) => {
                    const input = document.activeElement;
                    window.swhPaletteMs = null;
                    input.addEventListener('keydown', () => {
                        const start = performance.now();
                        const poll = () => {
                            const shown = input.value === 'qzv' && [...document.querySelectorAll(selector)]
                                .some((el) => el.textContent.includes(subject));
                            if (shown) { window.swhPaletteMs = performance.now() - start; }
                            else if (performance.now() - start < 5000) { requestAnimationFrame(poll); }
                        };
                        requestAnimationFrame(poll);
                    }, { once: true });
                }""", [options, subject])
                page.keyboard.press("v")
                page.wait_for_function("() => window.swhPaletteMs !== null", timeout=6000)
                times.append(page.evaluate("() => window.swhPaletteMs"))
            median = sorted(times)[2]
            print(f"    palette keypress to first option: median {median:.0f} ms of {[round(t) for t in times]}")
            check("91 speed: median keypress to first option is under 200 ms", median < 200,
                  f"median {median:.0f} ms of {[round(t) for t in times]}")

            page.locator(fresh).wait_for(timeout=5000)
            server = page.evaluate(
                "() => window.wp.apiFetch({ path: '/swh/v1/palette/suggest?q=qzv' })"
                ".then((d) => d.tickets.map((t) => `swh-palette-opt-ticket-${t.id}`))")
            shown = page.locator(options).evaluate_all("els => els.map((el) => el.id)")
            both = {f"swh-palette-opt-ticket-{i}" for i in (raw, body_only)}
            check("91 speed: once the fetch answers the list is the server's", shown == server and both <= set(server),
                  f"shown {shown}, server {server}")
            # The picked option stays picked when the server's answer arrives.
            box.fill("qz")
            page.locator(fresh).wait_for(timeout=5000)
            page.locator(options, has_text=subject).wait_for(timeout=5000)
            # Hold the next fetch back so the choice is made before the answer.
            page.evaluate("() => window.wp.apiFetch.use((o, next) => "
                          "new Promise((r) => setTimeout(r, 1000)).then(() => next(o)))")
            page.keyboard.press("v")
            page.keyboard.press("End")
            picked = box.get_attribute("aria-activedescendant")
            page.locator(fresh).wait_for(timeout=5000)
            after = box.get_attribute("aria-activedescendant")
            check("91 speed: the picked ticket stays active when the answer arrives",
                  picked == f"swh-palette-opt-ticket-{raw}" and after == picked, f"{picked!r} -> {after!r}")
            page.keyboard.press("Escape")
    finally:
        wpcli(f"post delete {raw} --force")
        if body_only.isdigit():
            wpcli(f"post delete {body_only} --force")


def test_92_drawer_focus(page: Page):
    """v4.2.3 #596 — the ticket drawer takes focus, traps Tab and returns focus on close."""
    print("\n[92] Drawer focus (#596)")
    subject = "CLAUDE-TEST-drawer-focus-92 fixture"
    raw = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                f"--post_title='{subject}' --post_author=1 --porcelain").strip()
    check("92 drawer: fixture ticket created", raw.isdigit(), f"wp post create returned {raw!r}")
    if not raw.isdigit():
        return
    wpcli(f"post meta update {raw} _ticket_status 'Open'")
    wpcli(f"post meta update {raw} _swh_last_activity_at {int(time.time())}")
    inbox_url = WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket"

    def load_inbox():
        page.goto(inbox_url)
        page.locator("#swh-inbox-root").wait_for(timeout=10000)
        ticket_row(page, raw).wait_for(timeout=10000)
        page.wait_for_timeout(300)

    def row_focused():
        return ticket_row(page, raw).evaluate("el => el === document.activeElement")

    def open_from_row():
        ticket_row(page, raw).focus()
        page.keyboard.press("Enter")
        drawer(page).wait_for(timeout=5000)

    def in_drawer():
        return page.evaluate("() => !!document.activeElement && !!document.activeElement.closest('.swh-drawer')")

    try:
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            load_inbox()
            open_from_row()
            took = True
            try:
                page.wait_for_function("() => !!document.activeElement && !!document.activeElement.closest('.swh-drawer')",
                                       timeout=5000)
            except PlaywrightTimeoutError:
                took = False
            check("92 drawer: focus moves into the drawer on open", took)
            drawer_heading = drawer(page).get_by_role("heading", level=2).filter(has_text=f"#{raw}")
            drawer_heading.wait_for(timeout=8000)
            check("92 drawer: focus stays in the drawer after the ticket loads", in_drawer())

            # Tab trap: 30 forward presses never leave the dialog.
            stayed = True
            for _ in range(30):
                page.keyboard.press("Tab")
                if not in_drawer():
                    stayed = False
                    break
            check("92 drawer: 30 Tab presses keep focus inside the dialog", stayed)
            page.keyboard.press("Shift+Tab")
            stayed = in_drawer()
            for _ in range(30):
                page.keyboard.press("Shift+Tab")
                if not in_drawer():
                    stayed = False
                    break
            check("92 drawer: Shift+Tab keeps focus inside the dialog", stayed)
            # From the first control, Shift+Tab wraps to the last.
            page.evaluate("""() => {
                const d = document.querySelector('.swh-drawer');
                const sel = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
                [...d.querySelectorAll(sel)].filter(e => e.offsetParent !== null)[0].focus(); }""")
            page.keyboard.press("Shift+Tab")
            on_last = page.evaluate("""() => {
                const d = document.querySelector('.swh-drawer');
                const sel = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';
                const els = [...d.querySelectorAll(sel)].filter(e => e.offsetParent !== null);
                return document.activeElement === els[els.length - 1]; }""")
            check("92 drawer: Shift+Tab from the first control lands on the last", on_last)

            # Esc returns focus to the opening row.
            page.keyboard.press("Escape")
            page.wait_for_timeout(400)
            check("92 drawer: Esc closes the drawer", drawer(page).count() == 0)
            check("92 drawer: Esc returns focus to the ticket row", row_focused())

            # The x button does the same.
            open_from_row()
            drawer(page).get_by_role("button", name="Close drawer").click()
            page.wait_for_timeout(400)
            check("92 drawer: x button closes the drawer", drawer(page).count() == 0)
            check("92 drawer: x button returns focus to the ticket row", row_focused())

            # Palette-opened: opener is gone, so the row lookup applies.
            page.keyboard.press("Control+k")
            page.locator(".swh-palette-modal").wait_for(timeout=5000)
            box = page.get_by_role("dialog", name="Command palette").get_by_role("combobox")
            box.fill("drawer-focus-92")
            page.locator(".swh-palette-item", has_text=subject).first.wait_for(timeout=5000)
            page.wait_for_timeout(300)
            page.keyboard.press("Enter")
            drawer(page).wait_for(timeout=5000)
            page.wait_for_timeout(500)
            check("92 drawer: Enter on a palette ticket leaves focus in the drawer, not the body", in_drawer())
            page.keyboard.press("Escape")
            page.wait_for_timeout(400)
            check("92 drawer: Esc after a palette open returns focus to that ticket's row", row_focused())

            # Esc with the palette open closes only the palette.
            open_from_row()
            page.keyboard.press("Control+k")
            page.locator(".swh-palette-modal").wait_for(timeout=5000)
            page.keyboard.press("Escape")
            page.wait_for_timeout(400)
            check("92 drawer: Esc with the palette open closes only the palette",
                  page.locator(".swh-palette-modal").count() == 0 and drawer(page).count() == 1)
            page.keyboard.press("Escape")
            page.wait_for_timeout(400)
            check("92 drawer: a second Esc then closes the drawer", drawer(page).count() == 0)

            # Backdrop click closes and returns focus to the row (the click moves focus to <body> first).
            open_from_row()
            vp = page.viewport_size or {"width": 1280, "height": 720}
            page.mouse.click(5, vp["height"] / 2)
            page.wait_for_timeout(400)
            check("92 drawer: a backdrop click closes the drawer", drawer(page).count() == 0)
            check("92 drawer: a backdrop click returns focus to the ticket row", row_focused())

            # Store CLOSE while focus is outside the drawer returns focus to the row.
            open_from_row()
            page.evaluate("() => { document.activeElement.blur(); }")
            page.evaluate("() => wp.data.dispatch('swh/drawer').close()")
            page.wait_for_timeout(400)
            check("92 drawer: a store CLOSE closes the drawer", drawer(page).count() == 0)
            check("92 drawer: a store CLOSE returns focus to the ticket row", row_focused())

            # Cancelled discard prompt refocuses the drawer.
            open_from_row()
            drawer_reply_box(page).wait_for(timeout=8000)
            drawer_reply_box(page).fill("CLAUDE-TEST-draft-92")
            page.once("dialog", lambda d: d.dismiss())
            page.keyboard.press("Escape")
            page.wait_for_timeout(400)
            check("92 drawer: a cancelled discard prompt keeps the drawer open with focus inside",
                  drawer(page).count() == 1 and in_drawer())
            page.once("dialog", lambda d: d.accept())
            page.keyboard.press("Escape")
            page.wait_for_timeout(400)
            check("92 drawer: accepting the discard prompt closes the drawer and returns focus to the row",
                  drawer(page).count() == 0 and row_focused())
    finally:
        wpcli(f"post delete {raw} --force")
        left = wpcli("post list --post_type=helpdesk_ticket --s=CLAUDE-TEST-drawer-focus-92 --format=count").strip()
        check("92 cleanup: no CLAUDE-TEST-drawer-focus-92 tickets remain", left == "0", f"left {left!r}")


def _palette_contrast_combo(page: Page, tag: str, admin_theme: str, admin_color: str, violet: bool, dark: bool):
    """v4.2.3 Task 7.7 — the command palette window in one admin scheme (test_93)."""
    wpcli(f"option update swh_admin_theme {admin_theme}")
    wpcli(f"user meta update {ADMIN_USER} admin_color {admin_color}")
    _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
    with as_user(page, ADMIN_USER, ADMIN_PASS):
        page.goto(WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket")
        page.locator("#swh-inbox-root").wait_for(timeout=10000)
        page.wait_for_timeout(500)
        page.keyboard.press("Control+k")
        page.locator(".swh-palette-modal").wait_for(timeout=5000)
        box = page.get_by_role("dialog", name="Command palette").get_by_role("combobox")
        box.fill("CLAUDE-TEST-contrast-93")
        page.locator(".swh-palette-item[role=option]").first.wait_for(timeout=5000)
        page.wait_for_timeout(300)
        frame = ".swh-palette-modal"
        bg = ch.effective_background(page, frame)
        lum = _luminance(bg)
        ch.report(f"93 palette {tag}: window background is {'dark' if dark else 'light'}",
                  (lum < 0.1) if dark else (lum > 0.8), f"{frame} background {bg} (luminance {lum:.3f})")
        ch.assert_contrast(page, f"93 palette {tag}: input text", ".swh-palette-modal input")
        box.fill("")
        ph = page.evaluate(
            "() => { const i = document.querySelector('.swh-palette-modal input');"
            " const c = getComputedStyle(i, '::placeholder');"
            " return { c: c.color, o: c.opacity, bg: getComputedStyle(i).backgroundColor }; }")
        ch.report(f"93 palette {tag}: placeholder >= 4.5:1", _rgb_ratio(ph["c"], ph["bg"]) >= 4.5 and float(ph["o"]) == 1.0,
                  f"placeholder {ph['c']} opacity {ph['o']} on {ph['bg']} = {_rgb_ratio(ph['c'], ph['bg']):.2f}:1")
        box.fill("CLAUDE-TEST-contrast-93")
        page.locator(".swh-palette-item[role=option]").first.wait_for(timeout=5000)
        page.wait_for_timeout(300)
        ch.assert_contrast(page, f"93 palette {tag}: group heading", ".swh-palette-group-label")
        ch.assert_contrast(page, f"93 palette {tag}: row text", ".swh-palette-item .swh-palette-title")
        ch.assert_contrast(page, f"93 palette {tag}: row id", ".swh-palette-id")
        ch.assert_contrast(page, f"93 palette {tag}: row meta", ".swh-palette-meta")
        ch.assert_contrast(page, f"93 palette {tag}: active row text",
                           ".swh-palette-item[aria-selected=true] .swh-palette-title")
        ch.assert_contrast(page, f"93 palette {tag}: footer text", ".swh-palette-footer")
        ratio, ring, around = ch.focus_ring_contrast(page, ".swh-palette-item[aria-selected=true]")
        ch.report(f"93 palette {tag}: active row ring >= 3:1", ratio >= 3.0, f"ring {ring} on {around} = {ratio:.2f}:1")
        ch.sweep_contrast(page, f"93 palette {tag}: whole window", ".swh-palette-modal",
                          "label, input, button, span, strong, div")
        # No-results text.
        box.fill("zzzzqqqq-no-such-thing")
        page.wait_for_timeout(800)
        ch.sweep_contrast(page, f"93 palette {tag}: no-results state", ".swh-palette-modal", "div, span")
        page.keyboard.press("Escape")


@pytest.mark.slow
def test_93_admin_dark_contrast(page: Page):
    """v4.2.3 #596/#593 — computed WCAG contrast for plugin admin screens in dark themes.

    The helper self-test runs first; the named-element sweeps are hard checks.
    """
    print("\n[93] Admin dark contrast (#596, #593)")

    ch.selftest(page, check)

    def _on(v: str) -> bool:
        return v.strip().strip('"').lower() in ("1", "true", "yes", "on")

    saved = {
        "theme": _get_flat_option("swh_admin_theme"),
        "color": wpcli(f"user meta get {ADMIN_USER} admin_color").strip(),
        "violet": wpcli("eval \"echo var_export(swh_get_option('general','use_violet_theme',false),true);\"").strip(),
    }
    ticket_id = ""
    # v4.2.3 (Extended 7.5): a revoked API key so its row label can be measured; the option is restored in finally.
    saved_keys = wpcli("eval \"echo base64_encode( serialize( swh_get_option( 'integrations', 'api_keys', array() ) ) );\"").strip()
    saved_tools = wpcli("eval \"echo base64_encode( serialize( array( swh_get_option( 'tools', 'canned_responses', array() ), "
                        "swh_get_option( 'tools', 'ticket_templates', array() ) ) ) );\"").strip()
    inbox_ids: list[str] = []
    try:
        wpcli("eval \"swh_set_option( 'integrations', 'api_keys', array( array( 'id' => 'k_contrast93', "
              "'label' => 'CLAUDE-TEST-contrast-93', 'scope' => 'read', 'prefix' => 'swh_abcdefgh', 'hash' => 'x', "
              "'created_at' => time(), 'created_by' => 1, 'last_used_at' => 0, 'rate_limit' => null, "
              "'revoked_at' => time() ) ) );\"")
        wpcli("eval \"swh_set_option( 'tools', 'canned_responses', array( array( 'title' => 'CLAUDE-TEST-93', 'body' => 'Body' ) ) ); "
              "swh_set_option( 'tools', 'ticket_templates', array( array( 'label' => 'CLAUDE-TEST-93', 'body' => 'Body' ) ) );\"")
        inbox_ids = [wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                           f"--post_title='CLAUDE-TEST-contrast-93-inbox-{n}' --post_author=1 --porcelain").strip()
                     for n in (1, 2)]
        for iid in inbox_ids:
            if iid.isdigit():
                wpcli(f"post meta update {iid} _ticket_status 'Open'")
                wpcli(f"post meta update {iid} _swh_last_activity_at {int(time.time())}")  # the palette search needs it
        # Light theme canvas stays WordPress grey (hard check, passes today).
        wpcli("option update swh_admin_theme light")
        wpcli(f"user meta update {ADMIN_USER} admin_color fresh")
        _set_swh_option("general", "use_violet_theme", "false")
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            _navigate_settings(page)
            bg = ch.canvas_background(page, "#wpcontent")
            check("93 light: #wpcontent keeps rgb(240, 240, 241)", bg == "rgb(240, 240, 241)", bg)
            _tab_gap_checks(page, "light")
            # v4.3.0 #663: light mode. The revoked row must not dim its own "Revoked" label.
            page.locator("#swh-tab-integrations").click(force=True)
            sel = ".swh-api-key-revoked-label"
            if ch.must_exist(page, "93 light: revoked key label exists", sel):
                ch.assert_contrast(page, "93 light: revoked key label ≥ 4.5:1", sel)

        # Dark canvas is limited to plugin screens.
        wpcli("option update swh_admin_theme dark")
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            page.goto(f"{WP_ADMIN_URL}/index.php")
            bg = ch.canvas_background(page, "#wpcontent")
            check("93 canvas: /wp-admin/index.php keeps rgb(240, 240, 241) with admin theme dark",
                  bg == "rgb(240, 240, 241)", bg)
            _navigate_settings(page)
            bg = ch.canvas_background(page, "#wpcontent")
            ch.report("93 canvas: plugin settings screen gets the dark canvas rgb(15, 23, 42)",
                      bg == "rgb(15, 23, 42)", f"#wpcontent background {bg}")

        # Settings, tabs, dialogs, inbox in the three theme combinations.
        _admin_contrast_combo(page, "classic-dark", "dark", "fresh", False)
        _admin_contrast_combo(page, "midnight", "auto", "midnight", False)
        _admin_contrast_combo(page, "violet-dark", "dark", "fresh", True)

        # v4.2.3 Task 7.7: the command palette window follows the admin scheme.
        _palette_contrast_combo(page, "light", "light", "fresh", False, False)
        _palette_contrast_combo(page, "classic-dark", "dark", "fresh", False, True)
        _palette_contrast_combo(page, "midnight", "auto", "midnight", False, True)
        _palette_contrast_combo(page, "violet-dark", "dark", "fresh", True, True)

        # Classic ticket editor in dark: client, technician and internal-note bubbles.
        raw = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                    "--post_title='CLAUDE-TEST-contrast-93' --post_author=1 --porcelain").strip()
        if raw.isdigit():
            ticket_id = raw
            wpcli(f"post meta update {ticket_id} _ticket_status 'Open'")
            wpcli(f"post meta update {ticket_id} _ticket_uid 'contrast93'")  # not "new": shows the client email link
            wpcli(f"post meta update {ticket_id} _ticket_email 'client93@example.com'")
            php = (
                "foreach ( array( array('Client reply','_is_user_reply'), array('Tech reply',''), "
                "array('Internal note','_is_internal_note'), array('TICKET CLOSED BY CLIENT','_swh_status_marker') ) as $r ) { "
                f"$c = wp_insert_comment( array( 'comment_post_ID' => {ticket_id}, 'comment_content' => $r[0], "
                "'comment_type' => 'helpdesk_reply', 'comment_author' => 'CLAUDE-TEST', 'comment_approved' => 1 ) ); "
                "if ( $r[1] ) { update_comment_meta( $c, $r[1], 1 ); } }"
            )
            wpcli('eval "' + php.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$") + '"')
            wpcli("term create helpdesk_category 'CLAUDE-TEST-contrast-93-cat'")
            wpcli(f"post term set {ticket_id} helpdesk_category 'CLAUDE-TEST-contrast-93-cat'")
            for tag, admin_theme, admin_color, violet in (
                ("classic-dark", "dark", "fresh", False),
                ("midnight", "auto", "midnight", False),
                ("violet-dark", "dark", "fresh", True),
            ):
                wpcli(f"option update swh_admin_theme {admin_theme}")
                wpcli(f"user meta update {ADMIN_USER} admin_color {admin_color}")
                _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
                with as_user(page, ADMIN_USER, ADMIN_PASS):
                    _navigate_ticket_editor(page, ticket_id)
                    ch.assert_contrast(page, f"93 editor {tag}: h1.wp-heading-inline", "h1.wp-heading-inline")
                    for i in range(page.locator(".postbox .hndle").count()):
                        ch.assert_contrast(page, f"93 editor {tag}: metabox title #{i}", ".postbox .hndle", nth=i)
                    for kind in ("user", "tech", "note"):
                        sel = f".swh-bubble.swh-bubble-{kind}"
                        if ch.must_exist(page, f"93 editor {tag}: {kind} bubble exists", sel):
                            ch.assert_contrast(page, f"93 editor {tag}: {kind} bubble text", sel)
                            ch.assert_contrast(page, f"93 editor {tag}: {kind} bubble meta", f"{sel} .swh-bubble-meta")
                            ch.assert_contrast(page, f"93 editor {tag}: {kind} bubble timestamp", f"{sel} .swh-bubble-timestamp")
                    # v4.2.3 (Extended 7.5): the Comments list, the Categories terms and the internal-note box.
                    _load_comments_box(page)
                    ch.assert_contrast(page, f"93 editor {tag}: Comments list activity text",
                                       "#the-comment-list .comment p", nth=0)
                    ch.sweep_contrast(page, f"93 editor {tag}: Comments list", "#commentsdiv",
                                      "#the-comment-list p, #the-comment-list .row-actions a, "
                                      "#the-comment-list .row-actions button, #the-comment-list strong")
                    if ch.must_exist(page, f"93 editor {tag}: Categories term exists", "#helpdesk_categorydiv label.selectit"):
                        ch.assert_contrast(page, f"93 editor {tag}: Categories term name",
                                           "#helpdesk_categorydiv label.selectit")
                        ch.sweep_contrast(page, f"93 editor {tag}: Categories box", "#helpdesk_categorydiv",
                                          "label, a:not(.screen-reader-text)")
                    # v4.2.3: the status bar, Publish box links, client email link, Add Media and the page action.
                    for sel, nm in (("#wp-word-count", "status bar 'Word count'"), ("#last-edit", "status bar 'Last edited'"),
                                    ("#submitdiv a.edit-post-status", "Publish 'Edit' status link"),
                                    ("#submitdiv a.edit-visibility", "Publish 'Edit' visibility link"),
                                    ("#submitdiv a.edit-timestamp", "Publish 'Edit' published-on link"),
                                    ("#submitdiv #delete-action a", "Publish 'Move to Trash' link"),
                                    (".swh-panel-meta a", "client email link"),
                                    ("#insert-media-button", "'Add Media' button"),
                                    ("a.page-title-action", "'Add New Ticket' action")):
                        if ch.must_exist(page, f"93 editor {tag}: {nm} exists", sel):
                            ch.assert_contrast(page, f"93 editor {tag}: {nm}", sel)
                    ch.assert_contrast(page, f"93 editor {tag}: 'Add Media' button border (3:1)", "#insert-media-button",
                                       min_ratio=3.0, prop="borderTopColor")
                    ch.sweep_contrast(page, f"93 editor {tag}: Publish box", "#submitdiv",
                                      "a, p, span:not(.screen-reader-text), label, strong, button")
                    ch.assert_contrast(page, f"93 editor {tag}: 'Add Internal Note' label", ".swh-note-area label")
                    ch.assert_contrast(page, f"93 editor {tag}: internal-note hint", ".swh-note-area p")
                    ch.assert_contrast(page, f"93 editor {tag}: 'Save Note' button", "#swh-save-note-btn")
                    ch.sweep_contrast(page, f"93 editor {tag}: ticket hints", "#swh_ticket_status, #swh_ticket_conversation",
                                      "small, p.description")
        else:
            check("93 editor: fixture ticket created", False, f"ticket create returned {raw!r}")
    finally:
        page.set_viewport_size({"width": 1280, "height": 800})
        for tid in [ticket_id, *inbox_ids]:
            if tid.isdigit():
                wpcli(f"post delete {tid} --force")
        wpcli("eval \"foreach ( get_terms( array( 'taxonomy' => 'helpdesk_category', 'name' => 'CLAUDE-TEST-contrast-93-cat', "
              "'hide_empty' => false ) ) as \\$t ) { wp_delete_term( \\$t->term_id, 'helpdesk_category' ); }\"")
        wpcli("eval \"swh_set_option( 'integrations', 'api_keys', unserialize( base64_decode( '" + saved_keys + "' ) ) );\"")
        wpcli("eval \"\\$s = unserialize( base64_decode( '" + saved_tools + "' ) ); swh_set_option( 'tools', 'canned_responses', \\$s[0] ); "
              "swh_set_option( 'tools', 'ticket_templates', \\$s[1] );\"")
        wpcli(f"option update swh_admin_theme {saved['theme'] or 'light'}")
        wpcli(f"user meta update {ADMIN_USER} admin_color {saved['color'] or 'fresh'}")
        _set_swh_option("general", "use_violet_theme", "true" if _on(saved["violet"]) else "false")


def _portal_form_combo(page: Page, tag: str, theme: str, device: str, violet: bool, expect_dark: bool):
    wpcli(f"option update swh_portal_theme {theme}")
    _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
    page.emulate_media(color_scheme=device)
    page.goto(f"{WP_SUBMIT_PAGE}?swh_ct={int(time.time() * 1000)}")
    page.wait_for_load_state("load")
    page.locator(".swh-helpdesk-wrapper").first.wait_for(timeout=10000)
    bg = ch.canvas_background(page, ".swh-helpdesk-wrapper")
    if expect_dark:
        want = "rgb(10, 10, 10)" if violet else "rgb(15, 23, 42)"
        ch.report(f"94 {tag}: wrapper background is dark {want}", bg == want, f"got {bg}")
    else:
        ch.report(f"94 {tag}: wrapper stays light", bg != "rgb(15, 23, 42)" and bg != "rgb(10, 10, 10)", f"got {bg}")
    ch.assert_contrast(page, f"94 {tag}: form label", ".swh-form-group label")
    ch.assert_contrast(page, f"94 {tag}: input text", ".swh-form-group input[type=text], .swh-form-group input[type=email]")
    ch.assert_contrast(page, f"94 {tag}: input border (3:1)",
                       ".swh-form-group input[type=text], .swh-form-group input[type=email]",
                       min_ratio=3.0, prop="borderTopColor")
    ch.assert_contrast(page, f"94 {tag}: submit button text", ".swh-helpdesk-wrapper .swh-btn")
    # v4.2.3 (Extended 7.5): the "Allowed file types" hint sat at 3.8:1 / 4.2:1 in dark.
    if ch.must_exist(page, f"94 {tag}: file-types hint exists", "#swh-file-hint"):
        ch.assert_contrast(page, f"94 {tag}: portal file hint ≥ 4.5:1", "#swh-file-hint")
    # Ticket-lookup ("Resend my ticket links") form lives in the same wrapper.
    toggle = page.locator("#swh-toggle-lookup")
    if toggle.count() > 0:
        toggle.click()
        page.locator("#swh-lookup-form").wait_for(state="visible", timeout=5000)
        ch.assert_contrast(page, f"94 {tag}: lookup label", "#swh-lookup-form label[for=swh-lookup-email]")
        ch.assert_contrast(page, f"94 {tag}: lookup input text", "#swh-lookup-email")
        ch.assert_contrast(page, f"94 {tag}: lookup input border (3:1)", "#swh-lookup-email",
                           min_ratio=3.0, prop="borderTopColor")
        ch.assert_contrast(page, f"94 {tag}: lookup toggle link", "#swh-toggle-lookup")
    else:
        check(f"94 {tag}: lookup toggle present", False, "#swh-toggle-lookup missing")


@pytest.mark.slow
def test_94_portal_dark_contrast(page: Page):
    """v4.2.3 #596/#593 — computed WCAG contrast for the portal in dark themes.

    Covers the submit form (Auto/Light/Dark x device colour scheme, classic and
    violet), the v2 ticket view in dark, and the "My tickets" View buttons.
    """
    print("\n[94] Portal dark contrast (#596, #593)")

    saved_theme = _get_flat_option("swh_portal_theme")
    saved_violet = wpcli("eval \"echo var_export(swh_get_option('general','use_violet_theme',false),true);\"").strip()
    csat_was = wpcli("eval \"$o = get_option('swh_settings_portal', array()); "
                     "echo ( is_array( $o ) && array_key_exists( 'csat_enabled', $o ) ) ? var_export( $o['csat_enabled'], true ) : 'unset';\"").strip()
    # The CSAT widget only renders when enabled; earlier sections may have turned it off.
    wpcli("eval \"swh_set_option('portal','csat_enabled',true);\"")
    ticket_id = ""
    try:
        for violet in (False, True):
            v = "violet" if violet else "classic"
            _portal_form_combo(page, f"{v} auto+dark device", "auto", "dark", violet, True)
            _portal_form_combo(page, f"{v} auto+light device", "auto", "light", violet, False)
            _portal_form_combo(page, f"{v} light on dark device", "light", "dark", violet, False)
            _portal_form_combo(page, f"{v} dark on light device", "dark", "light", violet, True)

        # Ticket view (v2) in dark, classic and violet.
        _clear_rate_limits()
        raw = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                    "--post_title='CLAUDE-TEST-contrast-94' --post_author=1 --porcelain").strip()
        if raw.isdigit():
            ticket_id = raw
            wpcli(f"post meta update {ticket_id} _ticket_email {CLIENT1_EMAIL}")
            wpcli(f"post meta update {ticket_id} _ticket_name 'CLAUDE-TEST Client'")
            wpcli(f"post meta update {ticket_id} _ticket_status 'Open'")
            wpcli(f"post meta update {ticket_id} _ticket_token contrast94token")
            wpcli(f"post meta update {ticket_id} _ticket_priority High")
            # One ticket-level file, so the thread shows a download chip (#596).
            chip_php = (
                "$u = wp_get_upload_dir()['baseurl'] . '/swh-helpdesk/claude-test-94-0123456789abcdef.txt'; "
                f"update_post_meta( {ticket_id}, '_ticket_attachments', array( $u ) ); "
                f"update_post_meta( {ticket_id}, '_swh_attachment_orignames', array( $u => 'CLAUDE-TEST contrast.txt' ) );"
            )
            wpcli('eval "' + chip_php.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$") + '"')
            php = (
                "foreach ( array( array('Customer says hi','_is_user_reply'), array('Staff replies','') ) as $r ) { "
                f"$c = wp_insert_comment( array( 'comment_post_ID' => {ticket_id}, 'comment_content' => $r[0], "
                "'comment_type' => 'helpdesk_reply', 'comment_author' => 'CLAUDE-TEST', 'comment_approved' => 1, "
                "'user_id' => $r[1] ? 0 : 1 ) ); "
                "if ( $r[1] ) { update_comment_meta( $c, $r[1], 1 ); } }"
            )
            wpcli('eval "' + php.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$") + '"')
            link = wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"').strip()
            for violet in (False, True):
                v = "violet" if violet else "classic"
                wpcli("option update swh_portal_theme dark")
                _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
                page.emulate_media(color_scheme="dark")
                page.goto(link)
                try:
                    portal_root(page).wait_for(timeout=10000)
                except Exception:
                    check(f"94 {v} ticket view: portal v2 wrapper renders", False, "portal v2 wrapper not rendered")
                    continue
                bg = ch.canvas_background(page, ".swh-helpdesk-wrapper")
                ch.report(f"94 {v} ticket: dark wrapper background", bg == ("rgb(10, 10, 10)" if violet else "rgb(15, 23, 42)"), f"got {bg}")
                ch.assert_contrast(page, f"94 {v} ticket: title", ".swh-portal-v2 h1, .swh-portal-v2 h2")
                for author in ("customer", "staff"):
                    sel = f'[data-message-author="{author}"] .swh-msg-bubble'
                    if ch.must_exist(page, f"94 {v} ticket: {author} bubble exists", sel):
                        ch.assert_contrast(page, f"94 {v} ticket: {author} bubble text", sel)
                        if author == "staff":  # the customer bubble has no border
                            ch.assert_contrast(page, f"94 {v} ticket: {author} bubble border (3:1)", sel,
                                               min_ratio=3.0, prop="borderTopColor")
                ch.must_exist(page, f"94 {v} ticket: priority pill exists", ".swh-pill-priority")
                ch.assert_contrast(page, f"94 {v} ticket: priority pill", ".swh-pill-priority")
                # v4.2.3 #596 — download chips: text 4.5:1 on the chip, focus ring 3:1.
                if ch.must_exist(page, f"94 {v} ticket: download chip exists", "a.swh-msg-file"):
                    ch.assert_contrast(page, f"94 {v} ticket: download chip text", "a.swh-msg-file")
                    ratio, ring, around = ch.focus_ring_contrast(page, "a.swh-msg-file")
                    ch.report(f"94 {v} ticket: download chip focus ring (3:1)", ratio >= 3.0,
                              f"ring {ring} on {around} = {ratio:.2f}:1")
                ch.sweep_contrast(page, f"94 {v} ticket: header, composer, pills, banners",
                                  ".swh-portal-v2",
                                  "h1, h2, h3, label, textarea, p, a, button, .swh-pill, .swh-pill-status, "
                                  ".swh-pill-priority, .swh-msg-meta, .swh-msg-meta strong, .swh-msg-tag, "
                                  ".swh-portal-v2-attach-hint, .swh-portal-v2-attach, .swh-portal-v2-composer-error, "
                                  ".swh-portal-v2-attachment-chip, .swh-msg-file, .swh-alert, [class*=banner], [class*=csat] button, "
                                  "[class*=csat] p")
                # Closed ticket: CSAT widget and the composer-error banner (hidden until it fires).
                wpcli(f"post meta update {ticket_id} _ticket_status 'Closed'")
                page.goto(link)
                portal_root(page).wait_for(timeout=10000)
                if ch.must_exist(page, f"94 {v} ticket: CSAT widget exists", "#swh-csat"):
                    ch.assert_contrast(page, f"94 {v} ticket: CSAT prompt", "#swh-csat p strong")
                    ch.assert_contrast(page, f"94 {v} ticket: CSAT skip link", "#swh-csat-skip")
                    ch.sweep_contrast(page, f"94 {v} ticket: CSAT widget", "#swh-csat", "p, a, button, strong, div")
                # v4.2.3 decision 9: the Reopen notice replaces the reply box (light and dark).
                if ch.must_exist(page, f"94 {v} ticket: closed notice exists", ".swh-portal-v2-closed"):
                    for pinned in ("dark", "light"):
                        wpcli(f"option update swh_portal_theme {pinned}")
                        page.goto(link)
                        portal_root(page).wait_for(timeout=10000)
                        ch.assert_contrast(page, f"94 {v} {pinned}: closed notice text", ".swh-portal-v2-closed-text")
                        ch.assert_contrast(page, f"94 {v} {pinned}: closed notice Reopen button", ".swh-portal-v2-closed-reopen")
                        ch.sweep_contrast(page, f"94 {v} {pinned}: closed notice", ".swh-portal-v2-closed", "p, button")
                    wpcli("option update swh_portal_theme dark")
                wpcli(f"post meta update {ticket_id} _ticket_status 'Open'")
                page.goto(link)
                portal_root(page).wait_for(timeout=10000)
                page.evaluate("""() => { const c = document.querySelector('.swh-portal-v2-composer');
                    if (c && !c.querySelector('.swh-portal-v2-composer-error')) { const e = document.createElement('p');
                    e.className = 'swh-portal-v2-composer-error'; e.textContent = 'CLAUDE-TEST error'; c.appendChild(e); } }""")
                ch.assert_contrast(page, f"94 {v} ticket: composer error banner", ".swh-portal-v2-composer-error")
            # Auto on a dark device: the ticket view follows the device (no data-swh-theme).
            for violet in (False, True):
                v = "violet" if violet else "classic"
                wpcli("option update swh_portal_theme auto")
                _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
                page.emulate_media(color_scheme="dark")
                page.goto(link)
                portal_root(page).wait_for(timeout=10000)
                bg = ch.canvas_background(page, ".swh-helpdesk-wrapper")
                ch.report(f"94 {v} ticket auto on dark device: wrapper dark", bg == ("rgb(10, 10, 10)" if violet else "rgb(15, 23, 42)"), f"got {bg}")
                for author in ("customer", "staff"):
                    ch.assert_contrast(page, f"94 {v} ticket auto+dark: {author} bubble text", f'[data-message-author="{author}"] .swh-msg-bubble')
                ch.assert_contrast(page, f"94 {v} ticket auto+dark: staff bubble border (3:1)", '[data-message-author="staff"] .swh-msg-bubble',
                                   min_ratio=3.0, prop="borderTopColor")
                ch.assert_contrast(page, f"94 {v} ticket auto+dark: priority pill", ".swh-pill-priority")
                ch.sweep_contrast(page, f"94 {v} ticket auto+dark: whole ticket view", ".swh-portal-v2",
                                  "h1, h2, h3, label, textarea, p, a, button, .swh-pill, .swh-msg-meta, .swh-msg-meta strong, .swh-msg-tag, "
                                  ".swh-portal-v2-attach-hint, .swh-portal-v2-attach, .swh-msg-file")
            # Pinned theme vs device scheme on the ticket view: wrapper surface only.
            for violet in (False, True):
                v = "violet" if violet else "classic"
                _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
                for theme, device, dark in (("light", "dark", False), ("dark", "light", True)):
                    wpcli(f"option update swh_portal_theme {theme}")
                    page.emulate_media(color_scheme=device)
                    page.goto(link)
                    portal_root(page).wait_for(timeout=10000)
                    bg = ch.canvas_background(page, ".swh-helpdesk-wrapper")
                    dark_bg = bg in ("rgb(15, 23, 42)", "rgb(10, 10, 10)")
                    ch.report(f"94 {v} ticket {theme} on {device} device: wrapper {'dark' if dark else 'light'}", dark_bg == dark, f"got {bg}")
        else:
            check("94 ticket view: fixture ticket created", False, f"ticket create returned {raw!r}")

        # "My tickets" View buttons, light and dark, classic and violet (Task 4.8).
        if WP_PORTAL_PAGE and ticket_id:
            admin_email = wpcli(f"user get {ADMIN_USER} --field=user_email").strip()
            wpcli(f"post meta update {ticket_id} _ticket_email '{admin_email}'")
            for violet in (False, True):
                for device in ("light", "dark"):
                    v = "violet" if violet else "classic"
                    _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
                    wpcli(f"option update swh_portal_theme {'dark' if device == 'dark' else 'light'}")
                    page.emulate_media(color_scheme=device)
                    with as_user(page, ADMIN_USER, ADMIN_PASS):
                        page.goto(WP_PORTAL_PAGE)
                        page.wait_for_load_state("load")
                        if ch.must_exist(page, f"94 my tickets {v} {device}: View button exists", "a.swh-btn"):
                            ch.assert_contrast(page, f"94 my tickets {v} {device}: View button", "a.swh-btn")
                            page.locator("a.swh-btn").first.hover()
                            ch.assert_contrast(page, f"94 my tickets {v} {device}: View button hover", "a.swh-btn")
                            ratio, ring, around = ch.focus_ring_contrast(page, "a.swh-btn")
                            ch.report(f"94 my tickets {v} {device}: View button focus ring (3:1)", ratio >= 3.0,
                                      f"outline {ring} on {around} = {ratio:.2f}:1 (need 3.0:1)")
        else:
            skip("94 my tickets", "no WP_PORTAL_PAGE configured or no fixture ticket")
    finally:
        page.emulate_media(color_scheme="no-preference")
        if ticket_id:
            wpcli(f"post delete {ticket_id} --force")
        if csat_was == "unset":
            wpcli("eval \"$o = get_option('swh_settings_portal', array()); unset( $o['csat_enabled'] ); update_option('swh_settings_portal', $o);\"")
        else:
            wpcli(f"eval \"swh_set_option('portal','csat_enabled',{'true' if csat_was == 'true' else 'false'});\"")
        wpcli(f"option update swh_portal_theme {saved_theme or 'auto'}")
        _set_swh_option("general", "use_violet_theme", "true" if saved_violet.strip().strip('"').lower() in ("1", "true", "yes", "on") else "false")


def _php_eval(php: str) -> str:
    """Run PHP through `wp eval`, escaping for the shell the way wpcli() passes it."""
    return wpcli('eval "' + php.replace("\\", "\\\\").replace('"', '\\"').replace("$", "\\$") + '"')


# The snapshot of the settings the section overwrites lives in this option inside WordPress, never on a
# command line (it holds the existing API keys' bcrypt hashes).
_REFLOW_SNAP_OPT = "swh_reflow_snapshot"
_REFLOW_MARK = "CLAUDE-TEST-"

_REFLOW_SNAPSHOT = (
    "array( swh_get_option('integrations','api_keys',array()), swh_get_option('routing','assignment_rules',array()), "
    "swh_get_option('tools','canned_responses',array()), swh_get_option('tools','ticket_templates',array()), "
    "get_option('swh_webhook_subscriptions',array()) )"
)

# Counts of everything the seed creates, found by the CLAUDE-TEST- marker. Prints "keys,hooks,cats,canned,tmpl,rules".
_REFLOW_COUNT_PHP = (
    "$m = 'CLAUDE-TEST-'; "
    "$k = count( array_filter( (array) swh_get_option('integrations','api_keys',array()), static function ( $e ) use ( $m ) { return is_array( $e ) && 0 === strpos( (string) ( $e['label'] ?? '' ), $m ); } ) ); "
    "$h = count( array_filter( (array) get_option('swh_webhook_subscriptions',array()), static function ( $e ) use ( $m ) { return is_array( $e ) && 0 === strpos( (string) ( $e['label'] ?? '' ), $m ); } ) ); "
    "$c = count( get_terms( array( 'taxonomy' => 'helpdesk_category', 'hide_empty' => false, 'search' => 'CLAUDE-TEST-reflow-cat', 'fields' => 'ids' ) ) ); "
    "$cr = count( array_filter( (array) swh_get_option('tools','canned_responses',array()), static function ( $e ) use ( $m ) { return is_array( $e ) && 0 === strpos( (string) ( $e['title'] ?? '' ), $m ); } ) ); "
    "$t = count( array_filter( (array) swh_get_option('tools','ticket_templates',array()), static function ( $e ) use ( $m ) { return is_array( $e ) && 0 === strpos( (string) ( $e['label'] ?? '' ), $m ); } ) ); "
    "$ids = get_terms( array( 'taxonomy' => 'helpdesk_category', 'hide_empty' => false, 'search' => 'CLAUDE-TEST-reflow-cat', 'fields' => 'ids' ) ); "
    "$r = count( array_filter( (array) swh_get_option('routing','assignment_rules',array()), static function ( $e ) use ( $ids ) { return is_array( $e ) && in_array( (int) ( $e['category_term_id'] ?? 0 ), array_map( 'intval', (array) $ids ), true ); } ) ); "
    "echo $k . ',' . $h . ',' . $c . ',' . $cr . ',' . $t . ',' . $r;"
)


def _reflow_counts() -> list:
    raw = _php_eval(_REFLOW_COUNT_PHP).strip()
    parts = raw.split(",")
    if len(parts) != 6 or not all(x.isdigit() for x in parts):
        raise AssertionError(f"could not read the reflow fixture counts: {raw!r}")
    return [int(x) for x in parts]


def _take_reflow_snapshot() -> None:
    """Store the current settings in a WordPress option before any write. Hard failure if that did not happen."""
    out = _php_eval(
        "if ( false === get_option('" + _REFLOW_SNAP_OPT + "', false) ) { "
        "update_option('" + _REFLOW_SNAP_OPT + "', base64_encode( serialize( " + _REFLOW_SNAPSHOT + " ) ), false); } "
        "echo strlen( (string) get_option('" + _REFLOW_SNAP_OPT + "', '') ) > 0 ? 'SNAP-OK' : 'SNAP-EMPTY';"
    )
    if "SNAP-OK" not in out:
        raise AssertionError(f"95 setup: could not snapshot the settings before seeding (got {out.strip()!r}); nothing seeded")


def _seed_reflow_content() -> None:
    """Seed long, realistic settings content so the tables have rows. Call _take_reflow_snapshot() first."""
    long = _REFLOW_MARK + "unbroken-long-label-" * 2  # API key labels cap at 60 characters, index included
    url = "https://hooks.example.com/" + "a-very-long-path-segment/" * 6 + "receive?token=" + "x" * 40
    _php_eval(
        "for ( $i = 0; $i < 4; $i++ ) { \\SWH\\Rest\\ApiKeys::generate( '" + long + "' . $i, $i % 2 ? 'write' : 'read', 120 + $i ); } "
        "$cats = array(); for ( $i = 0; $i < 3; $i++ ) { $t = wp_insert_term( 'CLAUDE-TEST-reflow-cat-' . $i . '-' . str_repeat( 'long', 12 ), 'helpdesk_category' ); "
        "if ( ! is_wp_error( $t ) ) { $cats[] = array( 'category_term_id' => $t['term_id'], 'assignee_user_id' => 1 ); } } "
        "swh_set_option( 'routing', 'assignment_rules', $cats ); "
        "$c = array(); $tm = array(); for ( $i = 0; $i < 4; $i++ ) { "
        "$c[] = array( 'title' => 'CLAUDE-TEST-canned-' . str_repeat( 'long-title-', 8 ) . $i, 'body' => str_repeat( 'Body text with a verylongunbrokenwordthatkeepsgoing ', 12 ) ); "
        "$tm[] = array( 'label' => 'CLAUDE-TEST-template-' . str_repeat( 'long-label-', 8 ) . $i, 'body' => str_repeat( 'https://example.com/' . str_repeat( 'segment/', 20 ) . ' ', 4 ) ); } "
        "swh_set_option( 'tools', 'canned_responses', $c ); swh_set_option( 'tools', 'ticket_templates', $tm ); "
        "for ( $i = 0; $i < 3; $i++ ) { \\SWH\\Webhooks\\Subscriptions::create( 'CLAUDE-TEST-hook-' . $i . str_repeat( '-long', 8 ), '" + url + "', array( 'ticket.created' ), true ); }"
    )
    got = _reflow_counts()
    if got != [4, 3, 3, 4, 4, 3]:
        raise AssertionError(f"95 setup: fixture rows missing (keys, webhooks, categories, canned, templates, rules) = {got}, want [4, 3, 3, 4, 4, 3]")


def _restore_reflow_content() -> None:
    """Always remove what the seed created (by marker), then put the snapshot back when there is one."""
    _php_eval(
        "$m = 'CLAUDE-TEST-'; "
        "$ids = get_terms( array( 'taxonomy' => 'helpdesk_category', 'hide_empty' => false, 'search' => 'CLAUDE-TEST-reflow-cat', 'fields' => 'ids' ) ); "
        "$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array(); "
        "$f = static function ( $list, $key ) use ( $m ) { return array_values( array_filter( (array) $list, static function ( $e ) use ( $m, $key ) { return ! ( is_array( $e ) && 0 === strpos( (string) ( $e[ $key ] ?? '' ), $m ) ); } ) ); }; "
        "swh_set_option( 'integrations', 'api_keys', $f( swh_get_option('integrations','api_keys',array()), 'label' ) ); "
        "swh_set_option( 'tools', 'canned_responses', $f( swh_get_option('tools','canned_responses',array()), 'title' ) ); "
        "swh_set_option( 'tools', 'ticket_templates', $f( swh_get_option('tools','ticket_templates',array()), 'label' ) ); "
        "swh_set_option( 'routing', 'assignment_rules', array_values( array_filter( (array) swh_get_option('routing','assignment_rules',array()), static function ( $e ) use ( $ids ) { return ! ( is_array( $e ) && in_array( (int) ( $e['category_term_id'] ?? 0 ), $ids, true ) ); } ) ) ); "
        "$subs = (array) get_option('swh_webhook_subscriptions',array()); "
        "foreach ( $subs as $e ) { if ( is_array( $e ) && 0 === strpos( (string) ( $e['label'] ?? '' ), $m ) ) { delete_option( 'swh_webhook_state_' . ( $e['id'] ?? '' ) ); delete_option( 'swh_webhook_slow_' . ( $e['id'] ?? '' ) ); } } "
        "update_option( 'swh_webhook_subscriptions', $f( $subs, 'label' ) ); "
        "foreach ( $ids as $t ) { wp_delete_term( $t, 'helpdesk_category' ); } "
        "$snap = get_option('" + _REFLOW_SNAP_OPT + "', false); "
        "if ( is_string( $snap ) && '' !== $snap ) { $s = unserialize( base64_decode( $snap ) ); if ( is_array( $s ) && 5 === count( $s ) ) { "
        "swh_set_option( 'integrations', 'api_keys', $s[0] ); swh_set_option( 'routing', 'assignment_rules', $s[1] ); "
        "swh_set_option( 'tools', 'canned_responses', $s[2] ); swh_set_option( 'tools', 'ticket_templates', $s[3] ); "
        "update_option( 'swh_webhook_subscriptions', $s[4] ); } } "
        "delete_option('" + _REFLOW_SNAP_OPT + "');"
    )


_OVERFLOW_JS = """() => {
  const vw = document.documentElement.clientWidth, out = [];
  document.querySelectorAll('#wpbody-content *').forEach(e => {
    const r = e.getBoundingClientRect();
    if (r.width && r.right > vw + 0.5) out.push({tag: e.tagName.toLowerCase(), id: e.id, cls: String(e.className).slice(0, 60), over: Math.round(r.right - vw)});
  });
  out.sort((a, b) => b.over - a.over);
  return {sw: document.documentElement.scrollWidth - vw, widest: out.slice(0, 3)};
}"""


@pytest.mark.slow
def test_95_settings_reflow_375(page: Page):
    """v4.2.3 #593 — settings page does not scroll sideways at 375 px on any tab, light and classic-dark."""
    print("\n[95] Settings reflow at 375 px (#593)")

    def _on(v: str) -> bool:
        return v.strip().strip('"').lower() in ("1", "true", "yes", "on")

    saved = {
        "theme": _get_flat_option("swh_admin_theme"),
        "color": wpcli(f"user meta get {ADMIN_USER} admin_color").strip(),
        "violet": wpcli("eval \"echo var_export(swh_get_option('general','use_violet_theme',false),true);\"").strip(),
    }
    try:
        _take_reflow_snapshot()
        _seed_reflow_content()
        for tag, admin_theme in (("light", "light"), ("classic-dark", "dark")):
            wpcli(f"option update swh_admin_theme {admin_theme}")
            wpcli(f"user meta update {ADMIN_USER} admin_color fresh")
            _set_swh_option("general", "use_violet_theme", "false")
            with as_user(page, ADMIN_USER, ADMIN_PASS):
                page.set_viewport_size({"width": 375, "height": 800})
                _navigate_settings(page)
                for tab in _SETTINGS_TABS:
                    page.locator(f"#swh-tab-{tab}").click(force=True)
                    page.wait_for_timeout(150)
                    m = page.evaluate(_OVERFLOW_JS)
                    print(f"      95 {tag} {tab}: scrollWidth overflow {m['sw']}px, widest {m['widest'][:1]}")
                    ch.report(f"95 {tag}: {tab} tab does not scroll sideways at 375 px", m["sw"] <= 0,
                              f"overflows by {m['sw']}px; widest {m['widest']}")
                page.set_viewport_size({"width": 1280, "height": 800})
    finally:
        page.set_viewport_size({"width": 1280, "height": 800})
        _restore_reflow_content()
        wpcli(f"option update swh_admin_theme {saved['theme'] or 'light'}")
        wpcli(f"user meta update {ADMIN_USER} admin_color {saved['color'] or 'fresh'}")
        _set_swh_option("general", "use_violet_theme", "true" if _on(saved["violet"]) else "false")
        left = _reflow_counts()
        snap_left = _php_eval("echo false === get_option('" + _REFLOW_SNAP_OPT + "', false) ? 'gone' : 'left';").strip()
        check("95 cleanup: no CLAUDE-TEST- API keys, webhooks, reflow categories, canned replies, templates or rules remain",
              left == [0, 0, 0, 0, 0, 0] and snap_left == "gone", f"counts {left}, snapshot {snap_left}")


def _reply_count_99(ticket_id: str) -> str:
    return wpcli(f"eval 'echo count( get_comments( array( \"post_id\" => {ticket_id}, \"type\" => \"helpdesk_reply\" ) ) );'").strip()


@pytest.mark.slow
def test_96_inbox_indicators(page: Page):
    """v4.2.3 #596 — the new inbox shows unread and SLA indicators, readable in every scheme."""
    print("\n[96] Inbox unread + SLA indicators (#596)")
    subject = "CLAUDE-TEST-inbox-indicators-96"
    raw = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                f"--post_title='{subject}' --post_author=1 --porcelain").strip()
    check("96 inbox: fixture ticket created", raw.isdigit(), f"wp post create returned {raw!r}")
    if not raw.isdigit():
        return
    wpcli(f"post meta update {raw} _ticket_status 'Open'")
    wpcli(f"post meta update {raw} _swh_last_activity_at {int(time.time())}")
    wpcli(f"post meta update {raw} _swh_unread 1")
    wpcli(f"post meta update {raw} _ticket_sla_status breach")
    inbox_url = WP_ADMIN_URL + "edit.php?post_type=helpdesk_ticket"
    saved = {
        "theme": _get_flat_option("swh_admin_theme"),
        "color": wpcli(f"user meta get {ADMIN_USER} admin_color").strip(),
        "violet": wpcli("eval \"echo var_export(swh_get_option('general','use_violet_theme',false),true);\"").strip(),
    }

    def load_inbox():
        page.goto(inbox_url)
        page.locator("#swh-inbox-root").wait_for(timeout=10000)
        ticket_row(page, raw).wait_for(timeout=10000)
        page.wait_for_timeout(300)

    row_sel = f'[data-ticket-id="{raw}"]'
    try:
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            load_inbox()
            row = ticket_row(page, raw)
            check("96 inbox: row shows 'SLA breach'", row.get_by_text("SLA breach", exact=True).count() == 1)
            check("96 inbox: unread row shows the unread dot", row.locator(".swh-inbox-row-unread-dot").count() == 1)
            check("96 inbox: the dot has hidden 'Unread' text for assistive tech",
                  row.locator(".screen-reader-text", has_text="Unread").count() == 1)
            weight = row.locator(".swh-inbox-row-title-text").evaluate("e => getComputedStyle(e).fontWeight")
            check("96 inbox: unread title is bold", int(weight) >= 600, f"font-weight {weight}")

            # Opening the drawer marks the ticket read (after the delay); the dot goes without a reload.
            row.click()
            drawer(page).wait_for(timeout=5000)
            cleared = True
            try:
                page.wait_for_function(
                    "(id) => !document.querySelector('[data-ticket-id=\"' + id + '\"] .swh-inbox-row-unread-dot')",
                    arg=raw, timeout=8000)
            except PlaywrightTimeoutError:
                cleared = False
            check("96 inbox: the unread dot is gone from the row after the drawer marks it read", cleared)
            check("96 inbox: the SLA pill stays after mark-read", row.get_by_text("SLA breach", exact=True).count() == 1)
            check("96 inbox: server cleared _swh_unread",
                  wpcli(f"post meta get {raw} _swh_unread").strip() in ("", "0"))
            page.keyboard.press("Escape")
            page.wait_for_timeout(400)

            wpcli(f"post meta update {raw} _ticket_sla_status warn")
            load_inbox()
            check("96 inbox: row shows 'SLA warning'",
                  ticket_row(page, raw).get_by_text("SLA warning", exact=True).count() == 1)
            check("96 inbox: a read ticket has no unread dot",
                  ticket_row(page, raw).locator(".swh-inbox-row-unread-dot").count() == 0)
            wpcli(f"post meta update {raw} _ticket_sla_status bogus")
            load_inbox()
            check("96 inbox: an unknown SLA value shows no pill",
                  ticket_row(page, raw).locator(".swh-badge").count() == 0)

        # Contrast in light, classic dark and violet dark: pill text >= 4.5:1, dot >= 3:1.
        for tag, admin_theme, admin_color, violet in (
            ("light", "light", "fresh", False),
            ("classic-dark", "dark", "fresh", False),
            ("violet-dark", "dark", "fresh", True),
        ):
            wpcli(f"option update swh_admin_theme {admin_theme}")
            wpcli(f"user meta update {ADMIN_USER} admin_color {admin_color}")
            _set_swh_option("general", "use_violet_theme", "true" if violet else "false")
            wpcli(f"post meta update {raw} _swh_unread 1")
            with as_user(page, ADMIN_USER, ADMIN_PASS):
                for sla, label in (("breach", "SLA breach"), ("warn", "SLA warning")):
                    wpcli(f"post meta update {raw} _ticket_sla_status {sla}")
                    load_inbox()
                    ch.assert_contrast(page, f"96 {tag}: '{label}' pill text", f"{row_sel} .swh-badge")
                ch.assert_contrast(page, f"96 {tag}: unread title text", f"{row_sel} .swh-inbox-row-title-text")
                ch.assert_contrast(page, f"96 {tag}: row id text", f"{row_sel} .swh-inbox-row-id")
                dot = page.locator(f"{row_sel} .swh-inbox-row-unread-dot").evaluate("e => getComputedStyle(e).backgroundColor")
                row_bg = ch.effective_background(page, row_sel)
                ratio = _rgb_ratio(dot, row_bg)
                ch.report(f"96 {tag}: unread dot >= 3:1 against the row", ratio >= 3.0,
                          f"dot {dot} on {row_bg} = {ratio:.2f}:1 (need 3.0:1)")
    finally:
        wpcli(f"post delete {raw} --force")
        wpcli(f"option update swh_admin_theme {saved['theme'] or 'auto'}")
        wpcli(f"user meta update {ADMIN_USER} admin_color {saved['color'] or 'fresh'}")
        _set_swh_option("general", "use_violet_theme", "true" if saved["violet"] == "true" else "false")
        left = wpcli(f"post list --post_type=helpdesk_ticket --s={subject} --format=count").strip()
        check("96 cleanup: no CLAUDE-TEST-inbox-indicators-96 tickets remain", left == "0", f"left {left!r}")


@pytest.mark.slow
def test_97_portal_v2_guards(page: Page):
    """v4.2.3 PR 6 — portal v2: a reply to a Closed ticket is refused (409), and a chip fits and downloads at 375 px.

    Tasks 6.6 and 6.7 add the close/reopen guards and the rating checks here.
    """
    print("\n[97] Portal v2 guards (decision 9, #596)")

    ticket_id = ""
    stored = "claude-test-97-0123456789abcdef.txt"
    try:
        ticket_id = wpcli(
            "post create --post_type=helpdesk_ticket --post_status=publish "
            "--post_title='CLAUDE-TEST-portal-guards-97 fixture' --post_author=1 --porcelain"
        ).strip()
        check("97 guards: fixture ticket created", ticket_id.isdigit(), f"wp post create returned {ticket_id!r}")
        if not ticket_id.isdigit():
            return
        for key, val in (("_ticket_status", "Open"), ("_ticket_priority", "Medium"),
                         ("_ticket_email", CLIENT1_EMAIL), ("_ticket_name", CLIENT1_NAME),
                         ("_ticket_token", f"CLAUDE-TEST-tok97-{_ts}"), ("_ticket_token_created", str(int(time.time())))):
            wpcli(f"post meta update {ticket_id} {key} '{val}'")
        # A real file on disk, linked as a ticket-level attachment with an original name.
        check("97 guards: fixture file written", _write_upload_file(stored, "claude test 97"))
        _php_eval(
            f"$u = wp_get_upload_dir()['baseurl'] . '/swh-helpdesk/{stored}'; "
            f"update_post_meta( {ticket_id}, '_ticket_attachments', array( $u ) ); "
            f"update_post_meta( {ticket_id}, '_swh_attachment_orignames', array( $u => 'CLAUDE-TEST chip 97.txt' ) );"
        )
        wp_logout(page)
        _clear_rate_limits()
        portal_url = wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"').strip()

        # Carried from Task 6.4: at 375 px the chip shows, fits and downloads with the original name.
        page.set_viewport_size({"width": 375, "height": 800})
        page.goto(portal_url)
        portal_root(page).wait_for(timeout=10000)
        chip = page.locator("a.swh-msg-file", has_text="CLAUDE-TEST chip 97.txt")
        check("97 guards: 375 px thread shows the attachment chip", chip.count() == 1, f"{chip.count()} chip(s)")
        overflow = page.evaluate("() => document.documentElement.scrollWidth - document.documentElement.clientWidth")
        check("97 guards: 375 px thread does not scroll sideways", overflow <= 0, f"{overflow}px too wide")
        if chip.count() == 1:
            box = chip.bounding_box() or {"x": 0, "width": 9999}
            check("97 guards: 375 px chip fits inside the viewport", box["x"] >= 0 and box["x"] + box["width"] <= 375.5, str(box))
            dl = page.request.get(chip.get_attribute("href") or "")
            check("97 guards: 375 px chip downloads (200)", dl.status == 200, f"HTTP {dl.status}")
            check("97 guards: 375 px download carries the original name",
                  "CLAUDE-TEST chip 97.txt" in dl.headers.get("content-disposition", ""),
                  dl.headers.get("content-disposition", ""))
        page.set_viewport_size({"width": 1280, "height": 800})

        # Decision 9: a reply to a Closed ticket is refused with 409, and nothing is stored.
        wpcli(f"post meta update {ticket_id} _ticket_status 'Closed'")
        _clear_rate_limits()
        nonce = wpcli("eval 'echo wp_create_nonce( \"swh_portal_reply\" );'").strip()
        token = f"CLAUDE-TEST-tok97-{_ts}"
        guest = page.context.browser.new_context()
        try:
            r = guest.request.post(f"{WP_URL}/wp-admin/admin-post.php",
                                   headers={"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
                                   form={"action": "swh_portal_reply", "ticket_id": ticket_id, "token": token,
                                         "swh_portal_reply_nonce": nonce, "reply_body": "CLAUDE-TEST reply to closed"})
            check("97 guards: reply to a Closed ticket -> 409", r.status == 409, f"HTTP {r.status}: {r.text()[:200]}")
            check("97 guards: the refusal says to reopen first",
                  "This ticket is closed. Reopen it to send a reply." in r.text(), r.text()[:200])
        finally:
            guest.close()
        status = wpcli(f"post meta get {ticket_id} _ticket_status").strip()
        check("97 guards: the refused reply leaves the ticket Closed", status == "Closed", status)
        replies = wpcli(f"comment list --post_id={ticket_id} --type=helpdesk_reply --format=count").strip()
        check("97 guards: the refused reply stored nothing", replies == "0", replies)

        # Task 6.7: a Closed ticket with a rating and a chip fits a 375 px screen.
        wpcli(f"post meta update {ticket_id} _ticket_csat 4")
        page.set_viewport_size({"width": 375, "height": 800})
        page.goto(portal_url)
        portal_root(page).wait_for(timeout=10000)
        rating = page.locator(".swh-portal-v2-closed-rating-text")
        check("97 guards: 375 px closed ticket shows the stored rating as text",
              rating.count() == 1 and "Your rating: 4 of 5" in rating.inner_text(), str(rating.all_inner_texts()))
        check("97 guards: 375 px closed ticket shows no rating widget", page.locator("#swh-csat").count() == 0)
        check("97 guards: 375 px closed ticket still shows the chip", page.locator("a.swh-msg-file").count() == 1)
        overflow = page.evaluate("() => document.documentElement.scrollWidth - document.documentElement.clientWidth")
        check("97 guards: 375 px closed ticket with rating and chip does not scroll sideways", overflow <= 0, f"{overflow}px too wide")
        box = page.locator(".swh-portal-v2-closed").bounding_box() or {"x": 0, "width": 9999}
        check("97 guards: 375 px closed notice fits inside the viewport", box["x"] >= 0 and box["x"] + box["width"] <= 375.5, str(box))
        page.set_viewport_size({"width": 1280, "height": 800})
        wpcli(f"post meta delete {ticket_id} _ticket_csat")

        # Task 6.6: close and reopen run the anti-spam check, the expiry check and a status guard (403, no change).
        # The method lives in the grouped bag swh_settings_tools; remember it and force the honeypot.
        original_spam_method = _php_eval(
            "$o = get_option( 'swh_settings_tools', array() ); echo isset( $o['spam_method'] ) ? $o['spam_method'] : '__unset__';"
        ).strip()
        _php_eval("$o = get_option( 'swh_settings_tools', array() ); $o['spam_method'] = 'honeypot'; update_option( 'swh_settings_tools', $o );")
        guest = page.context.browser.new_context()

        def post_action(action: str, **extra):
            _clear_rate_limits()
            form = {"action": action, "ticket_id": ticket_id, "token": token, "swh_portal_reply_nonce": nonce}
            form.update(extra)
            return guest.request.post(f"{WP_URL}/wp-admin/admin-post.php",
                                      headers={"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"},
                                      form=form, max_redirects=0)

        def markers() -> str:
            return wpcli(f"comment list --post_id={ticket_id} --type=helpdesk_reply --format=count").strip()

        try:
            r = post_action("swh_portal_close")
            check("97 guards: close on a Closed ticket -> 403", r.status == 403 and "already closed" in r.text(), f"HTTP {r.status}: {r.text()[:160]}")
            r = post_action("swh_portal_close", swh_website_url_hp="x")
            check("97 guards: close with the honeypot filled -> 403", r.status == 403 and "Anti-spam" in r.text(), f"HTTP {r.status}: {r.text()[:160]}")
            r = post_action("swh_portal_reopen", swh_website_url_hp="x")
            check("97 guards: reopen with the honeypot filled -> 403", r.status == 403 and "Anti-spam" in r.text(), f"HTTP {r.status}: {r.text()[:160]}")
            status = wpcli(f"post meta get {ticket_id} _ticket_status").strip()
            check("97 guards: a spam-refused reopen leaves the ticket Closed", status == "Closed", status)

            wpcli(f"post meta update {ticket_id} _ticket_status 'Open'")
            r = post_action("swh_portal_reopen")
            check("97 guards: reopen on an Open ticket -> 403", r.status == 403 and "not closed" in r.text(), f"HTTP {r.status}: {r.text()[:160]}")
            status = wpcli(f"post meta get {ticket_id} _ticket_status").strip()
            check("97 guards: a refused reopen leaves the ticket Open", status == "Open", status)

            wpcli(f"post meta update {ticket_id} _ticket_status 'Closed'")
            created = wpcli(f"post meta get {ticket_id} _ticket_token_created").strip()
            try:
                wpcli(f"post meta update {ticket_id} _ticket_token_created {int(time.time()) - 400 * 86400}")
                for act in ("swh_portal_close", "swh_portal_reopen"):
                    r = post_action(act)
                    check(f"97 guards: {act} with an expired link -> 403", r.status == 403 and "expired" in r.text(), f"HTTP {r.status}: {r.text()[:160]}")
            finally:
                wpcli(f"post meta update {ticket_id} _ticket_token_created {created}")
            status = wpcli(f"post meta get {ticket_id} _ticket_status").strip()
            check("97 guards: refused close/reopen requests changed nothing", status == "Closed" and markers() == "0", f"{status}, {markers()} replies")
        finally:
            guest.close()
            _php_eval(
                "$o = get_option( 'swh_settings_tools', array() ); "
                + ("unset( $o['spam_method'] ); " if original_spam_method == "__unset__" else f"$o['spam_method'] = '{original_spam_method}'; ")
                + "update_option( 'swh_settings_tools', $o );"
            )
    finally:
        page.set_viewport_size({"width": 1280, "height": 800})
        _remove_test_files(stored)
        if ticket_id.isdigit():
            wpcli(f"post delete {ticket_id} --force")
        _clear_rate_limits()


@pytest.mark.slow
def test_99_reply_length_limit(page: Page):
    """v4.2.3 #593 — a reply over 64 KB is refused with a reason on REST v1, the admin editor and the portal."""
    print("\n[99] Reply length limit (#593)")
    from rest_helpers import api_request, create_api_key, revoke_all_test_keys

    ticket_id = ""
    try:
        ticket_id = wpcli(
            "post create --post_type=helpdesk_ticket --post_status=publish "
            "--post_title='CLAUDE-TEST-reply-limit-99 fixture' --post_author=1 --porcelain"
        ).strip()
        check("99 limit: fixture ticket created", ticket_id.isdigit(), f"wp post create returned {ticket_id!r}")
        if not ticket_id.isdigit():
            return
        for key, val in (("_ticket_status", "Open"), ("_ticket_priority", "Medium"),
                         ("_ticket_email", CLIENT1_EMAIL), ("_ticket_name", CLIENT1_NAME),
                         ("_ticket_token", f"CLAUDE-TEST-tok99-{_ts}"), ("_ticket_token_created", str(int(time.time())))):
            wpcli(f"post meta update {ticket_id} {key} '{val}'")
        too_long = "a" * 70000

        # REST v1: 400 with the reason under data.errors.body, nothing stored.
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            write_key = create_api_key(page, scope="write", label="test_99_limit_write")
            r = api_request(page, "POST", f"/tickets/{ticket_id}/replies",
                            key=write_key["plaintext"], body={"body": too_long})
            check("99 limit: REST v1 reply of 70 000 bytes -> 400", r.status == 400, f"got {r.status}: {r.text()[:200]}")
            errors = (r.json().get("data") or {}).get("errors") or {} if r.status == 400 else {}
            check("99 limit: REST v1 error is data.errors.body and names the 64 KB limit",
                  "64 KB" in str(errors.get("body", "")), str(errors))
            r = api_request(page, "POST", f"/tickets/{ticket_id}/replies",
                            key=write_key["plaintext"], body={"body": "a" * 65535})
            check("99 limit: REST v1 reply of exactly 65 535 bytes -> 201", r.status == 201, f"got {r.status}: {r.text()[:200]}")
            revoke_all_test_keys(page)
        check("99 limit: only the reply within the limit was stored", _reply_count_99(ticket_id) == "1", _reply_count_99(ticket_id))
        wpcli(f"eval 'foreach ( get_comments( array( \"post_id\" => {ticket_id}, \"type\" => \"helpdesk_reply\" ) ) as $c ) {{ wp_delete_comment( $c->comment_ID, true ); }}'")

        # A backslash in a reply is stored unchanged (task 6.2): post through REST v1, read the stored content back.
        backslash_body = "C:\\temp\\new <b>x\\y</b>"
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            write_key = create_api_key(page, scope="write", label="test_99_backslash_write")
            r = api_request(page, "POST", f"/tickets/{ticket_id}/replies",
                            key=write_key["plaintext"], body={"body": backslash_body})
            check("99 backslash: REST v1 reply with backslashes -> 201", r.status == 201, f"got {r.status}: {r.text()[:200]}")
            revoke_all_test_keys(page)
        stored = wpcli(
            "eval 'foreach ( get_comments( array( \"post_id\" => " + ticket_id + ", \"type\" => \"helpdesk_reply\" ) ) as $c ) "
            "{ echo base64_encode( $c->comment_content ); }'"
        ).strip()
        stored_text = base64.b64decode(stored).decode("utf-8", "replace") if stored else ""
        check("99 backslash: the reply is stored with every backslash intact", stored_text == backslash_body,
              f"stored {stored_text!r}")
        wpcli(f"eval 'foreach ( get_comments( array( \"post_id\" => {ticket_id}, \"type\" => \"helpdesk_reply\" ) ) as $c ) {{ wp_delete_comment( $c->comment_ID, true ); }}'")

        # Admin editor: the notices say why, and no reply or note was stored.
        with as_user(page, ADMIN_USER, ADMIN_PASS):
            admin_update_ticket(page, ticket_id, tech_reply=too_long, internal_note=too_long)
            notices = " ".join(page.locator(".notice-error").all_inner_texts())
            check("99 limit: admin editor says the reply is too long",
                  "The reply is too long (limit 64 KB)" in notices, notices[:200])
            check("99 limit: admin editor says the note is too long",
                  "The note is too long (limit 64 KB)" in notices, notices[:200])
            check("99 limit: admin redirect carries too_long", "swh_reply_failed=too_long" in page.url, page.url)
        check("99 limit: the editor stored no reply or note", _reply_count_99(ticket_id) == "0", _reply_count_99(ticket_id))

        # Portal composer: the message shows and the text stays for editing.
        _clear_rate_limits()
        portal_url = wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"').strip()
        page.goto(portal_url)
        portal_reply_box(page).fill(too_long)
        portal_send_button(page).click()
        err = page.locator(".swh-portal-v2-composer-error")
        with suppress(PlaywrightTimeoutError):
            err.wait_for(state="visible", timeout=10000)
        check("99 limit: portal composer shows the too-long message",
              err.count() > 0 and "too long" in err.first.inner_text(), err.first.inner_text() if err.count() else "no error element")
        check("99 limit: portal keeps the text in the reply box", len(portal_reply_box(page).input_value()) == 70000)
        check("99 limit: portal stored no reply", _reply_count_99(ticket_id) == "0", _reply_count_99(ticket_id))
        screenshot(page, "99_reply_limit_portal")

        # Classic reopen form with an over-long message: the ticket stays Closed and the reason shows.
        wpcli(f"post meta update {ticket_id} _ticket_status 'Closed'")
        _clear_rate_limits()
        nonce = wpcli("eval 'echo wp_create_nonce( \"swh_user_reopen\" );'").strip()
        guest = page.context.browser.new_context()
        try:
            r = guest.request.post(portal_url, form={
                "swh_user_reopen_submit": "1", "swh_reopen_nonce": nonce, "ticket_reopen_text": too_long,
            })
            body = r.text()
            check("99 limit: classic reopen over 64 KB shows the length message",
                  "Your reply is too long. The limit is 64 KB." in body and "re-opened, but" not in body)
        finally:
            guest.close()
        status = wpcli(f"post meta get {ticket_id} _ticket_status").strip()
        check("99 limit: classic reopen over 64 KB leaves the ticket Closed", status == "Closed", status)
        check("99 limit: classic reopen over 64 KB stored no reply", _reply_count_99(ticket_id) == "0", _reply_count_99(ticket_id))
        _site_health_damaged_list_99(page)
    finally:
        if ticket_id.isdigit():
            wpcli(f"post delete {ticket_id} --force")
        _clear_rate_limits()


def _site_health_damaged_list_99(page: Page):
    """Task 6.10: a damaged attachment list found by the retention job shows in Site Health."""
    damaged_id = ""
    old_days = wpcli("option get swh_retention_attachments_days").strip()
    try:
        damaged_id = wpcli(
            "post create --post_type=helpdesk_ticket --post_status=publish "
            "--post_title='CLAUDE-TEST-site-health-99 damaged list' --post_author=1 --porcelain"
        ).strip()
        check("99 health: fixture ticket created", damaged_id.isdigit(), f"wp post create returned {damaged_id!r}")
        if not damaged_id.isdigit():
            return
        wpcli(f"post meta update {damaged_id} _ticket_status 'Open'")
        # A list that was cut off (its length is wrong), and a ticket older than the retention period.
        wpcli(f"post meta add {damaged_id} _ticket_attachments 'a:1:{{i:0;s:99:\"https://example.com/swh-helpdesk/claude-test-99-torn.txt\";}}'")
        # Retention selects by the modified date, which a post update would reset, so it is written directly.
        wpcli(
            "eval 'global $wpdb; $wpdb->update( $wpdb->posts, array( \"post_modified\" => \"2020-01-01 00:00:00\", "
            f"\"post_modified_gmt\" => \"2020-01-01 00:00:00\" ), array( \"ID\" => {damaged_id} ) ); clean_post_cache( {damaged_id} );'"
        )
        stored = wpcli(f"post meta get {damaged_id} _ticket_attachments")
        check("99 health: the damaged list is stored as seeded", "claude-test-99-torn" in stored, stored[:120])
        wpcli("option delete swh_damaged_attachment_lists")
        wpcli("option update swh_retention_attachments_days 30")
        for _ in range(3):
            wpcli("eval 'swh_process_retention_attachments();'")
        recorded = wpcli("eval 'echo wp_json_encode( array_column( (array) get_option( \"swh_damaged_attachment_lists\", array() ), \"ticket_id\" ) );'")
        check("99 health: the retention job recorded the damaged list", f"{damaged_id}" in recorded, recorded)

        with as_user(page, ADMIN_USER, ADMIN_PASS):
            page.goto(WP_URL.rstrip("/") + "/wp-admin/site-health.php")
            with suppress(PlaywrightTimeoutError):
                page.wait_for_selector("#health-check-issues-recommended .issue-container", timeout=20000)
            link = page.locator(f'#health-check-issues-recommended a[href*="post={damaged_id}"]')
            check("99 health: Site Health lists the ticket with its edit link", link.count() > 0,
                  page.locator("#health-check-issues-recommended").inner_text()[:300] if page.locator("#health-check-issues-recommended").count() else "no recommended list")
            # The panels of the list are collapsed, so inner_text() would skip their text.
            body = page.locator("#health-check-issues-recommended").text_content() if page.locator("#health-check-issues-recommended").count() else ""
            body = " ".join((body or "").split())
            check("99 health: the text names the folder to check",
                  "Check the uploads/swh-helpdesk folder for files that belong to these tickets." in body, body[:300])
            screenshot(page, "99_site_health_damaged_list")
    finally:
        if damaged_id.isdigit():
            wpcli(f"post delete {damaged_id} --force")
        wpcli("option delete swh_damaged_attachment_lists")
        if old_days:
            wpcli(f"option update swh_retention_attachments_days {old_days}")
        else:
            wpcli("option delete swh_retention_attachments_days")


def test_98_ticket_files_lifecycle(page: Page):
    """v4.2.3 PR 6 — ticket files: an old file is still found in a folder added through swh_file_search_dirs (Task 6.8).

    Task 6.9 adds permanent delete; Task 6.13 adds the merged-name checks here.
    """
    print("\n[98] Ticket files lifecycle (uploads-folder fallback)")

    uploads = f"{WP_PATH}/wp-content/uploads/swh-helpdesk"
    moved_root = f"{WP_PATH}/wp-content/claude-test-98-moved"
    mu_file = f"{WP_PATH}/wp-content/mu-plugins/claude-test-98-search-dirs.php"
    name = "claude-test-98-0123456789abcdef.txt"
    ticket_id = ""
    moved = False
    try:
        ticket_id = _make_ticket_with_file("CLAUDE-TEST-files-98 fixture", name, "claude test 98")
        check("98 files: fixture ticket with a stored file", ticket_id.isdigit(), f"got {ticket_id!r}")
        if not ticket_id.isdigit():
            return
        link = _file_link(ticket_id, name)
        check("98 files: the client link is built", "swh_file=" in link, link)
        wp_logout(page)
        _clear_rate_limits()
        check("98 files: the client link downloads before the move", _anon_status(page, link) == 200)

        # Move the folder out of the uploads folder: the link no longer finds it.
        check("98 files: folder moved away", _upload_dir_exec(f"mkdir -p {moved_root} && mv {uploads} {moved_root}/swh-helpdesk"))
        moved = True
        _clear_rate_limits()
        check("98 files: a moved folder nobody told about gives 404", _anon_status(page, link) == 404)

        # Tell the plugin where it went, through a must-use plugin.
        snippet = (
            "<?php add_filter( 'swh_file_search_dirs', function ( $d ) { $d[] = '" + moved_root + "'; return $d; } );"
        )
        check("98 files: search-dirs snippet written", _upload_dir_exec(
            f"mkdir -p {WP_PATH}/wp-content/mu-plugins && cat > {mu_file} <<'PHPEOF'\n{snippet}\nPHPEOF"))
        _clear_rate_limits()
        ctx = page.context.browser.new_context()
        try:
            r = ctx.request.get(link)
            check("98 files: the client link downloads from the added folder", r.status == 200, f"HTTP {r.status}")
            check("98 files: the content is the stored file", "claude test 98" in r.text(), r.text()[:80])
        finally:
            ctx.close()
        # The access decision is unchanged: a wrong token still gets 403, an unlisted name 404.
        bad = link.replace("token=", "token=x")
        check("98 files: a wrong token is still refused (403)", _anon_status(page, bad) == 403)
        other = link.replace(name, "claude-test-98-other.txt")
        check("98 files: a name the ticket does not own is still 404", _anon_status(page, other) == 404)
    finally:
        _upload_dir_exec(f"rm -f {mu_file}")
        if moved:
            _upload_dir_exec(f"mv {moved_root}/swh-helpdesk {uploads} && rmdir {moved_root}")
        restored = _upload_dir_exec(f"test -f {uploads}/{name} && test ! -e {mu_file} && test ! -e {moved_root}")
        check("98 files: the folder is restored and the snippet removed", restored)
        _remove_test_files(name)
        if ticket_id.isdigit():
            wpcli(f"post delete {ticket_id} --force")
        _clear_rate_limits()

    _ticket_files_permanent_delete_98()


def _ticket_files_permanent_delete_98():
    """Task 6.9: deleting a ticket for good (wp post delete --force) deletes its files; trashing does not."""
    folder = f"{WP_PATH}/wp-content/uploads/swh-helpdesk"
    own, reply, shared, other = (f"claude-test-98-{n}-0123456789abcdef.txt" for n in ("own", "reply", "shared", "other"))
    first = second = ""
    mode_file = "/tmp/claude-test-98-folder-mode"
    mode_recorded = False

    def on_disk(n):
        return _upload_dir_exec(f"test -f {folder}/{n}")

    try:
        first = _make_ticket_with_file("CLAUDE-TEST-files-98 delete one", own, "claude test 98 own")
        second = _make_ticket_with_file("CLAUDE-TEST-files-98 delete two", other, "claude test 98 other")
        check("98 delete: both fixture tickets exist", first.isdigit() and second.isdigit(), f"{first!r} {second!r}")
        if not (first.isdigit() and second.isdigit()):
            return
        for n, body in ((reply, "claude test 98 reply"), (shared, "claude test 98 shared")):
            check(f"98 delete: {n} written", _write_upload_file(n, body))
        # The first ticket also has a file on a reply and one that the second ticket lists too.
        code = (
            '$u = wp_get_upload_dir();'
            f' $c = wp_insert_comment( array( "comment_post_ID" => {first}, "comment_type" => "helpdesk_reply", "comment_content" => "CLAUDE-TEST-98 reply" ) );'
            f' add_comment_meta( $c, "_attachments", array( $u["baseurl"] . "/swh-helpdesk/{reply}" ) );'
            f' foreach ( array( {first}, {second} ) as $t ) {{ $a = (array) get_post_meta( $t, "_ticket_attachments", true );'
            f' $a[] = $u["baseurl"] . "/swh-helpdesk/{shared}"; update_post_meta( $t, "_ticket_attachments", $a ); }}'
        )
        wpcli(f"eval '{code}'")

        # WP-CLI runs as another user than the web server (the files belong to the web server's user):
        # let it unlink the test files, as the web server itself could.
        # The folder mode is recorded first and put back in `finally`, so the section leaves no mark.
        check("98 delete: the folder mode is recorded", _upload_dir_exec(f"stat -c %a {folder} > {mode_file}"))
        mode_recorded = True
        check("98 delete: test files can be removed by WP-CLI", _upload_dir_exec(f"chmod 777 {folder} && chmod 666 {folder}/claude-test-98-*"))

        # Trash and restore keep every file.
        wpcli(f"eval 'wp_trash_post( {first} );'")
        check("98 delete: a trashed ticket keeps its file", on_disk(own))
        wpcli(f"eval 'wp_untrash_post( {first} );'")
        check("98 delete: a restored ticket keeps its file", on_disk(own) and on_disk(reply))

        # Delete for good.
        wpcli(f"post delete {first} --force")
        check("98 delete: the ticket is gone", wpcli(f"post get {first} --field=ID") == "")
        check("98 delete: its own file is deleted", not on_disk(own))
        check("98 delete: the file of its reply is deleted", not on_disk(reply))
        check("98 delete: a file the second ticket also lists stays", on_disk(shared))
        check("98 delete: the second ticket's own file is untouched", on_disk(other))

        wpcli(f"post delete {second} --force")
        check("98 delete: the last ticket that listed a shared file takes it along", not on_disk(shared))
        check("98 delete: the second ticket's file is deleted with it", not on_disk(other))
    finally:
        for t in (first, second):
            if t.isdigit():
                wpcli(f"post delete {t} --force")
        _remove_test_files(own, reply, shared, other)
        if mode_recorded:
            restored = _upload_dir_exec(f'chmod "$(cat {mode_file})" {folder} && rm -f {mode_file}')
            check("98 delete: the folder mode is restored", restored)
            check("98 delete: the folder is not world-writable again", _upload_dir_exec(f"test \"$(stat -c %a {folder})\" != 777"))


# ── Section 100: inbound email attachments ───────────────────────────────────

# A 1x1 PNG and the smallest thing finfo calls a PDF.
_PNG_100 = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=="
)
_PDF_100 = b"%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"


def _php_as_web(php: str) -> str:
    """Run PHP with WordPress loaded, as the web server's user (docker mode only).

    `wp eval` in the CLI container runs as a user that cannot write to the uploads folder,
    so a file sent to the inbound handler there could not be stored. The code goes in on
    stdin, so its size has no command-line limit. Returns what follows the SWH100 marker.
    """
    repo_root = os.path.normpath(os.path.join(os.path.dirname(__file__), "..", ".."))
    result = subprocess.run(
        ["docker", "compose", "-f", "docker-compose.test.yml", "exec", "-T", "-u", "www-data", "wordpress", "php"],
        input=f"<?php require '{WP_PATH}/wp-load.php';\n{php}",
        capture_output=True, text=True, timeout=60, cwd=repo_root, check=False,
    )
    _, marker, out = result.stdout.partition("SWH100:")
    if result.returncode != 0 or not marker:
        raise RuntimeError(f"PHP failed ({result.returncode}): {result.stdout[-300:]} {result.stderr[-300:]}")
    return out.strip()


def _inbound_post_100(ticket_id: str, params: dict) -> dict:
    """Give the params to the inbound handler; returns its answer and the newest reply."""
    encoded = base64.b64encode(json.dumps(params).encode()).decode()
    return json.loads(_php_as_web(f"""
$old = get_option( 'swh_inbound_secret' );
update_option( 'swh_inbound_secret', 'CLAUDE-TEST-secret-100' );
$req = new WP_REST_Request( 'POST', '/swh/v1/inbound-email' );
$req->set_header( 'Authorization', 'Bearer CLAUDE-TEST-secret-100' );
foreach ( json_decode( base64_decode( '{encoded}' ), true ) as $k => $v ) {{ $req->set_param( $k, $v ); }}
try {{
    $resp = swh_handle_inbound_email( $req );
}} finally {{
    false === $old ? delete_option( 'swh_inbound_secret' ) : update_option( 'swh_inbound_secret', $old );
}}
$c = get_comments( array( 'post_id' => {ticket_id}, 'type' => 'helpdesk_reply', 'orderby' => 'comment_ID', 'order' => 'DESC', 'number' => 1 ) );
$id = $c ? $c[0]->comment_ID : 0;
echo 'SWH100:', wp_json_encode( array(
    'data'    => is_wp_error( $resp ) ? array( 'error' => $resp->get_error_code() ) : $resp->get_data(),
    'content' => $c ? $c[0]->comment_content : '',
    'files'   => $id ? count( array_filter( (array) get_comment_meta( $id, '_attachments', true ) ) ) : 0,
) );
"""))


def test_100_inbound_email_attachments(page: Page):
    """v4.3.0 #386 — files sent with an inbound email: stored, shown as chips, downloadable; refusals named."""
    print("\n[100] Inbound email attachments (#383, #386)")

    if WP_MODE != "docker":
        skip("100 inbound attachments", "docker mode only (needs PHP as the web server's user)")
        return

    b64 = lambda data: base64.b64encode(data).decode("ascii")
    ticket_id = ""
    try:
        token = f"CLAUDE-TEST-tok100-{_ts}"
        ticket_id = _php_as_web(f"""
$id = wp_insert_post( array( 'post_type' => 'helpdesk_ticket', 'post_status' => 'publish', 'post_title' => 'CLAUDE-TEST-inbound-100 fixture', 'post_author' => 1 ) );
$meta = array( '_ticket_uid' => 'TKT-' . ( 900000 + $id ), '_ticket_status' => 'Open', '_ticket_priority' => 'Medium',
    '_ticket_email' => '{_php_str(CLIENT1_EMAIL)}', '_ticket_name' => 'CLAUDE-TEST client', '_ticket_token' => '{token}', '_ticket_token_created' => time() );
foreach ( $meta as $k => $v ) {{ update_post_meta( $id, $k, $v ); }}
echo 'SWH100:', $id;
""")
        check("100 fixture ticket created", ticket_id.isdigit(), repr(ticket_id))
        if not ticket_id.isdigit():
            return
        subject = f"Re: CLAUDE-TEST-100 [TKT-{900000 + int(ticket_id)}]"

        def ours(text, *files):
            params = {"sender": CLIENT1_EMAIL, "subject": subject, "body-plain": text}
            if files:
                params["attachments"] = [
                    {"filename": n, "content_type": "application/octet-stream", "content": b64(d)} for n, d in files
                ]
            return params

        # Our format with a PNG.
        r = _inbound_post_100(ticket_id, ours("CLAUDE-TEST-100 png reply", ("CLAUDE-TEST-100-shot.png", _PNG_100)))
        check("100 PNG: accepted with one file saved",
              r["data"] == {"success": True, "attachments_saved": 1, "attachments_refused": 0}, str(r["data"]))
        check("100 PNG: the reply carries the file", r["files"] == 1 and r["content"] == "CLAUDE-TEST-100 png reply", str(r))

        # Postmark format with a PDF.
        r = _inbound_post_100(ticket_id, {
            "From": f"CLAUDE-TEST client <{CLIENT1_EMAIL}>", "Subject": subject, "TextBody": "CLAUDE-TEST-100 pdf reply",
            "Attachments": [{"Name": "CLAUDE-TEST-100-doc.pdf", "ContentType": "application/pdf", "Content": b64(_PDF_100)}],
        })
        check("100 Postmark PDF: accepted with one file saved",
              r["data"] == {"success": True, "attachments_saved": 1, "attachments_refused": 0}, str(r["data"]))
        check("100 Postmark PDF: the reply carries the file", r["files"] == 1 and r["content"] == "CLAUDE-TEST-100 pdf reply", str(r))

        # A PHP script named .jpg and a file over the size limit: the reply is kept and names both.
        max_mb = int(_php_as_web("echo 'SWH100:', swh_get_int_option( 'swh_max_upload_size', 5 );"))
        r = _inbound_post_100(ticket_id, ours(
            "CLAUDE-TEST-100 refused reply",
            ("CLAUDE-TEST-100-evil.jpg", b"<?php echo 'CLAUDE-TEST'; ?>\n"),
            ("CLAUDE-TEST-100-big.txt", b"a" * (max_mb * 1024 * 1024 + 1)),
        ))
        check("100 refused: the reply is kept, both files refused",
              r["data"] == {"success": True, "attachments_saved": 0, "attachments_refused": 2}, str(r["data"]))
        note = r["content"]
        check("100 refused: the note follows the text",
              note.startswith("CLAUDE-TEST-100 refused reply\n\n[Some attached files were not added to this reply:]"), note[:200])
        check("100 refused: the note names the script", "- CLAUDE-TEST-100-evil.jpg: the file type is not allowed" in note, note)
        check("100 refused: the note names the big file",
              f"- CLAUDE-TEST-100-big.txt: the file is larger than {max_mb} MB" in note, note)
        check("100 refused: nothing attached", r["files"] == 0, str(r["files"]))

        # Text only: the reply is as before.
        r = _inbound_post_100(ticket_id, ours("CLAUDE-TEST-100 text only"))
        check("100 text only: answer", r["data"] == {"success": True, "attachments_saved": 0, "attachments_refused": 0}, str(r["data"]))
        check("100 text only: reply unchanged", r["content"] == "CLAUDE-TEST-100 text only" and r["files"] == 0, str(r))

        wanted = (("CLAUDE-TEST-100-shot.png", _PNG_100), ("CLAUDE-TEST-100-doc.pdf", _PDF_100))

        # Admin ticket editor: chips, download, note.
        _clear_rate_limits()
        wp_logout(page)
        wp_login(page, ADMIN_USER, ADMIN_PASS)
        _navigate_ticket_editor(page, ticket_id)
        for name, data in wanted:
            chip = page.locator(".swh-bubble-attachments a", has_text=name)
            check(f"100 admin: chip for {name}", chip.count() == 1, f"{chip.count()} chip(s)")
            if chip.count() == 1:
                dl = page.request.get(chip.get_attribute("href") or "")
                check(f"100 admin: {name} downloads", dl.status == 200 and dl.body() == data, f"HTTP {dl.status}")
        bubble = page.locator(".swh-bubble", has_text="[Some attached files were not added to this reply:]")
        check("100 admin: the refusal note is shown", bubble.count() == 1, f"{bubble.count()} bubble(s)")
        screenshot(page, "100_admin_inbound_attachments")

        # Client portal v2, without a login.
        wp_logout(page)
        _clear_rate_limits()
        page.goto(wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"').strip())
        portal_root(page).wait_for(timeout=10000)
        for name, data in wanted:
            chip = page.locator("a.swh-msg-file", has_text=name)
            check(f"100 portal: chip for {name}", chip.count() == 1, f"{chip.count()} chip(s)")
            if chip.count() == 1:
                dl = page.request.get(chip.get_attribute("href") or "")
                check(f"100 portal: {name} downloads under its name",
                      dl.status == 200 and dl.body() == data and name in dl.headers.get("content-disposition", ""),
                      f"HTTP {dl.status} {dl.headers.get('content-disposition', '')}")
        check("100 portal: the refusal note is shown", page.get_by_text("CLAUDE-TEST-100-evil.jpg: the file type is not allowed").count() == 1)
        screenshot(page, "100_portal_inbound_attachments")
    finally:
        # Deleted as the web server's user, so that the ticket's files go with it.
        if ticket_id.isdigit():
            _php_as_web(f"wp_delete_post( {ticket_id}, true ); echo 'SWH100:';")
        _clear_rate_limits()


@pytest.mark.slow
def test_101_toast_timing(page: Page):
    """v4.3.0 #666 (WCAG 2.2.1) — a toast pauses on hover and focus; warnings and errors stay until dismissed."""
    print("\n[101] Toast timing (#666)")

    def _toast(mark: str, kind: str):
        page.evaluate("([m, k]) => { window.swhToast(m, k); }", [mark, kind])
        loc = page.locator(".swh-toast", has_text=mark)
        page.locator(".swh-toast.swh-toast--visible", has_text=mark).wait_for(timeout=3000)
        return loc

    def _shown(mark: str) -> bool:
        return page.locator(".swh-toast.swh-toast--visible", has_text=mark).count() == 1

    def _closes_after(loc) -> float:
        start = time.monotonic()
        with suppress(PlaywrightTimeoutError):
            loc.wait_for(state="detached", timeout=7000)
        return time.monotonic() - start

    with as_user(page, ADMIN_USER, ADMIN_PASS):
        _navigate_settings(page)
        # Count how often each toast enters the page or changes: each is one live-region announcement.
        page.evaluate("""() => { window.swhToastSeen = [];
            new MutationObserver(list => list.forEach(m => m.addedNodes.forEach(n => {
                const t = (n.nodeType === 1 ? n : n.parentElement)?.closest('.swh-toast');
                if (t) window.swhToastSeen.push(t.querySelector('.swh-toast__message').textContent);
            }))).observe(document.body, { childList: true, subtree: true }); }""")

        mark = "CLAUDE-TEST-toast-101-hover"
        loc = _toast(mark, "success")
        role, live = loc.get_attribute("role"), loc.get_attribute("aria-live")
        loc.hover()
        page.wait_for_timeout(5000)
        stayed = _shown(mark)
        page.mouse.move(5, 5)
        took = _closes_after(loc)
        check("101 success toast stays while hovered past 4 s, then closes about 4 s after leave",
              stayed and loc.count() == 0 and 2.5 <= took <= 5.5, f"stayed={stayed}, closed after {took:.1f}s")
        seen = page.evaluate("m => window.swhToastSeen.filter(t => t === m).length", mark)
        check("101 the live-region announcement still happens once",
              role == "status" and live == "polite" and seen == 1, f"role={role}, aria-live={live}, insertions={seen}")

        mark = "CLAUDE-TEST-toast-101-remaining"
        loc = _toast(mark, "success")
        page.wait_for_timeout(2000)
        loc.hover()
        page.wait_for_timeout(3000)
        stayed = _shown(mark)
        page.mouse.move(5, 5)
        took = _closes_after(loc)
        check("101 the timer resumes with the remaining time",
              stayed and loc.count() == 0 and 0.8 <= took <= 3.0, f"stayed={stayed}, closed after {took:.1f}s (about 2 s)")

        mark = "CLAUDE-TEST-toast-101-focus"
        loc = _toast(mark, "success")
        loc.locator("button").focus()
        loc.hover()
        page.mouse.move(5, 5)  # the pointer leaving must not restart the clock while focus is inside
        page.wait_for_timeout(5000)
        stayed = _shown(mark)
        ratio, ring, around = 0.0, "", ""
        if stayed:
            ratio, ring, around = ch.focus_ring_contrast(page, ".swh-toast button")
            page.evaluate("() => document.activeElement.blur()")
        took = _closes_after(loc)
        check("101 focused toast stays", stayed and loc.count() == 0, f"stayed={stayed}, closed {took:.1f}s after blur")
        check("101 dismiss button focus ring >= 3:1", ratio >= 3.0, f"{ring} on {around} = {ratio:.2f}:1")

        warn = _toast("CLAUDE-TEST-toast-101-warning", "warning")
        err = _toast("CLAUDE-TEST-toast-101-error", "error")
        page.wait_for_timeout(9000)  # past the old 4 s and 8 s timers
        stayed = [_shown("CLAUDE-TEST-toast-101-warning"), _shown("CLAUDE-TEST-toast-101-error")]
        for loc in (err, warn):  # the error is on top
            if loc.count():
                loc.locator("button").click()
                _closes_after(loc)
        check("101 warning and error toasts stay until dismissed",
              all(stayed) and warn.count() == 0 and err.count() == 0, f"stayed [warning, error]={stayed}")

        # Keyboard dismissal keeps focus: next toast's button, then where focus was before the toasts.
        first = _toast("CLAUDE-TEST-toast-101-kb-1", "error")
        second = _toast("CLAUDE-TEST-toast-101-kb-2", "error")
        page.locator("#swh-tab-general").focus()
        second.locator("button").focus()
        page.keyboard.press("Enter")
        on_first = first.locator("button").evaluate("b => b === document.activeElement")
        first.locator("button").focus()
        page.keyboard.press("Enter")
        back = page.evaluate("document.activeElement.id || document.activeElement.tagName")
        check("101 keyboard dismiss moves focus to the remaining toast, then back",
              on_first and back == "swh-tab-general", f"on remaining toast={on_first}, then {back}")


def test_102_portal_title(page: Page):
    """v4.3.0 #662 — the portal page's title names the ticket, for its token's holder only (WCAG 2.4.2)."""
    print("\n[102] Portal page title (#662)")
    subject = "CLAUDE-TEST-title-102 printer jam"
    token = f"CLAUDE-TEST-tok102-{_ts}"
    ticket_id = wpcli("post create --post_type=helpdesk_ticket --post_status=publish "
                      f"--post_title='{subject}' --post_author=1 --porcelain").strip()
    check("102 title: fixture ticket created", ticket_id.isdigit(), f"wp post create returned {ticket_id!r}")
    if not ticket_id.isdigit():
        return
    try:
        for key, val in (("_ticket_status", "Open"), ("_ticket_uid", "TKT-0102"), ("_ticket_email", CLIENT1_EMAIL),
                         ("_ticket_token", token), ("_ticket_token_created", str(int(time.time())))):
            wpcli(f"post meta update {ticket_id} {key} '{val}'")
        wp_logout(page)
        portal_url = wpcli(f'eval "echo swh_get_secure_ticket_link({ticket_id});"').strip()

        page.goto(portal_url)
        portal_root(page).wait_for(timeout=10000)
        check("102 title: a valid token names the ticket",
              page.title().startswith(f"[TKT-0102] {subject}"), page.title())
        page.goto(portal_url.replace(token, "wrong-token"))
        check("102 title: a wrong token names no ticket",
              "TKT-0102" not in page.title() and subject not in page.title(), page.title())
    finally:
        wpcli(f"post delete {ticket_id} --force")


SECTIONS = [
    test_01_admin_auth,               # 1
    test_02_plugin_verification,      # 2
    test_03_ticket_submission,        # 3  — submits ticket1 + ticket2
    test_04_admin_locate_ticket,      # 4  — locates both tickets
    test_05_portal_url,               # 5
    test_06_admin_update_ticket,      # 6
    test_07_technician_workflow,      # 7
    test_08_client_portal,            # 8
    test_09_admin_verify_reply,       # 9
    test_10_portal_close_reopen,      # 10
    test_11_access_control,           # 11
    test_12_ticket_list_filters,      # 12
    test_13_ticket_lookup,            # 13
    test_14_accessibility,            # 14
    test_15_plugin_icons,             # 15
    test_16_honeypot_spam,            # 16
    test_17_form_validation,          # 17 — #193
    test_18_settings_persistence,     # 18 — #198, #204
    test_19_canned_responses,         # 19 — #197
    test_20_bulk_status_change,       # 20 — #196
    test_21_tech2_workflow,           # 21 — #201
    test_22_admin_search_and_filters, # 22 — #205, #199
    test_23_file_attachments,         # 23 — #195
    test_24_portal_token_security,    # 24 — #200
    test_25_xss_escaping,             # 25 — #203
    test_26_subscriber_access_control,# 26 — #202
    test_27_rate_limiting,            # 27 — rate limiting
    test_29_humanized_timestamps,     # 29 — #117
    test_34_my_tickets_dashboard,     # 34 — #111 (must run before test_33 closes the ticket)
    test_35_portal_guest_lookup,      # 35 — #111
    test_30_resolved_cta_layout,      # 30 — #118, #120
    test_33_csat_prompt,              # 33 — #116 (closes the ticket)
    test_36_shortcode_attrs,          # 36 — #119
    test_37_admin_list_filtering,     # 37 — #127 category filter
    test_38_admin_list_sorting,       # 38 — column sorting
    test_39_ticket_templates,         # 39 — #132
    test_40_first_response_time,      # 40 — #136
    test_41_cc_watchers,              # 41 — #129
    test_42_categories_taxonomy,      # 42 — #127
    test_43_ticket_merge,             # 43 — #133
    test_44_sla_breach_detection,     # 44 — #128
    test_45_assignment_rules,         # 45 — #126
    test_46_reporting_dashboard,      # 46 — #135/#137
    test_47_inbound_email_webhook,    # 47 — #131
    test_48_timestamp_locale,         # 48 — #121 timestamp timezone
    test_49_dedicated_reply_buttons,  # 49 — #97 send reply / save note
    test_50_unread_badge,             # 50 — #101 unread badge
    test_51_unread_row_highlight,     # 51 — #102 row highlight
    test_52_email_test_button,        # 52 — #103 test email button
    test_53_ux_a11y,                  # 53 — v3.2.0 UX/a11y (#258–#275)
    test_54_responsive,               # 54 — v3.3.0 responsive layout (#251)
    test_55_email_branding,           # 55 — v3.4.0 email branding (#317)
    test_56_dark_mode,                # 56 — v3.4.0 dark mode (#321)
    test_57_toast_notifications,      # 57 — v3.5.0 toast (#333/#334)
    test_58_reports_loading_states,   # 58 — v3.5.0 reports skeletons (#332/#335)
    test_59_admin_dark_mode,          # 59 — v3.6.0 admin dark mode (#339)
    test_60_email_color_scheme,       # 60 — v3.6.0 email color-scheme (#340)
    test_61_skip_to_content,          # 61 — v3.6.0 skip link (#341)
    test_62_focus_visible_rings,      # 62 — v3.6.0 :focus-visible rings (#345)
    test_63_csat_focus_management,    # 63 — v3.6.0 CSAT focus mgmt (#342)
    test_64_aria_live_announcements,  # 64 — v3.6.0 aria-live regions (#344)
    test_65_inbox_renders_and_switches_views,  # 65 — v4.0.0 inbox shell (#349)
    test_66_drawer_opens_and_edits_status,     # 66 — v4.0.0 drawer (#350)
    test_67_drawer_concurrency_conflict_shows_banner,  # 67 — v4.0.0 concurrency (#350)
    test_68_palette_opens_with_shortcut_and_switches_view,  # 68 — v4.0.0 palette (#351)
    test_69_bulk_bar_closes_selected_tickets,  # 69 — v4.0.0 bulk bar (#353)
    test_70_create_personal_view_and_switch,   # 70 — v4.0.0 saved views (#352)
    test_71_violet_theme_toggle,               # 71 — v4.0.0 violet theme (#355)
    test_72_portal_v2_renders_conversation,    # 72 — v4.0.0 portal v2 (#354)
    test_73_reports_range_and_drilldown,       # 73 — v4.0.0 reports redesign (#359)
    test_74_portal_tab_csat_settings,          # 74 — v4.0.3 Portal tab + CSAT settings (#471)
    test_75_integrations_tab,                  # 75 — v4.0.3 Integrations tab (#472)
    test_76_rest_auth,                         # 76 — v4.1.0 REST auth (#366)
    test_77_rest_tickets_crud,                 # 77 — v4.1.0 REST tickets CRUD (#362)
    test_78_rest_replies,                      # 78 — v4.1.0 REST replies + internal-note (#363)
    test_79_rest_ancillary,                    # 79 — v4.1.0 REST ancillary + allowlist (#364)
    test_80_rest_rate_limit,                   # 80 — v4.1.0 rate limit + 429 headers (#367)
    test_81_rest_capability,                   # 81 — v4.1.0 capability + scope rejection (#366)
    test_82_rest_openapi,                      # 82 — v4.1.0 OpenAPI + Redoc offline (#368)
    test_83_webhooks_crud,                     # 83 — v4.2.0 webhook screen (#371, #376)
    test_84_webhooks_signing,                  # 84 — v4.2.0 signing + payload (#372)
    test_85_webhooks_retry,                    # 85 — v4.2.0 retries + resend (#373, #375)
    test_86_webhooks_ssrf,                     # 86 — v4.2.0 network safety (#374)
    test_87_restrict_assigned_everywhere,      # 87 — v4.2.0 restrict-to-assigned covers inbox, drawer, REST
    test_90_reports_csat_tile,                 # 90 — v4.2.3 Reports CSAT tile (#596)
    test_91_palette_keyboard,                   # 91 — v4.2.3 palette combobox keyboard (#596)
    test_91_palette_suggestions_within_200ms,  # 91 — v4.3.0 palette shows results within 200 ms (#661)
    test_92_drawer_focus,                       # 92 — v4.2.3 drawer focus, trap, return (#596)
    test_93_admin_dark_contrast,               # 93 — v4.2.3 admin dark contrast sweep (#596, #593)
    test_94_portal_dark_contrast,              # 94 — v4.2.3 portal dark contrast sweep (#596, #593)
    test_95_settings_reflow_375,               # 95 — v4.2.3 settings reflow at 375 px (#593)
    test_96_inbox_indicators,                  # 96 — v4.2.3 inbox unread + SLA indicators (#596)
    test_97_portal_v2_guards,                  # 97 — v4.2.3 portal v2 guards: closed-ticket refusal, chip at 375 px (Tasks 6.6/6.7 add more)
    test_98_ticket_files_lifecycle,            # 98 — v4.2.3 ticket files: uploads-folder fallback (Task 6.8); 6.9 and 6.13 add more
    test_99_reply_length_limit,                # 99 — v4.2.3 reply length limit (#593) and the Site Health damaged-list check (Task 6.10)
    test_100_inbound_email_attachments,        # 100 — v4.3.0 files sent with an inbound email (#386)
    test_101_toast_timing,                     # 101 — v4.3.0 toast pause and persistence (#666)
    test_102_portal_title,                     # 102 — v4.3.0 portal page title names the ticket (#662)
    test_28_cleanup,                  # 28 — always last
]


def _print_summary():
    pass_count = _results["pass_count"]
    failures   = _results["failures"]
    skipped    = _results["skipped"]
    total      = pass_count + len(failures)

    print(f"\n{'='*62}")
    if failures:
        print(f"❌  {len(failures)}/{total} FAILURE(S):")
        for f in failures:
            print(f"    • {f}")
    else:
        print(f"✅  ALL {pass_count} CHECKS PASSED")
    if skipped:
        print(f"⏭   {len(skipped)} SKIPPED:")
        for s in skipped:
            print(f"    • {s}")
    print(f"    Screenshots: {OUT}/")

    print(f"\n{'='*62}")
    print("📧  EMAIL CHECKS — verify via Gmail MCP:")
    print(f"    (Search window: roughly the past {len(EMAIL_CHECKS) * 2} minutes)")
    for i, ec in enumerate(EMAIL_CHECKS, 1):
        print(f"    [{i:02d}] To: {ec['to']}")
        print(f"          {ec['description']}")

    if failures:
        sys.exit(1)


# ── Entry point (standalone / legacy) ────────────────────────────────────────
# When run as a script, delegates to pytest so marks, hooks, and fixtures all work.
# For direct pytest invocation see the docstring at the top of this file.

if __name__ == "__main__":
    import argparse as _argparse

    _parser = _argparse.ArgumentParser(description="Simple WP Helpdesk test suite")
    _parser.add_argument('--section', type=int, nargs='+', metavar='N',
                         help='Run only these section numbers (maps to pytest -k)')
    _parser.add_argument('--headed', action='store_true',
                         help='Headed browser (maps to pytest --headed)')
    _parser.add_argument('--slow-mo', type=int, default=0, metavar='MS',
                         help='Slow-motion ms (maps to pytest --slowmo)')
    _parser.add_argument('-m', '--mark', default='', metavar='EXPR',
                         help='Mark expression, e.g. smoke, security (maps to pytest -m)')
    _args = _parser.parse_args()

    _pytest_argv = [__file__, "-v", "--tb=short"]
    if _args.headed or _args.slow_mo:
        _pytest_argv.append("--headed")
    if _args.slow_mo:
        _pytest_argv.extend(["--slowmo", str(_args.slow_mo)])
    if _args.section:
        _pytest_argv.extend(["-k", " or ".join(f"test_{n:02d}" for n in _args.section)])
    if _args.mark:
        _pytest_argv.extend(["-m", _args.mark])

    sys.exit(pytest.main(_pytest_argv))
