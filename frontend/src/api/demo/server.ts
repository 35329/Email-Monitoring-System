// In-memory fake of the backend API for VITE_API_MODE=demo. It follows docs/api-contract.md
// closely enough to build and review the UI; it runs no email tests.
import { ApiError, type RequestOptions } from '../client'
import * as db from './data'
import type {
  DailyReport,
  DashboardSummary,
  DiagnosticCategory,
  EmailAccount,
  EmailAccountInput,
  HealthCounts,
  MeResponse,
  Page,
  ProviderHealth,
} from '@/types/api'

type Params = Record<string, string | number | boolean | undefined>
type Handler = (match: RegExpMatchArray, params: Params, body: any) => unknown

const SESSION_KEY = 'ehm-demo-session' // a flag only; no credential is stored
const delay = (ms: number) => new Promise((r) => setTimeout(r, ms))
const nowIso = () => new Date().toISOString()

function me(): MeResponse {
  const u = db.users[0]
  return { user: { id: u.id, full_name: u.full_name, email: u.email, is_super_admin: true, memberships: [] }, csrf_token: 'demo' }
}

function requireSession() {
  if (sessionStorage.getItem(SESSION_KEY) !== '1') throw new ApiError(401, 'unauthenticated', 'Please sign in.')
}

function paginate<T extends object>(rows: T[], params: Params): Page<T> {
  let out = rows
  const reserved = new Set(['page', 'per_page', 'sort', 'q', 'from', 'to'])
  for (const [key, value] of Object.entries(params)) {
    if (reserved.has(key) || value === undefined || value === '' || value === 'all') continue
    out = out.filter((r) => String((r as Record<string, unknown>)[key]) === String(value))
  }
  if (params.q) {
    const q = String(params.q).toLowerCase()
    out = out.filter((r) => Object.values(r).some((v) => typeof v === 'string' && v.toLowerCase().includes(q)))
  }
  const sort = String(params.sort ?? '-created_at')
  const desc = sort.startsWith('-')
  const field = sort.replace(/^-/, '')
  out = [...out].sort((a, b) => {
    const av = (a as Record<string, unknown>)[field] as string | number | null
    const bv = (b as Record<string, unknown>)[field] as string | number | null
    if (av === bv) return 0
    if (av === null || av === undefined) return 1
    if (bv === null || bv === undefined) return -1
    return (av < bv ? -1 : 1) * (desc ? -1 : 1)
  })
  const page = Number(params.page ?? 1)
  const perPage = Math.min(Number(params.per_page ?? 25), 100)
  return { data: out.slice((page - 1) * perPage, page * perPage), meta: { page, per_page: perPage, total: out.length } }
}

function find<T extends { id: number }>(rows: T[], id: string | number): T {
  const row = rows.find((r) => r.id === Number(id))
  if (!row) throw new ApiError(404, 'not_found', 'This record does not exist or you do not have access to it.')
  return row
}

function required(body: Record<string, unknown>, fields: string[]) {
  const errors: Record<string, string[]> = {}
  for (const f of fields) if (body[f] === undefined || body[f] === null || body[f] === '') errors[f] = ['This field is required.']
  if (Object.keys(errors).length) throw new ApiError(422, 'validation_error', 'Some fields need attention.', errors)
}

function health(accounts: EmailAccount[]): HealthCounts {
  const h: HealthCounts = { healthy: 0, degraded: 0, failed: 0, inconclusive: 0, unknown: 0 }
  for (const a of accounts) h[a.overall_status.toLowerCase() as keyof HealthCounts]++
  return h
}

function applyAccountInput(target: EmailAccount, input: EmailAccountInput) {
  const project = find(db.projects, input.project_id)
  const employee = find(db.employees, input.employee_id)
  Object.assign(target, {
    project_id: project.id, project_name: project.name, employee_id: employee.id, employee_name: employee.full_name,
    department: employee.department, email_address: input.email_address, provider: input.provider,
    provider_label: input.provider_label ?? null, connection_timeout_s: input.connection_timeout_s,
    delivery_timeout_s: input.delivery_timeout_s, is_active: input.is_active, save_sent_copy: input.save_sent_copy, updated_at: nowIso(),
  })
  for (const proto of ['smtp', 'imap'] as const) {
    const { password, ...rest } = input[proto]
    target[proto] = { ...rest, password_set: Boolean(password) || target[proto]?.password_set === true }
  }
}

