# Hosting preflight: step-by-step

Run these on the **HostGator Baby** account before any application code is deployed. Total
time: about 30 minutes of work, plus a few hours of waiting for the cron log.

**Use only test mailboxes and synthetic data.** Never an employee's credentials. Delete the
probe files and `preflight.env` when finished.

## What you need

1. HostGator cPanel login. SSH access helps a lot: cPanel > *SSH Access* (on some HostGator
   plans it must be enabled by support). Without SSH, use cPanel > *Terminal* if present,
   otherwise run the scripts through cron jobs (step 3 shows how).
2. Two **new test mailboxes**:
   - **A** on Hostinger email (hPanel > Emails), e.g. `monitor-test-a@...`
   - **B** on HostGator email (cPanel > Email Accounts), e.g. `monitor-test-b@...`
3. HostGator's mail server name: cPanel > *Email Accounts* > *Connect Devices* on mailbox B.
   Note the "Incoming Server" and "Outgoing Server" names and ports exactly as shown.
4. A MySQL database and user: cPanel > *MySQL Databases*. Create database `ehm`, user `ehm`,
   add the user to the database with ALL PRIVILEGES. cPanel prefixes both names with your
   cPanel user (e.g. `abcuser_ehm`).

## Step 1: Upload the toolkit

Upload the whole `preflight/` folder to your HostGator home directory as
`/home/CPUSER/ehm-preflight/` (cPanel File Manager or SFTP). **Not** inside `public_html`.

In SSH:

```sh
cd ~/ehm-preflight
cp preflight.env.example preflight.env
chmod 600 preflight.env
nano preflight.env        # fill in mailbox addresses, hosts, database names; passwords optional
```

## Step 2: Base checks (no credentials)

```sh
python3 preflight.py --hostgator-mail-host mail.YOURDOMAIN.com
```

Use the host from Connect Devices, not a guess. This checks the Python versions available,
OpenSSL, CA certificates, resource limits, venv/pip, DNS, outbound TCP to ports 25/465/587/993
on both providers, TLS certificate verification, SMTP extensions (AUTH, **DSN**) and clock skew.
It writes `preflight-report-<time>.json`.

## Step 3: Packages

```sh
sh check_packages.sh                         # or: sh check_packages.sh /opt/alt/python311/bin/python3
```

Use the highest interpreter listed in step 2 under "installed pythons". Writes
`packages-report.txt`. The two lines that matter most: `fernet roundtrip` and
`argon2id hash/verify`.

## Step 4: MySQL

```sh
set -a; . ./preflight.env; set +a
.preflight-venv/bin/python check_mysql.py
```

Creates and drops one table `preflight_probe`. Writes `mysql-report.json`.

## Step 4b: PHP (fallback backend)

If Python turns out unsuitable, the backend will be PHP (Laravel). Check both the command-line
PHP and the web PHP, because cPanel can run different versions for each:

```sh
set -a; . ./preflight.env; set +a
php php/php_probe.php --hostgator-mail-host=mail.YOURDOMAIN.com
```

For the web version: edit `php/php_probe.php`, set `$PROBE_KEY` to a long random string,
upload it to `public_html/ehm-probe/php_probe.php`, and open
`https://YOURDOMAIN.com/ehm-probe/php_probe.php?key=YOUR_KEY&hg=mail.YOURDOMAIN.com`.
Save the page text. Also note the PHP version selected in cPanel > **MultiPHP Manager** and
whether newer versions are offered there.

## Step 5: Logins and end-to-end delivery (test mailboxes only)

```sh
set -a; . ./preflight.env; set +a
python3 preflight.py --hostgator-mail-host mail.YOURDOMAIN.com --e2e
```

Logs in to A and B over SMTP and IMAP, sends A→B and B→A with a unique test ID, then
searches the receiving INBOX read-only for that ID (headers only, nothing marked read). Waits
up to 5 minutes per direction (`--wait 300`). This proves the core monitoring method works
from HostGator in both directions.

## Step 6: Cron

cPanel > *Cron Jobs*. Add (adjust the interpreter path and user):

```
*/1 * * * * /usr/bin/python3 /home/CPUSER/ehm-preflight/cron_probe.py >/dev/null 2>&1
```

- If cPanel refuses `*/1` or later changes it to `*/15`, note that: it confirms the 15-minute
  limit. Use `*/15` then.
