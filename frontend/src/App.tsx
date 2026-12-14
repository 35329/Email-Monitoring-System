import { Suspense, lazy } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { BrowserRouter, Link, Route, Routes } from 'react-router'
import { Toaster } from '@/components/ui/sonner'
import { TooltipProvider } from '@/components/ui/tooltip'
import { ApiError } from '@/api/client'
import { RequireAuth } from '@/auth/auth'
import { AppLayout } from '@/layouts/app-layout'
import { EmptyState, LoadingState } from '@/components/page'
import { LoginPage } from '@/pages/login'
import { SetPasswordPage } from '@/pages/set-password'
import { ForgotPasswordPage } from '@/pages/forgot-password'

// Each page is its own chunk: the first load only fetches the shell and the current page.
const OverviewPage = lazy(() => import('@/pages/overview').then((m) => ({ default: m.OverviewPage })))
const OrganizationsPage = lazy(() => import('@/pages/organizations').then((m) => ({ default: m.OrganizationsPage })))
const ProjectsPage = lazy(() => import('@/pages/projects').then((m) => ({ default: m.ProjectsPage })))
const ProjectDetailPage = lazy(() => import('@/pages/project-detail').then((m) => ({ default: m.ProjectDetailPage })))
const EmployeesPage = lazy(() => import('@/pages/employees').then((m) => ({ default: m.EmployeesPage })))
const EmailAccountsPage = lazy(() => import('@/pages/email-accounts').then((m) => ({ default: m.EmailAccountsPage })))
const EmailAccountDetailPage = lazy(() => import('@/pages/email-account-detail').then((m) => ({ default: m.EmailAccountDetailPage })))
const EmailAccountFormPage = lazy(() => import('@/pages/email-account-form').then((m) => ({ default: m.EmailAccountFormPage })))
const MonitoringPage = lazy(() => import('@/pages/monitoring').then((m) => ({ default: m.MonitoringPage })))
const RunDetailPage = lazy(() => import('@/pages/monitoring').then((m) => ({ default: m.RunDetailPage })))
const DiagnosticDetailPage = lazy(() => import('@/pages/diagnostics').then((m) => ({ default: m.DiagnosticDetailPage })))
const DiagnosticsPage = lazy(() => import('@/pages/diagnostics').then((m) => ({ default: m.DiagnosticsPage })))
const DeliveriesPage = lazy(() => import('@/pages/deliveries').then((m) => ({ default: m.DeliveriesPage })))
const ReportsPage = lazy(() => import('@/pages/reports').then((m) => ({ default: m.ReportsPage })))
const NotificationsPage = lazy(() => import('@/pages/notifications').then((m) => ({ default: m.NotificationsPage })))
const UsersPage = lazy(() => import('@/pages/users').then((m) => ({ default: m.UsersPage })))
const AuditLogPage = lazy(() => import('@/pages/audit-log').then((m) => ({ default: m.AuditLogPage })))
const SettingsPage = lazy(() => import('@/pages/settings').then((m) => ({ default: m.SettingsPage })))

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      refetchOnWindowFocus: true,
      // never retry client errors (401/403/404/422); retry network and server errors once
      retry: (count, err) => !(err instanceof ApiError && err.status >= 400 && err.status < 500) && count < 1,
    },
  },
})

// A 401 anywhere means the session ended: go to the login page.
queryClient.getQueryCache().subscribe((event) => {
  const err = event.query.state.error
  if (event.type === 'updated' && err instanceof ApiError && err.status === 401 && !['/login', '/set-password', '/forgot-password'].includes(window.location.pathname)) {
    window.location.assign(`/login?next=${encodeURIComponent(window.location.pathname + window.location.search)}`)
  }
})

function NotFound() {
  return (
    <EmptyState
      title="Page not found"
      description="The address may be mistyped, or the page was moved."
      action={
        <Link to="/" className="text-sm font-medium text-primary underline-offset-4 hover:underline">
          Go to overview
        </Link>
      }
    />
  )
}

export default function App() {
  return (
    <QueryClientProvider client={queryClient}>
      <TooltipProvider>
        <BrowserRouter>
          <Routes>
            <Route path="/login" element={<LoginPage />} />
            <Route path="/set-password" element={<SetPasswordPage />} />
            <Route path="/forgot-password" element={<ForgotPasswordPage />} />
            <Route
              element={
                <RequireAuth>
                  <Suspense fallback={<LoadingState rows={6} className="p-6" />}>
                    <AppLayout />
                  </Suspense>
                </RequireAuth>
              }
            >
              <Route index element={<OverviewPage />} />
              <Route path="organizations" element={<OrganizationsPage />} />
              <Route path="projects" element={<ProjectsPage />} />
              <Route path="projects/:id" element={<ProjectDetailPage />} />
              <Route path="employees" element={<EmployeesPage />} />
              <Route path="email-accounts" element={<EmailAccountsPage />} />
              <Route path="email-accounts/new" element={<EmailAccountFormPage />} />
              <Route path="email-accounts/:id" element={<EmailAccountDetailPage />} />
              <Route path="email-accounts/:id/edit" element={<EmailAccountFormPage />} />
              <Route path="monitoring" element={<MonitoringPage />} />
              <Route path="monitoring/runs/:id" element={<RunDetailPage />} />
              <Route path="diagnostics" element={<DiagnosticsPage />} />
              <Route path="diagnostics/:id" element={<DiagnosticDetailPage />} />
              <Route path="deliveries" element={<DeliveriesPage />} />
              <Route path="reports" element={<ReportsPage />} />
              <Route path="notifications" element={<NotificationsPage />} />
              <Route path="audit-log" element={<AuditLogPage />} />
              <Route path="users" element={<UsersPage />} />
              <Route path="settings" element={<SettingsPage />} />
              <Route path="*" element={<NotFound />} />
            </Route>
          </Routes>
        </BrowserRouter>
        <Toaster richColors position="top-right" />
      </TooltipProvider>
    </QueryClientProvider>
  )
}
