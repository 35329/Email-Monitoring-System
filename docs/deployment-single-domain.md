# Deployment: one domain, shared hosting without SSH

For a single shared hosting account (cPanel or Hostinger hPanel) **without SSH**. The dashboard
and the API share one address, e.g. `https://emailmonitoring.example.com`:

```
 Browser ──https──> emailmonitoring.example.com      (the domain's folder)
                      ├─ index.html, assets/          React dashboard
                      ├─ .htaccess                    /api/* and /up -> ehm-api.php, rest -> dashboard
                      ├─ ehm-api.php                  Laravel front controller
                      └─ ehm-install.php              one-time installer (deleted at the end)
                    ~/ehm/backend/                    Laravel API + engine, OUTSIDE the web root
                      └─ .env                         settings and keys (never reachable from the web)
 cron (every minute, or every 15): PHP 8.3+ runs ~/ehm/backend/artisan ehm:tick
```

Once it is live, [production.md](production.md) covers running it: sign-in from any device,
users, the database, health checks, updates and troubleshooting.

Everything in [deployment.md](deployment.md) about the app still applies (preflight requirements,
first setup and pilot, backups, troubleshooting). This guide replaces its sections 1–6, which
assume two hosts and SSH. The code is the same; only the packaging differs.

**Host requirements:** PHP 8.3+, MySQL/MariaDB, cron jobs, `.htaccess` (Apache or LiteSpeed),
and outbound ports 465, 587 and 993. If the outbound mail ports are blocked, ask the host's
support to open them: the monitoring engine cannot work without them.

## 1. Build the packages (on your PC)

From the project folder, in Git Bash (needs PHP 8.3+, Composer and Node):

```sh
deployment/build-single-domain.sh --url https://emailmonitoring.example.com
```

It writes `release/<version>-single/`:

| File | Goes to |
|---|---|
| `ehm-backend-<version>.zip` | your **home folder**; creates `ehm/backend` (with `vendor/`, so no Composer on the server) |
| `ehm-site-<version>.zip` | the **domain's folder** (its document root) |
| `INSTALL.txt` | the installer address, with its secret token. Keep it private |

The packages contain no passwords. The installer token is the only secret.

## 2. Hosting panel preparation

| | cPanel | Hostinger hPanel |
|---|---|---|
| Domain or subdomain | *Domains* > *Create A New Domain* (or *Subdomains*). Note the **Document Root** | *Domains* > *Subdomains*. Folder is usually `public_html/<sub>` under the main domain |
| SSL / https | *SSL/TLS Status* > *Run AutoSSL*; turn on *Force HTTPS Redirect* | *Security* > *SSL*: install it, turn on *Force HTTPS* |
| PHP 8.3+ | *MultiPHP Manager* (version), *MultiPHP INI Editor*: `memory_limit` 256M | *Advanced* > *PHP Configuration* |
| Database | *MySQL Databases*: database + user, user added with **ALL PRIVILEGES** | *Databases* > *Management*: database + user |
| Alerts mailbox | *Email Accounts*: e.g. `alerts@example.com`; *Connect Devices* shows the SMTP server and port 465 | *Emails*: create the mailbox; SMTP server `smtp.hostinger.com`, port 465 |

Note the full database name, user and password: the panel adds a prefix, e.g. `abcuser_ehm` or
`u123456789_ehm`.

## 3. Upload

1. Open *File Manager* and turn on **Show hidden files** (dotfiles).
2. In your **home folder** (the top folder, the one that contains `public_html` or `domains`),
   upload `ehm-backend-<version>.zip` and *Extract* it. You now have `ehm/backend/`.
   - Never put it inside `public_html` or the domain's folder.
   - The site finds it as long as `ehm/` is at most four folders above the domain's folder. Your
     home folder, or `domains/<your domain>/` on Hostinger, both work.
3. Open the **domain's folder** and delete any default `index.html` / `default.php`. Then upload
   `ehm-site-<version>.zip` and *Extract* it. Check that `.htaccess`, `index.html`,
   `ehm-api.php` and `ehm-install.php` are there.

## 4. Run the installer

