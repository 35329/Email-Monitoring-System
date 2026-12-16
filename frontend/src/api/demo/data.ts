// Synthetic demo data. Every name, address and domain is invented (example.* domains).
// Used only when VITE_API_MODE=demo; never shipped as real behaviour.
import type {
  DeliveryEvent,
  Diagnostic,
  DiagnosticCategory,
  DirectionStatus,
  EmailAccount,
  Employee,
  MonitoringMailbox,
  MonitoringResult,
  MonitoringRun,
  MonitoringSettings,
  NotificationItem,
  Organization,
  OverallStatus,
  Project,
  ProjectNotificationSettings,
  Provider,
  ProviderPreset,
  User, AuditLogEntry } from '@/types/api'

const DAY = 86_400_000
const now = Date.now()
const iso = (ms: number) => new Date(ms).toISOString()

// deterministic pseudo-random numbers so the demo looks the same on every load
let seed = 42
const rand = () => {
  seed = (seed * 1_103_515_245 + 12_345) % 2_147_483_648
  return seed / 2_147_483_648
}
const pick = <T,>(items: T[]) => items[Math.floor(rand() * items.length)]

export const presets: ProviderPreset[] = [
  {
    provider: 'hostinger',
    label: 'Hostinger Email',
    smtp_hostname: 'smtp.hostinger.com',
    smtp_port: 465,
    smtp_encryption: 'ssl',
    imap_hostname: 'imap.hostinger.com',
    imap_port: 993,
    imap_encryption: 'ssl',
    note: 'Common Hostinger defaults. Confirm them in hPanel > Emails > Connect apps and devices.',
  },
  {
    provider: 'hostgator',
    label: 'HostGator (cPanel) Email',
    smtp_hostname: null,
    smtp_port: 465,
    smtp_encryption: 'ssl',
    imap_hostname: null,
    imap_port: 993,
    imap_encryption: 'ssl',
    note: 'HostGator has no single mail hostname. Copy it from cPanel > Email Accounts > Connect Devices.',
  },
  {
    provider: 'custom',
    label: 'Custom SMTP / IMAP',
    smtp_hostname: null,
    smtp_port: 587,
    smtp_encryption: 'starttls',
    imap_hostname: null,
    imap_port: 993,
    imap_encryption: 'ssl',
    note: 'Enter the settings your mail provider publishes.',
  },
]

export const organizations: Organization[] = [
  { id: 1, name: 'Alpha Trading', description: 'Head office and regional branches', status: 'active', project_count: 0, email_account_count: 0, created_at: iso(now - 90 * DAY), updated_at: iso(now - 10 * DAY) },
  { id: 2, name: 'Beta Logistics', description: 'Operations and marketing teams', status: 'active', project_count: 0, email_account_count: 0, created_at: iso(now - 60 * DAY), updated_at: iso(now - 5 * DAY) },
]

const emptyHealth = () => ({ healthy: 0, degraded: 0, failed: 0, inconclusive: 0, unknown: 0 })

export const projects: Project[] = [
  ['Alpha Website', 1, 'Asia/Karachi', '09:00'],
  ['Alpha Sales', 1, 'Asia/Karachi', '09:00'],
  ['Alpha Support', 1, 'Asia/Dubai', '08:30'],
  ['Beta Operations', 2, 'Asia/Karachi', '09:00'],
  ['Beta Marketing', 2, 'Europe/London', '07:00'],
].map(([name, orgId, timezone, time], i) => ({
  id: i + 1,
  organization_id: orgId as number,
  organization_name: organizations.find((o) => o.id === orgId)!.name,
  name: name as string,
  description: `${name} team mailboxes`,
  timezone: timezone as string,
  monitoring_enabled: i !== 4,
  monitoring_time: time as string,
  status: 'active' as const,
  employee_count: 0,
  email_account_count: 0,
  health: emptyHealth(),
  last_run_at: null,
  next_run_at: i !== 4 ? iso(now + 14 * 3_600_000) : null,
  created_at: iso(now - 80 * DAY),
  updated_at: iso(now - 3 * DAY),
}))

const firstNames = ['Ayesha', 'Bilal', 'Sara', 'Omar', 'Hina', 'Usman', 'Maria', 'Daniel', 'Fatima', 'Ali', 'Zara', 'James', 'Noor', 'Hamza', 'Leila', 'Imran', 'Sofia', 'Kamran', 'Rania', 'Tariq']
const lastNames = ['Khan', 'Malik', 'Ahmed', 'Hussain', 'Siddiqui', 'Shah', 'Qureshi', 'Iqbal', 'Raza', 'Butt']
const departments = ['Sales', 'Support', 'Finance', 'Operations', 'Marketing', 'IT']
const designations = ['Manager', 'Executive', 'Officer', 'Coordinator', 'Lead']

