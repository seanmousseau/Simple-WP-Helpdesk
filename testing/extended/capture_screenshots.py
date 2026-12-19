#!/usr/bin/env python3
"""
Screenshot capture for the RC runbook's visual sanity section.

Drives a headless Chromium via Playwright through the admin inbox,
reports, settings, and the portal lookup page in each theme
(light/dark/auto), and saves PNGs to
testing/extended/screenshots/<timestamp>/.

It signs in once, takes the host the login lands on as the base for every
later request, and switches themes through the real controls on
Settings -> Portal -> Theme (swh_admin_theme / swh_portal_theme). `auto`
follows the WP admin colour scheme for the admin (the script sets the
user's colour to `midnight` for that pass) and the visitor's colour scheme
for the portal (captured with prefers-color-scheme dark, then light). The
original theme settings and admin colour are restored when it finishes.

The operator attaches a subset to the RC PR (section 7.4 of the runbook).

Usage:

    python testing/extended/capture_screenshots.py
    python testing/extended/capture_screenshots.py --headed   # watch it work
    python testing/extended/capture_screenshots.py --only inbox,portal
    python testing/extended/capture_screenshots.py --self-check

Exit codes:
    0  All captures succeeded
    1  One or more captures, DOM checks or the restore failed (others
       still saved), or the sign-in did not complete
    2  Configuration error

Environment:
    WP_TESTING_URL, WP_TESTING_USER, WP_TESTING_PASS
    WP_PORTAL_PAGE   (optional) portal lookup page URL; its path is used on
                     the host the login lands on. No portal shots without it.

Dependencies:
    pip install playwright && playwright install chromium
"""

from __future__ import annotations

import argparse
import os
import sys
import time
from pathlib import Path
from urllib.parse import urljoin, urlsplit

try:
    from playwright.sync_api import sync_playwright, TimeoutError as PWTimeout
except ImportError:
    print("ERROR: playwright not installed. Run: pip install playwright && playwright install chromium",
          file=sys.stderr)
    sys.exit(2)


def env(name: str) -> str:
    v = os.environ.get(name, "")
    if not v:
        print(f"ERROR: env var {name} is not set.", file=sys.stderr)
        sys.exit(2)
    return v


THEMES = ["light", "dark", "auto"]

# Admin shots: (slug, admin path relative to the site root).
SHOTS = [
    ("inbox",    "/wp-admin/edit.php?post_type=helpdesk_ticket"),
    ("settings", "/wp-admin/edit.php?post_type=helpdesk_ticket&page=swh-settings"),
    ("reports",  "/wp-admin/edit.php?post_type=helpdesk_ticket&page=swh-reports"),
]
PORTAL_SLUG = "portal"
SETTINGS_PATH = "/wp-admin/edit.php?post_type=helpdesk_ticket&page=swh-settings"
ADMIN_SAVE = 'form:has(input[name="swh_admin_theme"]) input[name="swh_save_settings"]'
NAV_TIMEOUT = 15000
DARK_BG_TOKEN = "#0f172a"  # --swh-color-bg in the dark portal tokens (swh-shared.css)


class CaptureError(Exception):
    """A step failed; the run records it and carries on where it can."""


def _origin(url: str) -> str:
    parts = urlsplit(url)
    return f"{parts.scheme}://{parts.netloc}"


