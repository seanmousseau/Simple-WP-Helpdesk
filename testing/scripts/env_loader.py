"""One OpenBao-aware environment loader for the test scripts.

Precedence, highest first:

1. the real environment (including whatever ``bao-env`` injected),
2. ``testing/.env``,
3. ``.env`` (repository root, or the current directory),
4. ``~/.claude/dev-secrets.env``.

A name that is already set is never overwritten. After the files are read,
``ALIASES`` fills any still-unset wanted name from an OpenBao field name, and the
generic rule fills an unset ``WP_TESTING_<X>`` from ``WPT_<X>``.

Values are never printed: only file paths and ``alias <FROM> -> <TO>`` lines.
"""

from __future__ import annotations

import os
import re
import sys
from pathlib import Path
from typing import Iterable, Optional

_HERE = Path(__file__).resolve().parent
_IDENT = re.compile(r"^[A-Za-z_][A-Za-z0-9_]*$")

# wanted name -> OpenBao field names, first one set wins. Fields come from a
# keys-only listing of secret/dev/wordpress-testing (USER, PASS, TECH{1,2,3}_USER,
# TECH{1,2,3}_PASS) and secret/dev/mail (USERNAME, PASSWORD).
ALIASES: dict[str, tuple[str, ...]] = {
    "WP_TESTING_USER": ("USER",),
    "WP_TESTING_PASS": ("PASS",),
    "WP_TESTING_TECH_USER_1": ("TECH1_USER",),
    "WP_TESTING_TECH_PASS_1": ("TECH1_PASS",),
    "WP_TESTING_TECH_USER_2": ("TECH2_USER",),
    "WP_TESTING_TECH_PASS_2": ("TECH2_PASS",),
    "WP_TESTING_TECH_USER_3": ("TECH3_USER",),
    "WP_TESTING_TECH_PASS_3": ("TECH3_PASS",),
    "MAIL_USERNAME": ("USERNAME",),
    "MAIL_PASSWORD": ("PASSWORD",),
}

# ``USER`` is also the login-name variable every shell sets, so it only counts as
# an OpenBao field when its companion ``PASS`` was injected alongside it.
_REQUIRES: dict[str, str] = {"USER": "PASS", "USERNAME": "PASSWORD"}

# Printed once per process, so importing several scripts does not repeat the lines.
_printed: set[str] = set()


def _say(line: str) -> None:
    if line not in _printed:
        _printed.add(line)
        print(line)


def _skip_home_file() -> bool:
    """Docker mode and SWH_NO_HOME_ENV=1 never read ~/.claude/dev-secrets.env."""
    return os.environ.get("WP_MODE") == "docker" or os.environ.get("SWH_NO_HOME_ENV") == "1"


def _project_files() -> list[Path]:
    return [
        _HERE.parent / ".env",
        Path("testing/.env"),
        _HERE.parent.parent / ".env",
        Path(".env"),
    ]


def _home_file() -> Path:
    return Path.home() / ".claude" / "dev-secrets.env"


def _parse(path: Path) -> Iterable[tuple[str, str]]:
    for raw in path.read_text(encoding="utf-8").splitlines():
        line = raw.strip()
        if not line or line.startswith("#"):
            continue  # blank, comment, "# -> OpenBao" breadcrumb
        if line.startswith("export "):
            line = line[len("export "):].lstrip()
        key, sep, val = line.partition("=")
        key = key.strip()
        if not sep or not _IDENT.match(key):
            continue  # not an assignment, or a key like NPM-1-*
        val = val.strip()
        if len(val) >= 2 and val[0] == val[-1] and val[0] in ('"', "'"):
            val = val[1:-1]
        yield key, val


def _apply_aliases() -> list[str]:
    applied: list[str] = []
    for wanted, sources in ALIASES.items():
        if os.environ.get(wanted):
            continue
        for src in sources:
            guard = _REQUIRES.get(src)
            if guard and not os.environ.get(guard):
                continue
            if os.environ.get(src):
                os.environ[wanted] = os.environ[src]
                applied.append(f"{src} -> {wanted}")
                break
    prefix = "WP_TESTING_"
    for name in sorted(os.environ):
        if name.startswith("WPT_") and not os.environ.get(prefix + name[4:]) and os.environ[name]:
            os.environ[prefix + name[4:]] = os.environ[name]
            applied.append(f"{name} -> {prefix}{name[4:]}")
    return applied


def load_env(
    project_files: Optional[Iterable[Path]] = None,
    home_file: Optional[Path] = None,
) -> list[str]:
    """Load the files, then apply aliases. Returns the aliases applied ("FROM -> TO")."""
    seen: set[Path] = set()
    paths = list(project_files) if project_files is not None else _project_files()
    home = home_file if home_file is not None else _home_file()
    paths.append(home)
    for path in paths:
        if path is home and _skip_home_file():
            continue
        path = Path(os.path.normpath(path))
        try:
            resolved = path.resolve()
        except OSError:
            continue
        if resolved in seen or not path.is_file():
            continue
        seen.add(resolved)
        try:
            pairs = list(_parse(path))
        except (OSError, UnicodeDecodeError):
            print(f"WARNING: could not read env file: {path}", file=sys.stderr)
            continue
        for key, val in pairs:
            if key not in os.environ:
                os.environ[key] = val
        _say(f"Loaded env from: {path}")
    applied = _apply_aliases()
    for line in applied:
        _say(f"alias {line}")
    return applied


_loaded = False


def env(name: str, default: Optional[str] = None) -> str:
    """Return a required variable (loading the files first); exit 2 when unset."""
    global _loaded
    if not _loaded:
        _loaded = True
        load_env()
    val = os.environ.get(name, default)
    if val is None or val == "":
        print(
            f"ERROR: env var {name} is not set. Put it in testing/.env, or run under "
            "`bao-env secret/dev/<path> -- ...` (see testing/.env.example).",
            file=sys.stderr,
        )
        sys.exit(2)
    return val


if __name__ == "__main__":
    # `make` targets call this to echo the target host (never a credential).
    load_env()
    from urllib.parse import urlsplit

    print(f"WP target: {urlsplit(os.environ.get('WP_TESTING_URL', '')).hostname or 'NOT SET'}")
