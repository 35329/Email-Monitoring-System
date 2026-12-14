import { useQuery } from '@tanstack/react-query'
import { Link } from 'react-router'
import { ArrowDownToLine, ArrowUpFromLine, MailCheck } from 'lucide-react'
import { Card, CardContent } from '@/components/ui/card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip'
import { monitoring } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader } from '@/components/page'
import { FilterSelect, Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { StatusBadge } from '@/components/status-badge'
import type { DeliveryEvent } from '@/types/api'
import { formatDateTime } from '@/lib/format'
import { useProjectOptions } from './projects'

const STATUS_OPTIONS = ['DELIVERED', 'DELAYED', 'BOUNCED', 'FAILED', 'INCONCLUSIVE', 'DELIVERY_PENDING'].map((s) => ({
  value: s,
  label: s === 'DELIVERY_PENDING' ? 'Awaiting arrival' : s.charAt(0) + s.slice(1).toLowerCase(),
}))
const DIRECTION_OPTIONS = [
  { value: 'outgoing', label: 'Outgoing' },
  { value: 'incoming', label: 'Incoming' },
]

/**
 * SMTP acceptance and mailbox arrival are separate columns on purpose: a 250 from the server
 * only means it took the message; "Arrived" is the proof from the receiving mailbox.
 */
export function DeliveryTable({ rows, tz, showAccount = false }: { rows: DeliveryEvent[]; tz?: string; showAccount?: boolean }) {
  if (rows.length === 0) return <EmptyState icon={MailCheck} title="No delivery events" />
  return (
    <Table>
      <TableHeader>
        <TableRow>
          <TableHead>Test</TableHead>
          {showAccount && <TableHead className="hidden md:table-cell">Account</TableHead>}
          <TableHead>Status</TableHead>
          <TableHead className="hidden lg:table-cell">Server accepted</TableHead>
          <TableHead className="hidden lg:table-cell">Arrived in mailbox</TableHead>
          <TableHead className="hidden xl:table-cell">SMTP</TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        {rows.map((e) => (
          <TableRow key={e.id}>
            <TableCell>
              <div className="flex items-center gap-1.5">
                {e.direction === 'outgoing' ? (
                  <ArrowUpFromLine className="size-3.5 text-muted-foreground" aria-label="Outgoing" />
                ) : (
                  <ArrowDownToLine className="size-3.5 text-muted-foreground" aria-label="Incoming" />
                )}
                <code className="text-xs">{e.test_id}</code>
              </div>
              <p className="text-xs text-muted-foreground">
                {e.sender} → {e.recipient}
              </p>
            </TableCell>
            {showAccount && (
              <TableCell className="hidden md:table-cell">
                <Link to={`/email-accounts/${e.email_account_id}`} className="text-primary underline-offset-4 hover:underline">
                  {e.email_address}
                </Link>
              </TableCell>
            )}
            <TableCell>
              <StatusBadge status={e.delivery_status} />
              {e.error_summary && <p className="mt-1 text-xs text-muted-foreground">{e.error_summary}</p>}
            </TableCell>
            <TableCell className="hidden text-muted-foreground lg:table-cell">{formatDateTime(e.smtp_accepted_at, tz)}</TableCell>
            <TableCell className="hidden lg:table-cell">
              {e.delivered_at ? (
                <>
                  {formatDateTime(e.delivered_at, tz)}
                  {e.delivery_seconds !== null && <p className="text-xs text-muted-foreground">after {e.delivery_seconds} s</p>}
                </>
              ) : (
                <span className="text-muted-foreground">Not confirmed</span>
              )}
            </TableCell>
            <TableCell className="hidden xl:table-cell">
              {e.smtp_response_code ? (
                <Tooltip>
                  <TooltipTrigger render={<span className="cursor-help font-mono text-xs underline decoration-dotted" />}>
                    {e.smtp_response_code} {e.enhanced_status_code}
                  </TooltipTrigger>
                  <TooltipContent>Message ID: {e.message_id ?? 'none'}</TooltipContent>
                </Tooltip>
              ) : (
                '—'
              )}
            </TableCell>
          </TableRow>
        ))}
      </TableBody>
    </Table>
  )
}

export function DeliveriesPage() {
  const { params, set } = useListParams()
  const list = useQuery({ queryKey: ['deliveries', params], queryFn: () => monitoring.deliveries(params) })
  const projectOptions = useProjectOptions()
  return (
    <>
      <PageHeader title="Delivery history" description="Every test message: when the server accepted it and when it actually arrived." />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search test ID or address" />
        <FilterSelect label="Project" value={params.project_id as string} options={projectOptions} onChange={(v) => set('project_id', v)} />
        <FilterSelect label="Direction" value={params.direction as string} options={DIRECTION_OPTIONS} onChange={(v) => set('direction', v)} />
        <FilterSelect label="Status" value={params.delivery_status as string} options={STATUS_OPTIONS} onChange={(v) => set('delivery_status', v)} />
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : (
        <Card>
          <CardContent>
            <DeliveryTable rows={list.data.data} showAccount />
          </CardContent>
        </Card>
      )}
      <Pager meta={list.data?.meta} onPage={(p) => set('page', String(p))} />
    </>
  )
}
