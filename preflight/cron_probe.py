#!/usr/bin/env python3
"""Cron and execution-limit probe. Standard library only, Python 3.6+.

1. Cron reliability: add this to cPanel > Cron Jobs at the shortest interval cPanel accepts
   (try every minute; HostGator documents a 15-minute minimum on shared servers):

       */1 * * * * /usr/bin/python3 /home/CPUSER/ehm-preflight/cron_probe.py >/dev/null 2>&1

   Every run appends one line to cron-probe.log: UTC time, gap since the previous run,
   whether an earlier run still held the lock (overlap), interpreter, TZ and PATH.
   After a few hours: python3 cron_probe.py --summary

2. Execution limit: python3 cron_probe.py --duration 600
   Writes a heartbeat every 5 seconds while doing light CPU work, so the last heartbeat in
   cron-probe-duration.log shows when the host stopped the process (if it did). Run it once
   from SSH and once from cron. Bounded: it stops by itself after --duration seconds.
"""

import argparse
import json
import os
import sys
import time
from datetime import datetime, timezone

try:
    import fcntl
except ImportError:  # Windows, local development only
    fcntl = None

HERE = os.path.dirname(os.path.abspath(__file__))
LOG = os.path.join(HERE, "cron-probe.log")
STATE = os.path.join(HERE, "cron-probe.state")
LOCK = os.path.join(HERE, "cron-probe.lock")
DURATION_LOG = os.path.join(HERE, "cron-probe-duration.log")


def now():
    return datetime.now(timezone.utc)


def tick(hold_seconds):
    started = now()
    previous = None
    try:
        with open(STATE) as fh:
            previous = datetime.fromisoformat(fh.read().strip()) if hasattr(
                datetime, "fromisoformat") else None
    except (OSError, ValueError):
        pass
    gap = (started - previous).total_seconds() if previous else None

    overlap = False
    lock_fh = open(LOCK, "w")
    if fcntl is not None:
        try:
            fcntl.flock(lock_fh, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            overlap = True  # an earlier run is still going: this is what job locks must handle

    entry = {
        "utc": started.isoformat(), "gap_s": round(gap, 1) if gap is not None else None,
        "overlap": overlap, "pid": os.getpid(), "python": sys.version.split()[0],
        "executable": sys.executable, "tz": os.environ.get("TZ"),
        "local": time.strftime("%Y-%m-%d %H:%M:%S %Z"), "path": os.environ.get("PATH"),
        "interactive": sys.stdin.isatty(),
    }
    with open(LOG, "a") as fh:
        fh.write(json.dumps(entry) + "\n")
    with open(STATE, "w") as fh:
        fh.write(started.isoformat())
    if hold_seconds and not overlap:
        time.sleep(hold_seconds)  # optional: keeps the lock to provoke an overlap test
    lock_fh.close()


def duration(limit):
    started = time.time()
    with open(DURATION_LOG, "a") as fh:
        fh.write("start %s pid=%d limit=%ds\n" % (now().isoformat(), os.getpid(), limit))
        fh.flush()
        while time.time() - started < limit:
            busy_until = time.time() + 0.5  # half a second of CPU work every 5 seconds
            n = 0
            while time.time() < busy_until:
                n += 1
            time.sleep(4.5)
            fh.write("alive %s elapsed=%ds cpu=%.1fs\n" % (
                now().isoformat(), time.time() - started, time.process_time()))
            fh.flush()
        fh.write("finished %s: not stopped within %ds\n" % (now().isoformat(), limit))


def summary():
    try:
        with open(LOG) as fh:
            rows = [json.loads(line) for line in fh if line.strip()]
    except OSError:
        print("No cron-probe.log yet: cron has not run this script.")
        return 1
    gaps = [r["gap_s"] for r in rows if r.get("gap_s") is not None]
    print("runs: %d" % len(rows))
    print("first: %s  last: %s" % (rows[0]["utc"], rows[-1]["utc"]))
    if gaps:
        print("gap seconds: min %.0f  max %.0f  avg %.0f" % (min(gaps), max(gaps),
                                                          sum(gaps) / len(gaps)))
    print("overlaps seen: %d" % sum(1 for r in rows if r.get("overlap")))
    print("interpreters: %s" % sorted({r["executable"] for r in rows}))
    print("TZ values: %s" % sorted({str(r.get("tz")) for r in rows}))
    return 0


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--duration", type=int, help="seconds to run with heartbeats (max 1800)")
    parser.add_argument("--hold", type=int, default=0, help="keep the lock this many seconds")
    parser.add_argument("--summary", action="store_true")
    args = parser.parse_args()
    if args.summary:
        return summary()
    if args.duration:
        duration(min(args.duration, 1800))
        return 0
    tick(min(args.hold, 300))
    return 0


if __name__ == "__main__":
    sys.exit(main())
