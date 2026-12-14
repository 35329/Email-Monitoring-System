import { useQuery } from '@tanstack/react-query'
import { Link, useParams } from 'react-router'
import { ArrowDownToLine, ArrowLeft, ArrowUpFromLine, KeyRound, Pencil, Play, Power } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { diagnostics, emailAccounts, monitoring, projects } from '@/api/endpoints'
import { EmptyState, ErrorState, Field, LoadingState, PageHeader } from '@/components/page'
import { StatusBadge } from '@/components/status-badge'
import { ConfirmDialog } from '@/components/confirm-dialog'
import { useAuth } from '@/auth/auth'
import type { ServerSettings } from '@/types/api'
import { formatDateTime, formatDuration } from '@/lib/format'
import { DiagnosticList } from './diagnostics'
import { PROVIDER_LABEL, useAccountActions } from './email-accounts'
import { DeliveryTable } from './deliveries'

function ServerCard({ title, s }: { title: string; s: ServerSettings }) {
  return (
    <Card size="sm">
      <CardHeader>
        <CardTitle>{title}</CardTitle>
      </CardHeader>
      <CardContent>
        <dl className="grid grid-cols-2 gap-3">
          <Field label="Server" className="col-span-2">
            {s.hostname}
          </Field>
          <Field label="Port">{s.port}</Field>
          <Field label="Encryption">{s.encryption === 'ssl' ? 'SSL/TLS' : 'STARTTLS'}</Field>
          <Field label="Username" className="col-span-2">
            {s.username}
          </Field>
          <Field label="Password">
            <span className="inline-flex items-center gap-1">
              <KeyRound className="size-3.5" aria-hidden /> {s.password_set ? 'Stored, encrypted' : 'Not set'}
            </span>
          </Field>
        </dl>
      </CardContent>
    </Card>
  )
}

