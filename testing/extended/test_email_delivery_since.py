"""--since in email_delivery_check.py, with a fake mailbox (no IMAP server)."""

import email.utils
import os
import sys
import time

# Keep the operator's secrets file out of the test process.
os.environ["SWH_NO_HOME_ENV"] = "1"
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import email_delivery_check  # noqa: E402


class _Mailbox:
    """One message whose Date is `age` seconds old."""

    def __init__(self, age):
        self.raw = (
            "To: client@example.invalid\r\n"
            "Subject: CLAUDE-TEST-since\r\n"
            f"Date: {email.utils.formatdate(time.time() - age, usegmt=True)}\r\n"
            "\r\nbody\r\n"
        ).encode()

    def search(self, charset, criteria):
        return "OK", [b"1"]

    def fetch(self, message_id, parts):
        return "OK", [(b"1", self.raw)]

    def logout(self):
        pass


def _run(monkeypatch, *extra):
    values = {"MAIL_IMAP_PORT": "993"}
    monkeypatch.setattr(email_delivery_check, "env", lambda name: values.get(name, "x"))
    monkeypatch.setattr(email_delivery_check, "connect_imap", lambda *a: _Mailbox(age=500))
    monkeypatch.setattr(sys, "argv", [
        "email_delivery_check.py", "--to", "client@example.invalid",
        "--timeout", "1", "--poll-interval", "1", *extra,
    ])
    return email_delivery_check.main()


def test_since_option_widens_the_search_window(monkeypatch):
    assert _run(monkeypatch) == 1
    assert _run(monkeypatch, "--since", "600") == 0
