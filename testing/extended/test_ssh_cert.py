"""SSH certificate handling in _ssh.py. A throwaway key and certificates; no network."""

import os
import sys
import time

import paramiko
import pytest
from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _ssh  # noqa: E402


class _Channel:
    def recv_exit_status(self):
        return 0


class _Stream:
    channel = _Channel()

    def read(self):
        return b""

    def close(self):
        pass


class _Client:
    """Stands in for paramiko.SSHClient and records the certificate of each connection."""

    seen: list = []

    def load_system_host_keys(self):
        pass

    def connect(self, **kwargs):
        blob = kwargs["pkey"].public_blob
        assert blob is not None, "connected without the certificate"
        _Client.seen.append(blob.key_blob)

    def exec_command(self, command, timeout=None):
        return _Stream(), _Stream(), _Stream()

    def close(self):
        pass


@pytest.fixture
def key_file(tmp_path, monkeypatch):
    key = Ed25519PrivateKey.generate()
    path = tmp_path / "id_test"
    path.write_bytes(key.private_bytes(
        serialization.Encoding.PEM,
        serialization.PrivateFormat.OpenSSH,
        serialization.NoEncryption(),
    ))
    path.chmod(0o600)
    _Client.seen = []
    monkeypatch.setattr(_ssh.paramiko, "SSHClient", _Client)
    monkeypatch.setenv("SSH_KEY_FILE", str(path))
    return path


def _write_cert(key_file, valid_before, serial):
    """Signs the key with a new throwaway CA and writes <key>-cert.pub."""
    key = serialization.load_ssh_private_key(key_file.read_bytes(), password=None)
    cert = (
        serialization.SSHCertificateBuilder()
        .public_key(key.public_key())
        .serial(serial)
        .type(serialization.SSHCertificateType.USER)
        .valid_principals([b"tester"])
        .valid_after(0)
        .valid_before(valid_before)
        .sign(Ed25519PrivateKey.generate())
    )
    (key_file.parent / (key_file.name + "-cert.pub")).write_bytes(cert.public_bytes())


def test_cert_is_reloaded_on_every_connection(key_file):
    _write_cert(key_file, int(time.time()) + 600, serial=1)
    _ssh.ssh_run(["true"], target="tester@example.invalid")
    _write_cert(key_file, int(time.time()) + 600, serial=2)
    _ssh.ssh_run(["true"], target="tester@example.invalid")

    assert len(_Client.seen) == 2
    assert _Client.seen[0] != _Client.seen[1]


def test_an_expired_cert_fails_with_a_refresh_message(key_file):
    _write_cert(key_file, int(time.time()) - 1, serial=1)

    with pytest.raises(paramiko.SSHException, match="certificate expired.*refresh it"):
        _ssh.ssh_run(["true"], target="tester@example.invalid")

    assert _Client.seen == []


def test_a_key_without_a_cert_is_still_used(key_file, monkeypatch):
    connected = []
    monkeypatch.setattr(_Client, "connect", lambda self, **kw: connected.append(kw["pkey"]))

    _ssh.ssh_run(["true"], target="tester@example.invalid")

    assert connected[0].public_blob is None
