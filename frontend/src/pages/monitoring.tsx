import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useParams } from 'react-router'
import { toast } from 'sonner'
import { Activity, ArrowLeft, Loader2, Play } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { monitoring } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, StatCard, errorMessage } from '@/components/page'
import { FilterSelect, Pager, Toolbar, useListParams } from '@/components/list-controls'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import { formatDateTime, formatDuration, formatRelative } from '@/lib/format'
import { useProjectOptions } from './projects'

const RUN_STATUS = ['QUEUED', 'RUNNING', 'COMPLETED', 'PARTIAL', 'FAILED'].map((s) => ({ value: s, label: s.charAt(0) + s.slice(1).toLowerCase() }))

function RunNowDialog() {
  const qc = useQueryClient()
  const projectOptions = useProjectOptions()
  const [open, setOpen] = useState(false)
  const [projectId, setProjectId] = useState<string | null>(null)
  const run = useMutation({
    mutationFn: () => monitoring.run(Number(projectId)),
    onSuccess: (res) => {
      toast.success('Monitoring run queued', { description: res.message })
      qc.invalidateQueries({ queryKey: ['runs'] })
      setOpen(false)
    },
    onError: (err) => toast.error(errorMessage(err)),
  })
  return (
    <>
      <Button onClick={() => setOpen(true)}>
        <Play /> Run now
      </Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Run a manual check</DialogTitle>
            <DialogDescription>
              Every active account in the project gets an outgoing and an incoming test message. Tests are processed in small batches by the scheduler, so results come in over the next minutes.
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-1.5">
            <Label htmlFor="run-project">Project</Label>
            <Select items={projectOptions} value={projectId} onValueChange={(v) => setProjectId(v as string)}>
              <SelectTrigger id="run-project" className="w-full">
                <SelectValue placeholder="Choose a project" />
              </SelectTrigger>
              <SelectContent>
                {projectOptions.map((o) => (
                  <SelectItem key={o.value} value={o.value}>
                    {o.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)}>
              Cancel
            </Button>
            <Button disabled={!projectId || run.isPending} onClick={() => run.mutate()}>
              {run.isPending && <Loader2 className="animate-spin" />}
              Queue run
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  )
}

export function MonitoringPage() {
  const { can } = useAuth()
  const { params, set } = useListParams()
  const runs = useQuery({ queryKey: ['runs', params], queryFn: () => monitoring.runs(params), refetchInterval: 30_000 })
  const projectOptions = useProjectOptions()
  return (
    <>
      <PageHeader title="Monitoring" description="Scheduled and manual monitoring runs." actions={can('test') && <RunNowDialog />} />
      <Toolbar>
        <FilterSelect label="Project" value={params.project_id as string} options={projectOptions} onChange={(v) => set('project_id', v)} />
        <FilterSelect label="Status" value={params.status as string} options={RUN_STATUS} onChange={(v) => set('status', v)} />
        <FilterSelect
          label="Type"
          value={params.run_type as string}
          options={[
            { value: 'scheduled', label: 'Scheduled' },
            { value: 'manual', label: 'Manual' },
          ]}
          onChange={(v) => set('run_type', v)}
        />
      </Toolbar>
      {runs.isPending ? (
        <LoadingState />
      ) : runs.isError ? (
        <ErrorState error={runs.error} onRetry={() => runs.refetch()} />
      ) : runs.data.data.length === 0 ? (
        <EmptyState icon={Activity} title="No runs yet" description="Runs appear here once the scheduler starts or someone runs a manual check." />
      ) : (
        <Card>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Run</TableHead>
                  <TableHead>Project</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className="text-right">Passed</TableHead>
                  <TableHead className="text-right">Failed</TableHead>
                  <TableHead className="hidden text-right md:table-cell">Inconclusive</TableHead>
                  <TableHead className="hidden lg:table-cell">Started</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {runs.data.data.map((r) => (
                  <TableRow key={r.id}>
                    <TableCell>
                      <Link to={`/monitoring/runs/${r.id}`} className="font-medium text-primary underline-offset-4 hover:underline">
                        #{r.id}
                      </Link>
                      <p className="text-xs text-muted-foreground capitalize">{r.run_type}</p>
                    </TableCell>
                    <TableCell>{r.project_name}</TableCell>
                    <TableCell>
                      <StatusBadge status={r.status} />
                    </TableCell>
                    <TableCell className="text-right tabular-nums">
                      {r.passed_accounts}/{r.total_accounts}
                    </TableCell>
                    <TableCell className="text-right tabular-nums">{r.failed_accounts}</TableCell>
                    <TableCell className="hidden text-right tabular-nums md:table-cell">{r.inconclusive_accounts}</TableCell>
                    <TableCell className="hidden text-muted-foreground lg:table-cell">{r.started_at ? formatRelative(r.started_at) : 'Waiting for scheduler'}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      )}
      <Pager meta={runs.data?.meta} onPage={(p) => set('page', String(p))} />
    </>
  )
}

export function RunDetailPage() {
  const id = Number(useParams().id)
  const q = useQuery({ queryKey: ['runs', id], queryFn: () => monitoring.runDetail(id) })
  if (q.isPending) return <LoadingState rows={8} />
  if (q.isError) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const r = q.data
  return (
    <>
      <PageHeader title={`Run #${r.id}`} description={`${r.project_name} · ${r.run_type} · started ${formatDateTime(r.started_at)}`}>
        <Link to="/monitoring" className="mb-2 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
          <ArrowLeft className="size-4" /> Monitoring
        </Link>
        <StatusBadge status={r.status} className="mb-2" />
      </PageHeader>
      <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
        <StatCard label="Accounts" value={r.total_accounts} />
        <StatCard label="Passed" value={r.passed_accounts} tone="success" />
        <StatCard label="Failed or degraded" value={r.failed_accounts} tone="danger" />
        <StatCard label="Inconclusive" value={r.inconclusive_accounts} tone="info" />
        <StatCard label="Still pending" value={r.pending_accounts} />
      </div>
      {r.status === 'PARTIAL' && (
        <p className="mt-4 rounded-xl bg-warning-soft p-4 text-sm text-warning">
          This run finished partially: some accounts could not be tested before the run's deadline. Their status is inconclusive, not failed.
        </p>
      )}
      <Card className="mt-6">
        <CardContent>
          {r.results.length === 0 ? (
            <EmptyState title="No results yet" description="The scheduler has not processed this run yet." />
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Account</TableHead>
                  <TableHead>Incoming</TableHead>
                  <TableHead>Outgoing</TableHead>
                  <TableHead>Overall</TableHead>
                  <TableHead className="hidden md:table-cell">Arrival (in / out)</TableHead>
                  <TableHead className="hidden lg:table-cell">Diagnosis</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {r.results.map((x) => (
                  <TableRow key={x.id}>
                    <TableCell>
                      <Link to={`/email-accounts/${x.email_account_id}`} className="font-medium text-primary underline-offset-4 hover:underline">
                        {x.email_address}
                      </Link>
                      <p className="text-xs text-muted-foreground">{x.employee_name}</p>
                    </TableCell>
                    <TableCell>
                      <StatusBadge status={x.incoming_status} />
                    </TableCell>
                    <TableCell>
                      <StatusBadge status={x.outgoing_status} />
                    </TableCell>
                    <TableCell>
                      <StatusBadge status={x.overall_status} />
                    </TableCell>
                    <TableCell className="hidden text-muted-foreground md:table-cell">
                      {formatDuration(x.incoming_response_ms)} / {formatDuration(x.outgoing_response_ms)}
                    </TableCell>
                    <TableCell className="hidden lg:table-cell">
                      {[x.incoming_diagnostic_id, x.outgoing_diagnostic_id].filter(Boolean).map((d) => (
                        <Link key={d} to={`/diagnostics/${d}`} className="mr-2 text-sm text-primary underline-offset-4 hover:underline">
                          View
                        </Link>
                      ))}
                    </TableCell>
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
