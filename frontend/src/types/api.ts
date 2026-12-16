// API contract types. The backend (Flask or Laravel) implements docs/api-contract.md;
// these types mirror it exactly. Timestamps are ISO-8601 UTC strings.

export type Id = number
export type IsoDateTime = string

// ---------------------------------------------------------------- envelopes

export interface Page<T> {
  data: T[]
  meta: { page: number; per_page: number; total: number }
}

export interface ApiErrorBody {
  error: {
    code: string
    message: string
    fields?: Record<string, string[]>
  }
}

export interface ListParams {
  page?: number
  per_page?: number
  sort?: string
  q?: string
  [filter: string]: string | number | boolean | undefined
}

// ---------------------------------------------------------------- auth and users

export type Role = 'super_admin' | 'org_admin' | 'project_admin' | 'viewer'
export type ActiveStatus = 'active' | 'inactive'

export interface Membership {
  role: Role
  organization_id: Id | null
  project_id: Id | null
}

export interface CurrentUser {
  id: Id
  full_name: string
  email: string
  is_super_admin: boolean
  memberships: Membership[]
}

export interface MeResponse {
  user: CurrentUser
  csrf_token: string
}

export interface User {
  id: Id
  full_name: string
  email: string
  status: ActiveStatus
  is_super_admin: boolean
  last_login_at: IsoDateTime | null
  memberships: (Membership & { organization_name?: string; project_name?: string })[]
  created_at: IsoDateTime
}

// ---------------------------------------------------------------- organizations, projects

export interface Organization {
  id: Id
  name: string
  description: string | null
  status: ActiveStatus
  project_count: number
  email_account_count: number
  created_at: IsoDateTime
  updated_at: IsoDateTime
}

export interface Project {
  id: Id
  organization_id: Id
  organization_name: string
  name: string
  description: string | null
  timezone: string
  monitoring_enabled: boolean
  monitoring_time: string // HH:MM in the project's timezone
  status: ActiveStatus
  employee_count: number
  email_account_count: number
  health: HealthCounts
  last_run_at: IsoDateTime | null
  next_run_at: IsoDateTime | null
  created_at: IsoDateTime
  updated_at: IsoDateTime
}

export interface Employee {
  id: Id
  project_id: Id
  project_name: string
  full_name: string
  department: string | null
  designation: string | null
  status: ActiveStatus
  email_account_count: number
  created_at: IsoDateTime
  updated_at: IsoDateTime
}

// ---------------------------------------------------------------- email accounts

export type Provider = 'hostinger' | 'hostgator' | 'custom'
export type Encryption = 'ssl' | 'starttls'
export type AuthMethod = 'password' // OAuth providers are out of scope for the first release

export type DirectionStatus =
  | 'PENDING'
  | 'RUNNING'
  | 'PASS'
  | 'FAILED'
  | 'DELAYED'
  | 'INCONCLUSIVE'
  | 'NOT_CONFIGURED'

export type OverallStatus = 'HEALTHY' | 'DEGRADED' | 'FAILED' | 'UNKNOWN' | 'INCONCLUSIVE'

export interface HealthCounts {
  healthy: number
  degraded: number
  failed: number
  inconclusive: number
  unknown: number
}

export interface ServerSettings {
  hostname: string
  port: number
  encryption: Encryption
  username: string
  password_set: boolean // the password itself is never returned
}

export interface EmailAccount {
  id: Id
  project_id: Id
  project_name: string
  employee_id: Id
  employee_name: string
  department: string | null
  email_address: string
  provider: Provider
  provider_label: string | null
  smtp: ServerSettings
  imap: ServerSettings
  authentication_method: AuthMethod
  connection_timeout_s: number
  delivery_timeout_s: number
  is_active: boolean
  save_sent_copy: boolean
  incoming_status: DirectionStatus
  outgoing_status: DirectionStatus
  overall_status: OverallStatus
  last_checked_at: IsoDateTime | null
  last_successful_incoming_at: IsoDateTime | null
  last_successful_outgoing_at: IsoDateTime | null
  created_at: IsoDateTime
  updated_at: IsoDateTime
}

