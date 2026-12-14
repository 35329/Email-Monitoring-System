#!/usr/bin/env python3
"""Hosting preflight checks for the Email Health Monitor.

Runs on the HostGator account BEFORE any package is installed: standard library only,
compatible with Python 3.6+. It never prints or stores passwords.

Usage (from an SSH session or a cron job):

    python3 preflight.py --hostgator-mail-host mail.yourdomain.com
    python3 preflight.py --hostgator-mail-host mail.yourdomain.com --auth
    python3 preflight.py --hostgator-mail-host mail.yourdomain.com --e2e

--auth and --e2e need TEST mailbox credentials (never an employee's) in environment
variables; see preflight.env.example. The report is written to preflight-report-<utc>.json
next to this script and printed as a summary.
"""

import argparse
import email.utils
import getpass
import glob
import imaplib
import json
import os
import platform
import shutil
import smtplib
import socket
import ssl
import subprocess
import sys
import time
import uuid
from datetime import datetime, timezone

try:  # not available on Windows; the checks still run locally for development
    import resource
except ImportError:  # pragma: no cover
    resource = None

# Python 3.6 compatibility: these names arrived in 3.7
CertError = getattr(ssl, "SSLCertVerificationError", ssl.SSLError)

HOSTINGER_SMTP = "smtp.hostinger.com"
HOSTINGER_IMAP = "imap.hostinger.com"
TIMEOUT = 15

RESULTS = []


def record(group, name, status, detail=None, **data):
    """status: PASS, FAIL, WARN, INFO, SKIP."""
    item = {"group": group, "check": name, "status": status}
    if detail:
        item["detail"] = detail
    if data:
        item["data"] = data
    RESULTS.append(item)
    marker = {"PASS": "[ ok ]", "FAIL": "[FAIL]", "WARN": "[warn]", "INFO": "[info]",
              "SKIP": "[skip]"}[status]
    line = "%s %-10s %s" % (marker, group, name)
    if detail:
        line += " - " + detail
    print(line)
    sys.stdout.flush()


def run(cmd):
    try:
        proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                                universal_newlines=True)
        out, _ = proc.communicate(timeout=20)
        return proc.returncode, out.strip()
    except Exception as exc:  # noqa: BLE001 - report whatever went wrong
        return None, "%s: %s" % (type(exc).__name__, exc)


def safe_error(exc):
    """Exception text without anything that could be a credential."""
    text = "%s: %s" % (type(exc).__name__, exc)
    for var in ("PREFLIGHT_A_PASSWORD", "PREFLIGHT_B_PASSWORD"):
        secret = os.environ.get(var)
        if secret:
            text = text.replace(secret, "***")
    return text[:500]


# --------------------------------------------------------------------------- environment

