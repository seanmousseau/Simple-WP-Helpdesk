"""Tests for the inbound email reference adapter's sender, URL and answer checks.

Run: python3 -I -m unittest discover -s testing/scripts -p test_webhook_notify.py -v
"""

import importlib.util
import json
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


def payload_of(raw):
    message = adapter.BytesParser(policy=adapter.POLICY).parsebytes(raw)
    return adapter.build_payload(message, "a@x.com")


class LoneSurrogateTest(unittest.TestCase):
    """A header or body that decodes to half a surrogate pair must not stop the email for ever."""

    def encodes(self, payload):
        # The webhook reads UTF-8 JSON and refuses a lone surrogate, even written as an escape.
        json.dumps(payload, ensure_ascii=False).encode("utf-8")
        return payload

    def test_readable_replaces_it(self):
        self.assertEqual(adapter.readable("a\ud800b"), "a?b")

    def test_in_an_encoded_subject(self):
        payload = self.encodes(payload_of(b"Subject: [TKT-0001] =?utf-7?q?+2AA-?=\n\nx"))
        self.assertIn("[TKT-0001]", payload["subject"])

    def test_in_a_file_name(self):
        for header in (
            b'Content-Disposition: attachment; filename="=?utf-7?q?+2AA-?=.txt"',
            b"Content-Disposition: attachment; filename*=utf-7''%2B2AA-.txt",
            b"Content-Type: image/png; name*=utf-7''%2B2AA-.png",
        ):
            with self.subTest(header=header):
                self.assertEqual(len(self.encodes(payload_of(header + b"\n\nx"))["attachments"]), 1)

    def test_in_the_body(self):
        self.encodes(payload_of(b"Content-Type: text/plain; charset=utf-7\n\n+2AA-"))

    def test_in_the_sender_is_still_refused(self):
        message = adapter.BytesParser(policy=adapter.POLICY).parsebytes(
            b"From: =?utf-7?q?+2AA-?= <a@x.com>\n\nx"
        )
        self.assertIsNone(adapter.sender_of(message))


class AllowedUrlTest(unittest.TestCase):
    def test_https_and_local_http_only(self):
        for url in ("https://example.com/x", "http://localhost:8080/x", "http://127.0.0.1/x"):
            with self.subTest(url=url):
                self.assertTrue(adapter.is_allowed_url(url))
        for url in ("http://example.com/x", "http://localhost.example.com/x", "file:///etc/hosts", "https://", "http://[", ""):
            with self.subTest(url=url):
                self.assertFalse(adapter.is_allowed_url(url))


class FinalAnswerTest(unittest.TestCase):
    """Which HTTP 200 answers end the delivery (exit 0) and which are retried (exit 75)."""

    def test_webhook_answers_are_final(self):
        for body in ('{"success":true,"attachments_saved":2,"attachments_refused":0}',
                     '{"success":false,"error":"sender_mismatch"}',
                     '{"success":false,"error":"no_ticket_id"}'):
            with self.subTest(body=body):
                self.assertTrue(adapter.is_final_answer(body))

    def test_retryable_answers(self):
        for body in ('{"success":false,"error":"comment_insert_failed"}',
                     "<br /><b>Warning</b>: PHP Request Startup: POST Content-Length exceeds the limit",
                     "[]", "null", '"ok"', ""):
            with self.subTest(body=body):
                self.assertFalse(adapter.is_final_answer(body))


if __name__ == "__main__":
    unittest.main()