export const employees: Employee[] = firstNames.map((first, i) => {
  const project = projects[i % projects.length]
  return {
    id: i + 1,
    project_id: project.id,
    project_name: project.name,
    full_name: `${first} ${pick(lastNames)}`,
    department: pick(departments),
    designation: pick(designations),
    status: i === 17 ? 'inactive' : 'active',
    email_account_count: 0,
    created_at: iso(now - (70 - i) * DAY),
    updated_at: iso(now - 2 * DAY),
  }
})

const domains: Record<number, [string, Provider]> = {
  1: ['alpha-trading.example', 'hostinger'],
  2: ['alpha-trading.example', 'hostinger'],
  3: ['alpha-support.example', 'hostgator'],
  4: ['beta-logistics.example', 'hostgator'],
  5: ['beta-marketing.example', 'custom'],
}

function server(host: string, port: number, encryption: 'ssl' | 'starttls', username: string) {
  return { hostname: host, port, encryption, username, password_set: true }
}

const statusPlan: [DirectionStatus, DirectionStatus][] = [
  ['PASS', 'PASS'], ['PASS', 'PASS'], ['PASS', 'PASS'], ['PASS', 'PASS'], ['PASS', 'PASS'],
  ['PASS', 'FAILED'], ['FAILED', 'FAILED'], ['PASS', 'DELAYED'], ['INCONCLUSIVE', 'PASS'],
  ['PASS', 'PASS'], ['FAILED', 'PASS'], ['PASS', 'PASS'],
]

export function overallFrom(incoming: DirectionStatus, outgoing: DirectionStatus): OverallStatus {
  const statuses = [incoming, outgoing]
  if (statuses.every((s) => s === 'PASS')) return 'HEALTHY'
  if (statuses.every((s) => s === 'FAILED')) return 'FAILED'
  if (statuses.some((s) => s === 'FAILED' || s === 'DELAYED')) return 'DEGRADED'
  if (statuses.some((s) => s === 'INCONCLUSIVE')) return 'INCONCLUSIVE'
  return 'UNKNOWN'
}

export const emailAccounts: EmailAccount[] = []
employees.forEach((emp, i) => {
  const count = i % 4 === 0 ? 2 : 1
  for (let n = 0; n < count; n++) {
    const id = emailAccounts.length + 1
    const [domain, provider] = domains[emp.project_id]
    const local = emp.full_name.toLowerCase().replace(/[^a-z]+/g, '.') + (n ? '.alt' : '')
    const address = `${local}@${domain}`
    const isNew = id === 25
    const [incoming, outgoing]: [DirectionStatus, DirectionStatus] = isNew
      ? ['NOT_CONFIGURED', 'NOT_CONFIGURED']
      : statusPlan[id % statusPlan.length]
    const host = provider === 'hostinger' ? ['smtp.hostinger.com', 'imap.hostinger.com'] : provider === 'hostgator' ? [`mail.${domain}`, `mail.${domain}`] : [`smtp.${domain}`, `imap.${domain}`]
    const checked = isNew ? null : now - (2 + (id % 5)) * 3_600_000
    emailAccounts.push({
      id,
      project_id: emp.project_id,
      project_name: emp.project_name,
      employee_id: emp.id,
      employee_name: emp.full_name,
      department: emp.department,
      email_address: address,
      provider,
      provider_label: provider === 'custom' ? 'Example Mail Co.' : null,
      smtp: server(host[0], provider === 'custom' ? 587 : 465, provider === 'custom' ? 'starttls' : 'ssl', address),
      imap: server(host[1], 993, 'ssl', address),
      authentication_method: 'password',
      connection_timeout_s: 20,
      delivery_timeout_s: 300,
      is_active: emp.status === 'active',
      save_sent_copy: false,
      incoming_status: incoming,
      outgoing_status: outgoing,
      overall_status: isNew ? 'UNKNOWN' : overallFrom(incoming, outgoing),
      last_checked_at: checked ? iso(checked) : null,
      last_successful_incoming_at: incoming === 'PASS' && checked ? iso(checked) : isNew ? null : iso(now - 3 * DAY),
      last_successful_outgoing_at: outgoing === 'PASS' && checked ? iso(checked) : isNew ? null : iso(now - 2 * DAY),
      created_at: iso(now - 50 * DAY),
      updated_at: iso(now - 4 * DAY),
    })
  }
})