def check_environment():
    g = "env"
    v = sys.version_info
    status = "PASS" if v >= (3, 10) else ("WARN" if v >= (3, 8) else "FAIL")
    record(g, "python version", status, platform.python_version(),
           executable=sys.executable, target="3.10+ preferred, 3.8 minimum")
    record(g, "platform", "INFO", platform.platform(), libc=" ".join(platform.libc_ver()))
    record(g, "openssl", "PASS" if ssl.OPENSSL_VERSION_INFO >= (1, 1, 1) else "FAIL",
           ssl.OPENSSL_VERSION, note="TLS 1.2/1.3 to mail servers needs OpenSSL 1.1.1+")
    paths = ssl.get_default_verify_paths()
    ca_ok = bool((paths.cafile and os.path.exists(paths.cafile)) or
                 (paths.capath and os.path.isdir(paths.capath)))
    record(g, "CA certificates", "PASS" if ca_ok else "WARN",
           "%s | %s" % (paths.cafile, paths.capath))
    record(g, "user / home", "INFO", "%s %s" % (getpass.getuser(), os.path.expanduser("~")),
           cwd=os.getcwd())
    record(g, "timezone", "INFO", "TZ=%s local=%s" % (os.environ.get("TZ", "(unset)"),
                                                    time.strftime("%Z %z")),
           utc_now=datetime.now(timezone.utc).isoformat())

    found = set()
    patterns = ["/opt/alt/python*/bin/python3*", "/usr/bin/python3*", "/usr/local/bin/python3*",
                os.path.expanduser("~/.local/bin/python3*")]
    for pattern in patterns:
        for exe in glob.glob(pattern):
            if os.access(exe, os.X_OK) and not exe.endswith("-config"):
                found.add(exe)
    versions = {}
    for exe in sorted(found):
        code, out = run([exe, "-c", "import sys;print('%d.%d.%d'%sys.version_info[:3])"])
        if code == 0:
            versions[exe] = out
    best = max(versions.values(), key=lambda s: tuple(int(p) for p in s.split(".")),
               default=None) if versions else None
    record(g, "installed pythons", "INFO", "highest %s" % best if best else "none found",
           interpreters=versions)

    record(g, "cPanel", "INFO", _read("/usr/local/cpanel/version") or "version file not readable")
    cloudlinux = os.path.isdir("/opt/alt") or os.path.exists("/proc/lve")
    selector = shutil.which("selectorctl") or shutil.which("cloudlinux-selector")
    record(g, "CloudLinux / Python selector", "INFO" if (cloudlinux or selector) else "WARN",
           "CloudLinux=%s selector tool=%s" % (cloudlinux, selector or "not found"),
           note="'Setup Python App' in cPanel normally needs CloudLinux; confirm in cPanel UI")
    passenger = shutil.which("passenger-config") or os.path.isdir("/opt/cpanel/ea-ruby27") \
        or bool(glob.glob("/usr/local/apache/modules/mod_passenger*")) \
        or bool(glob.glob("/etc/apache2/modules/mod_passenger*"))
    record(g, "Passenger hint", "INFO", "found" if passenger else "no local sign (may be hidden)")


def _read(path):
    try:
        with open(path) as fh:
            return fh.read().strip()
    except OSError:
        return None


def check_limits():
    g = "limits"
    if resource is None:
        record(g, "rlimits", "SKIP", "resource module unavailable on this OS")
    else:
        names = ["RLIMIT_CPU", "RLIMIT_AS", "RLIMIT_NPROC", "RLIMIT_NOFILE", "RLIMIT_FSIZE"]
        limits = {}
        for name in names:
            if hasattr(resource, name):
                soft, hard = resource.getrlimit(getattr(resource, name))
                limits[name] = {"soft": _fmt_limit(soft), "hard": _fmt_limit(hard)}
        cpu = limits.get("RLIMIT_CPU", {}).get("soft")
        record(g, "rlimits", "INFO", "CPU seconds soft=%s" % cpu, limits=limits)
    record(g, "cpu count", "INFO", str(os.cpu_count()))
    mem = _read("/proc/meminfo")
    if mem:
        record(g, "memory", "INFO", mem.splitlines()[0])
    for path in ("/proc/lve/list", "/sys/fs/cgroup/memory.max", "/sys/fs/cgroup/pids.max",
                 "/sys/fs/cgroup/cpu.max"):
        value = _read(path)
        if value is not None:
            record(g, os.path.basename(path), "INFO", value.splitlines()[0][:200])
    code, out = run(["quota", "-s"])
    if code is not None and out:
        record(g, "disk quota", "INFO", out.splitlines()[-1][:200])
    record(g, "long-running processes", "INFO",
           "measured separately by cron_probe.py (run it from cron and with --duration)")


def _fmt_limit(value):
    return "unlimited" if resource is not None and value == resource.RLIM_INFINITY else value


