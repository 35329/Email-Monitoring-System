import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { BarChart3, Download, Loader2 } from 'lucide-react'
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { reports } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, errorMessage } from '@/components/page'
import { FilterSelect } from '@/components/list-controls'
import { HealthBar } from '@/components/health-bar'
import { browserTimeZone, todayIn } from '@/lib/format'
import type { DailyReport } from '@/types/api'
import { categoryLabel } from './diagnostics'
import { useOrganizationOptions, useProjectOptions } from './projects'

function totals(rows: DailyReport[]) {
  const t = { total: 0, healthy: 0, degraded: 0, failed: 0, inconclusive: 0, incoming: 0, outgoing: 0 }
  for (const r of rows) {
    t.total += r.total_accounts
    t.healthy += r.health.healthy
    t.degraded += r.health.degraded
    t.failed += r.health.failed
    t.inconclusive += r.health.inconclusive
    t.incoming += r.incoming_failures
    t.outgoing += r.outgoing_failures
  }
  return t
}

export function ReportsPage() {
  const [date, setDate] = useState(() => todayIn(browserTimeZone))
  const [organizationId, setOrganizationId] = useState<string>('all')
  const [projectId, setProjectId] = useState<string>('all')
  const [exporting, setExporting] = useState(false)
  const orgOptions = useOrganizationOptions()
  const projectOptions = useProjectOptions()
  const filter = {
    date,
    organization_id: organizationId === 'all' ? undefined : Number(organizationId),
    project_id: projectId === 'all' ? undefined : Number(projectId),
  }
  const q = useQuery({ queryKey: ['reports', 'daily', filter], queryFn: () => reports.daily(filter), enabled: /^\d{4}-\d{2}-\d{2}$/.test(date) })

  async function exportCsv() {
    setExporting(true)
    try {
      await reports.exportCsv(filter)
    } catch (err) {
      toast.error(errorMessage(err))
    } finally {
      setExporting(false)
    }
  }

  const rows = q.data ?? []
  const t = totals(rows)
  const errorCounts = new Map<string, number>()
  for (const r of rows) for (const e of r.errors) errorCounts.set(e.category, (errorCounts.get(e.category) ?? 0) + e.count)
  const errorData = [...errorCounts.entries()].map(([c, n]) => ({ name: categoryLabel(c as never), count: n })).sort((a, b) => b.count - a.count)
  const actions = [...new Set(rows.flatMap((r) => r.recommended_actions))]

  return (
    <>
      <PageHeader
        title="Reports"
        description="Daily summary per project. Each project's day is counted in its own timezone."
        actions={
          <Button variant="outline" onClick={exportCsv} disabled={exporting || rows.length === 0}>
            {exporting ? <Loader2 className="animate-spin" /> : <Download />} Export CSV
          </Button>
        }
      />
      <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-end">
        <div className="space-y-1.5">
          <Label htmlFor="report-date">Date</Label>
          <Input id="report-date" type="date" value={date} max={todayIn(browserTimeZone)} onChange={(e) => setDate(e.target.value)} className="w-44" />
        </div>
        <FilterSelect label="Organization" value={organizationId} options={orgOptions} onChange={setOrganizationId} />
        <FilterSelect label="Project" value={projectId} options={projectOptions} onChange={setProjectId} />
      </div>

      {q.isPending ? (
        <LoadingState rows={6} />
      ) : q.isError ? (
        <ErrorState error={q.error} onRetry={() => q.refetch()} />
      ) : rows.length === 0 ? (
        <EmptyState icon={BarChart3} title="No results for this day" description="No monitoring results were recorded for this date and filter." />
      ) : (
        <>
          <div className="grid grid-cols-2 gap-3 md:grid-cols-4 lg:grid-cols-7">
            {[
              ['Accounts tested', t.total],
              ['Healthy', t.healthy],
              ['Degraded', t.degraded],
              ['Failed', t.failed],
              ['Inconclusive', t.inconclusive],
              ['Incoming failures', t.incoming],
              ['Outgoing failures', t.outgoing],
            ].map(([label, value]) => (
              <Card size="sm" key={label}>
                <CardContent>
                  <p className="text-sm text-muted-foreground">{label}</p>
                  <p className="mt-1 text-2xl font-semibold tabular-nums">{value}</p>
                </CardContent>
              </Card>
            ))}
          </div>

          <div className="mt-6 grid gap-6 lg:grid-cols-2">
            <Card>
              <CardHeader>
                <CardTitle>Problems by type</CardTitle>
              </CardHeader>
              <CardContent>
                {errorData.length === 0 ? (
                  <EmptyState title="No problems recorded" />
                ) : (
                  <div className="h-56" role="img" aria-label={errorData.map((e) => `${e.name}: ${e.count}`).join(', ')}>
                    <ResponsiveContainer width="100%" height="100%">
                      <BarChart data={errorData} layout="vertical" margin={{ left: 40, right: 16 }}>
                        <CartesianGrid strokeDasharray="3 3" horizontal={false} stroke="var(--border)" />
                        <XAxis type="number" allowDecimals={false} tick={{ fontSize: 12 }} stroke="var(--muted-foreground)" />
                        <YAxis type="category" dataKey="name" width={150} tick={{ fontSize: 12 }} stroke="var(--muted-foreground)" />
                        <Tooltip contentStyle={{ borderRadius: 8, fontSize: 12 }} />
                        <Bar dataKey="count" name="Occurrences" fill="var(--danger)" radius={[0, 4, 4, 0]} />
                      </BarChart>
                    </ResponsiveContainer>
                  </div>
                )}
              </CardContent>
            </Card>
            <Card>
              <CardHeader>
                <CardTitle>Recommended actions</CardTitle>
                <CardDescription>Collected from the day's diagnostics.</CardDescription>
              </CardHeader>
              <CardContent>
                {actions.length === 0 ? (
                  <p className="text-sm text-muted-foreground">Nothing to do.</p>
                ) : (
                  <ol className="list-decimal space-y-2 pl-5 text-sm">
                    {actions.map((a) => (
                      <li key={a}>{a}</li>
                    ))}
                  </ol>
                )}
              </CardContent>
            </Card>
          </div>

          <Card className="mt-6">
            <CardHeader>
              <CardTitle>By project</CardTitle>
            </CardHeader>
            <CardContent>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Project</TableHead>
                    <TableHead className="hidden md:table-cell">Organization</TableHead>
                    <TableHead className="w-1/4">Health</TableHead>
                    <TableHead className="text-right">In / out failures</TableHead>
                    <TableHead className="hidden lg:table-cell">Providers</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {rows.map((r) => (
                    <TableRow key={r.project_id}>
                      <TableCell className="font-medium">{r.project_name}</TableCell>
                      <TableCell className="hidden md:table-cell">{r.organization_name}</TableCell>
                      <TableCell>
                        <HealthBar health={r.health} />
                      </TableCell>
                      <TableCell className="text-right tabular-nums">
                        {r.incoming_failures} / {r.outgoing_failures}
                      </TableCell>
                      <TableCell className="hidden text-sm text-muted-foreground lg:table-cell">
                        {r.providers.map((p) => `${p.label}: ${p.failures}/${p.accounts} failing`).join(' · ')}
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </CardContent>
          </Card>
        </>
      )}
    </>
  )
}