// ---------------------------------------------------------------- diagnostics catalogue

interface Template {
  category: DiagnosticCategory
  protocol: Diagnostic['protocol']
  operation: string
  stage: string
  certainty: Diagnostic['certainty']
  severity: Diagnostic['severity']
  confidence: Diagnostic['confidence']
  retry: boolean
  explanation: string
  causes: string[]
  action: string
  technical: Partial<Diagnostic['technical']>
  status?: Diagnostic['status']
}

const templates: Record<string, Template> = {
  auth: {
    category: 'AUTHENTICATION_FAILURE', protocol: 'SMTP', operation: 'SMTP authentication', stage: 'AUTH LOGIN',
    certainty: 'CONFIRMED', severity: 'HIGH', confidence: 'HIGH', retry: false,
    explanation: 'The outgoing mail server rejected the saved username or password, so this mailbox cannot send email.',
    causes: ['The mailbox password was changed', 'The saved password is incorrect', 'SMTP login is disabled for this mailbox', 'The account is suspended'],
    action: 'Ask the employee or mail administrator to confirm the current password, then update it on this account and run the test again.',
    technical: { exception_type: 'SMTPAuthenticationError', smtp_response_code: '535', enhanced_status_code: '5.7.8', server_response: '535 5.7.8 Error: authentication failed' },
  },
  imapAuth: {
    category: 'AUTHENTICATION_FAILURE', protocol: 'IMAP', operation: 'IMAP login', stage: 'LOGIN',
    certainty: 'CONFIRMED', severity: 'HIGH', confidence: 'HIGH', retry: false,
    explanation: 'The incoming mail server rejected the saved login, so the mailbox could not be checked for the test message.',
    causes: ['Password changed', 'IMAP access disabled for this mailbox', 'Wrong IMAP username'],
    action: 'Verify the IMAP username and password in the mail provider panel and update them here.',
    technical: { exception_type: 'IMAP4.error', imap_response: 'NO [AUTHENTICATIONFAILED] Authentication failed.' },
  },
  delayed: {
    category: 'DELIVERY_FAILURE', protocol: 'SMTP', operation: 'Delivery verification', stage: 'Waiting for arrival in monitoring mailbox',
    certainty: 'INCONCLUSIVE', severity: 'MEDIUM', confidence: 'MEDIUM', retry: true, status: 'DELAYED',
    explanation: 'The server accepted the test message (SMTP 250), but it had not arrived in the monitoring mailbox within 5 minutes. Acceptance alone does not prove delivery.',
    causes: ['Delivery is delayed at the provider', 'The message was filtered as spam', 'A downstream server rejected the message after accepting it'],
    action: 'Wait for the next check. If it keeps happening, look for bounce messages and check the spam folder of the monitoring mailbox.',
    technical: { smtp_response_code: '250', enhanced_status_code: '2.0.0', server_response: '250 2.0.0 Ok: queued' },
  },
  mailboxFull: {
    category: 'MAILBOX_FULL', protocol: 'SMTP', operation: 'Delivery to employee mailbox', stage: 'Bounce received',
    certainty: 'CONFIRMED', severity: 'HIGH', confidence: 'HIGH', retry: false,
    explanation: "The employee's mailbox is over its storage quota, so new incoming mail is being rejected.",
    causes: ['Mailbox storage quota reached', 'Large attachments not cleaned up'],
    action: 'Ask the employee to delete or archive old mail, or raise the mailbox quota in the hosting panel.',
    technical: { smtp_response_code: '552', enhanced_status_code: '5.2.2', server_response: '552 5.2.2 Mailbox full' },
  },
  timeout: {
    category: 'CONNECTION_FAILURE', protocol: 'IMAP', operation: 'IMAP connection', stage: 'TCP connect to port 993',
    certainty: 'TEMPORARY', severity: 'MEDIUM', confidence: 'MEDIUM', retry: true,
    explanation: 'The incoming mail server did not answer within 20 seconds.',
    causes: ['Temporary provider outage', 'Network problem between the monitor and the mail server', 'Port 993 blocked'],
    action: 'The test will be retried automatically. If it keeps failing, check the provider status page and the server name.',
    technical: { exception_type: 'socket.timeout', dns_result: 'Resolved', duration_ms: 20_000 },
  },
  infra: {
    category: 'MONITORING_INFRASTRUCTURE_FAILURE', protocol: 'SYSTEM', operation: 'Monitoring mailbox check', stage: 'Pre-run check',
    certainty: 'INCONCLUSIVE', severity: 'CRITICAL', confidence: 'HIGH', retry: true, status: 'INCONCLUSIVE',
    explanation: "The monitoring mailbox itself could not be reached, so this account's result is unknown. This is not a failure of the employee's mailbox.",
    causes: ['Monitoring mailbox password changed', 'Monitoring mailbox provider outage'],
    action: 'Check the monitoring mailbox under Settings and run its connection test.',
    technical: { exception_type: 'IMAP4.abort', imap_response: 'connection reset by peer' },
  },
}