def check_tooling():
    g = "tooling"
    try:
        import venv  # noqa: F401
        record(g, "venv module", "PASS", "available")
    except ImportError:
        record(g, "venv module", "FAIL", "missing: virtual environments may need cPanel's tool")
    try:
        import ensurepip  # noqa: F401
        record(g, "ensurepip", "PASS", "available")
    except ImportError:
        record(g, "ensurepip", "WARN", "missing: pip may have to come from the host's python")
    code, out = run([sys.executable, "-m", "pip", "--version"])
    record(g, "pip", "PASS" if code == 0 else "WARN", out.splitlines()[0] if out else "")
    for tool in ("gcc", "mysql", "crontab", "openssl"):
        path = shutil.which(tool)
        record(g, tool, "INFO" if path else "WARN", path or "not on PATH",
               note="gcc missing means packages must have binary wheels" if tool == "gcc" else None)
    try:
        import pymysql  # noqa: F401
        record(g, "PyMySQL", "INFO", "importable (run check_mysql.py)")
    except ImportError:
        record(g, "PyMySQL", "INFO", "not installed yet: run check_packages.sh, then check_mysql.py")


# --------------------------------------------------------------------------- network

def tls_context():
    ctx = ssl.create_default_context()  # verifies certificate and hostname; never disabled
    if hasattr(ssl, "TLSVersion"):
        ctx.minimum_version = ssl.TLSVersion.TLSv1_2
    return ctx


def check_dns(host):
    started = time.time()
    try:
        infos = socket.getaddrinfo(host, None, 0, socket.SOCK_STREAM)
        addrs = sorted({i[4][0] for i in infos})
        record("dns", host, "PASS", ", ".join(addrs[:4]),
               ms=int((time.time() - started) * 1000))
        return True
    except socket.gaierror as exc:
        record("dns", host, "FAIL", safe_error(exc))
        return False


def check_tcp(host, port, informational=False):
    started = time.time()
    try:
        sock = socket.create_connection((host, port), timeout=TIMEOUT)
        sock.close()
        record("tcp", "%s:%d" % (host, port), "INFO" if informational else "PASS", "connected",
               ms=int((time.time() - started) * 1000))
        return True
    except Exception as exc:  # noqa: BLE001
        status = "INFO" if informational else "FAIL"
        detail = safe_error(exc)
        if isinstance(exc, socket.timeout) or "timed out" in detail:
            detail += " (often a blocked outbound port on shared hosting)"
        record("tcp", "%s:%d" % (host, port), status, detail)
        return False


def _cert_summary(sock):
    cert = sock.getpeercert() or {}
    subject = dict(x[0] for x in cert.get("subject", ()))
    return {"subject_cn": subject.get("commonName"), "not_after": cert.get("notAfter"),
            "tls_version": sock.version(), "cipher": (sock.cipher() or [None])[0]}


def check_smtp(host, port, security):
    """Banner, EHLO, TLS with verification; reports AUTH and DSN support. No login."""
    name = "%s:%d %s" % (host, port, security)
    started = time.time()
    try:
        if security == "ssl":
            client = smtplib.SMTP_SSL(host, port, timeout=TIMEOUT, context=tls_context())
        else:
            client = smtplib.SMTP(host, port, timeout=TIMEOUT)
        try:
            client.ehlo()
            if security == "starttls":
                if not client.has_extn("starttls"):
                    record("smtp", name, "FAIL", "server does not offer STARTTLS; refusing plaintext")
                    return
                client.starttls(context=tls_context())
                client.ehlo()
            cert = _cert_summary(client.sock)
            # Extensions before login; DSN can in rare cases appear only after AUTH.
            auth = client.esmtp_features.get("auth", "").strip()
            dsn = client.has_extn("dsn")
            record("smtp", name, "PASS", "TLS ok, AUTH=%s DSN=%s" % (auth or "none", dsn),
                   ms=int((time.time() - started) * 1000), dsn=dsn, auth=auth,
                   size=client.esmtp_features.get("size"), **cert)
        finally:
            _quietly(client.quit)
    except CertError as exc:
        record("smtp", name, "FAIL", "certificate rejected: " + safe_error(exc))
    except Exception as exc:  # noqa: BLE001
        record("smtp", name, "FAIL", safe_error(exc))


