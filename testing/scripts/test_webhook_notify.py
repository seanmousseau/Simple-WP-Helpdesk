"""Tests for the inbound email reference adapter's sender and URL checks.

Run: python3 -I -m unittest discover -s testing/scripts -p test_webhook_notify.py -v
"""

import importlib.util
import os
import sys
import unittest
from email import policy
from email.parser import BytesParser

sys.dont_write_bytecode = True
_PATH = os.path.join(
    os.path.dirname(os.path.abspath(__file__)),
    "..", "..", "docs", "examples", "inbound-email", "dovecot-sieve", "webhook-notify.py",
)
_SPEC = importlib.util.spec_from_file_location("webhook_notify", _PATH)
adapter = importlib.util.module_from_spec(_SPEC)
_SPEC.loader.exec_module(adapter)


def sender_of(*from_headers):
    raw = b"".join(b"From: " + value.encode("utf-8") + b"\n" for value in from_headers)
    return adapter.sender_of(BytesParser(policy=policy.default).parsebytes(raw + b"\nx"))


class SenderOfTest(unittest.TestCase):
    def test_accepted(self):
        cases = {
            "client@x.com": "client@x.com",
            "Client <client@x.com>": '"Client" <client@x.com>',
            '"Doe, Jane" <j@x.com>': '"Doe, Jane" <j@x.com>',
            "Dr. J. Smith <j@x.com>": '"Dr. J. Smith" <j@x.com>',
            "José <a@x.com>": '"José" <a@x.com>',
            "=?utf-8?q?Ren=C3=A9?= <r@x.com>": '"René" <r@x.com>',
            '"client@x.com" <attacker@y.com>': '"client@x.com" <attacker@y.com>',
        }
        for header, expected in cases.items():
            with self.subTest(header=header):
                self.assertEqual(sender_of(header), expected)

    def test_refused(self):
        cases = (
            "=?utf-8?q?client=40x.com?=",
            "Eve <=?utf-8?q?client?=@x.com>",
            "team: client@x.com;",
            "a@x.com, b@y.com",
            "client@x.com <attacker@y.com>",
            "<client@x.com> attacker@y.com",
            "Smith, John <a@x.com>",
            "josé@x.com",
            "",
        )
        for header in cases:
            with self.subTest(header=header):
                self.assertIsNone(sender_of(header))

    def test_two_from_headers_are_refused(self):
        self.assertIsNone(sender_of("a@x.com", "b@y.com"))


class AllowedUrlTest(unittest.TestCase):
    def test_https_and_local_http_only(self):
        for url in ("https://example.com/x", "http://localhost:8080/x", "http://127.0.0.1/x"):
            with self.subTest(url=url):
                self.assertTrue(adapter.is_allowed_url(url))
        for url in ("http://example.com/x", "http://localhost.example.com/x", "file:///etc/hosts", "https://", "http://[", ""):
            with self.subTest(url=url):
                self.assertFalse(adapter.is_allowed_url(url))


if __name__ == "__main__":
    unittest.main()
