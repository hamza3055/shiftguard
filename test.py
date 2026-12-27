"""Black-box HTTP tests with two PHP processes sharing one temporary database."""
import json
import os
import socket
import subprocess
import tempfile
import time
import unittest
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import Request, urlopen

SHIFT = dict(employee="e7", starts="2026-06-01 09:00:00", ends="2026-06-01 17:00:00")


class Reservations(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.urls = []
        for _ in range(2):
            with socket.socket() as sock:
                sock.bind(("127.0.0.1", 0))
                host = "127.0.0.1:%d" % sock.getsockname()[1]
            worker = subprocess.Popen(
                ["php", "-S", host, "api.php"], cwd=Path(__file__).parent,
                env=dict(os.environ, SHIFT_DB=tmp.name + "/test.sqlite"),
                stderr=subprocess.DEVNULL)
            self.addCleanup(worker.wait, timeout=3)
            self.addCleanup(worker.terminate)
            self.urls.append("http://" + host + "/shifts")
            for _ in range(100):
                try:
                    with socket.create_connection((host.split(":")[0], int(host.split(":")[1]))):
                        break
                except OSError:
                    time.sleep(.02)
            else:
                self.fail("Server failed to start")

    def book(self, key, worker=0, **changes):
        request = Request(self.urls[worker], json.dumps(SHIFT | changes).encode(),
                          {"Idempotency-Key": key, "Content-Type": "application/json"})
        try:
            response = urlopen(request, timeout=8)
        except HTTPError as error:
            response = error
        with response:
            return response.status, json.load(response)

    def test_retry(self):
        self.assertEqual(self.book("k"), (201, {"id": 1, "replayed": False}))
        self.assertEqual(self.book("k", 1), (200, {"id": 1, "replayed": True}))
        self.assertEqual(self.book("k", employee="b"), (409, {"error": "key_reused"}))

    def test_boundaries(self):
        self.assertEqual(self.book("a")[0], 201)
        self.assertEqual(self.book("b", starts=SHIFT["ends"], ends="2026-06-02 01:00:00")[0], 201)
        self.assertEqual(self.book("c", employee="e8")[0], 201)
        self.assertEqual(self.book("d", starts="2026-06-01 10:00:00")[1]["error"], "shift_overlap")

    def test_invalid(self):
        for changes in [dict(employee=""), dict(starts="2026-02-30 10:00:00"), dict(ends=SHIFT["starts"])]:
            self.assertEqual(self.book("a", **changes)[0], 422)

    def test_race(self):
        with ThreadPoolExecutor(2) as pool:
            jobs = [pool.submit(self.book, str(i), i) for i in range(2)]
            self.assertEqual(sorted(job.result()[0] for job in jobs), [201, 409])
        with urlopen(self.urls[0] + "?employee=e7", timeout=5) as response:
            self.assertEqual(json.load(response)["shifts"], [dict(SHIFT, id=1)])


if __name__ == "__main__":
    unittest.main(verbosity=2)
