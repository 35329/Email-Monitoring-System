# Production guide: running the live site

How the live Email Health Monitor is set up, how people use it from any device, how to reach its
database, and how to check, update, back up and fix it.

For the first installation itself, follow the step-by-step guides; this page is about the
installation once it is live.

> No real passwords, keys or private addresses belong in this file or anywhere in the
> repository. Examples use `emailmonitoring.example.com`; replace it with your live address.

---

## 0. Which document is which

| Document | Read it when you… |
|---|---|
| **This page** (`production.md`) | run, check, update or fix the live site |
| [deployment-single-domain.md](deployment-single-domain.md) | install on **one domain, without SSH** (the live setup: Hostinger hPanel or cPanel) |
| [deployment.md](deployment.md) | install on **two hosts with SSH** (dashboard on Hostinger, API on HostGator); also first setup, backups, troubleshooting |
| [data-storage.md](data-storage.md) | need the database, its 23 tables, and how sign-in and passwords are stored |
| [architecture.md](architecture.md) | want the design and why it was built this way |
| [api-contract.md](api-contract.md) | work on the code: every API address, roles and error codes |
| [../backend/README.md](../backend/README.md) | run the backend on your own PC, or want the `ehm:*` commands |

---

## 1. The live setup

Everything runs on **one shared hosting account** under **one address**: the dashboard and the
API share the same domain, so no cross-site settings are needed.

```
Any browser (PC, phone, tablet)
   │ https://emailmonitoring.example.com   (http is redirected to https)
   ▼
Domain folder on the host (the web root)
   ├─ index.html, assets/     React dashboard (static files)
   ├─ .htaccess               routing + security headers
   │     /api/*, /up   ──► ehm-api.php ──► Laravel (below)
   │     anything else ──► index.html (dashboard page)
   └─ ehm-api.php             Laravel entry point
                                   │
~/ehm/backend/   (home folder, OUTSIDE the web root: never downloadable)
   ├─ app/, vendor/ …         Laravel API + monitoring engine
   ├─ .env                    settings and keys
   └─ storage/logs/           laravel.log, cron.log
                                   │
MySQL database (on the host's database server, e.g. u123456789_ehm)
                                   ▲
Cron, every minute (or as often as the host allows): PHP 8.3+ runs ~/ehm/backend/artisan ehm:tick
   └─► SMTP 465/587 + IMAP 993 (verified TLS) ──► employee mailboxes + the monitoring mailbox
```

| Part | Where | Technology |
|---|---|---|
| Dashboard | the domain's folder | React 19, TypeScript, Vite (built files only) |
| API | `~/ehm/backend`, reached through `/api/v1/...` | Laravel 13, PHP 8.3+ (8.4 on the live host) |
| Database | the host's MySQL/MariaDB | one database, 23 tables ([data-storage.md](data-storage.md)) |
| Engine | same backend, started by cron | `php artisan ehm:tick`, every minute on Hostinger, every 15 on HostGator (section 4) |
| Alert emails | the alerts mailbox in `.env` (`MAIL_*`) | SMTP over TLS |

---

## 2. Signing in from any device

The dashboard is a normal website, so **any device with a modern browser** can use it: Windows,
Mac, Linux, Android, iPhone, iPad (current Chrome, Edge, Firefox or Safari). Nothing needs
installing, and the layout adapts to phone screens.

**What makes it work everywhere:**

| Piece | Setting | Why it matters |
|---|---|---|
| One address for dashboard and API | same domain | the browser treats them as one site, so the sign-in cookie just works |
| HTTPS forced | http → 301 → https | passwords and the session cookie are always encrypted in transit |
| Session cookie | `Secure`, `HttpOnly`, `SameSite=Lax`, 8 hours | sent only over https, unreadable to scripts, not usable by other sites |
| CSRF token | `X-CSRF-Token` header on every change | stops other websites acting in your name |
| Sessions in the database | `SESSION_DRIVER=database` | signing in on one device doesn't sign you out on another |

**Requirements on the device:** cookies allowed for the site (the default), and the correct
date and time (very wrong clocks break https).

**Sessions:** each device gets its own session. A session ends after **8 hours without
activity**, on *Sign out*, or when that user's password is changed (which signs them out
everywhere).

### Giving other people access

Each person gets **their own account**; never share the admin login.

1. Sign in as a super admin → **User management** → **Invite user**.
2. Enter their email and choose a role:

   | Role | Sees | Can |
   |---|---|---|
   | **Super admin** | everything | everything, incl. users, Settings, monitoring mailbox, audit log |
   | **Org admin** | one organization | manage its projects, employees, accounts and their users; run tests |
   | **Project admin** | one project | manage its employees, accounts and alert settings; run tests |
   | **Viewer** | one project or organization | read only |

