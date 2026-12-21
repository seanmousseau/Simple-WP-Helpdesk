"""Pure-Python checks of webhook_roundtrip.py's argument handling (no SMTP, no wp-cli)."""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import webhook_roundtrip  # noqa: E402


def test_no_ticket_id_rejection_builds_a_subject_without_a_tag():
    subject = webhook_roundtrip.build_subject("no_ticket_id", None, "TKT-0042", "roundtrip-abc12345")
    assert "[TKT-" not in subject
    assert "roundtrip-abc12345" in subject


def test_ticket_not_found_still_references_a_missing_uid():
    subject = webhook_roundtrip.build_subject("ticket_not_found", None, "TKT-0042", "m")
    assert "[TKT-999999]" in subject


def test_subject_override_wins_and_the_default_names_the_ticket():
    assert webhook_roundtrip.build_subject("no_ticket_id", "Mine", "TKT-0042", "m") == "Mine"
    assert "[TKT-0042]" in webhook_roundtrip.build_subject(None, None, "TKT-0042", "m")
