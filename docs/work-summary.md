# Email Health Monitor: work summary

What has been built so far, how it was checked, and what is left to do.
Status as of **16 December 2026** (commit history: 14–16 December 2026).

---

## 1. What the product does

A platform that proves, on a schedule, that company mailboxes can **really** send and receive email,
and explains in plain English why when they can't.

- **Hierarchy:** Organization → Projects → Employees → Email accounts → Monitoring results.
- **Two tests per account:**
  - **Outgoing:** the account sends a test email to the platform's *monitoring mailbox*.
  - **Incoming:** the monitoring mailbox sends a test email to the account.
- **Proof of delivery:** a test only passes when the email is **found by IMAP search** using its
  unique test ID. "SMTP 250 OK" alone never counts as success.
- **Statuses:** per direction PASS, DELAYED, FAILED, INCONCLUSIVE, NOT_CONFIGURED; overall
  HEALTHY, DEGRADED, FAILED, INCONCLUSIVE. INCONCLUSIVE means the problem is on the platform's
  side (its monitoring mailbox), not the employee's.
- **Diagnostics:** rule-based (no AI service), with category, severity, likely causes and the next step.
- **Incidents and alerts:** deduplicated incidents, alert and recovery emails, daily report, CSV export.
- **Roles:** Super Admin, Org Admin, Project Admin, Viewer, each limited to its own scope.

## 2. Hosting and stack

Runs only on hosting already owned, with no added paid services.

| Part | Where | Technology |
|---|---|---|
| Dashboard | Hostinger Business (static files) | React 19, TypeScript 7, Vite 8, Tailwind CSS 4, React Router 7, TanStack Query 5, react-hook-form + zod 4, Recharts 3, Lucide icons |
| API + engine | HostGator Baby (cPanel) | PHP 8.3+, Laravel 13 |
| Database | HostGator | MySQL (MariaDB locally) |
| Scheduler | cPanel cron | every 15 min on HostGator (its minimum); every 1 min locally |

Not used, by design: VPS or cloud servers, Docker, Redis, RabbitMQ/Celery, PostgreSQL,
serverless functions, paid AI APIs.

```
Browser ─► Dashboard (Hostinger) ─HTTPS /api─► Laravel API (HostGator) ─► MySQL
                                                     ▲
                               cPanel cron ─► ehm:tick (monitoring engine)
                                                     │
                       SMTP 465/587 + IMAP 993 over verified TLS ─► employee mailboxes
                                                                 ─► monitoring mailbox
```

## 3. Repository layout

GitHub: `35329/Email-Monitoring-System`, branch `main`.

| Folder | Contents |
|---|---|
| `backend/` | Laravel API, monitoring engine, migrations, 171 PHPUnit tests |
| `frontend/` | React dashboard (18 pages) with a demo mode (`VITE_API_MODE=demo`) |
| `docs/` | `architecture.md`, `api-contract.md`, `deployment.md`, this file |
| `deployment/`, `release/` | Deploy script, packaging, `ehm:doctor` checks |
| `preflight/` | Scripts used first to check what the HostGator plan allows (PHP, MySQL, cron, outbound ports) |

## 4. Work done, in order

### Phase 1: hosting checks and design (14 Dec)
- `343197b` Preflight toolkit to test the HostGator plan, plus the draft architecture.
- `468fd9d` Chose PHP/Laravel for the backend, because Python is not dependable on HostGator shared hosting.
- `1d38fb9` React dashboard and the API contract, built first and independent of the backend.

### Phase 2: backend and engine (14 Dec)
- `a02e9ef` Laravel backend: database schema, login, roles and scoping, management API, reports.
- `af94889` Monitoring engine:
  - own SMTP and IMAP clients over TLS (no third-party mail libraries);
  - cron worker with a race-safe job queue in MySQL;
  - rule-based diagnostics.
- `13527d6` Notifications: incident alerts, recovery emails, daily report.

### Phase 3: deployment (14 Dec)
- `c13275c`, `1b20722`, `6e6281a` Deployment packages for HostGator (API) and Hostinger
  (dashboard), deploy script with checksum check, `ehm:doctor` health check, step-by-step guide
  (`docs/deployment.md`).

### Phase 4: finishing features (14 Dec)
- `010f653`
  - Forgot / reset / set password, and change password.
  - Audit log page (super admin) with filters.
  - Parallel sending through helper processes (`ehm:send`), with orphaned jobs requeued.
  - Dashboard bundle split for faster loading.

### Phase 5: local run and walkthrough (15 Dec)
- App run locally: API on `127.0.0.1:8000`, dashboard on `localhost:5173`, local MariaDB.
- All pages walked through by hand: organization → project → employee → account, tests, reports,
  CSV, invite and password reset, viewer scoping, audit log.
