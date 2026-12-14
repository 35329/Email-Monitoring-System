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
  (SSL/TLS). There is no plaintext option. The engine will also check, at connect time, that
  the name resolves only to public addresses.
- **Users** are invited by email with a single-use set-password link (72 h). The API never
  accepts or returns their passwords. Super admins are created only with `ehm:create-admin`.

## Not built yet

- The monitoring engine:
  - the SMTP/IMAP clients;
  - the cron worker that claims `monitoring_jobs`;
  - test messages, IMAP search and cleanup;
  - the diagnostics rules.

  Until then, queued tests stay `QUEUED`, and `POST /settings/monitoring-mailboxes/{id}/test` answers 501.
- Notifications (alert emails with incident deduplication, the daily report email).
- HostGator deployment: `api.` subdomain document root on `public/`, `.env`, the cron entry.