3. They receive an email with a **set-password link** (valid 72 hours), choose their own
   password (12+ characters), and sign in from any device.

The invitation email is sent through the alerts mailbox in `.env`. If it doesn't arrive, check
*Notifications* in the dashboard and the `MAIL_*` settings.

**Forgotten password:** *Forgot password?* on the sign-in page emails a link valid for 60 minutes.

**Protection against guessing:** 5 wrong passwords for one email, or 20 from one IP address,
lock sign-in for 15 minutes.

---

## 3. The database on the live host

### Where it is

The live database is on the **hosting company's MySQL server**, not in your files: *File
Manager* will never show it. Reach it through the hosting panel:

| Want to | Hostinger hPanel | cPanel |
|---|---|---|
| See the database, its user and size | *Websites → (site) → Databases → Management* | *MySQL Databases* |
| Browse tables and rows | *Databases → phpMyAdmin* → the `…_ehm` database | *phpMyAdmin* |
| Download a copy (`.sql`) | phpMyAdmin → select the database → **Export** → **Go** | *Backup* → MySQL database, or phpMyAdmin → Export |
| See which database the app uses | *File Manager* → `ehm/backend/.env` → `DB_DATABASE`, `DB_USERNAME` | same |

The panel adds an account prefix to the name, e.g. `u123456789_ehm`.

### Giving someone database access

Most people only need a **dashboard account** (section 2), not the database. If a developer
really needs the database:

| Need | How |
|---|---|
| **Work on the live data** from their PC | In the panel, create a **separate MySQL user** for them (never share the app's user from `.env`), then *Remote MySQL*: add **their IP address** for that database. They connect with a MySQL tool (e.g. HeidiSQL) to the host shown there, port 3306. Remove the IP and user when done. Take a backup first: changes are immediate |
| **A copy to experiment with** | Export the `.sql` (above) and send it privately. They import it into MariaDB on their PC and run the app from GitHub against it ([../backend/README.md](../backend/README.md)). It is a snapshot with no link to the live site |

**Never share `EHM_CREDENTIAL_KEY`.** Without it, the mailbox passwords in a copy can't be
decrypted, which is exactly what keeps a copied or stolen database harmless.

### Rules for the live database

- Don't edit tables by hand unless you know why: the app enforces its own rules (unique test
  IDs, one active run per project…).
- Never run anything that empties tables (`migrate:fresh`, `db:wipe`, `DROP`). Updates only ever
  **add** to the schema.
- Back it up before any manual change (section 7).

---

## 4. The scheduler (cron)

| | Value |
|---|---|
| Cron job | **every minute** (`* * * * *`) where the host allows it, e.g. Hostinger; HostGator shared hosting allows every **15 minutes** (`*/15 * * * *`) at most |
| Command | see below. It must start with the full path of **PHP 8.3 or newer** |
| One pass | works up to 50 seconds with `--seconds=50` (every minute), or up to **10 minutes** (`EHM_PASS_SECONDS=600`) with a 15-minute cron. Checks for arrivals every 20 s |
| Overlap | impossible: a MySQL lock lets only one pass run at a time |
| Daily tests | once a day per project, at its **monitoring time** (default 09:00 Asia/Karachi), started by the first pass at or after that time |
| Manual tests | *Complete test* / *Run now* starts at once and checks for about a minute (`EHM_RUN_TESTS_NOW=true`, the default). If the email or bounce has not arrived by then, cron finishes the test |
| Late emails | re-checked at most every 15 minutes, for 24 hours |
| Log | the panel's cron output (Hostinger: *View Output*), or `~/ehm/backend/storage/logs/cron.log` if the command writes to it |

**Hostinger** (*Advanced → Cron Jobs → Custom*, every minute, all on one line):

```
/opt/alt/php84/usr/bin/php -d display_errors=1 /home/u123456789/domains/example.com/ehm/backend/artisan ehm:tick --seconds=50 2>&1
```

Use your own path to `ehm/backend` (File Manager shows it). **Don't use plain `php` or
`/usr/bin/php` there:** cron can run an older PHP than the website does (8.2 instead of 8.4, for
example), and then no pass ever runs.

**HostGator** (*Cron Jobs → Once Per Fifteen Minutes*):

```
/opt/cpanel/ea-php83/root/usr/bin/php /home/CPUSER/ehm/backend/artisan ehm:tick >> /home/CPUSER/ehm/backend/storage/logs/cron.log 2>&1
```

Set `EHM_CRON_INTERVAL_MINUTES` in `.env` to match the cron (1 or 15), then rebuild the settings
cache (section 6). This value is only what *Settings* displays and what the health checks expect:
**it does not create or change the cron job.** Keep one `ehm:tick` job only.