def check_imap(host, port):
    name = "%s:%d ssl" % (host, port)
    started = time.time()
    try:
        client = _imap_connect(host, port)
        try:
            caps = " ".join(c if isinstance(c, str) else c.decode() for c in client.capabilities)
            record("imap", name, "PASS", "TLS ok", capabilities=caps,
                   ms=int((time.time() - started) * 1000), **_cert_summary(client.sock))
        finally:
            _quietly(client.logout)
    except CertError as exc:
        record("imap", name, "FAIL", "certificate rejected: " + safe_error(exc))
    except Exception as exc:  # noqa: BLE001
        record("imap", name, "FAIL", safe_error(exc))


def _imap_connect(host, port):
    if sys.version_info >= (3, 9):
        return imaplib.IMAP4_SSL(host, port, ssl_context=tls_context(), timeout=TIMEOUT)
    socket.setdefaulttimeout(TIMEOUT)
    try:
        return imaplib.IMAP4_SSL(host, port, ssl_context=tls_context())
    finally:
        socket.setdefaulttimeout(None)


def _quietly(fn):
    try:
        fn()
    except Exception:  # noqa: BLE001,S110 - closing a connection we no longer need
        pass


def check_clock(url):
    """Compares the server clock with an HTTPS Date header (edge case: incorrect clock)."""
    import urllib.request
    try:
        req = urllib.request.Request(url, method="HEAD",
                                     headers={"User-Agent": "preflight-check"})
        with urllib.request.urlopen(req, timeout=TIMEOUT, context=tls_context()) as resp:
            remote = email.utils.parsedate_to_datetime(resp.headers["Date"])
        skew = (datetime.now(timezone.utc) - remote).total_seconds()
        status = "PASS" if abs(skew) < 30 else ("WARN" if abs(skew) < 120 else "FAIL")
        record("clock", "skew vs " + url, status, "%.1f s" % skew)
    except Exception as exc:  # noqa: BLE001
        record("clock", "skew vs " + url, "WARN", safe_error(exc))


# --------------------------------------------------------------------------- credentials

def mailbox_from_env(prefix):
    keys = ["ADDRESS", "SMTP_HOST", "SMTP_PORT", "SMTP_SECURITY", "SMTP_USER",
            "IMAP_HOST", "IMAP_PORT", "IMAP_USER"]
    box = {k.lower(): os.environ.get("PREFLIGHT_%s_%s" % (prefix, k)) for k in keys}
    if not box["address"]:
        return None
    box["smtp_user"] = box["smtp_user"] or box["address"]
    box["imap_user"] = box["imap_user"] or box["address"]
    box["smtp_port"] = int(box["smtp_port"] or 465)
    box["imap_port"] = int(box["imap_port"] or 993)
    box["smtp_security"] = box["smtp_security"] or ("ssl" if box["smtp_port"] == 465 else "starttls")
    box["password"] = os.environ.get("PREFLIGHT_%s_PASSWORD" % prefix)
    if not box["password"] and sys.stdin.isatty():
        box["password"] = getpass.getpass("Password for TEST mailbox %s: " % box["address"])
    return box


def smtp_login(box):
    if box["smtp_security"] == "ssl":
        client = smtplib.SMTP_SSL(box["smtp_host"], box["smtp_port"], timeout=TIMEOUT,
                                  context=tls_context())
        client.ehlo()
    else:
        client = smtplib.SMTP(box["smtp_host"], box["smtp_port"], timeout=TIMEOUT)
        client.ehlo()
        client.starttls(context=tls_context())
        client.ehlo()
    client.login(box["smtp_user"], box["password"])
    return client