def login(page, wp_url: str, user: str, password: str) -> str:
    """Sign in and return the base (scheme://netloc) of the post-login page.

    WordPress can post the login form to a different host than the one that
    served it (the site URL differs from WP_TESTING_URL, for example behind a
    proxy). The test cookie would then be set on the wrong host and the login
    fails, so when #loginform's action points at another origin the script
    loads wp-login.php there and signs in on that host. The post-login origin
    is the base for every later request.
    """
    try:
        page.goto(f"{wp_url}/wp-login.php")
        action = page.locator("#loginform").first.get_attribute("action", timeout=NAV_TIMEOUT) or ""
        form_origin = _origin(urljoin(page.url, action))
        if form_origin != _origin(page.url):
            print(f"Login form posts to {form_origin}; signing in there")
            page.goto(f"{form_origin}{urlsplit(page.url).path}")
        page.fill("input[name=log]", user, timeout=NAV_TIMEOUT)
        page.fill("input[name=pwd]", password, timeout=NAV_TIMEOUT)
        page.click("input[name=wp-submit]", timeout=NAV_TIMEOUT)
        page.wait_for_load_state("networkidle")
    except (PWTimeout, AttributeError) as e:
        raise CaptureError(f"sign-in failed: {str(e).splitlines()[0]}") from e
    if "wp-login.php" in page.url:
        raise CaptureError("sign-in did not complete (still on wp-login.php)")
    return _origin(page.url)


def open_theme_settings(page, site: str) -> None:
    page.goto(f"{site}{SETTINGS_PATH}")
    page.wait_for_load_state("networkidle")
    page.click("#swh-tab-portal", timeout=NAV_TIMEOUT)


def read_theme_settings(page, site: str) -> dict:
    open_theme_settings(page, site)
    out = {}
    for name in ("swh_admin_theme", "swh_portal_theme"):
        out[name] = page.locator(f'input[name="{name}"]:checked').first.get_attribute("value", timeout=NAV_TIMEOUT)
    return out


def set_theme_settings(page, site: str, values: dict) -> None:
    """Pick the radios, save, reload, and confirm each radio is checked.

    A radio that is missing or a save that does not stick raises
    CaptureError; nothing is swallowed.
    """
    try:
        open_theme_settings(page, site)
        for name, value in values.items():
            page.locator(f'input[name="{name}"][value="{value}"]').first.check(timeout=NAV_TIMEOUT)
        page.click(ADMIN_SAVE, timeout=NAV_TIMEOUT)
        page.wait_for_load_state("networkidle")
        open_theme_settings(page, site)  # fresh load = what the server stored
        for name, value in values.items():
            if not page.locator(f'input[name="{name}"][value="{value}"]').first.is_checked(timeout=NAV_TIMEOUT):
                raise CaptureError(f"{name}={value} was not stored after save")
    except PWTimeout as e:
        raise CaptureError(f"theme switch {values} timed out: {str(e).splitlines()[0]}") from e


def read_admin_color(page, site: str) -> str:
    page.goto(f"{site}/wp-admin/profile.php")
    page.wait_for_load_state("networkidle")
    return page.locator('#color-picker input[name="admin_color"]:checked').first.get_attribute("value", timeout=NAV_TIMEOUT) or "fresh"


def set_admin_color(page, site: str, scheme: str) -> None:
    try:
        page.goto(f"{site}/wp-admin/profile.php")
        page.wait_for_load_state("networkidle")
        page.locator(f'#color-picker .color-option:has(input[value="{scheme}"])').first.click(timeout=NAV_TIMEOUT)
        page.click("#submit", timeout=NAV_TIMEOUT)
        page.wait_for_load_state("networkidle")
        if read_admin_color(page, site) != scheme:
            raise CaptureError(f"admin colour {scheme!r} was not stored")
    except PWTimeout as e:
        raise CaptureError(f"admin colour switch to {scheme!r} timed out: {str(e).splitlines()[0]}") from e


def check_admin_hook(page, expected: str) -> None:
    """body.swh-helpdesk-admin.swh-admin-theme-<expected> (admin_body_class)."""
    sel = f"body.swh-helpdesk-admin.swh-admin-theme-{expected}"
    if page.locator(sel).count() == 0:
        raise CaptureError(f"DOM hook missing: {sel}")