export function EmailAccountDetailPage() {
  const id = Number(useParams().id)
  const { can } = useAuth()
  const { test, setActive } = useAccountActions()
  const account = useQuery({ queryKey: ['email-accounts', id], queryFn: () => emailAccounts.get(id) })
  const project = useQuery({
    queryKey: ['projects', account.data?.project_id],
    queryFn: () => projects.get(account.data!.project_id),
    enabled: !!account.data,
  })
  const history = useQuery({ queryKey: ['results', { email_account_id: id }], queryFn: () => monitoring.results({ email_account_id: id, per_page: 30 }) })
  const deliveries = useQuery({ queryKey: ['deliveries', { email_account_id: id }], queryFn: () => monitoring.deliveries({ email_account_id: id, per_page: 30 }) })
  const diags = useQuery({ queryKey: ['diagnostics', { email_account_id: id }], queryFn: () => diagnostics.list({ email_account_id: id, per_page: 20 }) })

  if (account.isPending) return <LoadingState rows={8} />
  if (account.isError) return <ErrorState error={account.error} onRetry={() => account.refetch()} />
  const a = account.data
  const tz = project.data?.timezone
  const editable = can('edit', a.project_id)
  const latestProblem = diags.data?.data[0]

  return (
    <>
      <PageHeader
        title={a.email_address}
        description={`${a.employee_name}${a.department ? ` · ${a.department}` : ''} · ${a.project_name} · ${a.provider_label ?? PROVIDER_LABEL[a.provider]}`}
        actions={
          editable && (
            <>
              <Button variant="outline" disabled={!a.is_active || test.isPending} onClick={() => test.mutate({ id, kind: 'incoming' })}>
                <ArrowDownToLine /> Test incoming
              </Button>
              <Button variant="outline" disabled={!a.is_active || test.isPending} onClick={() => test.mutate({ id, kind: 'outgoing' })}>
                <ArrowUpFromLine /> Test outgoing
              </Button>
              <Button disabled={!a.is_active || test.isPending} onClick={() => test.mutate({ id, kind: 'full' })}>
                <Play /> Complete test
              </Button>
            </>
          )
        }
      >
        <Link to="/email-accounts" className="mb-2 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
          <ArrowLeft className="size-4" /> Email accounts
        </Link>
      </PageHeader>

      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <Card size="sm">
          <CardContent>
            <p className="text-sm text-muted-foreground">Overall</p>
            <StatusBadge status={a.overall_status} className="mt-2" />
            <p className="mt-2 text-xs text-muted-foreground">Last checked {formatDateTime(a.last_checked_at, tz)}</p>
          </CardContent>
        </Card>
        <Card size="sm">
          <CardContent>
            <p className="text-sm text-muted-foreground">Receiving (incoming)</p>
            <StatusBadge status={a.incoming_status} className="mt-2" />
            <p className="mt-2 text-xs text-muted-foreground">Last success {formatDateTime(a.last_successful_incoming_at, tz)}</p>
          </CardContent>
        </Card>
        <Card size="sm">
          <CardContent>
            <p className="text-sm text-muted-foreground">Sending (outgoing)</p>
            <StatusBadge status={a.outgoing_status} className="mt-2" />
            <p className="mt-2 text-xs text-muted-foreground">Last success {formatDateTime(a.last_successful_outgoing_at, tz)}</p>
          </CardContent>
        </Card>
        <Card size="sm">
          <CardContent>
            <p className="text-sm text-muted-foreground">Monitoring</p>
            <StatusBadge status={a.is_active ? 'active' : 'inactive'} className="mt-2" />
            {editable && (
              <div className="mt-2 flex gap-1">
                <Button variant="ghost" size="xs" nativeButton={false} render={<Link to={`/email-accounts/${a.id}/edit`} />}>
                  <Pencil /> Edit
                </Button>
                <ConfirmDialog
                  trigger={
                    <Button variant="ghost" size="xs">
                      <Power /> {a.is_active ? 'Deactivate' : 'Activate'}
                    </Button>
                  }
                  title={a.is_active ? 'Stop monitoring this account?' : 'Start monitoring this account?'}
                  description={a.is_active ? 'It will be skipped by scheduled runs. Its history is kept.' : 'It will be included in the next scheduled run.'}
                  confirmLabel={a.is_active ? 'Deactivate' : 'Activate'}
                  onConfirm={() => setActive.mutateAsync({ id, active: !a.is_active })}
                />
              </div>
            )}
          </CardContent>
        </Card>
      </div>

      {latestProblem && a.overall_status !== 'HEALTHY' && (
        <Card className="mt-4 border-warning/30 bg-warning-soft/40">
          <CardContent>
            <p className="text-sm font-medium">Latest problem: {latestProblem.operation}</p>
            <p className="mt-1 text-sm">{latestProblem.explanation}</p>
            <p className="mt-2 text-sm">
              <span className="font-medium">What to do: </span>
              {latestProblem.recommended_action}
            </p>
            <Link to={`/diagnostics/${latestProblem.id}`} className="mt-2 inline-block text-sm font-medium text-primary underline-offset-4 hover:underline">
              Full diagnosis
            </Link>
          </CardContent>
        </Card>
      )}

      <div className="mt-4 grid gap-4 md:grid-cols-2">
        <ServerCard title="Sending server (SMTP)" s={a.smtp} />
        <ServerCard title="Receiving server (IMAP)" s={a.imap} />
      </div>

      <Tabs defaultValue="history" className="mt-6">
        <TabsList>
          <TabsTrigger value="history">Monitoring history</TabsTrigger>
          <TabsTrigger value="deliveries">Delivery history</TabsTrigger>
          <TabsTrigger value="errors">Error history</TabsTrigger>
        </TabsList>
        <TabsContent value="history">
          <Card>
            <CardContent>
              {history.isPending ? (
                <LoadingState />
              ) : history.isError ? (
                <ErrorState error={history.error} />
              ) : history.data.data.length === 0 ? (
                <EmptyState title="No results yet" description="Results appear after the first test." />
              ) : (
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Tested</TableHead>
                      <TableHead>Incoming</TableHead>
                      <TableHead>Outgoing</TableHead>
                      <TableHead>Overall</TableHead>
                      <TableHead className="hidden md:table-cell">Arrival time (in / out)</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {history.data.data.map((r) => (
                      <TableRow key={r.id}>
                        <TableCell>{formatDateTime(r.tested_at, tz)}</TableCell>
                        <TableCell>
                          <StatusBadge status={r.incoming_status} />
                        </TableCell>
                        <TableCell>
                          <StatusBadge status={r.outgoing_status} />
                        </TableCell>
                        <TableCell>
                          <StatusBadge status={r.overall_status} />
                        </TableCell>
                        <TableCell className="hidden text-muted-foreground md:table-cell">
                          {formatDuration(r.incoming_response_ms)} / {formatDuration(r.outgoing_response_ms)}
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              )}
            </CardContent>
          </Card>
        </TabsContent>
        <TabsContent value="deliveries">
          <Card>
            <CardContent>
              {deliveries.isPending ? (
                <LoadingState />
              ) : deliveries.isError ? (
                <ErrorState error={deliveries.error} />
              ) : (
                <DeliveryTable rows={deliveries.data.data} tz={tz} />
              )}
            </CardContent>
          </Card>
        </TabsContent>
        <TabsContent value="errors">
          <Card>
            <CardContent>
              {diags.isPending ? (
                <LoadingState />
              ) : diags.isError ? (
                <ErrorState error={diags.error} />
              ) : diags.data.data.length === 0 ? (
                <EmptyState title="No errors recorded" />
              ) : (
                <DiagnosticList items={diags.data.data} />
              )}
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </>
  )
}