def imap_login(box):
    client = _imap_connect(box["imap_host"], box["imap_port"])
    client.login(box["imap_user"], box["password"])
    return client


def check_auth(box, label):
    try:
        client = smtp_login(box)
        _quietly(client.quit)
        record("auth", "%s SMTP login" % label, "PASS", box["smtp_host"])
    except smtplib.SMTPAuthenticationError as exc:
        record("auth", "%s SMTP login" % label, "FAIL", "rejected: %s %s" % (
            exc.smtp_code, exc.smtp_error.decode(errors="replace")[:200]))
    except Exception as exc:  # noqa: BLE001
        record("auth", "%s SMTP login" % label, "FAIL", safe_error(exc))
    try:
        client = imap_login(box)
        typ, data = client.select("INBOX", readonly=True)  # read-only: nothing is changed
        _quietly(client.logout)
        record("auth", "%s IMAP login" % label, "PASS", "INBOX messages=%s" % data[0].decode())
    except Exception as exc:  # noqa: BLE001
        record("auth", "%s IMAP login" % label, "FAIL", safe_error(exc))


def check_e2e(sender, receiver, wait_seconds):
    """Sends one message A -> B and proves arrival in B's INBOX by a unique test id."""
    test_id = "PREFLIGHT-%s-%s" % (datetime.now(timezone.utc).strftime("%Y%m%d%H%M%S"),
                                   uuid.uuid4().hex[:8].upper())
    subject = "[EMAIL-MONITOR] %s" % test_id
    msg_id = email.utils.make_msgid(domain=sender["address"].split("@")[-1])
    body = ("This is an automated email delivery verification test.\r\n"
            "Test ID: %s\r\n" % test_id)
    message = ("From: %s\r\nTo: %s\r\nSubject: %s\r\nMessage-ID: %s\r\nDate: %s\r\n"
               "X-Email-Monitor-Test-Id: %s\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n%s"
               % (sender["address"], receiver["address"], subject, msg_id,
                  email.utils.formatdate(usegmt=True), test_id, body))
    name = "%s -> %s" % (sender["address"], receiver["address"])
    try:
        client = smtp_login(sender)
        refused = client.sendmail(sender["address"], [receiver["address"]], message)
        _quietly(client.quit)
        if refused:
            record("e2e", name, "FAIL", "recipient refused: %r" % refused)
            return
        accepted_at = time.time()
        record("e2e", "SMTP accepted", "INFO", test_id,
               note="SMTP acceptance is not delivery; waiting for IMAP proof")
    except Exception as exc:  # noqa: BLE001
        record("e2e", name, "FAIL", "send failed: " + safe_error(exc))
        return

    deadline = accepted_at + wait_seconds
    delay = 10
    while time.time() < deadline:
        time.sleep(min(delay, max(1, deadline - time.time())))
        try:
            client = imap_login(receiver)
            try:
                client.select("INBOX", readonly=True)
                typ, data = client.uid("SEARCH", None, "HEADER", "Subject", test_id)
                uids = data[0].split() if typ == "OK" and data and data[0] else []
                if uids:
                    # headers only, with PEEK: the message is not marked read
                    typ, fetched = client.uid("FETCH", uids[-1],
                                              "(BODY.PEEK[HEADER.FIELDS (FROM TO MESSAGE-ID)])")
                    headers = fetched[0][1].decode(errors="replace") if fetched and fetched[0] else ""
                    ok = sender["address"].lower() in headers.lower() and \
                        receiver["address"].lower() in headers.lower()
                    record("e2e", name, "PASS" if ok else "WARN",
                           "arrived after %.0f s" % (time.time() - accepted_at),
                           test_id=test_id, headers_match=ok)
                    return
            finally:
                _quietly(client.logout)
        except Exception as exc:  # noqa: BLE001
            record("e2e", "IMAP poll", "WARN", safe_error(exc))
        delay = min(delay * 2, 60)
    record("e2e", name, "WARN",
           "not in INBOX after %d s (delayed, spam folder or downstream rejection)" % wait_seconds,
           test_id=test_id)


