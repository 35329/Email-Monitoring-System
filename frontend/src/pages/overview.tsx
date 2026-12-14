import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router'
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Building2, CircleAlert, CircleCheck, CircleDashed, CircleX, FolderKanban, Mail, ServerCrash } from 'lucide-react'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { dashboard, projects as projectsApi } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, StatCard } from '@/components/page'
import { formatDateTime, formatPercent, formatRelative } from '@/lib/format'
import { HealthBar } from '@/components/health-bar'

export function OverviewPage() {
  const summary = useQuery({ queryKey: ['dashboard', 'summary'], queryFn: dashboard.summary })
  const providers = useQuery({ queryKey: ['dashboard', 'providers'], queryFn: dashboard.providerHealth })
  const projects = useQuery({ queryKey: ['projects', { per_page: 100 }], queryFn: () => projectsApi.list({ per_page: 100 }) })

  if (summary.isPending) return <LoadingState rows={8} />
  if (summary.isError) return <ErrorState error={summary.error} onRetry={() => summary.refetch()} />
  const s = summary.data

  return (
    <>
      <PageHeader
        title="Overview"
        description={`Last run ${formatRelative(s.last_run_at)} · next scheduled ${s.next_run_at ? formatDateTime(s.next_run_at) : 'none'}`}
      />

      {!s.monitoring_mailbox_ok && (
        <div className="mb-4 flex items-start gap-3 rounded-xl border border-danger/30 bg-danger-soft p-4 text-sm" role="alert">
          <ServerCrash className="mt-0.5 size-5 shrink-0 text-danger" aria-hidden />
          <div>
            <p className="font-medium text-danger">The monitoring mailbox is not working</p>
            <p className="text-muted-foreground">
              Results are marked inconclusive until it is fixed. This is not a failure of employee mailboxes.{' '}
              <Link to="/settings" className="font-medium text-primary underline-offset-4 hover:underline">
                Check settings
              </Link>
            </p>
          </div>
        </div>
      )}

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-7">
        <StatCard label="Organizations" value={s.organizations} icon={Building2} />
        <StatCard label="Projects" value={s.projects} icon={FolderKanban} />
        <StatCard label="Email accounts" value={s.email_accounts} icon={Mail} />
        <StatCard label="Healthy" value={s.health.healthy} tone="success" icon={CircleCheck} />
        <StatCard label="Degraded" value={s.health.degraded} tone="warning" icon={CircleAlert} />
        <StatCard label="Failed" value={s.health.failed} tone="danger" icon={CircleX} />
        <StatCard label="Inconclusive" value={s.health.inconclusive} tone="info" icon={CircleDashed} hint={s.health.unknown ? `${s.health.unknown} not tested yet` : undefined} />
      </div>

      <div className="mt-6 grid gap-6 lg:grid-cols-3">
        <Card className="lg:col-span-2">
          <CardHeader>
            <CardTitle>Account health, last 14 days</CardTitle>
            <CardDescription>Results per daily run. Inconclusive means our side could not decide.</CardDescription>
          </CardHeader>
          <CardContent>
            {s.trend.length === 0 ? (
              <EmptyState title="No runs yet" description="Results appear after the first monitoring run." />
            ) : (
              <div className="h-64" role="img" aria-label="Stacked area chart of healthy, degraded, failed and inconclusive results per day">
                <ResponsiveContainer width="100%" height="100%">
                  <AreaChart data={s.trend} margin={{ left: -20, right: 8, top: 8 }}>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="var(--border)" />
                    <XAxis dataKey="date" tickFormatter={(d: string) => d.slice(5)} tick={{ fontSize: 12 }} stroke="var(--muted-foreground)" />
                    <YAxis allowDecimals={false} tick={{ fontSize: 12 }} stroke="var(--muted-foreground)" />
                    <Tooltip contentStyle={{ borderRadius: 8, fontSize: 12 }} />
                    <Area type="monotone" dataKey="healthy" stackId="1" name="Healthy" stroke="var(--success)" fill="var(--success)" fillOpacity={0.25} />
                    <Area type="monotone" dataKey="degraded" stackId="1" name="Degraded" stroke="var(--chart-2)" fill="var(--chart-2)" fillOpacity={0.35} />
                    <Area type="monotone" dataKey="failed" stackId="1" name="Failed" stroke="var(--danger)" fill="var(--danger)" fillOpacity={0.3} />
                    <Area type="monotone" dataKey="inconclusive" stackId="1" name="Inconclusive" stroke="var(--info)" fill="var(--info)" fillOpacity={0.2} />
                  </AreaChart>
                </ResponsiveContainer>
              </div>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Provider health</CardTitle>
            <CardDescription>Pass rate over the last 7 days.</CardDescription>
          </CardHeader>
          <CardContent>
            {providers.isPending ? (
              <LoadingState rows={3} />
            ) : providers.isError ? (
              <ErrorState error={providers.error} />
            ) : (
              <ul className="space-y-4">
                {providers.data.filter((p) => p.accounts > 0).map((p) => (
                  <li key={p.provider}>
                    <div className="flex items-baseline justify-between text-sm">
                      <span className="font-medium">{p.label}</span>
                      <span className="tabular-nums text-muted-foreground">{p.pass_rate === null ? 'No results' : formatPercent(p.pass_rate)}</span>
                    </div>
                    <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-muted" aria-hidden>
                      <div className="h-full rounded-full bg-success" style={{ width: formatPercent(p.pass_rate ?? 0) }} />
                    </div>
                    <p className="mt-1 text-xs text-muted-foreground">
                      {p.accounts} accounts · {p.failing} with problems
                    </p>
                  </li>
                ))}
              </ul>
            )}
          </CardContent>
        </Card>
      </div>

      <Card className="mt-6">
        <CardHeader>
          <CardTitle>Projects</CardTitle>
        </CardHeader>
        <CardContent>
          {projects.isPending ? (
            <LoadingState rows={4} />
          ) : projects.isError ? (
            <ErrorState error={projects.error} onRetry={() => projects.refetch()} />
          ) : projects.data.data.length === 0 ? (
            <EmptyState title="No projects yet" description="Create an organization and a project to start monitoring." />
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Project</TableHead>
                  <TableHead className="hidden md:table-cell">Organization</TableHead>
                  <TableHead className="text-right">Accounts</TableHead>
                  <TableHead className="w-1/3">Health</TableHead>
                  <TableHead className="hidden lg:table-cell">Last run</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {projects.data.data.map((p) => (
                  <TableRow key={p.id}>
                    <TableCell>
                      <Link to={`/projects/${p.id}`} className="font-medium text-primary underline-offset-4 hover:underline">
                        {p.name}
                      </Link>
                    </TableCell>
                    <TableCell className="hidden md:table-cell">{p.organization_name}</TableCell>
                    <TableCell className="text-right tabular-nums">{p.email_account_count}</TableCell>
                    <TableCell>
                      <HealthBar health={p.health} />
                    </TableCell>
                    <TableCell className="hidden text-muted-foreground lg:table-cell">{formatRelative(p.last_run_at)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </CardContent>
      </Card>
    </>
  )
}