- Also add one-off timing runs (remove them afterwards):
  ```
  */15 * * * * /usr/bin/python3 /home/CPUSER/ehm-preflight/cron_probe.py --duration 900 >/dev/null 2>&1
  ```
  Leave both for 2–3 hours, then in SSH:
  ```sh
  python3 cron_probe.py --summary
  tail -n 5 cron-probe-duration.log
  ```
  The duration log shows whether a cron-started process was stopped before 15 minutes.
- Without SSH: the same pattern runs steps 2–4 as one-off cron jobs, e.g.
  `python3 /home/CPUSER/ehm-preflight/preflight.py --hostgator-mail-host mail.YOURDOMAIN.com`,
  and you download the report files with File Manager.

## Step 7: Web hosting (Passenger, then CGI)

**7a. Python app (preferred).** cPanel > *Software* > **Setup Python App**. If it is missing,
note it and go to 7b.

- Python version: the highest offered. Application root: `ehm-probe-app`.
  Application URL: `api.YOURDOMAIN.com` (or a path). Startup file: `passenger_wsgi.py`.
  Entry point: `application`.
- Upload `web_probe/probe_app.py` and `web_probe/passenger_wsgi.py` into the application root.
- Add environment variable `PROBE_ALLOWED_ORIGIN` = `https://app.YOURDOMAIN.com` (the
  Hostinger site's exact origin). Restart the app.
- Open `https://api.YOURDOMAIN.com/` in a browser: you should see JSON with the Python version.

**7b. CGI fallback.** Create `public_html/ehm-probe/` (or the subdomain's folder), upload
`probe_app.py`, `probe.cgi`, and `htaccess-cgi.txt` renamed to `.htaccess`. Edit the
`SetEnv PROBE_ALLOWED_ORIGIN` line. `chmod 755 probe.cgi`. Open
`https://YOURDOMAIN.com/ehm-probe/`. A 500 error usually means the first line of
`probe.cgi` has the wrong interpreter path or Windows line endings.

**7c. Frontend to API.** Upload `web_probe/cors-probe.html` to the Hostinger site, open
`https://app.YOURDOMAIN.com/cors-probe.html`, enter the probe URL from 7a or 7b, and click
*Run checks*. All lines should say PASS.

Ideal setup: the Hostinger site and the HostGator API are subdomains of **one** domain
(`app.` and `api.`). Point `api.YOURDOMAIN.com` at HostGator with an A record in the domain's
DNS, and add it as a subdomain/addon domain in HostGator cPanel with AutoSSL enabled.

## Step 8: Send back the results

Paste or attach:

- `preflight-report-*.json` (both runs: step 2 and step 5)
- `packages-report.txt`
- `mysql-report.json`
- output of `python3 cron_probe.py --summary` and `tail cron-probe-duration.log`
- the JSON from the probe URL and the text from `cors-probe.html`
- `php/php-report-*.json` and the text of the web PHP probe page; PHP versions in MultiPHP Manager
- yes/no: does cPanel show *Setup Python App*? Did cPanel accept `*/1` in cron?
- the server names and ports shown in Connect Devices

None of these files contain passwords. They do contain your cPanel user name and paths;
share them with me in the chat, not publicly.

## Step 9: Clean up

Delete the cron jobs, `public_html/ehm-probe/` (including `php_probe.php`), the Python app, `cors-probe.html` on
Hostinger, `~/ehm-preflight/preflight.env`, and `.preflight-venv/`. Keep the test mailboxes:
they will become the monitoring mailbox and a pilot account.

## Results template

| Capability | Result | Evidence |
|---|---|---|
| Setup Python App available | | cPanel screenshot / 7a |
| Highest Python version | | step 2 |
| Flask via Passenger / CGI | | 7a / 7b JSON |
| Packages (fernet, argon2) | | step 3 |
| MySQL version, SKIP LOCKED, GET_LOCK | | step 4 |
| Outbound 465 / 587 / 993 to Hostinger | | step 2 |
| Outbound 465 / 587 / 993 to HostGator mail | | step 2 |
| SMTP DSN offered (Hostinger / HostGator) | | step 2 |
| E2E A→B and B→A arrival time | | step 5 |
| Cron minimum interval, overlap, TZ | | step 6 |
| Max run time of a cron process | | step 6 |
| Frontend→API CORS + cookie | | 7c |
| PHP version CLI / web, MultiPHP options | | 4b |
| PHP extensions, disabled functions, sodium, argon2 | | 4b |
| PHP max_execution_time / memory_limit | | 4b |
