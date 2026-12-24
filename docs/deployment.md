# Deployment: HostGator (API, database, cron) + Hostinger (dashboard)

> The live site uses the one-domain, no-SSH setup instead:
> [deployment-single-domain.md](deployment-single-domain.md). Running it once live:
> [production.md](production.md).

```
 Browser ──https──> app.YOURDOMAIN.com   Hostinger Business: static dashboard (React build)
    │
    └──https──────> api.YOURDOMAIN.com   HostGator Baby: Laravel API (PHP 8.3+), MySQL
                                          cron every 15 min: php artisan ehm:tick
                                            ├─ SMTP 465/587 + IMAP 993 to the mail servers
                                            └─ alert emails through alerts@YOURDOMAIN.com
```

There is no VPS, Docker, Redis or queue service. Everything runs on the two existing hosting
plans.

Placeholders used below:
- `YOURDOMAIN.com`: your domain.
- `CPUSER`: your HostGator cPanel user name.

**Before you start**, the [preflight checks](../deployment/compatibility/preflight-checks.md)
must have passed on HostGator:
- PHP 8.3 or newer in MultiPHP Manager;
- outbound ports 465, 587 and 993 open;
- a 15-minute cron;
- MySQL with `GET_LOCK`.

If outbound mail ports are blocked, ask HostGator support to open them for your account. The
engine cannot work without them.

Total time: about one hour, plus waiting for DNS and SSL.

## 1. Domains and SSL

Put both sites under **one domain**: `app.` for the dashboard, `api.` for the API. Sign-in uses a
secure cookie, and browsers only send it between subdomains of the same site. On two unrelated
domains, sign-in fails. `ehm:doctor` checks this.

1. **HostGator: create the API subdomain.**
   - In cPanel, open *Domains* and choose *Create A New Domain* (on older cPanel: *Subdomains*).
   - Domain: `api.YOURDOMAIN.com`.
   - Document root: **`ehm/backend/public`**. This is outside `public_html`, so the code,
     `.env` and logs are never reachable from the web.
2. **DNS.** Where your domain's DNS is managed (Hostinger hPanel if it uses Hostinger's
   nameservers), add an **A record** `api` pointing to HostGator's server IP. cPanel shows it
   under *General Information > Shared IP Address*.
3. **HostGator SSL.**
   - In cPanel, open *SSL/TLS Status*, select `api.YOURDOMAIN.com` and choose *Run AutoSSL*.
   - Then, under *Domains*, turn on *Force HTTPS Redirect* for it.
4. **Hostinger: create the dashboard subdomain.**
   - In hPanel, open *Domains > Subdomains* and create `app`. Note its folder, usually
     `public_html/app`.
   - In *Security > SSL*, install the free SSL for `app.YOURDOMAIN.com`.
   - Turn on *Force HTTPS*.

## 2. HostGator preparation (cPanel)

1. **PHP version.**
   - Open *MultiPHP Manager*, tick `api.YOURDOMAIN.com` and choose **PHP 8.3** or newer.
   - In *MultiPHP INI Editor*, for the same domain, set `memory_limit` to `256M`.
2. **Database.**
   - Open *MySQL Databases* and create the database `ehm` and the user `ehm`, with a long
     generated password.
   - Add the user to the database with **ALL PRIVILEGES**.
   - cPanel shows the real names with your user as a prefix: `CPUSER_ehm`.
3. **Alerts mailbox.**
   - In *Email Accounts*, create `alerts@YOURDOMAIN.com`. It sends alert emails, daily reports
     and invitations.
   - Under *Connect Devices*, note the **outgoing server** name and the SSL port (465).
4. **SSH.**
   - Open *SSH Access*. If it is not enabled, ask HostGator support to turn it on.
   - Without SSH, you can use *Terminal*, if your cPanel has it.

## 3. Build the packages (on your PC)

From the project folder, in Git Bash:

```sh
deployment/build-release.sh --api https://api.YOURDOMAIN.com --app https://app.YOURDOMAIN.com
```

