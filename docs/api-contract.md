# API contract (v1)

The single contract between the React frontend and the backend. Whether the backend ends up
Flask or Laravel (see [architecture.md](architecture.md) section 6), it implements exactly
this. Field-level shapes are the TypeScript types in
[`frontend/src/types/api.ts`](../frontend/src/types/api.ts); this file covers the rules.

## Conventions

- Base URL: `https://api.<domain>/api/v1`. JSON in and out, UTF-8.
- Timestamps: ISO-8601 in UTC (`2026-12-14T09:00:00Z`). The frontend converts them to the
  project's timezone. `monitoring_time` is `HH:MM` in the project's timezone.
- IDs are integers.
- **Session:** an HttpOnly, Secure, `SameSite=Lax` session cookie set by the API on login.
  Sessions expire after 8 hours idle (configurable). Nothing is stored in browser storage.
- **CSRF:** `GET /auth/csrf` → `{ "csrf_token": "..." }`, bound to the session. Every
  POST/PUT/DELETE must send it as `X-CSRF-Token`; otherwise `419` with code `csrf_failed`.
  The token is also returned by `/auth/me` and `/auth/login` (the session is renewed at login).
- **CORS:** only the configured frontend origin, with `Access-Control-Allow-Credentials: true`.
- **Lists:** `?page=1&per_page=25&sort=-created_at&q=text&<field>=<value>` →
  `{ "data": [...], "meta": { "page": 1, "per_page": 25, "total": 140 } }`.
  `per_page` max 100. `sort` takes one field, `-` for descending; unknown fields are rejected.
- **Errors:** always
  `{ "error": { "code": "validation_error", "message": "Human-readable text", "fields": { "smtp.port": ["..."] } } }`.

  | HTTP | code | when |
  |---|---|---|
  | 400 | `bad_request` | malformed JSON, unknown sort field |
  | 401 | `unauthenticated`, `invalid_credentials` | no session; wrong login |
  | 403 | `forbidden` | signed in, but the role does not allow the action |
  | 404 | `not_found` | missing **or not visible to this user** (never reveal existence) |
  | 409 | `conflict`-type codes (`has_projects`, `account_inactive`, ...) | state forbids it |
  | 419 | `csrf_failed` | missing/invalid CSRF token |
  | 422 | `validation_error` | field errors in `fields` (dot paths for nested fields) |
  | 429 | `rate_limited` | login attempts, manual tests |
  | 5xx | `server_error` | message is generic; details only in server logs |

## Secrets

- SMTP/IMAP passwords are **write-only**. Responses carry `password_set: true|false`, never
  the password, never an encrypted value.
- On update, an omitted or `null` password keeps the stored one; a non-empty string replaces it.
- No password, token or full server response containing credentials appears in logs, errors
  or audit metadata.

## Roles and visibility

| Role | Scope | Can |
|---|---|---|
| `super_admin` | everything | all, including organizations, users, global settings, monitoring mailboxes |
| `org_admin` | one organization | manage its projects, employees, accounts, users of its projects; run tests |
| `project_admin` | one project | manage its employees and accounts, notification settings; run tests |
| `viewer` | one project or organization | read only |

Every list and detail endpoint filters by the user's scope **in the query** (plus database
constraints); out-of-scope IDs return 404. Mutations check the role for the target project.
Super admin is a flag on the user, not a membership.

## Endpoints

