import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useParams } from 'react-router'
import { toast } from 'sonner'
import { ArrowDownToLine, ArrowLeft, ArrowUpFromLine, CircleCheck, CircleX, Mail, Pencil, Play, Users } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { dashboard, emailAccounts, monitoring } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, StatCard, errorMessage } from '@/components/page'
import { ConfirmDialog } from '@/components/confirm-dialog'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import { formatDateTime } from '@/lib/format'
import { AccountsTable } from './email-accounts'
import { ProjectDialog } from './projects'
import { DiagnosticList } from './diagnostics'

function DirectionCard({ title, icon: Icon, counts }: { title: string; icon: typeof Mail; counts: { pass: number; failed: number; other: number } }) {
  const total = counts.pass + counts.failed + counts.other
  return (
    <Card size="sm">
      <CardContent>
        <div className="flex items-center gap-2 text-sm text-muted-foreground">
          <Icon className="size-4" aria-hidden /> {title}
        </div>
        <p className="mt-1 text-2xl font-semibold tabular-nums">
          {counts.pass}
          <span className="text-base font-normal text-muted-foreground"> / {total} working</span>
        </p>
        <p className="mt-1 text-xs text-muted-foreground">
          {counts.failed} failed · {counts.other} delayed, inconclusive or untested
        </p>
      </CardContent>
    </Card>
  )
}

export function ProjectDetailPage() {
  const id = Number(useParams().id)
  const { can } = useAuth()
  const qc = useQueryClient()
  const [editOpen, setEditOpen] = useState(false)
  const data = useQuery({ queryKey: ['dashboard', 'project', id], queryFn: () => dashboard.project(id) })
  const accounts = useQuery({ queryKey: ['email-accounts', { project_id: id, per_page: 100 }], queryFn: () => emailAccounts.list({ project_id: id, per_page: 100 }) })
  const run = useMutation({
    mutationFn: () => monitoring.run(id),
    onSuccess: (res) => {
      toast.success('Monitoring run queued', { description: res.message })
      qc.invalidateQueries({ queryKey: ['runs'] })
    },
  })

  if (data.isPending) return <LoadingState rows={8} />
  if (data.isError) return <ErrorState error={data.error} onRetry={() => data.refetch()} />
  const { project, incoming, outgoing, recent_diagnostics } = data.data
  const editable = can('edit', project.id, project.organization_id)

  return (
    <>
      <PageHeader
        title={project.name}
        description={`${project.organization_name} · ${project.monitoring_enabled ? `daily at ${project.monitoring_time} (${project.timezone})` : 'daily monitoring off'}`}
        actions={
          editable && (
            <>
              <Button variant="outline" onClick={() => setEditOpen(true)}>
                <Pencil /> Edit
              </Button>
              <ConfirmDialog
                trigger={
                  <Button>
                    <Play /> Run tests now
                  </Button>
                }
                title="Run tests for all accounts?"
                description={`This sends one test message from and to each of the ${project.email_account_count} accounts in ${project.name}. They are processed in small batches by the scheduler.`}
                confirmLabel="Queue run"
                onConfirm={() =>
                  run.mutateAsync().catch((err) => {
                    toast.error(errorMessage(err))
                    throw err
                  })
                }
              />
            </>
          )
        }
      >
        <Link to="/projects" className="mb-2 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
          <ArrowLeft className="size-4" /> Projects
        </Link>
      </PageHeader>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label="Employees" value={project.employee_count} icon={Users} />
        <StatCard label="Email accounts" value={project.email_account_count} icon={Mail} />
        <StatCard label="Healthy" value={project.health.healthy} tone="success" icon={CircleCheck} />
        <StatCard label="Failed or degraded" value={project.health.failed + project.health.degraded} tone="danger" icon={CircleX} />
        <DirectionCard title="Incoming (receiving)" icon={ArrowDownToLine} counts={incoming} />
        <DirectionCard title="Outgoing (sending)" icon={ArrowUpFromLine} counts={outgoing} />
        <Card size="sm" className="col-span-2">
          <CardContent className="grid grid-cols-2 gap-3 text-sm">
            <div>
              <p className="text-muted-foreground">Last execution</p>
              <p className="mt-1 font-medium">{formatDateTime(project.last_run_at, project.timezone)}</p>
            </div>
            <div>
              <p className="text-muted-foreground">Next scheduled</p>
              <p className="mt-1 font-medium">{project.next_run_at ? formatDateTime(project.next_run_at, project.timezone) : 'Not scheduled'}</p>
            </div>
            <div className="col-span-2 flex items-center gap-2">
              <span className="text-muted-foreground">Status</span>
              <StatusBadge status={project.status} />
            </div>
          </CardContent>
        </Card>
      </div>

      <Card className="mt-6">
        <CardHeader>
          <CardTitle>Recent problems</CardTitle>
          <CardDescription>The latest diagnostics in this project, newest first.</CardDescription>
        </CardHeader>
        <CardContent>
          {recent_diagnostics.length === 0 ? (
            <EmptyState icon={CircleCheck} title="No recent problems" description="Every recent test in this project passed." />
          ) : (
            <DiagnosticList items={recent_diagnostics} />
          )}
        </CardContent>
      </Card>

      <Card className="mt-6">
        <CardHeader>
          <CardTitle>Email accounts</CardTitle>
        </CardHeader>
        <CardContent>
          {accounts.isPending ? (
            <LoadingState />
          ) : accounts.isError ? (
            <ErrorState error={accounts.error} onRetry={() => accounts.refetch()} />
          ) : accounts.data.data.length === 0 ? (
            <EmptyState
              icon={Mail}
              title="No accounts in this project"
              action={editable && <Button nativeButton={false} render={<Link to={`/email-accounts/new?project_id=${project.id}`} />}>Add account</Button>}
            />
          ) : (
            <AccountsTable accounts={accounts.data.data} showProject={false} />
          )}
        </CardContent>
      </Card>
      <ProjectDialog project={project} open={editOpen} onOpenChange={(o) => (setEditOpen(o), !o && qc.invalidateQueries({ queryKey: ['dashboard', 'project', id] }))} />
    </>
  )
}
