# Email Health Monitor

Multi-project platform that checks whether employee mailboxes can send and receive mail. It
proves delivery end to end (the message must arrive, found by IMAP) and explains failures in
plain English. It runs on existing shared hosting: React static build on Hostinger Business,
Laravel (PHP) + MySQL + cron on HostGator Baby. No VPS, cloud, Docker or queue services.

## Status

- **Phase 1, hosting compatibility:** preflight toolkit ready; waiting for the HostGator results.
- **Frontend:** React dashboard with every page, connected to the Laravel API in development
  (`npm run dev`), or on synthetic demo data (`npm run dev:demo`).
- **Backend (Laravel 13, `backend/`):** database schema, sign-in with CSRF, roles and
  per-project visibility, all management APIs, dashboards, daily reports and CSV export,
  encrypted mailbox passwords, test queueing, "forgot password" and change-password, and an
  audit log page for super admins.
- **Monitoring engine:**
  - its own SMTP and IMAP clients, with verified TLS and an SSRF guard;
  - the cron worker `php artisan ehm:tick`, which proves delivery by IMAP search;
  - deterministic diagnostics, daily scheduling and history retention;
  - optional parallel sending (`max_concurrent_connections`) through helper processes that
    the cron pass starts and waits for.

  166 automated tests run against an in-memory mail world (no network). TLS was checked live
  against Hostinger and Gmail servers, without logging in.
- **Notifications:**
  - incident-based alert emails (one when a problem starts, one when it is fixed);
  - provider-wide and monitoring-mailbox alerts;
  - a daily report email with a CSV attachment.
- **Deployment:** live, on one domain on shared hosting (Hostinger), installed without SSH.
  - Running, checking, updating and fixing the live site: [docs/production.md](docs/production.md).
  - Install on one domain without SSH: [docs/deployment-single-domain.md](docs/deployment-single-domain.md)
    (`deployment/build-single-domain.sh` builds the packages).
  - Install on two hosts with SSH: [docs/deployment.md](docs/deployment.md)
    (`deployment/build-release.sh`, `deployment/hostgator/deploy.sh`).
  - `php artisan ehm:doctor` (installer Step 4) checks the server.

- Architecture and risks: [docs/architecture.md](docs/architecture.md)
- API contract (frontend ↔ backend): [docs/api-contract.md](docs/api-contract.md)
- Database, sign-in and how passwords are stored: [docs/data-storage.md](docs/data-storage.md)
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
backend/                   Laravel API (HostGator), see backend/README.md
frontend/                  React dashboard (static build for Hostinger)
docs/                      architecture, API contract
deployment/                hosting guides
```

## Rules

- Test mailboxes and synthetic data only; never an employee's credentials in testing.
- TLS certificates are always verified; no plaintext fallback.
- Secrets in environment files outside the web root, never committed.
