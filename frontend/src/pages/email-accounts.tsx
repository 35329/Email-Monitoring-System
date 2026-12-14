import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useNavigate } from 'react-router'
import { toast } from 'sonner'
import { ArrowDownToLine, ArrowUpFromLine, Eye, History, Mail, MoreHorizontal, Pencil, Play, Plus, Power } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { emailAccounts } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, errorMessage } from '@/components/page'
import { FilterSelect, Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import type { EmailAccount, TestQueued } from '@/types/api'
import { formatRelative } from '@/lib/format'
import { useProjectOptions } from './projects'

export const PROVIDER_LABEL: Record<string, string> = { hostinger: 'Hostinger', hostgator: 'HostGator', custom: 'Custom' }
const OVERALL_OPTIONS = ['HEALTHY', 'DEGRADED', 'FAILED', 'INCONCLUSIVE', 'UNKNOWN'].map((v) => ({
  value: v,
  label: v === 'UNKNOWN' ? 'No results yet' : v.charAt(0) + v.slice(1).toLowerCase(),
}))
const PROVIDER_OPTIONS = Object.entries(PROVIDER_LABEL).map(([value, label]) => ({ value, label }))

/** Test and activation actions shared by the table and the detail page. */
export function useAccountActions() {
  const qc = useQueryClient()
  const done = (res: TestQueued) => {
    toast.success('Test queued', { description: res.message })
    qc.invalidateQueries({ queryKey: ['email-accounts'] })
    qc.invalidateQueries({ queryKey: ['runs'] })
  }
  const onError = (err: unknown) => toast.error(errorMessage(err))
  return {
    test: useMutation({
      mutationFn: ({ id, kind }: { id: number; kind: 'incoming' | 'outgoing' | 'full' }) =>
        kind === 'incoming' ? emailAccounts.testIncoming(id) : kind === 'outgoing' ? emailAccounts.testOutgoing(id) : emailAccounts.testAll(id),
      onSuccess: done,
      onError,
    }),
    setActive: useMutation({
      mutationFn: ({ id, active }: { id: number; active: boolean }) => emailAccounts.setActive(id, active),
      onSuccess: (a) => {
        toast.success(a.is_active ? 'Account activated' : 'Account deactivated', {
          description: a.is_active ? undefined : 'It is excluded from monitoring; its history is kept.',
        })
        qc.invalidateQueries({ queryKey: ['email-accounts'] })
      },
      onError,
    }),
  }
}

function AccountMenu({ account }: { account: EmailAccount }) {
  const { can } = useAuth()
  const navigate = useNavigate()
  const { test, setActive } = useAccountActions()
  const editable = can('edit', account.project_id)
  return (
    <DropdownMenu>
      <DropdownMenuTrigger
        render={
          <Button variant="ghost" size="icon-sm" aria-label={`Actions for ${account.email_address}`}>
            <MoreHorizontal />
          </Button>
        }
      />
      <DropdownMenuContent align="end" className="w-52">
        <DropdownMenuGroup>
          <DropdownMenuItem onClick={() => navigate(`/email-accounts/${account.id}`)}>
            <Eye /> View details
          </DropdownMenuItem>
          <DropdownMenuItem onClick={() => navigate(`/diagnostics?email_account_id=${account.id}`)}>
            <History /> Diagnostic history
          </DropdownMenuItem>
        </DropdownMenuGroup>
        {editable && (
          <>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
              <DropdownMenuItem disabled={!account.is_active} onClick={() => test.mutate({ id: account.id, kind: 'incoming' })}>
                <ArrowDownToLine /> Test incoming
              </DropdownMenuItem>
              <DropdownMenuItem disabled={!account.is_active} onClick={() => test.mutate({ id: account.id, kind: 'outgoing' })}>
                <ArrowUpFromLine /> Test outgoing
              </DropdownMenuItem>
              <DropdownMenuItem disabled={!account.is_active} onClick={() => test.mutate({ id: account.id, kind: 'full' })}>
                <Play /> Run complete test
              </DropdownMenuItem>
            </DropdownMenuGroup>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
              <DropdownMenuItem onClick={() => navigate(`/email-accounts/${account.id}/edit`)}>
                <Pencil /> Edit account
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => setActive.mutate({ id: account.id, active: !account.is_active })}>
                <Power /> {account.is_active ? 'Deactivate' : 'Activate'}
              </DropdownMenuItem>
            </DropdownMenuGroup>
          </>
        )}
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export function AccountsTable({ accounts, showProject = true }: { accounts: EmailAccount[]; showProject?: boolean }) {
  return (
    <Table>
      <TableHeader>
        <TableRow>
          <TableHead>Email address</TableHead>
          <TableHead className="hidden md:table-cell">Employee</TableHead>
          {showProject && <TableHead className="hidden xl:table-cell">Project</TableHead>}
          <TableHead className="hidden lg:table-cell">Provider</TableHead>
          <TableHead>Incoming</TableHead>
          <TableHead>Outgoing</TableHead>
          <TableHead>Overall</TableHead>
          <TableHead className="hidden lg:table-cell">Last checked</TableHead>
          <TableHead className="w-12">
            <span className="sr-only">Actions</span>
          </TableHead>
        </TableRow>
      </TableHeader>
      <TableBody>
        {accounts.map((a) => (
          <TableRow key={a.id} className={a.is_active ? undefined : 'opacity-60'}>
            <TableCell className="max-w-64">
              <Link to={`/email-accounts/${a.id}`} className="block truncate font-medium text-primary underline-offset-4 hover:underline">
                {a.email_address}
              </Link>
              {!a.is_active && <span className="text-xs text-muted-foreground">Inactive</span>}
            </TableCell>
            <TableCell className="hidden md:table-cell">
              {a.employee_name}
              {a.department && <p className="text-xs text-muted-foreground">{a.department}</p>}
            </TableCell>
            {showProject && <TableCell className="hidden xl:table-cell">{a.project_name}</TableCell>}
            <TableCell className="hidden lg:table-cell">{a.provider_label ?? PROVIDER_LABEL[a.provider]}</TableCell>
            <TableCell>
              <StatusBadge status={a.incoming_status} />
            </TableCell>
            <TableCell>
              <StatusBadge status={a.outgoing_status} />
            </TableCell>
            <TableCell>
              <StatusBadge status={a.overall_status} />
            </TableCell>
            <TableCell className="hidden text-muted-foreground lg:table-cell">{formatRelative(a.last_checked_at)}</TableCell>
            <TableCell>
              <AccountMenu account={a} />
            </TableCell>
          </TableRow>
        ))}
      </TableBody>
    </Table>
  )
}

export function EmailAccountsPage() {
  const { can } = useAuth()
  const { params, set } = useListParams({ sort: 'email_address' })
  const list = useQuery({ queryKey: ['email-accounts', params], queryFn: () => emailAccounts.list(params) })
  const projectOptions = useProjectOptions()

  return (
    <>
      <PageHeader
        title="Email accounts"
        description="Employee mailboxes tested for sending and receiving."
        actions={
          can('edit') && (
            <Button nativeButton={false} render={<Link to="/email-accounts/new" />}>
              <Plus /> Add account
            </Button>
          )
        }
      />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search address or employee" />
        <FilterSelect label="Project" value={params.project_id as string} options={projectOptions} onChange={(v) => set('project_id', v)} />
        <FilterSelect label="Status" value={params.overall_status as string} options={OVERALL_OPTIONS} onChange={(v) => set('overall_status', v)} />
        <FilterSelect label="Provider" value={params.provider as string} options={PROVIDER_OPTIONS} onChange={(v) => set('provider', v)} />
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={Mail} title="No email accounts" description={params.q || params.project_id ? 'Nothing matches these filters.' : 'Add the first mailbox to start monitoring.'} />
      ) : (
        <Card>
          <CardContent>
            <AccountsTable accounts={list.data.data} />
          </CardContent>
        </Card>
      )}
      <Pager meta={list.data?.meta} onPage={(p) => set('page', String(p))} />
    </>
  )
}