# --------------------------------------------------------------------------- main

def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    parser.add_argument("--hostgator-mail-host",
                        help="mail server from cPanel > Email Accounts > Connect Devices")
    parser.add_argument("--extra", action="append", default=[], metavar="HOST:PORT:KIND",
                        help="additional target; KIND is smtp-ssl, smtp-starttls or imap")
    parser.add_argument("--auth", action="store_true",
                        help="log in to TEST mailboxes A and B (env vars, see preflight.env.example)")
    parser.add_argument("--e2e", action="store_true",
                        help="send A->B and B->A and verify arrival by IMAP (implies --auth)")
    parser.add_argument("--wait", type=int, default=300, help="e2e delivery wait in seconds")
    parser.add_argument("--clock-url", default="https://www.cloudflare.com/")
    parser.add_argument("--skip-network", action="store_true")
    args = parser.parse_args()

    started = datetime.now(timezone.utc)
    print("Email Health Monitor preflight, %s UTC" % started.strftime("%Y-%m-%d %H:%M:%S"))
    check_environment()
    check_limits()
    check_tooling()

    if not args.skip_network:
        targets = [(HOSTINGER_SMTP, 465, "smtp-ssl"), (HOSTINGER_SMTP, 587, "smtp-starttls"),
                   (HOSTINGER_IMAP, 993, "imap")]
        if args.hostgator_mail_host:
            h = args.hostgator_mail_host
            targets += [(h, 465, "smtp-ssl"), (h, 587, "smtp-starttls"), (h, 993, "imap")]
        else:
            record("config", "HostGator mail host", "SKIP",
                   "pass --hostgator-mail-host (from cPanel Connect Devices); not guessed")
        for spec in args.extra:
            host, port, kind = spec.rsplit(":", 2)
            targets.append((host, int(port), kind))
        for host in sorted({t[0] for t in targets}):
            check_dns(host)
            check_tcp(host, 25, informational=True)  # commonly blocked; the product never uses 25
        for host, port, kind in targets:
            if not check_tcp(host, port):
                continue
            if kind == "imap":
                check_imap(host, port)
            else:
                check_smtp(host, port, "ssl" if kind == "smtp-ssl" else "starttls")
        check_clock(args.clock_url)

    if args.auth or args.e2e:
        box_a, box_b = mailbox_from_env("A"), mailbox_from_env("B")
        for label, box in (("A", box_a), ("B", box_b)):
            if box is None:
                record("auth", "mailbox " + label, "SKIP", "PREFLIGHT_%s_ADDRESS not set" % label)
            elif not box["password"]:
                record("auth", "mailbox " + label, "SKIP", "no password given")
            else:
                check_auth(box, label)
        if args.e2e:
            if box_a and box_b and box_a["password"] and box_b["password"]:
                check_e2e(box_a, box_b, args.wait)
                check_e2e(box_b, box_a, args.wait)
            else:
                record("e2e", "end-to-end", "SKIP", "needs TEST mailboxes A and B")

    counts = {}
    for item in RESULTS:
        counts[item["status"]] = counts.get(item["status"], 0) + 1
    report = {"tool": "email-health-monitor preflight", "version": 1,
              "started_at": started.isoformat(),
              "finished_at": datetime.now(timezone.utc).isoformat(),
              "summary": counts, "results": RESULTS}
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)),
                       "preflight-report-%s.json" % started.strftime("%Y%m%dT%H%M%SZ"))
    with open(out, "w") as fh:
        json.dump(report, fh, indent=2, default=str)
    print("\nSummary: %s" % ", ".join("%s=%d" % kv for kv in sorted(counts.items())))
    print("Report written to %s (contains no passwords)" % out)
    return 1 if counts.get("FAIL") else 0


if __name__ == "__main__":
    sys.exit(main())
