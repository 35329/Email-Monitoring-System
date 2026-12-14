#!/usr/bin/env python3
"""MySQL capability check. Run inside the preflight venv (needs PyMySQL).

    PREFLIGHT_DB_HOST=localhost PREFLIGHT_DB_NAME=cpuser_ehm PREFLIGHT_DB_USER=cpuser_ehm \
        python check_mysql.py

The password comes from PREFLIGHT_DB_PASSWORD or an interactive prompt. The script creates
one table named preflight_probe, uses it, and drops it again. It touches nothing else.
"""

import getpass
import json
import os
import sys
import time
from datetime import datetime, timezone

import pymysql

RESULTS = []


def record(name, status, detail=""):
    RESULTS.append({"check": name, "status": status, "detail": str(detail)})
    print("[%s] %-28s %s" % (status, name, detail))


def connect():
    password = os.environ.get("PREFLIGHT_DB_PASSWORD", "")
    return pymysql.connect(
        host=os.environ.get("PREFLIGHT_DB_HOST", "localhost"),
        port=int(os.environ.get("PREFLIGHT_DB_PORT", "3306")),
        user=os.environ["PREFLIGHT_DB_USER"],
        password=password,
        database=os.environ["PREFLIGHT_DB_NAME"],
        charset="utf8mb4",
        connect_timeout=15,
        autocommit=False,
    )


def scalar(cur, sql, *args):
    cur.execute(sql, args)
    row = cur.fetchone()
    return row[0] if row else None


def main():
    try:
        conn = connect()
    except Exception as exc:  # noqa: BLE001
        record("connect", "FAIL", "%s: %s" % (type(exc).__name__, exc))
        return 1
    record("connect", "PASS", "connected")
    cur = conn.cursor()

    version = scalar(cur, "SELECT VERSION()")
    is_mariadb = "mariadb" in version.lower()
    record("server version", "INFO", version)
    for var in ("default_storage_engine", "sql_mode", "time_zone", "system_time_zone",
                "max_connections", "max_user_connections", "wait_timeout",
                "innodb_lock_wait_timeout", "character_set_server", "max_allowed_packet"):
        cur.execute("SHOW VARIABLES LIKE %s", (var,))
        row = cur.fetchone()
        record(var, "INFO", row[1] if row else "(not reported)")

    cur.execute("SELECT ENGINE, SUPPORT FROM information_schema.ENGINES WHERE ENGINE='InnoDB'")
    row = cur.fetchone()
    record("InnoDB", "PASS" if row and row[1] in ("YES", "DEFAULT") else "FAIL", row)
    record("UTC_TIMESTAMP", "INFO", "%s (script UTC %s)" % (
        scalar(cur, "SELECT UTC_TIMESTAMP()"), datetime.now(timezone.utc).replace(microsecond=0)))

    try:
        cur.execute("DROP TABLE IF EXISTS preflight_probe")
        cur.execute(
            "CREATE TABLE preflight_probe (id INT PRIMARY KEY AUTO_INCREMENT,"
            " k VARCHAR(64) NOT NULL UNIQUE, state VARCHAR(16) NOT NULL,"
            " created_at DATETIME(6) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4")
        cur.executemany("INSERT INTO preflight_probe (k, state, created_at) VALUES (%s,'q',UTC_TIMESTAMP(6))",
                        [("job-%d" % i,) for i in range(5)])
        conn.commit()
        record("create/insert InnoDB", "PASS", "5 rows")
    except Exception as exc:  # noqa: BLE001
        record("create/insert InnoDB", "FAIL", exc)
        return finish(1)

    # Idempotency: unique key rejects a duplicate job (edge case: cron runs twice).
    try:
        cur.execute("INSERT INTO preflight_probe (k, state, created_at) VALUES ('job-1','q',UTC_TIMESTAMP(6))")
        conn.commit()
        record("unique constraint", "FAIL", "duplicate accepted")
    except pymysql.err.IntegrityError:
        conn.rollback()
        record("unique constraint", "PASS", "duplicate rejected")

    # Job claiming: FOR UPDATE SKIP LOCKED (MySQL 8.0.1+, MariaDB 10.6+) lets two cron
    # processes take different jobs without waiting. Fallback design: GET_LOCK + claim UPDATE.
    try:
        cur.execute("SELECT id FROM preflight_probe WHERE state='q' ORDER BY id LIMIT 2 FOR UPDATE SKIP LOCKED")
        first = [r[0] for r in cur.fetchall()]
        conn2 = connect()
        cur2 = conn2.cursor()
        cur2.execute("SELECT id FROM preflight_probe WHERE state='q' ORDER BY id LIMIT 2 FOR UPDATE SKIP LOCKED")
        second = [r[0] for r in cur2.fetchall()]
        conn2.rollback()
        conn2.close()
        conn.rollback()
        ok = first and second and not set(first) & set(second)
        record("SKIP LOCKED", "PASS" if ok else "WARN", "first=%s second=%s" % (first, second))
    except Exception as exc:  # noqa: BLE001
        conn.rollback()
        record("SKIP LOCKED", "WARN", "unsupported (%s); queue will use GET_LOCK claims" % exc)

    lock = scalar(cur, "SELECT GET_LOCK('ehm_preflight', 0)")
    if lock == 1:
        conn2 = connect()
        other = scalar(conn2.cursor(), "SELECT GET_LOCK('ehm_preflight', 0)")
        conn2.close()
        scalar(cur, "SELECT RELEASE_LOCK('ehm_preflight')")
        record("GET_LOCK", "PASS" if other == 0 else "WARN",
               "second session blocked" if other == 0 else "second session also got the lock")
    else:
        record("GET_LOCK", "FAIL", "could not take a named lock")

    started = time.time()
    for _ in range(20):
        cur.execute("SELECT 1")
        cur.fetchall()
    record("20 round trips", "INFO", "%.0f ms" % ((time.time() - started) * 1000))

    cur.execute("DROP TABLE IF EXISTS preflight_probe")
    conn.commit()
    record("cleanup", "PASS", "preflight_probe dropped")
    if is_mariadb:
        record("note", "INFO", "MariaDB: use MySQL-compatible SQL only; checked features above")
    return finish(0)


def finish(code):
    out = os.path.join(os.path.dirname(os.path.abspath(__file__)), "mysql-report.json")
    with open(out, "w") as fh:
        json.dump(RESULTS, fh, indent=2)
    print("Report written to %s (no password in it)" % out)
    return code


if __name__ == "__main__":
    if not os.environ.get("PREFLIGHT_DB_PASSWORD") and sys.stdin.isatty():
        os.environ["PREFLIGHT_DB_PASSWORD"] = getpass.getpass("MySQL password: ")
    sys.exit(main())
