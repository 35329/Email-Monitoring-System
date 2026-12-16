# Backend (Laravel API)

Laravel 13, PHP 8.3+, MySQL/MariaDB. Implements [../docs/api-contract.md](../docs/api-contract.md)
under `/api/v1`. Runs on HostGator shared hosting: no Redis, no queue daemon, no Docker.

## Local setup (Windows, macOS, Linux)

Needs PHP 8.3+ with `pdo_mysql`, `sodium`, `mbstring`, `openssl`, `intl`, `fileinfo`,
plus Composer and MySQL 8 or MariaDB 10.6+.

```sh
composer install
cp .env.example .env               # then set DB_* for your local database
php artisan key:generate
php artisan ehm:credential-key     # paste the output into EHM_CREDENTIAL_KEY in .env
php artisan migrate
php artisan ehm:create-admin you@example.com --name="Your Name"   # asks for the password
php artisan serve                  # http://127.0.0.1:8000
```

Then `cd ../frontend && npm run dev`: the dashboard on http://localhost:5173 proxies `/api` to
port 8000.

Locally, emails (invitations, password resets, alerts) are not sent: they are written to
`storage/logs/mail.log`, links included. There is no cron; instead run
`php artisan ehm:work`, which runs a pass every `EHM_CRON_INTERVAL_MINUTES` until you stop
it (for every minute, set `EHM_CRON_INTERVAL_MINUTES=1` and `EHM_PASS_SECONDS=50` in `.env`).
Or run one pass by hand: `php artisan ehm:tick --seconds=60`.

## Tests

```sh
php artisan test
```

They need a separate database named `ehm_test` (same user as in `.env`): `phpunit.xml` points
there and every test resets it. Tests use synthetic `example.com` data only. They open no SMTP
or IMAP connection and send no email (the array mail driver).

## Security

- **Mailbox passwords** are encrypted with XChaCha20-Poly1305 (`App\Support\CredentialCipher`)
  using `EHM_CREDENTIAL_KEY`. The key lives in `.env`, outside the database. Back it up: if it
  is lost, every saved mailbox password has to be entered again. The API never returns a
  password or its ciphertext (`password_set: true/false` only), and the audit log drops any key
  that looks like a secret.
- **Sign-in** uses an HttpOnly session cookie plus a session-bound CSRF token in the
  `X-CSRF-Token` header. Logins are rate limited per email (5) and per IP (20) for 15 minutes.
  Unknown email, wrong password and inactive account give the same answer in the same time.
- **Visibility** is applied in every query (`App\Support\Access`). Anything outside a user's
  projects is a 404.
- **SSRF guard:** mail servers must be public host names (no IPs, `localhost` or internal
  suffixes). Ports are limited to SMTP 465 (SSL/TLS), SMTP 587 (STARTTLS) and IMAP 993
  (SSL/TLS). There is no plaintext option. At connect time the engine checks that the name
  resolves only to public addresses and connects to the address it checked.
- **TLS** is always verified (certificate chain and host name, TLS 1.2+). Port 587 must offer
  STARTTLS or the test fails; there is never a plaintext fallback.
- **Users** are invited by email with a single-use set-password link (72 h). The API never
  accepts or returns their passwords. Super admins are created only with `ehm:create-admin`.

## Monitoring engine

One cron entry runs everything. On HostGator (15-minute minimum):

```
*/15 * * * * /usr/local/bin/php /home/USER/ehm/backend/artisan ehm:tick >> /home/USER/ehm/backend/storage/logs/cron.log 2>&1
```

Each pass (at most `EHM_PASS_SECONDS`, default 600) does the following:

1. **Schedules** a daily run for projects that are due.
2. **Logs in to the monitoring mailbox** (SMTP and IMAP). If that fails, results are
   INCONCLUSIVE, never blamed on employees.
3. **Sends** the test messages:
   - outgoing: the employee's SMTP sends to the monitoring mailbox;
   - incoming: the monitoring mailbox sends to the employee.
4. **Checks by IMAP** every 20 s until each message is found or its delivery timeout passes.
   Checks still open continue in the next pass. SMTP "250 accepted" alone is never a PASS.
