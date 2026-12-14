import { download, request, setCsrfToken } from './client'
import type {
  CurrentUser,
  DailyReport,
  DashboardSummary,
  DeliveryEvent,
  Diagnostic,
  EmailAccount,
  EmailAccountInput,
  Employee,
  Id,
  ListParams,
  MeResponse,
  MonitoringMailbox,
  MonitoringMailboxInput,
  MonitoringResult,
  MonitoringRun,
  MonitoringRunDetail,
  MonitoringSettings,
  NotificationItem,
  AuditLogEntry,
  Organization,
  Page,
  Project,
  ProjectDashboard,
  ProjectNotificationSettings,
  ProviderHealth,
  ProviderPreset,
  Role,
  TestQueued,
  User,
} from '@/types/api'

export const auth = {
  async me(): Promise<CurrentUser> {
    const res = await request<MeResponse>('GET', '/auth/me')
    setCsrfToken(res.csrf_token)
    return res.user
  },
  async login(email: string, password: string): Promise<CurrentUser> {
    const res = await request<MeResponse>('POST', '/auth/login', { body: { email, password } })
    setCsrfToken(res.csrf_token) // the session is renewed at login, so is the token
    return res.user
  },
  setPassword: (input: { email: string; token: string; password: string; password_confirmation: string }) =>
    request<{ message: string }>('POST', '/auth/set-password', { body: input }),
  forgotPassword: (email: string) => request<{ message: string }>('POST', '/auth/forgot-password', { body: { email } }),
  async changePassword(input: { current_password: string; password: string; password_confirmation: string }): Promise<CurrentUser> {
    const res = await request<MeResponse>('POST', '/auth/change-password', { body: input })
    setCsrfToken(res.csrf_token) // the session is renewed
    return res.user
  },
  async logout() {
    await request<void>('POST', '/auth/logout')
    setCsrfToken(null)
  },
}

function crud<T, TInput>(base: string) {
  return {
    list: (params?: ListParams) => request<Page<T>>('GET', base, { params }),
    get: (id: Id) => request<T>('GET', `${base}/${id}`),
    create: (input: TInput) => request<T>('POST', base, { body: input }),
    update: (id: Id, input: TInput) => request<T>('PUT', `${base}/${id}`, { body: input }),
    remove: (id: Id) => request<void>('DELETE', `${base}/${id}`),
  }
}

export interface OrganizationInput {
  name: string
  description: string | null
  status: 'active' | 'inactive'
}
export interface ProjectInput {
  organization_id: Id
  name: string
  description: string | null
  timezone: string
  monitoring_enabled: boolean
  monitoring_time: string
  status: 'active' | 'inactive'
}
export interface EmployeeInput {
  project_id: Id
  full_name: string
  department: string | null
  designation: string | null
  status: 'active' | 'inactive'
}
export interface UserInput {
  full_name: string
  email: string
  status: 'active' | 'inactive'
  memberships: { role: Role; organization_id: Id | null; project_id: Id | null }[]
}

export const organizations = crud<Organization, OrganizationInput>('/organizations')
export const projects = crud<Project, ProjectInput>('/projects')
export const employees = crud<Employee, EmployeeInput>('/employees')
export const users = crud<User, UserInput>('/users')

export const emailAccounts = {
  ...crud<EmailAccount, EmailAccountInput>('/email-accounts'),
  presets: () => request<ProviderPreset[]>('GET', '/email-accounts/provider-presets'),
  setActive: (id: Id, is_active: boolean) =>
    request<EmailAccount>('POST', `/email-accounts/${id}/${is_active ? 'activate' : 'deactivate'}`),
  testIncoming: (id: Id) => request<TestQueued>('POST', `/email-accounts/${id}/test-incoming`),
  testOutgoing: (id: Id) => request<TestQueued>('POST', `/email-accounts/${id}/test-outgoing`),
  testAll: (id: Id) => request<TestQueued>('POST', `/email-accounts/${id}/test`),
}

export const monitoring = {
  run: (project_id: Id) => request<TestQueued>('POST', '/monitoring/run', { body: { project_id } }),
  runs: (params?: ListParams) => request<Page<MonitoringRun>>('GET', '/monitoring/runs', { params }),
  runDetail: (id: Id) => request<MonitoringRunDetail>('GET', `/monitoring/runs/${id}`),
  results: (params?: ListParams) => request<Page<MonitoringResult>>('GET', '/monitoring/results', { params }),
  deliveries: (params?: ListParams) => request<Page<DeliveryEvent>>('GET', '/monitoring/deliveries', { params }),
}

export const diagnostics = {
  list: (params?: ListParams) => request<Page<Diagnostic>>('GET', '/diagnostics', { params }),
  get: (id: Id) => request<Diagnostic>('GET', `/diagnostics/${id}`),
}

export const dashboard = {
  summary: () => request<DashboardSummary>('GET', '/dashboard/summary'),
  project: (id: Id) => request<ProjectDashboard>('GET', `/dashboard/project/${id}`),
  providerHealth: () => request<ProviderHealth[]>('GET', '/dashboard/provider-health'),
}

export const reports = {
  daily: (params: { date: string; project_id?: Id; organization_id?: Id }) =>
    request<DailyReport[]>('GET', '/reports/daily', { params }),
  exportCsv: (params: { date: string; project_id?: Id; organization_id?: Id }) =>
    download('/reports/export', { ...params, format: 'csv' }, `email-health-${params.date}.csv`),
}

export const notifications = {
  list: (params?: ListParams) => request<Page<NotificationItem>>('GET', '/notifications', { params }),
  settings: (project_id: Id) =>
    request<ProjectNotificationSettings>('GET', `/projects/${project_id}/notification-settings`),
  saveSettings: (s: ProjectNotificationSettings) =>
    request<ProjectNotificationSettings>('PUT', `/projects/${s.project_id}/notification-settings`, { body: s }),
}

export const settings = {
  monitoring: () => request<MonitoringSettings>('GET', '/settings/monitoring'),
  saveMonitoring: (s: MonitoringSettings) => request<MonitoringSettings>('PUT', '/settings/monitoring', { body: s }),
  mailboxes: () => request<MonitoringMailbox[]>('GET', '/settings/monitoring-mailboxes'),
  saveMailbox: (id: Id | null, input: MonitoringMailboxInput) =>
    id
      ? request<MonitoringMailbox>('PUT', `/settings/monitoring-mailboxes/${id}`, { body: input })
      : request<MonitoringMailbox>('POST', '/settings/monitoring-mailboxes', { body: input }),
  testMailbox: (id: Id) => request<MonitoringMailbox>('POST', `/settings/monitoring-mailboxes/${id}/test`),
}

export const auditLogs = {
  list: (params?: ListParams) => request<Page<AuditLogEntry>>('GET', '/audit-logs', { params }),
}