def check_portal_hook(page, theme: str, scheme: str | None) -> None:
    """Explicit themes set data-swh-theme; auto leaves it off and the
    prefers-color-scheme media query picks the dark tokens."""
    if page.locator(".swh-helpdesk-wrapper").count() == 0:
        raise CaptureError("DOM hook missing: .swh-helpdesk-wrapper")
    wrapper = page.locator(".swh-helpdesk-wrapper").first
    attr = wrapper.get_attribute("data-swh-theme")
    want_attr = theme if theme in ("light", "dark") else None
    if attr != want_attr:
        raise CaptureError(f"portal data-swh-theme is {attr!r}, expected {want_attr!r}")
    is_dark = (theme == "dark") or (theme == "auto" and scheme == "dark")
    token = wrapper.evaluate("el => getComputedStyle(el).getPropertyValue('--swh-color-bg').trim().toLowerCase()")
    if (token == DARK_BG_TOKEN) != is_dark:
        raise CaptureError(f"portal --swh-color-bg is {token!r}, dark tokens {'expected' if is_dark else 'not expected'}")


def shoot(page, url: str, out_path: Path, check=None) -> None:
    page.goto(url)
    page.wait_for_load_state("networkidle")
    if check is not None:
        check()
    page.wait_for_timeout(1200)  # React mount + dark-mode CSS settle
    page.screenshot(path=str(out_path), full_page=True)