This builds from the **last commit** and needs PHP, Composer and Node. It writes
`release/<version>/`, which contains:

| File | Goes to |
|---|---|
| `ehm-backend-<version>.zip` | HostGator `~/ehm/`. Includes `vendor/`, so Composer is not needed on the server |
| `deploy.sh`, `SHA256SUMS` | HostGator `~/ehm/` |
| `ehm-frontend-<version>.zip` | Hostinger, the `app` subdomain's folder |

The packages contain no `.env`, passwords or keys.

## 4. Install the backend (HostGator)

1. Upload `ehm-backend-<version>.zip`, `deploy.sh` and `SHA256SUMS` to `/home/CPUSER/ehm/`,
   using cPanel *File Manager* or SFTP. Create the `ehm` folder in your home directory, **not**
   in `public_html`.
2. In SSH:

   ```sh
   bash ~/ehm/deploy.sh ~/ehm/ehm-backend-<version>.zip
   ```

   The first run unpacks the code to `~/ehm/backend` and creates `~/ehm/backend/.env` from the
   production template.
3. Fill in `.env`:

   ```sh
   nano ~/ehm/backend/.env
   ```

   Fill in every value marked `CHANGE`: the two addresses, the database, and the alerts mailbox
   with its password. The deploy script prints the PHP path it found; below it is
   `/opt/cpanel/ea-php83/root/usr/bin/php`, shortened here to `PHP`.
4. Generate the keys:

   ```sh
   PHP=/opt/cpanel/ea-php83/root/usr/bin/php
   $PHP ~/ehm/backend/artisan key:generate --force
   $PHP ~/ehm/backend/artisan ehm:credential-key
   ```

   Paste the second command's output into `.env` as `EHM_CREDENTIAL_KEY`.

   > **Back up `EHM_CREDENTIAL_KEY` now**, in a password manager, not on the server. It
   > encrypts every saved mailbox password. Without it, a database backup cannot be used and
   > every password must be entered again.
5. Finish the install and create your admin account:

   ```sh
   bash ~/ehm/deploy.sh --finish
   $PHP ~/ehm/backend/artisan ehm:create-admin you@YOURDOMAIN.com --name="Your Name"
   ```

   `--finish` creates the tables, caches the configuration and runs `ehm:doctor`. The admin
   password is asked at a hidden prompt: 12 or more characters.
6. Open `https://api.YOURDOMAIN.com/api/v1/auth/csrf`. It should show a small JSON with
   `csrf_token`. A 500 error is explained in `~/ehm/backend/storage/logs/`.

## 5. Cron (HostGator)

In cPanel, open *Cron Jobs*. Choose "Once Per Fifteen Minutes" and add this command:

```
/opt/cpanel/ea-php83/root/usr/bin/php /home/CPUSER/ehm/backend/artisan ehm:tick >> /home/CPUSER/ehm/backend/storage/logs/cron.log 2>&1
```

- Use the same PHP path as in section 4. The plain `php` command can be an older version.
- The redirect keeps cPanel from emailing you every 15 minutes.
- Two passes never overlap (MySQL lock), and passes skip themselves during an update.
- After 15 minutes, check that it ran: run `tail ~/ehm/backend/storage/logs/cron.log`, or look
  at *Settings* in the dashboard, which shows the last monitoring pass.

## 6. Install the dashboard (Hostinger)

1. In hPanel, open *File Manager* and go to the `app` subdomain's folder. Delete the default
   `default.php` or `index.html` if present.
2. Upload `ehm-frontend-<version>.zip` and *Extract* it there.
   - Check that the hidden file `.htaccess` is present (File Manager settings: show hidden
     files).
   - It sends every page address to the dashboard and sets the security headers. It also
     allows the page to talk only to your API.
3. Open `https://app.YOURDOMAIN.com` and sign in with the admin account from section 4.

## 7. First setup and pilot (before any employee account)

Use the two **test mailboxes** from the preflight checks, never an employee's mailbox, until
the pilot passes.

