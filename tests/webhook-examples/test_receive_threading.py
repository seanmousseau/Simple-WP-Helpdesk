"""receive.py must keep answering while one client stalls halfway through a request."""
import hashlib
import hmac
import http.client
import json
import os
import socket
import subprocess
import sys
import time
from pathlib import Path

HERE = Path(__file__).resolve().parent
SECRET = "swhs_test"


def free_port():
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def wait_listening(port):
    deadline = time.time() + 5
    while time.time() < deadline:
        try:
            socket.create_connection(("127.0.0.1", port), 0.2).close()
            return
        except OSError:
            time.sleep(0.05)
    raise AssertionError("receive.py did not start")


def test_a_stalled_client_does_not_block_another(tmp_path):
    port = free_port()
    env = dict(os.environ, SWH_WEBHOOK_SECRET=SECRET, SWH_DEDUP_DB=str(tmp_path / "seen.sqlite"), SWH_PORT=str(port))
    proc = subprocess.Popen([sys.executable, str(HERE / "receive.py")], cwd=HERE, env=env)
    stalled = None
    try:
        wait_listening(port)
        # Headers promise 100 bytes; none follow.
        stalled = socket.create_connection(("127.0.0.1", port))
        stalled.sendall(b"POST / HTTP/1.1\r\nHost: x\r\nContent-Length: 100\r\n\r\n")
        time.sleep(0.3)

        body = json.dumps({"event": "ticket.created", "delivery_id": "d-1"}).encode()
        ts = str(int(time.time()))
        sig = "sha256=" + hmac.new(SECRET.encode(), ts.encode() + b"." + body, hashlib.sha256).hexdigest()
        conn = http.client.HTTPConnection("127.0.0.1", port, timeout=3)
        conn.request("POST", "/", body, {"X-SWH-Timestamp": ts, "X-SWH-Signature": sig, "Content-Length": str(len(body))})
        assert conn.getresponse().status == 204
        conn.close()
    finally:
        if stalled:
            stalled.close()
        proc.terminate()
        try:
            proc.wait(5)
        except subprocess.TimeoutExpired:
            proc.kill()
            proc.wait(5)
