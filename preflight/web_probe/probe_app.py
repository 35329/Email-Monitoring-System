"""Minimal WSGI app (standard library only) that answers the web-hosting questions:

* Does Passenger (cPanel "Setup Python App") or CGI run Python here, and which version?
* Is it long-lived (Passenger) or a new process per request (CGI)?
* Can the Hostinger frontend call it with CORS and a session cookie?

Served by passenger_wsgi.py (Python app) or probe.cgi (CGI fallback). Remove it after the
preflight: it reports interpreter details.

Endpoints (relative to where it is mounted):
  GET  /            JSON: interpreter, server, process id and uptime
  POST /cookie      sets an HttpOnly, Secure, SameSite=Lax test cookie (no real session)
  GET  /cookie      reports whether the test cookie came back
Set PROBE_ALLOWED_ORIGIN (e.g. https://app.example.com) to allow that frontend origin.
"""

import json
import os
import platform
import sys
import time

STARTED = time.time()
COUNTER = {"requests": 0}


def application(environ, start_response):
    COUNTER["requests"] += 1
    origin = environ.get("HTTP_ORIGIN", "")
    allowed = os.environ.get("PROBE_ALLOWED_ORIGIN", "")
    headers = [("Content-Type", "application/json"), ("Cache-Control", "no-store")]
    if allowed and origin == allowed:
        headers += [("Access-Control-Allow-Origin", origin),
                    ("Access-Control-Allow-Credentials", "true"),
                    ("Access-Control-Allow-Methods", "GET, POST, OPTIONS"),
                    ("Access-Control-Allow-Headers", "Content-Type, X-CSRF-Token"),
                    ("Vary", "Origin")]

    method = environ.get("REQUEST_METHOD", "GET")
    path = (environ.get("PATH_INFO") or "/").rstrip("/") or "/"
    body = {"ok": True}

    if method == "OPTIONS":
        start_response("204 No Content", headers)
        return [b""]
    if path.endswith("/cookie") and method == "POST":
        headers.append(("Set-Cookie", "ehm_probe=1; Path=/; HttpOnly; Secure; SameSite=Lax; Max-Age=600"))
        body = {"ok": True, "cookie": "set"}
    elif path.endswith("/cookie"):
        body = {"ok": True, "cookie_returned": "ehm_probe=1" in environ.get("HTTP_COOKIE", "")}
    else:
        body = {
            "ok": True,
            "python": sys.version.split()[0],
            "implementation": platform.python_implementation(),
            "executable": sys.executable,
            "server_software": environ.get("SERVER_SOFTWARE"),
            "gateway": environ.get("GATEWAY_INTERFACE") or "wsgi",
            "wsgi_multithread": environ.get("wsgi.multithread"),
            "wsgi_multiprocess": environ.get("wsgi.multiprocess"),
            "pid": os.getpid(),
            "process_uptime_s": round(time.time() - STARTED, 1),
            "requests_in_this_process": COUNTER["requests"],
            "https": environ.get("HTTPS") or environ.get("wsgi.url_scheme"),
            "origin_seen": origin or None,
            "origin_allowed": bool(allowed and origin == allowed),
        }
    data = json.dumps(body).encode("utf-8")
    headers.append(("Content-Length", str(len(data))))
    start_response("200 OK", headers)
    return [data]
