# Email Health Monitor

Multi-project platform that checks whether employee mailboxes can send and receive mail. It
proves delivery end to end (the message must arrive, found by IMAP) and explains failures in
plain English. It runs on existing shared hosting: React static build on Hostinger Business,
Flask (or Laravel if Python is not usable there) + MySQL + cron on HostGator Baby. No VPS, cloud, Docker or queue services.

## Status

**Phase 1: hosting compatibility.** Only the preflight toolkit exists. Application code starts
once the preflight results confirm what the HostGator account supports.

- Architecture and risks: [docs/architecture.md](docs/architecture.md)
- How to run the checks: [deployment/compatibility/preflight-checks.md](deployment/compatibility/preflight-checks.md)

## Layout

```
preflight/                 hosting checks (standard library, Python 3.6+)
  preflight.py             environment, limits, DNS/TCP/TLS, SMTP/IMAP, logins, end-to-end
  check_packages.sh        venv + install + import of the backend packages
  check_mysql.py           MySQL version, InnoDB, unique keys, SKIP LOCKED, GET_LOCK
  cron_probe.py            cron interval, overlap and execution-time limit
  web_probe/               Passenger/CGI WSGI probe and frontend-to-API CORS/cookie page
  php/php_probe.php        PHP fallback: version, extensions, limits, sodium, mail TLS
docs/                      architecture and decisions
deployment/                hosting guides
```

## Rules

- Test mailboxes and synthetic data only; never an employee's credentials in testing.
- TLS certificates are always verified; no plaintext fallback.
- Secrets in environment files outside the web root, never committed.