- `a41c51f` Fixes found:
  - Local emails were invisible: they now go to `storage/logs/mail.log`.
  - Password-set audit entries are credited to the right user.
- `07ae65f` The Settings page had no way to add a monitoring mailbox; an **Add** form now exists.

### Phase 6: real mailboxes and fixes (16 Dec)
- `9552c5c` **1-minute scheduling** locally:
  - new `ehm:work` command;
  - late-arrival re-checks throttled to every 15 min per message, so frequent runs can't get
    the app's IP blocked by a mail server.
- `e3f6f23` Diagnostic wording follows the server that failed: "cannot send" for SMTP,
  "cannot receive" for IMAP.
- `3375fe9` IMAP search limited to the last 2 days of mail.
- `af3a59d` **Gmail fix:** measured on a real Gmail mailbox, the combined "header OR subject"
  search took 38 s and timed out, while each search alone took under 1 s. Now two plain searches.
- `b74ac5c` **Opt-in "Save outgoing tests in Sent"** switch per account. Off by default; when on,
  each outgoing test is added to the account's Sent folder (marked read). Nothing else in the
  mailbox is ever touched, and a failure here never changes the test result.

## 5. Real-world test results (local, 16 Dec)

Monitoring mailbox: a dedicated Gmail account (with a Google App Password).
Tested accounts: two mailboxes on the company domain, hosted on HostGator cPanel mail.

| Check | Result |
|---|---|
| TLS to the company mail server and Gmail | TLS 1.3, certificates verified |
| Incoming test (Gmail → company mailbox) | ✅ Delivered to the inbox in ~2 s |
| Outgoing test (company mailbox → Gmail) | ✅ Delivered in ~2 s, **but to Gmail Spam** |
| Overall status of both accounts | **Healthy** |
| Copy in the company mailbox's Sent folder | ✅ Visible in Roundcube (`INBOX.Sent`) |

**Problems found and fixed along the way:**
- **Monitoring mailbox with wrong settings** (pointed at the company server, refused password)
  → tests correctly showed INCONCLUSIVE, with a "monitoring system problem" diagnosis.
- **Gmail search timeout** → fixed (`af3a59d`).

**Domain finding (not an app problem):** the company domain has SPF and DKIM but **no DMARC
record**, which is the likely reason Gmail files its mail as spam.

## 6. Security rules followed

- Passwords are encrypted (XChaCha20) with a key kept in `.env`, outside the database. They are
  never logged, returned by the API, or stored in the browser.
- TLS certificates are always verified; there is never a fallback to plain text.
- SSRF guard: only public IPs, and only ports 465, 587 and 993.
- Employee mailboxes are opened **read-only**: nothing is marked read, moved or deleted. The one
  exception is the opt-in Sent copy, which only adds the app's own test email.
- Test emails are removed only from the platform's own monitoring mailbox.
- Automated tests use a fake mail world: no real emails, no real credentials.
- `.env` files are never committed.

## 7. Quality checks

- **Backend:** 171 PHPUnit tests (558 assertions) passing; Pint code style passing.
- **Frontend:** TypeScript typecheck clean; oxlint shows only older warnings, no errors.
- Manual end-to-end walkthrough of every page, plus real-mailbox tests above.

## 8. Useful commands (backend)

| Command | Purpose |
|---|---|
| `php artisan ehm:tick` | One monitoring pass (what cron runs) |
| `php artisan ehm:work` | Local stand-in for cron: a pass every `EHM_CRON_INTERVAL_MINUTES` |
| `php artisan ehm:send` | Helper process for parallel sending (started automatically) |
| `php artisan ehm:doctor` | Checks the server setup |
| `php artisan ehm:probe-server {host} {port}` | Tests TLS to a mail server without logging in |
| `php artisan ehm:create-admin {email}` | Creates the first super admin |
| `php artisan ehm:credential-key` | Generates the encryption key for `.env` |

## 9. What's left

1. **Add a DMARC record** for the company domain in cPanel → Zone Editor
   (`_dmarc` TXT `v=DMARC1; p=none; rua=mailto:<an admin address>`), then retest until the
   outgoing test lands in the inbox instead of spam.
2. **Deploy to production** following `docs/deployment.md`:
   - API and database on HostGator, with cron every 15 minutes;
   - dashboard on Hostinger;
   - a real outgoing mail setup for alerts.
3. **Optional improvement:** stop a monitoring mailbox from being saved with the same address as
   a monitored account, since a mailbox can't test itself.
4. **Housekeeping:** test copies build up in the monitoring Gmail's Sent folder (and in employee
   Sent folders when the opt-in switch is on). Delete them now and then, or add a mail filter.