1. **Monitoring mailbox.**
   - Go to *Settings > Monitoring mailboxes > Add*.
   - Use test mailbox A, which belongs to the platform. Test messages are sent to it and
     deleted from it.
   - Click **Test connection**. It must say *OK*.
2. **Settings > Monitoring defaults**: set the time zone and the daily test time.
3. **Organization and project.** Create them, then open *Notifications* for the project. Add
   recipients and choose the alert types.
4. **Pilot account.** Add test mailbox B as an email account, then click **Run test**.
5. The test starts at once. Within a few minutes (or at the next cron pass, if the email is slow),
   the account should show **Healthy**:
   - sending passes when the message was found in the monitoring mailbox;
   - receiving passes when it was found in mailbox B.
6. Run `$PHP ~/ehm/backend/artisan ehm:doctor` again. Every line should be OK.

Then add the real employee accounts. Their passwords are stored encrypted and never shown
again. Employee mailboxes are only searched read-only: nothing is marked as read, downloaded or
deleted.

## 8. Updates and rollback

1. Commit the change, then run `deployment/build-release.sh` again.
2. Upload the new backend zip, `deploy.sh` and `SHA256SUMS` to `~/ehm/`, and run:

   ```sh
   bash ~/ehm/deploy.sh ~/ehm/ehm-backend-<new version>.zip
   ```

   The script:
   - checks the zip against `SHA256SUMS`;
   - puts the API in maintenance mode and waits for a running cron pass to finish;
   - swaps in the new code, keeping `.env`, logs and cPanel's PHP version line;
   - runs migrations, caches the configuration, comes back up and runs `ehm:doctor`.

   The previous version stays in `~/ehm/backend.prev`.
3. If the dashboard changed, extract the new frontend zip over the old files on Hostinger.

**If something fails:** run `bash ~/ehm/deploy.sh --rollback`. It restores the previous code.
Database migrations are not undone; they only ever add things.

## 9. Backups

- **Database:**
  - In cPanel, open *Backup* and download a MySQL database backup weekly, or after big
    changes.
  - HostGator's own backups are a courtesy and are not guaranteed.
- **Keys:** keep `EHM_CREDENTIAL_KEY` and `APP_KEY` in your password manager. Keep a copy of
  `.env` there too; it contains the database and alerts mailbox passwords.
- **Restore:** restore the database, put back the same `.env`, then run
  `bash ~/ehm/deploy.sh --finish`.

## 10. Troubleshooting

| Symptom | Check |
|---|---|
| API shows 500 | `~/ehm/backend/storage/logs/laravel-*.log`, then `ehm:doctor` |
| Dashboard says "network error" | CSP or address: was the build made with the right `--api`? Is the API reachable over https? |
| Sign-in loops back to the login page | Dashboard and API must be `app.` and `api.` of one domain (`ehm:doctor`: "one site") |
| Tests stay "Queued" | Cron not running: Settings shows the last pass; check `cron.log` and the PHP path in the cron line |
| Every account: CONNECTION_FAILURE or timeout | Outbound ports blocked. Run `$PHP ~/ehm/backend/artisan ehm:probe-server smtp.hostinger.com 465` and ask HostGator support to open 465/587/993 |
| Results INCONCLUSIVE | The monitoring mailbox failed: Settings shows the reason, and an alert went to super admins |
| No alert emails | *Notifications* page: SUPPRESSED rows say why; FAILED rows show the mail error. Check `MAIL_*` in `.env`, then `php artisan config:cache` |
| Changed `.env` but nothing changed | Run `php artisan config:cache` after every `.env` edit |

## Security checklist

- [ ] The code is in `~/ehm/backend`, not `public_html`, and the document root is
  `ehm/backend/public`.
- [ ] `.env` is `chmod 600`; `APP_DEBUG=false`; `SESSION_SECURE_COOKIE=true`.
- [ ] `EHM_CREDENTIAL_KEY` is backed up outside the server.
- [ ] Both sites use https, with Force HTTPS on.
- [ ] `ehm:doctor` shows no FAIL.
- [ ] Preflight leftovers are deleted (`public_html/ehm-probe`, `preflight.env`, probe cron
  jobs).