function queueTest(accountId: number, type: 'incoming' | 'outgoing' | 'full') {
  const account = find(db.emailAccounts, accountId)
  if (!account.is_active) throw new ApiError(409, 'account_inactive', 'Activate the account before testing it.')
  if (type !== 'outgoing') account.incoming_status = 'PENDING'
  if (type !== 'incoming') account.outgoing_status = 'PENDING'
  const project = find(db.projects, account.project_id)
  const run = {
    id: db.runs.length + 1, project_id: project.id, project_name: project.name, run_type: 'manual' as const, status: 'QUEUED' as const,
    started_at: null, completed_at: null, total_accounts: 1, passed_accounts: 0, failed_accounts: 0, inconclusive_accounts: 0,
    pending_accounts: 1, created_at: nowIso(),
  }
  db.runs.push(run)
  return { run_id: run.id, job_ids: [run.id * 10], message: 'Test queued. It runs at the next scheduler pass (demo: never runs).' }
}

const routes: [string, RegExp, Handler][] = [
  // auth
  ['GET', /^\/auth\/csrf$/, () => ({ csrf_token: 'demo' })],
  ['GET', /^\/auth\/me$/, () => (requireSession(), me())],
  ['POST', /^\/auth\/login$/, (_m, _p, body) => {
    if (!body?.email || !body?.password || String(body.password).length < 8) {
      throw new ApiError(401, 'invalid_credentials', 'Email or password is incorrect.')
    }
    sessionStorage.setItem(SESSION_KEY, '1')
    return me()
  }],
  ['POST', /^\/auth\/set-password$/, () => ({ message: 'Password set. You can sign in now.' })],
  ['POST', /^\/auth\/forgot-password$/, () => ({ message: 'If this address has an account, a reset link is on its way. It is valid for 60 minutes.' })],
  ['POST', /^\/auth\/change-password$/, () => me()],
  ['POST', /^\/auth\/logout$/, () => (sessionStorage.removeItem(SESSION_KEY), undefined)],

  // dashboard
  ['GET', /^\/dashboard\/summary$/, (): DashboardSummary => {
    const byDay = new Map<string, DashboardSummary['trend'][number]>()
    for (const r of db.results) {
      const date = r.tested_at.slice(0, 10)
      const row = byDay.get(date) ?? { date, healthy: 0, degraded: 0, failed: 0, inconclusive: 0 }
      if (r.overall_status === 'HEALTHY') row.healthy++
      else if (r.overall_status === 'DEGRADED') row.degraded++
      else if (r.overall_status === 'FAILED') row.failed++
      else if (r.overall_status === 'INCONCLUSIVE') row.inconclusive++
      byDay.set(date, row)
    }
    return {
      organizations: db.organizations.length, projects: db.projects.length, email_accounts: db.emailAccounts.length,
      health: health(db.emailAccounts.filter((a) => a.is_active)),
      last_run_at: db.runs.at(-1)?.completed_at ?? null,
      next_run_at: db.projects.map((p) => p.next_run_at).filter(Boolean).sort()[0] ?? null,
      monitoring_mailbox_ok: db.mailboxes.every((m) => m.status === 'OK'),
      trend: [...byDay.values()].sort((a, b) => a.date.localeCompare(b.date)),
    }
  }],
  ['GET', /^\/dashboard\/project\/(\d+)$/, (m) => {
    const project = find(db.projects, m[1])
    const accounts = db.emailAccounts.filter((a) => a.project_id === project.id && a.is_active)
    const count = (key: 'incoming_status' | 'outgoing_status') => ({
      pass: accounts.filter((a) => a[key] === 'PASS').length,
      failed: accounts.filter((a) => a[key] === 'FAILED').length,
      other: accounts.filter((a) => a[key] !== 'PASS' && a[key] !== 'FAILED').length,
    })
    return {
      project, incoming: count('incoming_status'), outgoing: count('outgoing_status'),
      recent_diagnostics: db.diagnostics.filter((d) => d.project_id === project.id).slice(-6).reverse(),
    }
  }],
  ['GET', /^\/dashboard\/provider-health$/, (): ProviderHealth[] =>
    db.presets.map((p) => {
      const accounts = db.emailAccounts.filter((a) => a.provider === p.provider && a.is_active)
      const ids = new Set(accounts.map((a) => a.id))
      const recent = db.results.filter((r) => ids.has(r.email_account_id)).slice(-accounts.length * 7)
      return {
        provider: p.provider, label: p.label, accounts: accounts.length,
        healthy: accounts.filter((a) => a.overall_status === 'HEALTHY').length,
        failing: accounts.filter((a) => a.overall_status === 'FAILED' || a.overall_status === 'DEGRADED').length,
        pass_rate: recent.length ? recent.filter((r) => r.overall_status === 'HEALTHY').length / recent.length : null,
      }
    })],

  // organizations, projects, employees, users
  ['GET', /^\/organizations$/, (_m, p) => paginate(db.organizations, { sort: '-created_at', ...p })],
  ['GET', /^\/organizations\/(\d+)$/, (m) => find(db.organizations, m[1])],
  ['POST', /^\/organizations$/, (_m, _p, b) => {
    required(b, ['name'])
    const row = { id: db.organizations.length + 1, project_count: 0, email_account_count: 0, created_at: nowIso(), updated_at: nowIso(), ...b }
    db.organizations.push(row)
    return row
  }],
  ['PUT', /^\/organizations\/(\d+)$/, (m, _p, b) => (required(b, ['name']), Object.assign(find(db.organizations, m[1]), b, { updated_at: nowIso() }))],
  ['DELETE', /^\/organizations\/(\d+)$/, (m) => {
    const org = find(db.organizations, m[1])
    if (db.projects.some((p) => p.organization_id === org.id)) {
      throw new ApiError(409, 'has_projects', 'Move or delete this organization’s projects first, or deactivate it instead.')
    }
    db.organizations.splice(db.organizations.indexOf(org), 1)
  }],

  ['GET', /^\/projects$/, (_m, p) => paginate(db.projects, { sort: '-created_at', ...p })],
  ['GET', /^\/projects\/(\d+)$/, (m) => find(db.projects, m[1])],
  ['POST', /^\/projects$/, (_m, _p, b) => {
    required(b, ['name', 'organization_id', 'timezone', 'monitoring_time'])
    const org = find(db.organizations, b.organization_id)
    const row = {
      id: db.projects.length + 1, organization_name: org.name, employee_count: 0, email_account_count: 0,
      health: { healthy: 0, degraded: 0, failed: 0, inconclusive: 0, unknown: 0 }, last_run_at: null, next_run_at: null,
      created_at: nowIso(), updated_at: nowIso(), ...b,
    }
    db.projects.push(row)
    db.recount()
    return row
  }],
  ['PUT', /^\/projects\/(\d+)$/, (m, _p, b) => {
    required(b, ['name', 'organization_id', 'timezone', 'monitoring_time'])
    return Object.assign(find(db.projects, m[1]), b, { organization_name: find(db.organizations, b.organization_id).name, updated_at: nowIso() })
  }],
  ['DELETE', /^\/projects\/(\d+)$/, (m) => {
    const project = find(db.projects, m[1])
    if (db.emailAccounts.some((a) => a.project_id === project.id)) {
      throw new ApiError(409, 'has_accounts', 'This project still has email accounts. Deactivate the project instead to keep its history.')
    }
    db.projects.splice(db.projects.indexOf(project), 1)
  }],
  ['GET', /^\/projects\/(\d+)\/notification-settings$/, (m) => {
    const s = db.notificationSettings.find((n) => n.project_id === Number(m[1]))
    if (!s) throw new ApiError(404, 'not_found', 'Project not found.')
    return s
  }],
  ['PUT', /^\/projects\/(\d+)\/notification-settings$/, (m, _p, b) => {
    const s = db.notificationSettings.find((n) => n.project_id === Number(m[1]))!
    return Object.assign(s, b)
  }],

  ['GET', /^\/employees$/, (_m, p) => paginate(db.employees, { sort: '-created_at', ...p })],
  ['GET', /^\/employees\/(\d+)$/, (m) => find(db.employees, m[1])],
  ['POST', /^\/employees$/, (_m, _p, b) => {
    required(b, ['full_name', 'project_id'])
    const row = { id: db.employees.length + 1, project_name: find(db.projects, b.project_id).name, email_account_count: 0, created_at: nowIso(), updated_at: nowIso(), ...b }
    db.employees.push(row)
    db.recount()
    return row
  }],
  ['PUT', /^\/employees\/(\d+)$/, (m, _p, b) => (required(b, ['full_name', 'project_id']),
    Object.assign(find(db.employees, m[1]), b, { project_name: find(db.projects, b.project_id).name, updated_at: nowIso() }))],
  ['DELETE', /^\/employees\/(\d+)$/, (m) => {
    const e = find(db.employees, m[1])
    if (db.emailAccounts.some((a) => a.employee_id === e.id)) {
      throw new ApiError(409, 'has_accounts', 'This employee still has email accounts. Deactivate the employee instead to keep history.')
    }
    db.employees.splice(db.employees.indexOf(e), 1)
  }],

  ['GET', /^\/users$/, (_m, p) => paginate(db.users, { sort: '-created_at', ...p })],
  ['GET', /^\/users\/(\d+)$/, (m) => find(db.users, m[1])],
  ['POST', /^\/users$/, (_m, _p, b) => {
    required(b, ['full_name', 'email'])
    if (db.users.some((u) => u.email.toLowerCase() === String(b.email).toLowerCase())) {
      throw new ApiError(422, 'validation_error', 'Some fields need attention.', { email: ['A user with this email already exists.'] })
    }
    const row = { id: db.users.length + 1, is_super_admin: false, last_login_at: null, created_at: nowIso(), ...b }
    db.users.push(row)
    return row
  }],
  ['PUT', /^\/users\/(\d+)$/, (m, _p, b) => Object.assign(find(db.users, m[1]), b)],
  ['DELETE', /^\/users\/(\d+)$/, (m) => {
    const u = find(db.users, m[1])
    if (u.is_super_admin) throw new ApiError(409, 'last_super_admin', 'The last super admin cannot be removed.')
    db.users.splice(db.users.indexOf(u), 1)
  }],

  // email accounts
  ['GET', /^\/email-accounts\/provider-presets$/, () => db.presets],
  ['GET', /^\/email-accounts$/, (_m, p) => paginate(db.emailAccounts, { sort: '-created_at', ...p })],
  ['GET', /^\/email-accounts\/(\d+)$/, (m) => find(db.emailAccounts, m[1])],
  ['POST', /^\/email-accounts$/, (_m, _p, b: EmailAccountInput) => {
    required(b as never, ['email_address', 'project_id', 'employee_id'])
    if (db.emailAccounts.some((a) => a.email_address.toLowerCase() === b.email_address.toLowerCase())) {
      throw new ApiError(422, 'validation_error', 'Some fields need attention.', { email_address: ['This address is already monitored.'] })
    }
    if (!b.smtp.password || !b.imap.password) {
      throw new ApiError(422, 'validation_error', 'Some fields need attention.', {
        ...(b.smtp.password ? {} : { 'smtp.password': ['Required for a new account.'] }),
        ...(b.imap.password ? {} : { 'imap.password': ['Required for a new account.'] }),
      })
    }
    const row = {
      id: db.emailAccounts.length + 1, authentication_method: 'password', incoming_status: 'PENDING', outgoing_status: 'PENDING',
      overall_status: 'UNKNOWN', last_checked_at: null, last_successful_incoming_at: null, last_successful_outgoing_at: null, created_at: nowIso(),
    } as unknown as EmailAccount
    applyAccountInput(row, b)
    db.emailAccounts.push(row)
    db.recount()
    return row
  }],
  ['PUT', /^\/email-accounts\/(\d+)$/, (m, _p, b: EmailAccountInput) => {
    const row = find(db.emailAccounts, m[1])
    applyAccountInput(row, b)
    db.recount()
    return row
  }],
  ['DELETE', /^\/email-accounts\/(\d+)$/, (m) => {
    const row = find(db.emailAccounts, m[1])
    db.emailAccounts.splice(db.emailAccounts.indexOf(row), 1)
    db.recount()
  }],
  ['POST', /^\/email-accounts\/(\d+)\/(activate|deactivate)$/, (m) => Object.assign(find(db.emailAccounts, m[1]), { is_active: m[2] === 'activate', updated_at: nowIso() })],
  ['POST', /^\/email-accounts\/(\d+)\/test-incoming$/, (m) => queueTest(Number(m[1]), 'incoming')],
  ['POST', /^\/email-accounts\/(\d+)\/test-outgoing$/, (m) => queueTest(Number(m[1]), 'outgoing')],
  ['POST', /^\/email-accounts\/(\d+)\/test$/, (m) => queueTest(Number(m[1]), 'full')],

  // monitoring and diagnostics
  ['POST', /^\/monitoring\/run$/, (_m, _p, b) => {
    const project = find(db.projects, b.project_id)
    const accounts = db.emailAccounts.filter((a) => a.project_id === project.id && a.is_active)
    const run = {
      id: db.runs.length + 1, project_id: project.id, project_name: project.name, run_type: 'manual' as const, status: 'QUEUED' as const,
      started_at: null, completed_at: null, total_accounts: accounts.length, passed_accounts: 0, failed_accounts: 0,
      inconclusive_accounts: 0, pending_accounts: accounts.length, created_at: nowIso(),
    }
    db.runs.push(run)
    return { run_id: run.id, job_ids: [], message: `Run queued for ${accounts.length} accounts. The scheduler processes it in batches (demo: never runs).` }
  }],
  ['GET', /^\/monitoring\/runs$/, (_m, p) => paginate(db.runs, p)],
  ['GET', /^\/monitoring\/runs\/(\d+)$/, (m) => ({ ...find(db.runs, m[1]), results: db.results.filter((r) => r.run_id === Number(m[1])) })],
  ['GET', /^\/monitoring\/results$/, (_m, p) => paginate(db.results, { sort: '-tested_at', ...p })],
  ['GET', /^\/monitoring\/deliveries$/, (_m, p) => paginate(db.deliveries, p)],
  ['GET', /^\/diagnostics$/, (_m, p) => paginate(db.diagnostics, p)],
  ['GET', /^\/diagnostics\/(\d+)$/, (m) => find(db.diagnostics, m[1])],

  // reports
  ['GET', /^\/reports\/daily$/, (_m, p) => dailyReports(String(p.date), p)],

  // notifications and settings
  ['GET', /^\/notifications$/, (_m, p) => paginate(db.notifications, p)],
  ['GET', /^\/audit-logs$/, (_m, p) => {
    const action = String(p.action ?? '')
    const rows = action ? db.auditLogs.filter((a) => (action.includes('.') ? a.action === action : a.action.startsWith(`${action}.`))) : db.auditLogs
    return paginate(rows, { ...p, action: undefined })
  }],
  ['GET', /^\/settings\/monitoring$/, () => db.monitoringSettings],
  ['PUT', /^\/settings\/monitoring$/, (_m, _p, b) => Object.assign(db.monitoringSettings, b, { cron_interval_minutes: db.monitoringSettings.cron_interval_minutes })],
  ['GET', /^\/settings\/monitoring-mailboxes$/, () => db.mailboxes],
  ['PUT', /^\/settings\/monitoring-mailboxes\/(\d+)$/, (m, _p, b) => {
    const box = find(db.mailboxes, m[1])
    box.email_address = b.email_address
    for (const proto of ['smtp', 'imap'] as const) {
      const { password, ...rest } = b[proto]
      box[proto] = { ...rest, password_set: Boolean(password) || box[proto].password_set }
    }
    box.status = 'UNTESTED'
    box.updated_at = nowIso()
    return box
  }],
  ['POST', /^\/settings\/monitoring-mailboxes\/(\d+)\/test$/, (m) => Object.assign(find(db.mailboxes, m[1]), { status: 'OK', last_checked_at: nowIso(), last_error: null })],
]

