# Email Health Monitor

Multi-project platform that checks whether employee mailboxes can send and receive mail. It
proves delivery end to end (the message must arrive, found by IMAP) and explains failures in
plain English. It runs on existing shared hosting: React static build on Hostinger Business,
Flask (or Laravel if Python is not usable there) + MySQL + cron on HostGator Baby. No VPS, cloud, Docker or queue services.

## Status

- **Phase 1, hosting compatibility:** preflight toolkit ready; waiting for the HostGator results.
- **Frontend (Phase 7, started early):** React dashboard with every page, built against the API
  contract and runnable on synthetic demo data (`cd frontend && npm run dev:demo`). Not yet
  connected to a real backend.
- **Backend:** not started. Flask or Laravel, decided by the preflight results.

- Architecture and risks: [docs/architecture.md](docs/architecture.md)
- API contract (frontend ↔ backend): [docs/api-contract.md](docs/api-contract.md)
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
frontend/                  React dashboard (static build for Hostinger)
docs/                      architecture, API contract
deployment/                hosting guides
```

## Rules

- Test mailboxes and synthetic data only; never an employee's credentials in testing.
- TLS certificates are always verified; no plaintext fallback.
- Secrets in environment files outside the web root, never committed.
