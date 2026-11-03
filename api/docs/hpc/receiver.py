#!/usr/bin/env python3
"""
Minimal webhook receiver for inspecting Fleetbase payloads.

Runs on the fleetbase docker network so the queue worker can reach it at
http://webhook-receiver:9999/. Every request is appended to payloads.log as
pretty-printed JSON with its headers, and echoed to the container log.

Deliberately local: Fleetbase order payloads carry customer names, phone
numbers and addresses, which should not be sent to a public inspection
service such as webhook.site.
"""

import json
import os
import datetime
from http.server import BaseHTTPRequestHandler, HTTPServer

LOGFILE = os.environ.get("LOGFILE", "/data/payloads.log")
PORT    = int(os.environ.get("PORT", "9999"))


class Receiver(BaseHTTPRequestHandler):
    def _record(self):
        length = int(self.headers.get("Content-Length") or 0)
        raw = self.rfile.read(length) if length else b""

        try:
            body = json.dumps(json.loads(raw.decode("utf-8")), indent=2, ensure_ascii=False)
        except Exception:
            body = raw.decode("utf-8", "replace")

        stamp = datetime.datetime.now().isoformat(timespec="seconds")
        interesting = ("content-type", "user-agent", "x-webhook-signature",
                       "x-fleetbase-signature", "x-webhook-event", "x-signature")
        headers = "\n".join(
            f"  {k}: {v}" for k, v in self.headers.items()
            if k.lower() in interesting
        )

        entry = (
            f"\n{'=' * 72}\n"
            f"{stamp}  {self.command} {self.path}\n"
            f"{'-' * 72}\n"
            f"{headers}\n"
            f"{'-' * 72}\n"
            f"{body}\n"
        )

        with open(LOGFILE, "a", encoding="utf-8") as fh:
            fh.write(entry)
        print(entry, flush=True)

        # Fleetbase treats 2xx as delivered.
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"received":true}')

    def do_POST(self):
        self._record()

    def do_PUT(self):
        self._record()

    def do_GET(self):
        self._record()

    def log_message(self, fmt, *args):
        pass  # suppress default per-request noise; _record already prints


if __name__ == "__main__":
    print("webhook receiver listening on :%d" % PORT, flush=True)
    HTTPServer(("0.0.0.0", PORT), Receiver).serve_forever()