function dailyReports(date: string, p: Params): DailyReport[] {
  return db.projects
    .filter((proj) => (!p.project_id || proj.id === Number(p.project_id)) && (!p.organization_id || proj.organization_id === Number(p.organization_id)))
    .map((proj) => {
      const results = db.results.filter((r) => r.project_id === proj.id && r.tested_at.slice(0, 10) === date)
      const h: HealthCounts = { healthy: 0, degraded: 0, failed: 0, inconclusive: 0, unknown: 0 }
      for (const r of results) h[r.overall_status.toLowerCase() as keyof HealthCounts]++
      const diags = db.diagnostics.filter((d) => d.project_id === proj.id && d.created_at.slice(0, 10) === date)
      const errors = new Map<DiagnosticCategory, number>()
      for (const d of diags) errors.set(d.category, (errors.get(d.category) ?? 0) + 1)
      const providers = db.presets.map((pr) => {
        const ids = new Set(db.emailAccounts.filter((a) => a.provider === pr.provider && a.project_id === proj.id).map((a) => a.id))
        const rs = results.filter((r) => ids.has(r.email_account_id))
        return { provider: pr.provider, label: pr.label, accounts: ids.size, failures: rs.filter((r) => r.overall_status === 'FAILED' || r.overall_status === 'DEGRADED').length }
      }).filter((x) => x.accounts)
      return {
        date, organization_id: proj.organization_id, organization_name: proj.organization_name, project_id: proj.id, project_name: proj.name,
        total_accounts: results.length, health: h,
        incoming_failures: results.filter((r) => r.incoming_status === 'FAILED').length,
        outgoing_failures: results.filter((r) => r.outgoing_status === 'FAILED').length,
        providers, errors: [...errors.entries()].map(([category, count]) => ({ category, count })),
        recommended_actions: [...new Set(diags.map((d) => d.recommended_action))].slice(0, 4),
      }
    })
    .filter((r) => r.total_accounts > 0)
}

export async function demoRequest<T>(method: string, path: string, options: RequestOptions): Promise<T> {
  await delay(150 + Math.random() * 250)
  for (const [m, pattern, handler] of routes) {
    const match = path.match(pattern)
    if (m === method && match) {
      if (!path.startsWith('/auth/')) requireSession()
      return structuredClone(handler(match, (options.params ?? {}) as Params, options.body) ?? null) as T
    }
  }
  throw new ApiError(404, 'not_found', `Demo API has no route for ${method} ${path}.`)
}

export async function demoDownload(_path: string, params: RequestOptions['params']): Promise<Blob> {
  requireSession()
  const reports = dailyReports(String(params?.date), (params ?? {}) as Params)
  const header = 'date,organization,project,total,healthy,degraded,failed,inconclusive,incoming_failures,outgoing_failures'
  const lines = reports.map((r) =>
    [r.date, r.organization_name, r.project_name, r.total_accounts, r.health.healthy, r.health.degraded, r.health.failed,
      r.health.inconclusive, r.incoming_failures, r.outgoing_failures].map((v) => `"${String(v).replace(/"/g, '""')}"`).join(','),
  )
  return new Blob([[header, ...lines].join('\r\n')], { type: 'text/csv' })
}