def main() -> int:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("--headed", action="store_true",
                   help="Run with a visible browser instead of headless.")
    p.add_argument("--only", default="",
                   help="Comma-separated list of shot slugs to take (e.g. 'inbox,portal').")
    p.add_argument("--themes", default=",".join(THEMES),
                   help=f"Comma-separated themes. Default: {','.join(THEMES)}")
    p.add_argument("--out-dir", default=None,
                   help="Override the output directory.")
    p.add_argument("--self-check", action="store_true",
                   help="After each switch assert the DOM hook (admin body class, portal "
                        "data-swh-theme / dark tokens); exit 1 when one is missing.")
    args = p.parse_args()

    wp_url = env("WP_TESTING_URL").rstrip("/")
    user = env("WP_TESTING_USER")
    password = env("WP_TESTING_PASS")
    portal_url = os.environ.get("WP_PORTAL_PAGE", "").strip()

    shot_filter = {s.strip() for s in args.only.split(",") if s.strip()}
    theme_filter = [t.strip() for t in args.themes.split(",") if t.strip()]
    shots = [s for s in SHOTS if not shot_filter or s[0] in shot_filter]
    want_portal = bool(portal_url) and (not shot_filter or PORTAL_SLUG in shot_filter)

    # Validate that filters didn't reduce the work set to empty. Without this
    # guard a typo like --only=inboxs silently succeeds with 0 screenshots.
    if shot_filter and not shots and PORTAL_SLUG not in shot_filter:
        valid = ", ".join([s[0] for s in SHOTS] + [PORTAL_SLUG])
        print(f"ERROR: --only={args.only!r} matched no known shots. "
              f"Valid: {valid}", file=sys.stderr)
        return 2
    if PORTAL_SLUG in shot_filter and not portal_url:
        print("ERROR: --only includes 'portal' but WP_PORTAL_PAGE is not set.", file=sys.stderr)
        return 2
    if not portal_url:
        print("NOTE: WP_PORTAL_PAGE is not set; skipping the portal shots.")
    if not theme_filter:
        valid = ", ".join(THEMES)
        print(f"ERROR: --themes={args.themes!r} produced an empty set. "
              f"Valid: {valid}", file=sys.stderr)
        return 2
    unknown_themes = [t for t in theme_filter if t not in THEMES]
    if unknown_themes:
        valid = ", ".join(THEMES)
        print(f"ERROR: --themes contains unknown value(s): {unknown_themes}. "
              f"Valid: {valid}", file=sys.stderr)
        return 2

    ts = time.strftime("%Y%m%d-%H%M%S", time.gmtime())
    out_dir = Path(args.out_dir) if args.out_dir else (
        Path(__file__).parent / "screenshots" / ts
    )
    out_dir.mkdir(parents=True, exist_ok=True)
    print(f"Screenshots -> {out_dir}")

    failures = 0
    written = 0

    def fail(msg: str) -> None:
        nonlocal failures
        failures += 1
        print(f"  FAIL {msg}", file=sys.stderr)

    with sync_playwright() as pw:
        browser = pw.chromium.launch(headless=not args.headed)
        original_settings = None
        original_color = None
        page = None
        site = ""
        try:
            context = browser.new_context(viewport={"width": 1440, "height": 900})
            page = context.new_page()
            try:
                base = login(page, wp_url, user, password)
            except CaptureError as e:
                print(f"ERROR: {e}", file=sys.stderr)
                return 1
            # Keep the WordPress sub-path (WP_TESTING_URL may be a subdirectory
            # install) but take scheme://netloc from where the login landed.
            site = base + urlsplit(wp_url).path.rstrip("/")
            print(f"Signed in; base {base}")

            try:
                original_settings = read_theme_settings(page, site)
                original_color = read_admin_color(page, site)
            except (PWTimeout, AttributeError) as e:
                print(f"ERROR: could not read the start values: {str(e).splitlines()[0]}", file=sys.stderr)
                return 1
            print(f"Start values: {original_settings}, admin_color={original_color}")

            visitor = None
            if want_portal:
                visitor = browser.new_context(viewport={"width": 1440, "height": 900})
                portal_page = visitor.new_page()
                portal_target = base + urlsplit(portal_url).path
                if urlsplit(portal_url).query:
                    portal_target += "?" + urlsplit(portal_url).query

            for theme in theme_filter:
                print(f"\n[{theme}]")
                try:
                    if theme == "auto":
                        set_admin_color(page, site, "midnight")
                    set_theme_settings(page, site, {"swh_admin_theme": theme, "swh_portal_theme": theme})
                except CaptureError as e:
                    fail(f"{theme}: {e}")
                    continue
                for slug, path in shots:
                    out_path = out_dir / f"{slug}-{theme}.png"
                    expected = "dark" if theme in ("dark", "auto") else "light"  # auto runs on midnight
                    try:
                        shoot(page, f"{site}{path}", out_path,
                              (lambda: check_admin_hook(page, expected)) if args.self_check else None)
                        written += 1
                        print(f"  ok {out_path.name}")
                    except Exception as e:  # noqa: BLE001 - capture-all
                        fail(f"{out_path.name} - {e}")
                if want_portal:
                    schemes = ["dark", "light"] if theme == "auto" else [None]
                    for scheme in schemes:
                        name = f"{PORTAL_SLUG}-{theme}" + (f"-{scheme}" if scheme else "") + ".png"
                        out_path = out_dir / name
                        try:
                            if scheme:
                                portal_page.emulate_media(color_scheme=scheme)
                            else:
                                portal_page.emulate_media(color_scheme="no-preference")
                            shoot(portal_page, portal_target, out_path,
                                  (lambda: check_portal_hook(portal_page, theme, scheme)) if args.self_check else None)
                            written += 1
                            print(f"  ok {out_path.name}")
                        except Exception as e:  # noqa: BLE001 - capture-all
                            fail(f"{name} - {e}")
        finally:
            # Put the site back the way it was found, even after a failure.
            if page is not None and original_settings is not None:
                try:
                    set_theme_settings(page, site, original_settings)
                    if read_theme_settings(page, site) != original_settings:
                        raise CaptureError("settings differ after restore")
                    print(f"\nRestored theme settings: {original_settings}")
                except Exception as e:  # noqa: BLE001
                    fail(f"RESTORE of theme settings {original_settings} failed - {e}")
            if page is not None and original_color is not None:
                try:
                    if read_admin_color(page, site) != original_color:
                        set_admin_color(page, site, original_color)
                    print(f"Restored admin colour: {original_color}")
                except Exception as e:  # noqa: BLE001
                    fail(f"RESTORE of admin colour {original_color!r} failed - {e}")
            browser.close()

    print(f"\nDone. {written} file(s) written, {failures} failure(s).")
    return 0 if failures == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