5. **Records** one result per account, plus a diagnostic for every problem (`App\Monitoring\Diagnoser`,
   a fixed rule table).
6. **Removes old history** once a day.

A MySQL `GET_LOCK` stops two passes from overlapping. A temporary failure (4xx, timeout) is
retried after 5 minutes, up to `max_retries`. A wrong password is never retried.

**How often.** The cron line decides how often passes run; set `EHM_CRON_INTERVAL_MINUTES`
to match it (the dashboard and `ehm:doctor` use it) and keep `EHM_PASS_SECONDS` below it.
HostGator shared hosting allows cron every 15 minutes at most. On a host that allows every
minute, use `EHM_CRON_INTERVAL_MINUTES=1` and `EHM_PASS_SECONDS=50`: a pass then stops after
50 s and open checks continue in the next one. Late-arrival re-checks of DELAYED messages
stay at most every 15 minutes per message (`EHM_LATE_CHECK_MINUTES`), because each one is a
mailbox login.

**Capacity.** A pass sends in batches of `batch_size` for up to 60 % of its time, then
checks deliveries; whatever is left continues in the next pass. With
`max_concurrent_connections` above 1, the pass also starts up to that many minus one
`php artisan ehm:send` helper processes (plain children of the cron job, via `proc_open`;
no daemon or queue service). They only send, and they end before the pass does. Each job is
claimed by exactly one process (a conditional update, plus `SKIP LOCKED` on MySQL 8 /
MariaDB 10.6+). Jobs held by a helper that crashed are queued again at the end of the pass.
If the host disables `proc_open`, the pass runs on its own. Helper output goes to
`storage/logs/cron-helpers.log`. Keep the setting modest on shared hosting (2–3): each
process holds a few mail connections and one database connection.

**Employee mailboxes are never changed.**
- They are opened with IMAP `EXAMINE` (read-only, so nothing is marked as read).
- They are searched on the server for the test ID, and only the arrival time of a match is
  fetched.
- No message body is downloaded and nothing is deleted.
- Spam/junk folders are searched too. A test found there passes with a note.
- Test messages and bounce reports are deleted only from the platform's own monitoring mailbox.

Useful commands:

```
php artisan ehm:tick --seconds=60           # one short pass by hand
php artisan ehm:send --seconds=60           # send-only helper (ehm:tick starts these itself)
php artisan ehm:probe-server smtp.hostinger.com 465   # reachability + verified TLS, no login
```

## Notifications

After each pass, `App\Alerts\Alerts` turns new results into **incidents** (table `incidents`).
There is one open incident per problem. An email goes out when the incident opens, and a
RECOVERED email when it clears. Nothing is sent in between, however many runs see the same
problem.

| Incident | Opens when | Clears when |
|---|---|---|
| Account sending or receiving (`OUTGOING_FAILED`, `INCOMING_FAILED`; `CREDENTIALS_REJECTED` if the password was refused) | a direction FAILED, or DELAYED twice in a row | that direction passes |
| `PROVIDER_FAILURES` | 3 or more accounts of one provider in a project, at least half of them failing | fewer fail |
| `MONITORING_INFRASTRUCTURE` (to super admins) | the monitoring mailbox fails its login check | it works again |

- INCONCLUSIVE results neither open nor clear anything, so employees are never blamed for our
  problems.
- Who gets what is set per project (recipients, types, minimum severity). `ACCOUNT_FAILED`
  covers both directions.
- An alert that is filtered out is still logged as SUPPRESSED, with the reason.
- The **daily report** goes out once per project and day, after the scheduled run finishes. It
  has every account's result as a CSV attachment, with spreadsheet formulas neutralized.
- Mail goes through Laravel's mailer (`MAIL_*` in `.env`), at most `EHM_MAX_EMAILS_PER_PASS`
  emails per pass. A failed send is logged as FAILED. The SMTP login name is masked in the log.

## Deployment

See [docs/deployment.md](../docs/deployment.md). Run `php artisan ehm:doctor` on the server
after every deployment: it checks PHP, keys, database, https and cookie layout, mail, the
monitoring mailbox and whether cron is running.