const templateFor = (status: DirectionStatus, direction: 'incoming' | 'outgoing', id: number): Template | null => {
  if (status === 'FAILED') return direction === 'outgoing' ? templates.auth : id % 2 ? templates.mailboxFull : templates.imapAuth
  if (status === 'DELAYED') return templates.delayed
  if (status === 'INCONCLUSIVE') return templates.infra
  return null
}

export const diagnostics: Diagnostic[] = []
export function makeDiagnostic(account: EmailAccount, t: Template, at: number, runId: number | null): Diagnostic {
  const d: Diagnostic = {
    id: diagnostics.length + 1,
    project_id: account.project_id,
    project_name: account.project_name,
    email_account_id: account.id,
    email_address: account.email_address,
    monitoring_run_id: runId,
    test_id: `${t.protocol === 'IMAP' ? 'IN' : 'OUT'}-EMP${account.employee_id}-${new Date(at).toISOString().slice(0, 10).replace(/-/g, '')}-${String(account.id).padStart(3, '0')}`,
    protocol: t.protocol,
    operation: t.operation,
    error_stage: t.stage,
    category: t.category,
    status: t.status ?? 'FAILED',
    certainty: t.certainty,
    severity: t.severity,
    confidence: t.confidence,
    retry_recommended: t.retry,
    explanation: t.explanation,
    possible_causes: t.causes,
    recommended_action: t.action,
    technical: {
      exception_type: null, smtp_response_code: null, enhanced_status_code: null, server_response: null,
      imap_response: null, dns_result: null, tls_result: 'TLS 1.3, certificate valid', duration_ms: 1_800, retry_count: t.retry ? 2 : 0,
      ...t.technical,
    },
    created_at: iso(at),
  }
  diagnostics.push(d)
  return d
}

// ---------------------------------------------------------------- runs, results, deliveries

export const runs: MonitoringRun[] = []
export const results: MonitoringResult[] = []
export const deliveries: DeliveryEvent[] = []
export const monitorAddress = 'monitor@monitoring.example'