/** Write model. Passwords are write-only: omit (or send null) to keep the stored one. */
export interface EmailAccountInput {
  project_id: Id
  employee_id: Id
  email_address: string
  provider: Provider
  provider_label?: string | null
  smtp: { hostname: string; port: number; encryption: Encryption; username: string; password?: string | null }
  imap: { hostname: string; port: number; encryption: Encryption; username: string; password?: string | null }
  connection_timeout_s: number
  delivery_timeout_s: number
  is_active: boolean
  save_sent_copy: boolean
}

export interface ProviderPreset {
  provider: Provider
  label: string
  smtp_hostname: string | null // null: must be taken from the provider's control panel
  smtp_port: number
  smtp_encryption: Encryption
  imap_hostname: string | null
  imap_port: number
  imap_encryption: Encryption
  note: string
}

// ---------------------------------------------------------------- monitoring

export type RunType = 'scheduled' | 'manual'
export type RunStatus = 'QUEUED' | 'RUNNING' | 'COMPLETED' | 'PARTIAL' | 'FAILED'
export type JobType = 'incoming' | 'outgoing' | 'full'

export interface MonitoringRun {
  id: Id
  project_id: Id
  project_name: string
  run_type: RunType
  status: RunStatus
  started_at: IsoDateTime | null
  completed_at: IsoDateTime | null
  total_accounts: number
  passed_accounts: number
  failed_accounts: number
  inconclusive_accounts: number
  pending_accounts: number
  created_at: IsoDateTime
}

export interface MonitoringResult {
  id: Id
  run_id: Id
  project_id: Id
  email_account_id: Id
  email_address: string
  employee_name: string
  incoming_status: DirectionStatus
  outgoing_status: DirectionStatus
  overall_status: OverallStatus
  incoming_response_ms: number | null
  outgoing_response_ms: number | null
  incoming_diagnostic_id: Id | null
  outgoing_diagnostic_id: Id | null
  tested_at: IsoDateTime
}

export interface MonitoringRunDetail extends MonitoringRun {
  results: MonitoringResult[]
}

export interface TestQueued {
  run_id: Id
  job_ids: Id[]
  message: string
}

// ---------------------------------------------------------------- delivery and diagnostics

export type DeliveryStatus =
  | 'QUEUED'
  | 'SMTP_CONNECTED'
  | 'AUTHENTICATED'
  | 'SMTP_ACCEPTED'
  | 'DELIVERY_PENDING'
  | 'DELIVERED'
  | 'DELAYED'
  | 'BOUNCED'
  | 'FAILED'
  | 'INCONCLUSIVE'

export type Direction = 'incoming' | 'outgoing'

export interface DeliveryEvent {
  id: Id
  project_id: Id
  email_account_id: Id
  email_address: string
  test_id: string
  direction: Direction
  sender: string
  recipient: string
  message_id: string | null
  delivery_status: DeliveryStatus
  smtp_response_code: string | null
  enhanced_status_code: string | null
  smtp_accepted_at: IsoDateTime | null
  delivered_at: IsoDateTime | null
  delivery_seconds: number | null
  error_summary: string | null
  created_at: IsoDateTime
}

export type DiagnosticCategory =
  | 'HEALTHY'
  | 'AUTHENTICATION_FAILURE'
  | 'DNS_FAILURE'
  | 'CONNECTION_FAILURE'
  | 'TLS_FAILURE'
  | 'SMTP_FAILURE'
  | 'IMAP_FAILURE'
  | 'DELIVERY_FAILURE'
  | 'MAILBOX_UNAVAILABLE'
  | 'MAILBOX_FULL'
  | 'CONFIGURATION_ERROR'
  | 'TEMPORARY_PROVIDER_FAILURE'
  | 'RATE_LIMITED'
  | 'MONITORING_INFRASTRUCTURE_FAILURE'
  | 'NOT_CONFIGURED'
  | 'UNKNOWN_ERROR'

export type Level = 'LOW' | 'MEDIUM' | 'HIGH' | 'CRITICAL'
export type Certainty = 'CONFIRMED' | 'SUSPECTED' | 'TEMPORARY' | 'INCONCLUSIVE'