**Is it running?** *Settings* shows the time of the last pass. It should be 1–2 minutes old with
a one-minute cron, or up to about 25 with a 15-minute one. A manual test also updates it, so look again
a few minutes later. A pass that worked prints a line such as
`scheduled_runs=0 claimed=0 finalized=0 …`; zeros only mean there was nothing to do.

If the time keeps growing:

1. Check that the cron list has an `ehm:tick` job for this app.
2. Read its output. `require a PHP version ">= 8.3.0"` means the command starts with an old PHP:
   change its first part to the PHP 8.3+ path.
3. If `cron.log` is empty, that can be the same problem with the error hidden. Use the command
   with `-d display_errors=1` and without `>> …cron.log`, then read the panel's output.

---

## 5. Making the product usable: first setup

After installing, a super admin does this once, in the dashboard:

1. **Settings → Monitoring mailbox → Add.** The platform's own helper mailbox (a mailbox used
   only for this, ideally at a different provider than the employees, e.g. a Gmail with a
   **Google App Password**). Save, then **Test connection**: it must say **OK**. It must never be
   one of the monitored accounts.
2. **Settings → defaults:** time zone, daily monitoring time, retries, history kept (180 days).
3. **Organizations → Projects → Employees → Email accounts.** For each account: the mail server
   from the host (cPanel: *Email Accounts → Connect Devices*), ports 465 / 993 SSL/TLS, the full
   email address as username, and its password in **both** password boxes.
   - Watch for browser autofill: it can put a saved personal login into these fields.
4. **Project → Notifications:** who receives alerts and the daily report.
5. **Pilot:** run **Complete test** on one account and wait a few minutes. It should show
   **Healthy**. Only then add the rest.
6. **Users:** invite the people who need access (section 2).

Healthy / Delayed / Failed / Inconclusive, and every diagnosis, are explained on the
*Diagnostics* page. **Inconclusive** always means the platform's side (the monitoring mailbox),
never the employee.

---

## 6. Settings and secrets (`~/ehm/backend/.env`)

| Key | Purpose |
|---|---|
| `APP_URL`, `FRONTEND_URL` | the live address |
| `APP_ENV=production`, `APP_DEBUG=false` | no error details shown to visitors |
| `APP_KEY` | encrypts sessions and cookies |
| `EHM_CREDENTIAL_KEY` | encrypts mailbox passwords; **back it up** |
| `DB_*` | the database login |
| `MAIL_*` | the alerts mailbox |
| `SESSION_SECURE_COOKIE=true` | cookie only over https |
| `EHM_CRON_INTERVAL_MINUTES`, `EHM_PASS_SECONDS` | must match the cron (section 4) |
| `EHM_RUN_TESTS_NOW` | optional, default `true`: manual tests start at once |
| `EHM_KEEP_TEST_MESSAGES` | optional, default `true`: test emails stay in the monitoring mailbox; `false` removes them |

The file is created by installer Step 1, sits outside the web root and is never in the
packages or on GitHub.

**After changing `.env`**, rebuild the settings cache or the change is ignored:
- without SSH: upload `ehm-install.php` again and run **Step 4**, or delete
  `ehm/backend/bootstrap/cache/config.php` in File Manager;
- with SSH: `php artisan config:cache`.

---

## 7. Backups and restore

Back up **both, together**:

1. **Database:** phpMyAdmin → Export (or the panel's backup). Weekly, and before every update or
   manual change.
2. **`.env`**, or at least `APP_KEY` and `EHM_CREDENTIAL_KEY`: in a password manager.

A database without its matching `EHM_CREDENTIAL_KEY` restores everything except the mailbox
passwords, which then have to be entered again.

**Restore:** import the `.sql` into the database (phpMyAdmin → Import), put back the same `.env`,
rebuild the settings cache (section 6).

---

## 8. Updating the live site

1. On a PC with the code: commit the change, then build the packages:
   `deployment/build-single-domain.sh --url https://emailmonitoring.example.com`
2. **Back up** the database and `.env` (section 7). Optionally pause the cron job.
3. In File Manager: extract the new `ehm-backend-<version>.zip` in the **home folder** over the old
   one, and `ehm-site-<version>.zip` in the **domain's folder** over the old one. Your `.env`,
   logs and keys are kept.
4. Open the installer address from the new `INSTALL.txt`, run **Step 2** (database updates) and
   **Step 4** (cache and checks), then **Delete the installer**.
5. Run the health check (section 9). Resume the cron job.

Full details: [deployment-single-domain.md](deployment-single-domain.md#updates).

---

## 9. Health check

Run these from any computer (PowerShell, Git Bash or a terminal); replace the address. They
only read public pages and never sign in.

| Check | Command | Expected |
|---|---|---|
| Dashboard loads | `curl -I https://emailmonitoring.example.com/` | `200` |
| Deep links work (phone bookmarks, refresh) | `curl -I https://emailmonitoring.example.com/settings` | `200`, the dashboard page |
| http goes to https | `curl -I http://emailmonitoring.example.com/` | `301` to `https://…` |
| Laravel is up | `curl -I https://emailmonitoring.example.com/up` | `200` |
| API + **database** work | `curl https://emailmonitoring.example.com/api/v1/auth/csrf` | `200` with a `csrf_token` and a session cookie (the session is written to the database) |
| Sign-in is protected | `curl https://emailmonitoring.example.com/api/v1/projects` | `401` "Sign in to continue." |
| Secrets are hidden | `curl -I https://emailmonitoring.example.com/.env` | `403` |
| Installer is gone | `curl -I https://emailmonitoring.example.com/ehm-install.php` | `404` |
| Security headers | `curl -I https://emailmonitoring.example.com/` | `strict-transport-security`, `content-security-policy`, `x-frame-options: DENY`, `x-content-type-options: nosniff` |

Inside the dashboard (signed in as super admin):

- **Settings:** last monitoring pass 1–2 minutes ago (up to about 25 with a 15-minute cron); monitoring mailbox **OK**.
- **Overview / Monitoring:** recent runs finish; accounts show their status.
- **Notifications:** alert emails show *Sent*, not *Failed*.
- After an update, installer **Step 4** (`ehm:doctor`) must show no **FAIL**.

### Last verified

Checked from outside on **18 December 2026**:

| Check | Result |
|---|---|
| Dashboard, sign-in page and deep links (`/settings`, `/email-accounts/…`) | ✅ 200 |
| http → https redirect | ✅ 301 |
| `/up` (Laravel) | ✅ 200 |
| API answers, creates a database-backed session | ✅ 200 + `Secure; HttpOnly; SameSite=Lax` cookie, 8 h |
| Sign-in against the database (made-up account) | ✅ "Email or password is incorrect" (401) |
| Requests without the CSRF token | ✅ refused (419) |
| Protected data without signing in | ✅ 401 |
| `.env`, `.git`, `.sql` files | ✅ 403 |
| Logs and `composer.json` | ✅ not served (the dashboard page is returned instead) |
| Installer removed | ✅ 404 |
| Security headers (HSTS, CSP, frame, nosniff, referrer, permissions) | ✅ all present |
| Error responses | ✅ short JSON messages, no technical details |
| Dashboard version | ✅ latest (includes the "Save outgoing tests in Sent" switch) |

Not checkable from outside (look in the dashboard): the cron heartbeat in *Settings*, the
monitoring mailbox status, and whether alert emails are sent.

---

## 10. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| Sign-in page says the session expired | page open for hours, or cookies blocked | reload the page; allow cookies for the site |
| "Email or password is incorrect" | wrong password, or wrong account | *Forgot password?*; check for autofill |
| "Too many sign-in attempts" | 5 wrong tries for this email (or 20 from this network) | wait 15 minutes |
| Invitation / reset email never arrives | alerts mailbox in `.env` wrong | *Notifications* page shows the error; fix `MAIL_*`, rebuild cache |
| Tests stay *Queued* or *Running* | cron not running, often because of an old PHP in its command | *Settings* last pass, then "Is it running?" in section 4 |
| Everything **Inconclusive** | monitoring mailbox wrong or refused | *Settings → Monitoring mailbox → Test connection*; Gmail needs an App Password |
| One account **Failed**, "authentication" | that mailbox's saved password is wrong | *Edit* the account, type the password in both boxes |
| Outgoing passes but "Delivered to spam" | the sending domain lacks DMARC (or SPF/DKIM) | add the DNS records in the domain's zone editor |
| Changed `.env`, nothing changed | settings cache | section 6 |
| 500 errors after an update | database update not run | installer **Step 2** and **Step 4** again |
| Mailbox passwords "could not be decrypted" | `EHM_CREDENTIAL_KEY` changed or lost | put back the original key; otherwise re-enter every mailbox password |

More: [deployment.md, section 10](deployment.md#10-troubleshooting).

---

## 11. Security checklist

- [ ] `ehm/backend` is outside the web root; `.env` returns 403/404 from the web.
- [ ] `ehm-install.php` is deleted after every install or update.
- [ ] https is forced; `SESSION_SECURE_COOKIE=true`; `APP_DEBUG=false`.
- [ ] `APP_KEY`, `EHM_CREDENTIAL_KEY` and a copy of `.env` are in a password manager.
- [ ] Every person has their own dashboard account with the smallest role they need.
- [ ] Nobody shares the admin login; former staff are deactivated in *User management*.
- [ ] Database access for developers uses their own MySQL user and IP, removed afterwards.
- [ ] Weekly database backup kept with the matching keys.
- [ ] The monitoring mailbox uses an app password, not a personal password.
