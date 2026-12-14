import { useQuery } from '@tanstack/react-query'
import { ScrollText } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { auditLogs } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader } from '@/components/page'
import { FilterSelect, Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { formatDateTime } from '@/lib/format'
import type { AuditLogEntry } from '@/types/api'

const AREAS = [
  ['auth', 'Sign-ins and passwords'],
  ['organization', 'Organizations'],
  ['project', 'Projects'],
  ['employee', 'Employees'],
  ['email_account', 'Email accounts'],
  ['monitoring', 'Monitoring runs'],
  ['monitoring_mailbox', 'Monitoring mailboxes'],
  ['user', 'Users'],
  ['settings', 'Settings'],
].map(([value, label]) => ({ value, label }))

/** "email_account.test_queued" -> "Email account test queued" */
function describe(action: string) {
  const text = action.replace(/[._]/g, ' ')
  return text.charAt(0).toUpperCase() + text.slice(1)
}

function details(entry: AuditLogEntry) {
  const parts = Object.entries(entry.metadata).map(([k, v]) => `${k.replace(/_/g, ' ')}: ${Array.isArray(v) ? v.join(', ') : typeof v === 'object' ? JSON.stringify(v) : String(v)}`)
  if (entry.subject_type) parts.unshift(`${entry.subject_type.replace(/([a-z])([A-Z])/g, '$1 $2')} #${entry.subject_id}`)
  return parts.join(' · ')
}

/** Super admins: who changed what, newest first. The server never records secrets. */
export function AuditLogPage() {
  const { params, set } = useListParams()
  const list = useQuery({ queryKey: ['audit-logs', params], queryFn: () => auditLogs.list(params) })

  return (
    <>
      <PageHeader title="Audit log" description="Sign-ins and every change made by administrators. Passwords are never recorded." />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search user, action or IP…" />
        <FilterSelect label="Area" value={params.action as string} options={AREAS} onChange={(v) => set('action', v)} />
        <div className="flex items-center gap-2">
          <Input type="date" aria-label="From date" className="w-40" value={(params.from as string) ?? ''} onChange={(e) => set('from', e.target.value)} />
          <span className="text-sm text-muted-foreground">to</span>
          <Input type="date" aria-label="To date" className="w-40" value={(params.to as string) ?? ''} onChange={(e) => set('to', e.target.value)} />
        </div>
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={ScrollText} title="No entries" description="Nothing matches these filters." />
      ) : (
        <Card>
          <CardHeader className="sr-only">
            <CardTitle>Audit entries</CardTitle>
            <CardDescription>Newest first</CardDescription>
          </CardHeader>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>When</TableHead>
                  <TableHead>Who</TableHead>
                  <TableHead>What</TableHead>
                  <TableHead className="hidden md:table-cell">IP address</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.data.data.map((a) => (
                  <TableRow key={a.id}>
                    <TableCell className="whitespace-nowrap text-muted-foreground">{formatDateTime(a.created_at)}</TableCell>
                    <TableCell>
                      {a.user_email ? (
                        <>
                          <p className="font-medium">{a.user_name}</p>
                          <p className="text-xs text-muted-foreground">{a.user_email}</p>
                        </>
                      ) : (
                        <Badge variant="outline">{a.user_id ? 'Deleted user' : 'System'}</Badge>
                      )}
                    </TableCell>
                    <TableCell className="max-w-md">
                      <p className="font-medium">{describe(a.action)}</p>
                      {details(a) && <p className="truncate text-xs text-muted-foreground" title={details(a)}>{details(a)}</p>}
                    </TableCell>
                    <TableCell className="hidden font-mono text-xs md:table-cell">{a.ip_address}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      )}
      <Pager meta={list.data?.meta} onPage={(p) => set('page', String(p))} />
    </>
  )
}