export interface Diagnostic {
  id: Id
  project_id: Id
  project_name: string
  email_account_id: Id | null
  email_address: string | null
  monitoring_run_id: Id | null
  test_id: string | null
  protocol: 'SMTP' | 'IMAP' | 'DNS' | 'TLS' | 'SYSTEM'
  operation: string // e.g. "SMTP authentication", "IMAP search for test message"
  error_stage: string
  category: DiagnosticCategory
  status: 'FAILED' | 'DELAYED' | 'INCONCLUSIVE'
  certainty: Certainty
  severity: Level
  confidence: 'LOW' | 'MEDIUM' | 'HIGH'
  retry_recommended: boolean
  explanation: string
  possible_causes: string[]
  recommended_action: string
  technical: {
    exception_type: string | null
    smtp_response_code: string | null
    enhanced_status_code: string | null
    server_response: string | null // sanitized
    imap_response: string | null
    dns_result: string | null
    tls_result: string | null
    duration_ms: number | null
    retry_count: number
  }
  created_at: IsoDateTime
}

// ---------------------------------------------------------------- dashboard and reports

export interface DashboardSummary {
  organizations: number
  projects: number
  email_accounts: number
  health: HealthCounts
  last_run_at: IsoDateTime | null
  next_run_at: IsoDateTime | null
  monitoring_mailbox_ok: boolean
  trend: { date: string; healthy: number; degraded: number; failed: number; inconclusive: number }[]
}

export interface ProviderHealth {
  provider: Provider
  label: string
  accounts: number
  healthy: number
  failing: number
  pass_rate: number | null // 0..1 over the last 7 days; null when there are no results
}

export interface ProjectDashboard {
  project: Project
  incoming: { pass: number; failed: number; other: number }
  outgoing: { pass: number; failed: number; other: number }
  recent_diagnostics: Diagnostic[]
}

export interface DailyReport {
  date: string // YYYY-MM-DD in the project's timezone
  organization_id: Id
  organization_name: string
  project_id: Id
  project_name: string
  total_accounts: number
  health: HealthCounts
  incoming_failures: number
  outgoing_failures: number
  providers: { provider: Provider; label: string; accounts: number; failures: number }[]
  errors: { category: DiagnosticCategory; count: number }[]
  recommended_actions: string[]
}

// ---------------------------------------------------------------- notifications and settings

export type NotificationType =
  | 'ACCOUNT_FAILED'
  | 'INCOMING_FAILED'
  | 'OUTGOING_FAILED'
  | 'CREDENTIALS_REJECTED'
  | 'PROVIDER_FAILURES'
  | 'MONITORING_INFRASTRUCTURE'
  | 'RECOVERED'
  | 'DAILY_REPORT'

export interface NotificationItem {
  id: Id
  project_id: Id | null
  project_name: string | null
  recipient: string
  notification_type: NotificationType
  incident_key: string | null
  subject: string
  status: 'PENDING' | 'SENT' | 'FAILED' | 'SUPPRESSED'
  error: string | null
  sent_at: IsoDateTime | null
  created_at: IsoDateTime
}

export interface ProjectNotificationSettings {
  project_id: Id
  enabled: boolean
  recipients: string[]
  types: NotificationType[]
  min_severity: Level
  daily_report: boolean
}

export interface MonitoringMailbox {
  id: Id
  project_id: Id | null // null: shared by all projects
  email_address: string
  smtp: ServerSettings
  imap: ServerSettings
  status: 'OK' | 'FAILING' | 'UNTESTED'
  last_checked_at: IsoDateTime | null
  last_error: string | null // plain-language reason of the last failed check; never credentials
  updated_at: IsoDateTime
}

export interface MonitoringMailboxInput {
  project_id: Id | null
  email_address: string
  smtp: EmailAccountInput['smtp']
  imap: EmailAccountInput['imap']
}

export interface MonitoringSettings {
  default_timezone: string
  default_monitoring_time: string
  connection_timeout_s: number
  delivery_timeout_s: number
  max_retries: number
  max_concurrent_connections: number
  batch_size: number
  history_retention_days: number
  cron_interval_minutes: number // read-only: what the host allows (from preflight)
  last_cron_run_at: IsoDateTime | null // read-only: when the cron pass last finished
}

export interface AuditLogEntry {
  id: Id
  action: string
  user_id: Id | null
  user_name: string | null
  user_email: string | null
  subject_type: string | null
  subject_id: Id | null
  metadata: Record<string, unknown>
  ip_address: string | null
  created_at: string
}