for (let day = 13; day >= 0; day--) {
  for (const project of projects.filter((p) => p.monitoring_enabled)) {
    const started = now - day * DAY - 6 * 3_600_000 + project.id * 60_000
    const run: MonitoringRun = {
      id: runs.length + 1, project_id: project.id, project_name: project.name, run_type: day === 0 && project.id === 2 ? 'manual' : 'scheduled',
      status: 'COMPLETED', started_at: iso(started), completed_at: iso(started + 9 * 60_000),
      total_accounts: 0, passed_accounts: 0, failed_accounts: 0, inconclusive_accounts: 0, pending_accounts: 0, created_at: iso(started),
    }
    runs.push(run)
    for (const account of emailAccounts.filter((a) => a.project_id === project.id && a.is_active && a.overall_status !== 'UNKNOWN')) {
      // older days were healthier: failures in the plan only appear in the last few days
      const recent = day <= (account.id % 4)
      const incoming: DirectionStatus = recent ? account.incoming_status : rand() < 0.04 ? 'DELAYED' : 'PASS'
      const outgoing: DirectionStatus = recent ? account.outgoing_status : rand() < 0.03 ? 'FAILED' : 'PASS'
      const overall = overallFrom(incoming, outgoing)
      const at = started + account.id * 15_000
      const inDiag = templateFor(incoming, 'incoming', account.id)
      const outDiag = templateFor(outgoing, 'outgoing', account.id)
      results.push({
        id: results.length + 1, run_id: run.id, project_id: project.id, email_account_id: account.id,
        email_address: account.email_address, employee_name: account.employee_name,
        incoming_status: incoming, outgoing_status: outgoing, overall_status: overall,
        incoming_response_ms: incoming === 'PASS' ? 4_000 + Math.floor(rand() * 40_000) : null,
        outgoing_response_ms: outgoing === 'PASS' ? 3_000 + Math.floor(rand() * 30_000) : null,
        incoming_diagnostic_id: inDiag ? makeDiagnostic(account, inDiag, at, run.id).id : null,
        outgoing_diagnostic_id: outDiag ? makeDiagnostic(account, outDiag, at, run.id).id : null,
        tested_at: iso(at),
      })
      run.total_accounts++
      if (overall === 'HEALTHY') run.passed_accounts++
      else if (overall === 'INCONCLUSIVE') run.inconclusive_accounts++
      else run.failed_accounts++
      for (const [direction, status] of [['outgoing', outgoing], ['incoming', incoming]] as const) {
        const accepted = status !== 'FAILED' || direction === 'incoming'
        deliveries.push({
          id: deliveries.length + 1, project_id: project.id, email_account_id: account.id, email_address: account.email_address,
          test_id: `${direction === 'incoming' ? 'IN' : 'OUT'}-EMP${account.employee_id}-${iso(at).slice(0, 10).replace(/-/g, '')}-${String(deliveries.length + 1).padStart(4, '0')}`,
          direction,
          sender: direction === 'outgoing' ? account.email_address : monitorAddress,
          recipient: direction === 'outgoing' ? monitorAddress : account.email_address,
          message_id: accepted ? `<${deliveries.length + 1}.${at}@monitoring.example>` : null,
          delivery_status: status === 'PASS' ? 'DELIVERED' : status === 'DELAYED' ? 'DELAYED' : status === 'INCONCLUSIVE' ? 'INCONCLUSIVE' : accepted ? 'BOUNCED' : 'FAILED',
          smtp_response_code: accepted ? '250' : '535',
          enhanced_status_code: accepted ? '2.0.0' : '5.7.8',
          smtp_accepted_at: accepted ? iso(at) : null,
          delivered_at: status === 'PASS' ? iso(at + 12_000) : null,
          delivery_seconds: status === 'PASS' ? 4 + Math.floor(rand() * 40) : null,
          error_summary: status === 'PASS' ? null : status === 'DELAYED' ? 'Not found in mailbox within 5 minutes' : status === 'INCONCLUSIVE' ? 'Monitoring mailbox unavailable' : accepted ? 'Bounce received' : 'SMTP authentication rejected',
          created_at: iso(at),
        })
      }
    }
  }
}

// derived counters
function recount() {
  for (const p of projects) {
    const accounts = emailAccounts.filter((a) => a.project_id === p.id)
    p.employee_count = employees.filter((e) => e.project_id === p.id).length
    p.email_account_count = accounts.length
    p.health = emptyHealth()
    for (const a of accounts) p.health[a.overall_status.toLowerCase() as keyof Project['health']]++
    const last = runs.filter((r) => r.project_id === p.id).at(-1)
    p.last_run_at = last?.completed_at ?? null
  }
  for (const o of organizations) {
    o.project_count = projects.filter((p) => p.organization_id === o.id).length
    o.email_account_count = emailAccounts.filter((a) => projects.find((p) => p.id === a.project_id)?.organization_id === o.id).length
  }
  for (const e of employees) e.email_account_count = emailAccounts.filter((a) => a.employee_id === e.id).length
}
recount()
export { recount }

// ---------------------------------------------------------------- users, notifications, settings

export const users: User[] = [
  { id: 1, full_name: 'Demo Administrator', email: 'admin@example.com', status: 'active', is_super_admin: true, last_login_at: iso(now - 3_600_000), memberships: [], created_at: iso(now - 100 * DAY) },
  { id: 2, full_name: 'Alpha Org Admin', email: 'alpha.admin@example.com', status: 'active', is_super_admin: false, last_login_at: iso(now - DAY), memberships: [{ role: 'org_admin', organization_id: 1, project_id: null, organization_name: 'Alpha Trading' }], created_at: iso(now - 80 * DAY) },
  { id: 3, full_name: 'Beta Ops Lead', email: 'beta.ops@example.com', status: 'active', is_super_admin: false, last_login_at: iso(now - 2 * DAY), memberships: [{ role: 'project_admin', organization_id: 2, project_id: 4, project_name: 'Beta Operations' }], created_at: iso(now - 50 * DAY) },
  { id: 4, full_name: 'Read Only Auditor', email: 'auditor@example.com', status: 'inactive', is_super_admin: false, last_login_at: null, memberships: [{ role: 'viewer', organization_id: 1, project_id: 2, project_name: 'Alpha Sales' }], created_at: iso(now - 20 * DAY) },
]

