# Architecture and hosting compatibility assessment (Phase 1)

Status: **draft, waiting on preflight results.** Nothing below is confirmed for the actual
HostGator Baby account until the preflight toolkit (`preflight/`) has been run there. Each
assumption names the check that settles it.

## 1. Target layout

```
Browser ──HTTPS──> app.<domain>  (Hostinger Business: static React build, SPA fallback)
   │
   └──HTTPS, cookie session──> api.<domain>  (HostGator Baby: Flask WSGI app)
                                     │
                                     ├── MySQL (HostGator, localhost)
                                     └── cron (HostGator): monitoring CLI, short batches
                                              │
                                              ├── SMTP/IMAP to employee mail servers
                                              └── SMTP/IMAP to the monitoring mailbox
```

- **Same registrable domain for frontend and API.** `app.example.com` on Hostinger and
  `api.example.com` on HostGator (a DNS A record pointing the subdomain at HostGator, added
  as an addon/subdomain in HostGator cPanel). Requests are cross-origin but *same-site*, so an
  HttpOnly, Secure, `SameSite=Lax` session cookie works without third-party-cookie problems.
  Two unrelated domains would need `SameSite=None` cookies, which Safari and Chrome
  increasingly block. Checked by `web_probe/cors-probe.html`.
- **No long-running process.** The web app only serves the API. All monitoring work happens
  in cron-started CLI commands that process a bounded batch, persist after every step and exit.
- **MySQL is the queue and the lock.** Jobs are rows with an idempotency key (unique index);
  claims use `SELECT ... FOR UPDATE SKIP LOCKED` if the server supports it, otherwise a
  `GET_LOCK` named lock around a claim `UPDATE`. Checked by `check_mysql.py`.

## 2. Known risks from public sources (to be confirmed or ruled out)

