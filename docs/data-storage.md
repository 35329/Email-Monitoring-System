# Data storage: database, sign-in and credentials

For running the live site (database access, backups, updates, health checks), see also
[production.md](production.md).

Where the Email Health Monitor keeps its data, how each kind of password is saved, and how to
look after it. Covers both the live server and a local copy.

> **This page never contains real passwords, keys or mailbox addresses**, and none should ever be
> added to it or to anything else in this repository. It explains *where* and *how* secrets are
> kept. The values themselves live only on the server (`backend/.env` and the database) and in
> your password manager.

---

## 1. One database, nothing else

The app keeps everything in **one MySQL database**. It doesn't use Redis, Memcached, a separate
queue server, files for sessions, or browser storage.

| | Live server | Local copy (a developer's PC) |
|---|---|---|
| Database | **MySQL/MariaDB** on the hosting account (cPanel or Hostinger hPanel) | MySQL or MariaDB (MariaDB 11.4 was used) |
| Host | `localhost`, as seen from the API on the same server | `127.0.0.1:3306` |
| Database name | Created in cPanel → *MySQL Databases* (or hPanel → *Databases*). The panel adds the account prefix, e.g. `cpuser_ehm` | `ehm` (automated tests use a separate `ehm_test`) |
| Database user | Created in cPanel, given **ALL PRIVILEGES** on that database only | Any local user (`root` is fine locally) |
| Connection settings | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` in the server's `backend/.env` | the same keys in the local `backend/.env` |
| How to look inside | cPanel or hPanel → **phpMyAdmin** | any MySQL client, e.g. `mysql -uroot ehm` |

**Each installation has its own database.** Organizations, accounts, results and users added
on a local copy are not on the live server, and the other way round.

The tables are created by Laravel migrations (`backend/database/migrations/`): by installer
Step 2 on a no-SSH install ([deployment-single-domain.md](deployment-single-domain.md)), by the
deploy script, or with `php artisan migrate`. Migrations only ever add things.

### Settings in `backend/.env` that decide where data goes

| Setting | Value used | Effect |
|---|---|---|
| `CACHE_STORE` | `database` | The cache is the `cache` table |
| `SESSION_DRIVER` | `database` | Sign-in sessions are the `sessions` table |
| `SESSION_ENCRYPT` | `true` | Session contents are encrypted inside that table |
| `QUEUE_CONNECTION` | `sync` | No queue server; monitoring work is the app's own `monitoring_jobs` table |

## 2. All tables and what they hold

### Structure

| Table | Holds | Secrets? |
|---|---|---|
| `organizations` | Organizations | — |
| `projects` | Projects, their schedule (daily time, time zone) and settings | — |
| `employees` | Employees in each project | — |
| `email_accounts` | Each monitored mailbox: address, SMTP/IMAP server, port, encryption, usernames, test settings, the "Save outgoing tests in Sent" switch, current statuses | `smtp_password_enc`, `imap_password_enc`: **encrypted** |
| `monitoring_mailboxes` | The platform's own helper mailbox (sends incoming tests, receives outgoing ones) and its status | `smtp_password_enc`, `imap_password_enc`: **encrypted** |

### Monitoring results

| Table | Holds |
|---|---|
| `monitoring_runs` | One row per run (scheduled or manual), with totals |
| `monitoring_jobs` | The work queue: one job per account per run, claimed safely by each cron pass |
| `monitoring_results` | The outcome per account per run: incoming, outgoing and overall status |
| `delivery_events` | Each test email: test ID, direction, sender, recipient, SMTP reply code, when it was accepted, when it arrived, which folder it was found in, the error if any |
| `diagnostics` | Plain-English diagnosis for each failure: category, severity, likely causes, next step |

### Problems and alerts

| Table | Holds |
|---|---|
| `incidents` | Open and resolved problems, deduplicated so one problem gives one alert |
| `notification_logs` | Every alert, recovery and daily-report email: recipient, subject, text, sent/failed/suppressed |
| `project_notification_settings` | Who receives alerts for each project |

### Users and sign-in

| Table | Holds | Secrets? |
|---|---|---|
| `users` | Dashboard users: name, email, status, super-admin flag, last sign-in | `password`: **one-way bcrypt hash** |
| `memberships` | Each user's role (Org Admin, Project Admin, Viewer) and its organization or project | — |
| `sessions` | Who is signed in, from which IP and browser | `payload`: **encrypted** |
| `password_reset_tokens` | Pending invitation / set-password links | Token stored **hashed** |
| `password_reset_requests` | Pending "Forgot password" links | Token stored **hashed** |

### Settings, history and internals

| Table | Holds |
|---|---|
| `app_settings` | Global settings from the Settings page (defaults, retries, retention, …) |
| `audit_logs` | Who did what and when: sign-ins, changes to accounts, users and settings. Never includes passwords |
| `cache` | Short-lived counters, mainly sign-in rate limits (attempts per email and per IP) |
| `cache_locks` | Locks, e.g. the one that stops two cron passes running at once |
| `migrations` | Which schema changes have been applied |

### What is never stored

- **The content of anyone's email.** The app only records facts about its own test emails
  (test ID, times, folder). In employee mailboxes it searches for its test ID and reads the
  arrival date; it never downloads other messages.
- **Readable passwords**, anywhere: not in the database, logs, API responses or the browser.
- **The encryption key.** It's in `backend/.env`, not the database (see section 4).

## 3. Dashboard sign-in (user accounts)

### How a user's password is saved

| Step | What happens | Code |
|---|---|---|
| Created | The first super admin is created in **installer Step 3** (no-SSH install: a web form, only while no super admin exists), or with `php artisan ehm:create-admin <email>` over SSH. Both ask for the password (at least 12 characters, typed twice) and save only its hash | `deployment/single-domain/ehm-install.php`, `backend/routes/console.php` |
| Other users | Invited from *User management*; they choose their own password through the invitation link | `AuthController::setPassword` |
| Saved | Only a **bcrypt hash** (`BCRYPT_ROUNDS=12`) goes in `users.password`. A hash can't be turned back into the password, so **nobody, including the app, can read a user's password** | `User` model: `'password' => 'hashed'` |
| Checked | At sign-in the typed password is hashed and compared with the stored hash | `AuthController` (`Hash::check`) |
| Hidden | The `password` column is never included in any API response | `User` model: `$hidden` |

There is **no seeder and no default password**. A fresh installation has no users until the
first super admin is created, so no password is ever written in the code or on GitHub.

### After signing in

- A session row is created in `sessions`, with its contents encrypted.
- The browser gets only a **session cookie**: HttpOnly (scripts can't read it), `SameSite=Lax`,
  and `Secure` on the live site (`SESSION_SECURE_COOKIE=true`, HTTPS only).
- Changes also need a CSRF token, sent in the `X-CSRF-Token` header.
- A session ends after **8 hours without activity** (`SESSION_LIFETIME=480`) or on sign-out.
- Nothing is put in the browser's localStorage.

### Protection against guessing

| Rule | Value |
|---|---|
| Wrong attempts per email address | 5, then locked for 15 minutes |
| Wrong attempts per IP address | 20, then locked for 15 minutes |
| Invitation link valid for | 72 hours (`EHM_INVITE_HOURS`) |
| Forgot-password link valid for | 60 minutes |
| Minimum password length | 12 characters |

The counters live in the `cache` table.

### Lost or changed passwords

- **A user forgot their password:** click *Forgot password?* on the sign-in page. The link is
  emailed. On a local copy, emails aren't sent: they are written to
  `backend/storage/logs/mail.log`.
- **Change your own password:** your name (top right) → *Change password*.
- **No admin can sign in at all:** use *Forgot password?* (needs the alerts mailbox in `.env`
  to work). With SSH, `php artisan ehm:create-admin <new email>` creates another super admin.
  The installer can't do this: it only creates an admin while none exists.
- Setting a new password signs that user out everywhere.

## 4. Mailbox passwords (monitored accounts and the monitoring mailbox)

The engine has to log in to each mailbox, so these passwords can't be hashed: they are
**encrypted**, and decrypted only at the moment of connecting.

| | |
|---|---|
| Where | `email_accounts` and `monitoring_mailboxes`, columns `smtp_password_enc` and `imap_password_enc` |
| Method | **XChaCha20-Poly1305** (authenticated encryption, PHP's built-in libsodium) |
| Key | `EHM_CREDENTIAL_KEY` in the server's `backend/.env`, **outside the database** |
| Extra binding | The column name is bound into the encryption, so a value can't be copied into another column and still decrypt |
| Code | `backend/app/Support/CredentialCipher.php` (encrypt/decrypt), `backend/app/Monitoring/Credentials.php` (decrypts for one connection only) |

### Rules

- **Typed once**, sent over HTTPS when the form is saved, and **never shown again**: edit forms
  show an empty box ("leave empty to keep the stored password").
- **Never returned by the API**, not even in encrypted form (the `_enc` columns are hidden).
- **Never written to logs or error messages.** Errors describe what failed, never the password.
- A stolen database backup is useless without the key, because the key isn't in the database.
- For a Gmail mailbox, use a **Google App Password** (needs 2-Step Verification), never the
  normal Gmail password.

### The encryption key: handle with care

- Generate it once per installation: `php artisan ehm:credential-key`, then put the output in
  `.env` as `EHM_CREDENTIAL_KEY`.
- **Back it up in a password manager.** If it's lost or changed, every saved mailbox password
  can no longer be decrypted: each mailbox shows a "could not be decrypted" error, and all
  mailbox passwords must be entered again.
- Every installation (live, each local copy) has its **own** key. Data can't be moved between
  them with mailbox passwords intact.

## 5. `backend/.env`: the secrets file

Everything secret the server needs is in one file, `backend/.env`. It is **never committed to
git** (`.gitignore`); `backend/.env.example` shows the keys without values.

| Key | What it is |
|---|---|
| `APP_KEY` | Laravel's key: encrypts sessions and cookies |
| `EHM_CREDENTIAL_KEY` | Encrypts mailbox passwords (section 4) |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | The MySQL login |
| `MAIL_*` | The mailbox the app sends alert emails from |

On the live server:
- the file is readable only by your cPanel user (`chmod 600`);
- it sits outside `public_html`, so it can't be downloaded from the website;
- `APP_DEBUG=false`, so errors never show settings to visitors.

**Keep a copy of `.env` in your password manager.** Settings are read from a cache, so after
every change rebuild it: `php artisan config:cache` with SSH; without SSH, run installer Step 4
again, or delete `backend/bootstrap/cache/config.php` in File Manager.

## 6. How long data is kept

- Test history (`monitoring_runs`, `monitoring_results`, `delivery_events`, `diagnostics`,
  resolved `incidents`, `notification_logs`) is deleted automatically after
  **180 days** by default. Change it in *Settings → Keep history (days)*. The clean-up runs
  once a day during a cron pass.
- Organizations, projects, employees, accounts, users and the audit log are kept until someone
  deletes them.
- Expired sessions are cleaned up automatically. Expired reset links stop working at once and
  are replaced the next time a link is requested for that email.

## 7. Backups and restore

**Back up two things, and keep them together:**

1. **The database:** cPanel → *Backup* → download the MySQL database. Weekly, and before big
   changes.
2. **`backend/.env`** (or at least `APP_KEY` and `EHM_CREDENTIAL_KEY`): in your password manager.

A database backup without the matching `EHM_CREDENTIAL_KEY` restores everything except the
mailbox passwords.

**Restore:** restore the database, put back the same `.env`, then rebuild the settings cache
(section 5). See [deployment.md](deployment.md) and
[deployment-single-domain.md](deployment-single-domain.md) for the full steps.

## 8. Where to find things (quick reference)

| I want to… | Go to |
|---|---|
| See the live data | cPanel/hPanel → phpMyAdmin → the `…_ehm` database |
| Find the database name and login | Server's `backend/.env` (`DB_*`) |
| Create the first admin | Installer Step 3 (no SSH), or `php artisan ehm:create-admin <email>` |
| Reset a forgotten dashboard password | *Forgot password?* on the sign-in page |
| Change a mailbox password | *Email accounts* → the account → *Edit* (or *Settings → Monitoring mailbox*) |
| Back up | cPanel → Backup (database) + password manager (`.env`) |
| Check who changed what | *Audit log* page (super admin) |