export const notifications: NotificationItem[] = diagnostics
  .filter((d) => d.severity === 'HIGH' || d.severity === 'CRITICAL')
  .slice(-14)
  .map((d, i) => ({
    id: i + 1,
    project_id: d.project_id,
    project_name: d.project_name,
    recipient: 'it-alerts@example.com',
    notification_type: d.category === 'AUTHENTICATION_FAILURE' ? 'CREDENTIALS_REJECTED' : d.category === 'MONITORING_INFRASTRUCTURE_FAILURE' ? 'MONITORING_INFRASTRUCTURE' : 'ACCOUNT_FAILED',
    incident_key: `${d.email_account_id}:${d.category}`,
    subject: `[Email Monitor] ${d.email_address}: ${d.operation} failed`,
    status: i === 3 ? 'FAILED' : i % 5 === 0 ? 'SUPPRESSED' : 'SENT',
    error: i === 3 ? '421 4.7.0 Try again later' : null,
    sent_at: i === 3 ? null : d.created_at,
    created_at: d.created_at,
  }))
notifications.push({
  id: notifications.length + 1, project_id: 1, project_name: 'Alpha Website', recipient: 'it-alerts@example.com',
  notification_type: 'RECOVERED', incident_key: '3:TIMEOUT', subject: '[Email Monitor] Recovered: incoming mail works again',
  status: 'SENT', error: null, sent_at: iso(now - 7_200_000), created_at: iso(now - 7_200_000),
})

export const notificationSettings: ProjectNotificationSettings[] = projects.map((p) => ({
  project_id: p.id,
  enabled: true,
  recipients: ['it-alerts@example.com'],
  types: ['ACCOUNT_FAILED', 'INCOMING_FAILED', 'OUTGOING_FAILED', 'CREDENTIALS_REJECTED', 'MONITORING_INFRASTRUCTURE', 'RECOVERED'],
  min_severity: 'MEDIUM',
  daily_report: p.id !== 5,
}))

export const mailboxes: MonitoringMailbox[] = [
  {
    id: 1, project_id: null, email_address: monitorAddress,
    smtp: server('smtp.monitoring.example', 465, 'ssl', monitorAddress),
    imap: server('imap.monitoring.example', 993, 'ssl', monitorAddress),
    status: 'OK', last_checked_at: iso(now - 6 * 3_600_000), last_error: null, updated_at: iso(now - 30 * DAY),
  },
]

export const monitoringSettings: MonitoringSettings = {
  default_timezone: 'Asia/Karachi',
  default_monitoring_time: '09:00',
  connection_timeout_s: 20,
  delivery_timeout_s: 300,
  max_retries: 2,
  max_concurrent_connections: 3,
  batch_size: 10,
  history_retention_days: 180,
  cron_interval_minutes: 15,
  last_cron_run_at: iso(now - 7 * 60_000),
}

// ---------------------------------------------------------------- audit log (synthetic)

const AUDIT_SAMPLE: [string, string | null, Record<string, unknown>][] = [
  ['auth.login', null, {}],
  ['email_account.updated', 'EmailAccount', { email_address: 'sales@alpha.example.com', changed: ['imap_hostname'] }],
  ['monitoring.run_queued', 'Project', { accounts: 6 }],
  ['user.invited', 'User', { email: 'new.admin@example.com' }],
  ['project.notification_settings_updated', 'Project', {}],
  ['settings.monitoring_updated', null, { changed: ['batch_size'] }],
  ['auth.logout', null, {}],
]
export const auditLogs: AuditLogEntry[] = Array.from({ length: 40 }, (_, i) => {
  const [action, subject_type, metadata] = AUDIT_SAMPLE[i % AUDIT_SAMPLE.length]
  const u = users[i % 3]
  return {
    id: 40 - i, action, user_id: u.id, user_name: u.full_name, user_email: u.email,
    subject_type, subject_id: subject_type ? (i % 5) + 1 : null, metadata,
    ip_address: `198.51.100.${(i % 20) + 10}`, created_at: iso(now - i * 3 * 3_600_000),
  }
})
