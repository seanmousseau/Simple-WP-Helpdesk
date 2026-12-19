"""Unit tests for env_loader (no browser, no network)."""

import os
import sys

import pytest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import env_loader  # noqa: E402

SENTINEL = "s3ntinel-VALUE-9f2c"


@pytest.fixture(autouse=True)
def _clean(monkeypatch):
    for name in ("WP_TESTING_USER", "WP_TESTING_PASS", "WP_TESTING_URL", "FOO_KEY",
                 "USER", "PASS", "WPT_URL", "NPM_OK", "SECRET_X"):
        monkeypatch.delenv(name, raising=False)


def _write(path, text):
    path.write_text(text, encoding="utf-8")
    return path


def test_real_environment_beats_every_file(tmp_path, monkeypatch):
    proj = _write(tmp_path / "p.env", "FOO_KEY=project\n")
    home = _write(tmp_path / "h.env", "FOO_KEY=home\n")
    monkeypatch.setenv("FOO_KEY", "real")
    env_loader.load_env([proj], home)
    assert os.environ["FOO_KEY"] == "real"


def test_project_file_beats_home_file(tmp_path):
    proj = _write(tmp_path / "p.env", "FOO_KEY=project\n")
    home = _write(tmp_path / "h.env", "FOO_KEY=home\nSECRET_X='quoted'\n")
    env_loader.load_env([proj], home)
    assert os.environ["FOO_KEY"] == "project"
    assert os.environ["SECRET_X"] == "quoted"  # home still fills what project lacks


def test_an_alias_fills_an_unset_name_and_never_overrides_a_set_one(tmp_path, monkeypatch):
    empty = tmp_path / "none.env"
    monkeypatch.setenv("USER", "u1")
    monkeypatch.setenv("PASS", "p1")
    applied = env_loader.load_env([empty], empty)
    assert os.environ["WP_TESTING_USER"] == "u1"
    assert os.environ["WP_TESTING_PASS"] == "p1"
    assert "USER -> WP_TESTING_USER" in applied

    monkeypatch.setenv("WP_TESTING_USER", "kept")
    env_loader.load_env([empty], empty)
    assert os.environ["WP_TESTING_USER"] == "kept"


def test_login_name_user_is_not_an_alias_without_pass(tmp_path, monkeypatch):
    empty = tmp_path / "none.env"
    monkeypatch.setenv("USER", "login-name")
    env_loader.load_env([empty], empty)
    assert "WP_TESTING_USER" not in os.environ


def test_wpt_prefix_fills_wp_testing(tmp_path, monkeypatch):
    empty = tmp_path / "none.env"
    monkeypatch.setenv("WPT_URL", "https://example.test")
    env_loader.load_env([empty], empty)
    assert os.environ["WP_TESTING_URL"] == "https://example.test"


def test_dash_keys_and_breadcrumb_lines_are_skipped(tmp_path):
    home = _write(
        tmp_path / "h.env",
        "NPM-1-TOKEN=nope\n"
        "# FOO_KEY -> OpenBao secret/dev/x\n"
        "FOO_KEY -> OpenBao\n"
        "export NPM_OK=yes\n",
    )
    env_loader.load_env([], home)
    assert "NPM-1-TOKEN" not in os.environ
    assert "FOO_KEY" not in os.environ
    assert os.environ["NPM_OK"] == "yes"


def test_no_value_appears_in_captured_output(tmp_path, monkeypatch, capsys):
    home = _write(tmp_path / "h.env", f"SECRET_X={SENTINEL}\n")
    monkeypatch.setenv("USER", SENTINEL)
    monkeypatch.setenv("PASS", SENTINEL)
    env_loader.load_env([], home)
    out = capsys.readouterr()
    assert SENTINEL not in out.out + out.err
    assert "alias USER -> WP_TESTING_USER" in out.out