Open the address from `INSTALL.txt`:
`https://emailmonitoring.example.com/ehm-install.php?token=...`

1. **Step 1: Create .env and keys.** It creates `ehm/backend/.env` and generates `APP_KEY` and
   `EHM_CREDENTIAL_KEY`.
   > **Back up the key shown in the red box now**, in a password manager, not on the server.
   > It encrypts every saved mailbox password. Without it, a database backup is useless and every
   > password must be entered again.
2. In File Manager, edit `ehm/backend/.env` (right-click > *Edit*) and fill in:
   - `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` (from section 2);
   - `MAIL_HOST`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` (the alerts mailbox).

   Save, then reload the installer page. "Database connection" must say OK.
3. **Step 2: Create / update tables.**
4. **Step 3: Create super admin.** Use your email and a password of 12+ characters.
5. **Step 4: Cache configuration and check.** Every line of the check should be OK except:
   - *Monitoring mailbox* (you add it in the dashboard);
   - *Cron* (until the cron job has run);
   - *Config cache* (on this page only).
6. **Step 5** shows the exact cron command. See section 5.
7. Click **Delete the installer**, or delete `ehm-install.php` in File Manager.

## 5. Cron job

- **cPanel:** *Cron Jobs* > *Once Per Fifteen Minutes*, with the command shown by the installer,
  for example:

  ```
  /opt/cpanel/ea-php83/root/usr/bin/php /home/CPUSER/ehm/backend/artisan ehm:tick >> /home/CPUSER/ehm/backend/storage/logs/cron.log 2>&1
  ```

- **Hostinger:** *Advanced* > *Cron Jobs* > *Custom*, every minute (`* * * * *`), all on one line:

  ```
  /opt/alt/php84/usr/bin/php -d display_errors=1 /home/u123456789/domains/example.com/ehm/backend/artisan ehm:tick --seconds=50 2>&1
  ```

Use your own path to `ehm/backend`, and always the full path of PHP 8.3 or newer: plain `php` or
`/usr/bin/php` can be an older version than the website uses, and then no pass runs. If the
installer shows a different PHP path for Hostinger, use the one above.

Set `EHM_CRON_INTERVAL_MINUTES` in `.env` to match the cron (1 or 15). After the next cron run,
*Settings* in the dashboard shows the last monitoring pass. If it doesn't, see
[production.md, section 4](production.md#4-the-scheduler-cron).

## 6. Sign in and first setup

Open `https://emailmonitoring.example.com` and sign in with the admin from step 3. Then follow
[deployment.md, section 7](deployment.md#7-first-setup-and-pilot-before-any-employee-account): add
the monitoring mailbox, defaults, an organization and project, and a pilot account. Use test
mailboxes only until the pilot passes.

## Changing `.env` later

`.env` is read from a cache. After editing it, the change only takes effect once the cache is
rebuilt. Without SSH, there are two ways:
- upload `ehm-install.php` again, from the same package or a new build, and run **Step 4**;
- or delete `ehm/backend/bootstrap/cache/config.php` in File Manager. The settings are then read
  from `.env` directly; this is slightly slower but correct.

## Updates

1. Commit the change and run `deployment/build-single-domain.sh` again.
2. Extract the new `ehm-backend-<version>.zip` in your home folder, over the old one.
   - Your `.env`, logs and keys are kept: the zip has no `.env`, only `.env.template`.
   - In the panel, you can pause the cron job while you do this.
3. Extract the new `ehm-site-<version>.zip` in the domain's folder, over the old one.
4. Open the new installer address from the new `INSTALL.txt`. Run **Step 2** (database updates)
   and **Step 4**, then delete the installer. Steps 1 and 3 never replace existing keys or admins.

## Security checklist

- [ ] `ehm/` is outside the domain's folder and outside `public_html`.
- [ ] `ehm-install.php` is deleted after installing or updating.
- [ ] `EHM_CREDENTIAL_KEY` and `APP_KEY` are backed up outside the server, with a copy of `.env`.
- [ ] https is forced for the domain.
- [ ] `ehm:doctor` (installer step 4) shows no FAIL.