| Method and path | Who | Notes |
|---|---|---|
| `GET /auth/csrf` | anyone | starts a session if none |
| `POST /auth/login` `{email,password}` | anyone | rate limited per IP and per email; → `MeResponse` |
| `POST /auth/set-password` `{email,token,password,password_confirmation}` | anyone | from the invitation email (72 h) or a reset email (60 min, link has `&reset=1`); token single-use; ends all the user's sessions; 422 `invalid_token` |
| `POST /auth/forgot-password` `{email}` | anyone | always 202 with the same message, whether or not the address has an account; the email goes out after the response. 5 per IP per 15 min (429), at most one email per user per 2 min |
| `POST /auth/change-password` `{current_password,password,password_confirmation}` | user | new password ≥ 12 characters and different; wrong current password → 422 field `current_password` (5 tries per 15 min). Ends the user's other sessions, renews this one → `MeResponse` |
| `POST /auth/logout` | user | destroys the session |
| `GET /auth/me` | user | → `MeResponse` |
| `GET/POST /organizations`, `GET/PUT/DELETE /organizations/{id}` | read: scoped; write: super admin | DELETE only without projects (409 `has_projects`) |
| `GET/POST /projects`, `GET/PUT/DELETE /projects/{id}` | read: scoped; write: org admin+ | DELETE only without accounts (409 `has_accounts`); deactivate instead |
| `GET/PUT /projects/{id}/notification-settings` | read: scoped; write: project admin+ | |
| `GET/POST /employees`, `GET/PUT/DELETE /employees/{id}` | write: project admin+ | filter `project_id`, `status`; DELETE only without accounts |
| `GET /email-accounts/provider-presets` | user | Hostinger defaults; HostGator and custom have `null` hostnames |
| `GET/POST /email-accounts`, `GET/PUT/DELETE /email-accounts/{id}` | write: project admin+ | filters `project_id`, `employee_id`, `provider`, `overall_status`, `is_active` |
| `POST /email-accounts/{id}/activate` \| `/deactivate` | project admin+ | |
| `POST /email-accounts/{id}/test-incoming` \| `/test-outgoing` \| `/test` | project admin+ | queues jobs → `TestQueued` (202); 409 `account_inactive`; 429 `test_already_queued` |
| `POST /monitoring/run` `{project_id}` | project admin+ | queues a manual run for all active accounts (202); while one is queued/running, returns it (200). 409 `no_active_accounts`, `already_queued` |
| `GET /monitoring/runs`, `GET /monitoring/runs/{id}` | scoped | detail includes `results` |
| `GET /monitoring/results`, `GET /monitoring/results/{id}` | scoped | filters `run_id`, `email_account_id`, `overall_status` |
| `GET /monitoring/deliveries` | scoped | filters `email_account_id`, `direction`, `delivery_status`, `q` (test id) |
| `GET /diagnostics`, `GET /diagnostics/{id}` | scoped | filters `project_id`, `email_account_id`, `category`, `severity` |
| `GET /dashboard/summary` | scoped | counts only over visible projects |
| `GET /dashboard/project/{id}` | scoped | |
| `GET /dashboard/provider-health` | scoped | |
| `GET /reports/daily?date=YYYY-MM-DD[&project_id][&organization_id]` | scoped | one row per project; `date` in each project's timezone |
| `GET /reports/project/{id}?from&to` | scoped | daily rows for one project |
| `GET /reports/export?format=csv&date=...` | scoped | `text/csv`, same rows as `/reports/daily` |
| `GET /notifications` | scoped | filters `project_id`, `status`, `notification_type` |
| `GET /audit-logs` | super admin | newest first; filters `action` (`auth`, `user`… or an exact `user.invited`), `user_id`, `subject_type`, `q` (user, action, IP), `from`/`to` (YYYY-MM-DD, UTC); sort `created_at`, `action`. Rows: `id, action, user_id, user_name, user_email, subject_type, subject_id, metadata, ip_address, created_at`. Secrets are never recorded |
| `GET/POST /users`, `GET/PUT/DELETE /users/{id}` | super admin; org admin for its org's projects | new users get an emailed set-password link (no password in the API) |
| `GET/PUT /settings/monitoring` | read: user; write: super admin | `cron_interval_minutes` is read-only |
| `GET/POST /settings/monitoring-mailboxes`, `PUT /settings/monitoring-mailboxes/{id}` | super admin | |
| `POST /settings/monitoring-mailboxes/{id}/test` | super admin | connects and logs in over SMTP and IMAP; no message sent, nothing read. Returns the mailbox with `status` OK/FAILING and `last_error` (plain-language reason, never credentials) |

## Status semantics (the backend owns them; the frontend only displays)

- Direction status: `PASS` only after the test message is **found in the receiving mailbox by
  IMAP**. SMTP `250` alone is never `PASS`; it is `DELIVERY_PENDING` in the delivery event.
- `INCONCLUSIVE` means our side could not decide (e.g. monitoring mailbox down). It never
  counts as an employee failure and never triggers an employee-failure notification.
- Notifications are per incident: one email when a problem starts, one `RECOVERED` email when
  it clears. `ACCOUNT_FAILED` selects alerts for either direction; `INCOMING_FAILED`,
  `OUTGOING_FAILED` and `CREDENTIALS_REJECTED` select narrower ones. A filtered alert appears in
  `GET /notifications` as `SUPPRESSED`, with the reason in `error`.
- Overall: `HEALTHY` both pass; `DEGRADED` one direction failed/delayed; `FAILED` both failed
  or a critical account-level failure; `INCONCLUSIVE` monitoring could not decide;
  `UNKNOWN` no valid results yet.
- Results and delivery events are history: a late arrival updates its own delivery event but
  never overwrites a newer result.