| # | Risk | Source | Impact | Check |
|---|------|--------|--------|-------|
| R1 | HostGator shared plans may **not** offer cPanel "Setup Python App" (Passenger). Third-party reviews say Python apps need VPS/dedicated. | [HostAdvice review](https://hostadvice.com/hosting-company/hostgator-reviews/hostgator-python-hosting-review/) | No WSGI hosting for Flask | cPanel UI + `web_probe/passenger_wsgi.py` |
| R2 | HostGator documents a **15-minute minimum** cron interval on shared servers; shorter schedules get reset. | [HostGator help: Cron Job Basics](https://my.hostgator.sg/cgi/help/cron), [EasyCron note](https://www.easycron.com/support/i-am-using-hostgator-shared-hosting-they-have-cron-job-limit-which-doesnt-meet-my-need) | No "every minute" processor | `cron_probe.py` log gaps |
| R3 | Shared hosts often restrict **outbound SMTP** to external servers. No authoritative HostGator statement found. | [WP Mail SMTP article](https://wpmailsmtp.com/ja/why-your-web-host-blocked-smtp/) | Outgoing tests impossible from HostGator | `preflight.py` TCP + SMTP checks on 465/587 |
| R4 | HostGator caps outbound mail on shared plans (500/hour stated in its mail policy). | [HostGator mail policy](https://www.hostgator.com/mailpolicy) | Only matters for notifications; 50 accounts x 1 test is far below | none needed |
| R5 | Old system Python / glibc: compiled packages (`cryptography`, `argon2-cffi`) may lack wheels and there may be no compiler. | general shared-hosting experience | Encryption/hashing libraries unusable | `check_packages.sh` |
| R6 | Process killed after an unknown CPU/wall time. | unknown | Batch size and per-run budget | `cron_probe.py --duration` |

## 3. Design decisions that hold regardless of the results

- **Flask + WSGI**, not FastAPI/ASGI (cPanel Passenger and CGI are WSGI).
- **Standard library `smtplib`/`imaplib`** for mail. They are maintained with Python, verify
  TLS through `ssl.create_default_context()`, and need no extra dependency.
- **Credentials:** Fernet (AES-128-CBC + HMAC, authenticated) from `cryptography`, key in an
  environment variable outside the web root and outside the database. Fallback if R5 fails:
  to be decided after the results; no home-made cryptography.
- **Passwords:** Argon2id (`argon2-cffi`), fallback bcrypt; only if both fail, `hashlib.scrypt`
  from the standard library (needs OpenSSL 1.1+).
- **Delivery truth comes from IMAP**, never from SMTP 250. SMTP acceptance and mailbox arrival
  are separate columns and separate status steps.
- **IMAP safety:** `SELECT ... readonly`/`EXAMINE`, `UID SEARCH HEADER Subject <test id>`,
  `BODY.PEEK[HEADER.FIELDS ...]` only. Never fetch bodies, set flags or expunge in employee
  mailboxes. The preflight end-to-end test already works this way.
- **Diagnostics:** deterministic rules over the captured stage, exception type, SMTP code,
  enhanced status code and server text. No LLM.

## 4. How the 15-minute cron limit (R2) changes the design, if confirmed

The prompt's "every minute" processor is not possible. The plan instead:

- One cron entry every 15 minutes runs `ehm tick`, which in one bounded run (budget from R6,
  e.g. 4–8 minutes) does, in order: recover stale locks → create due scheduled runs → send
  due tests (bounded batch, 3–5 at a time) → check pending deliveries → process notifications
  → generate due reports. Each step persists progress and stops when the budget is spent.
- Delivery verification gets two chances per tick: right after sending (poll with backoff for
  up to ~2–3 minutes inside the same run, which most deliveries need), then on the next tick.
  A test not verified within its window (default 5 minutes after acceptance) is marked
  DELAYED at the next tick; a late arrival found later still updates that event.
- 50 accounts x 2 directions = 100 sends per day, spread over two or three ticks after the
  project's scheduled time. Reports run once all jobs of the run have reached a final state
  or the run's deadline has passed (missing accounts reported as INCONCLUSIVE, never skipped).
- Manual "Test now" from the dashboard: the API queues the job; the next tick runs it. If
  the web runtime allows it (Passenger, R6), the API can run a single account's test inline
  within a strict time limit, which keeps manual tests interactive.

## 5. Fallbacks for each failing check (all inside the two existing accounts)

| If this fails | Fallback | Cost |
|---|---|---|
| R1 Passenger, or R5 packages | **PHP backend** (section 7). Decided by the user on 2026-12-14: use another framework if Python is not good on this host. | none |
| R1 and PHP unusable too | No backend runtime on this plan. **Stop and decide**: plan change at HostGator, or the API on Hostinger. Not decided by me. | business decision |
| R3 outbound SMTP/IMAP blocked | Outgoing and incoming tests cannot run from HostGator. **Stop and decide**: ask HostGator to open the ports, or run the monitoring CLI somewhere else allowed. Not decided by me. | business decision |
| R5 wheels missing | Try another interpreter version from `/opt/alt`; then pure-Python options; never weaker crypto. | small |
| SKIP LOCKED missing | `GET_LOCK` around claim `UPDATE ... WHERE status='QUEUED' AND id=...` | none |

## 6. Backend choice

The user decided (2026-12-14): if Python is not a good fit on HostGator Baby, use another
framework. Node.js is no alternative: "Setup Node.js App" depends on the same CloudLinux
feature as "Setup Python App". PHP is what cPanel shared hosting is built for. Decision rule,
applied to the preflight results:

| Preflight result | Backend |
|---|---|
| Setup Python App works, packages install (fernet, argon2), Python 3.10+ | **Flask** on Passenger, as specified |
| Anything else, and PHP 8.3+ with the required extensions | **Laravel** (PHP), see below |
| PHP 8.2 or older only | Ask HostGator for 8.3+ in MultiPHP Manager first |

**Decision (2026-12-14): the user chose Laravel** and asked to start building it before the
preflight results. It lives in `backend/`. The preflight is still needed to confirm PHP 8.3+,
the extensions, outbound ports 465/587/993 and the cron interval.

Flask through CGI is possible but not chosen: every request would start Python and load
Flask and SQLAlchemy again (about a second per request), and it still needs the packages.

**Laravel variant** (`preflight/php/php_probe.php` checks every item):

- Laravel 13 on PHP 8.3+ (Composer platform pinned to 8.3), deployed with `vendor/` built
  locally if Composer is missing on the host. Web root points at `public/`; the rest of the
  app sits outside `public_html`.
- Login: Laravel's own session (database driver, encrypted payload, HttpOnly `SameSite=Lax`
  cookie) plus a session-bound CSRF token in the `X-CSRF-Token` header. Sanctum is not needed:
  there are no API tokens, only the dashboard's cookie session.
- MySQL through Eloquent and migrations; the job queue is our own `monitoring_jobs` table
  (same design as section 1), run by `php artisan` commands from cron.
- SMTP and IMAP: small clients on `stream_socket_client` with verified TLS, written for this
  product so every server reply (code, enhanced status, text) is captured for diagnostics.
  Mail libraries hide those details. The `imap` PHP extension is not needed (it left the PHP
  core in 8.4).
- Credentials: libsodium XChaCha20-Poly1305 (authenticated), key outside the database and web
  root (`EHM_CREDENTIAL_KEY`), the column name bound as associated data. User passwords:
  bcrypt through Laravel's hasher.
- Everything else in this document (statuses, IMAP safety rules, diagnostics, cron design,
  tenant isolation) is language-independent and stays the same.

## 7. What the preflight does not cover

- Whether the employees' real mail servers accept test mail from each other (checked later,
  with consent, on one pilot account).
- Spam placement: the e2e test only searches INBOX; a message in spam shows as "not arrived".
  The product will search the spam/junk folder read-only as a diagnostic aid.
- Hostinger Business static hosting is well known to serve static files with `.htaccess`
  rewrites; the SPA fallback is tested at deployment.
