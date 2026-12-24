import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { toast } from 'sonner'
import { Building2, Loader2, Pencil, Plus, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { organizations, type OrganizationInput } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, errorMessage } from '@/components/page'
import { FilterSelect, Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { SelectField, TextField, handleFormError } from '@/components/form'
import { ConfirmDialog } from '@/components/confirm-dialog'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import type { Organization } from '@/types/api'
import { formatDate } from '@/lib/format'

const schema = z.object({
  name: z.string().trim().min(2, 'At least 2 characters.').max(150),
  description: z.string().trim().max(500).nullable(),
  status: z.enum(['active', 'inactive']),
})

export const STATUS_OPTIONS = [
  { value: 'active', label: 'Active' },
  { value: 'inactive', label: 'Inactive' },
]

function OrganizationDialog({ org, open, onOpenChange }: { org: Organization | null; open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient()
  const form = useForm<OrganizationInput>({
    resolver: zodResolver(schema),
    values: { name: org?.name ?? '', description: org?.description ?? '', status: org?.status ?? 'active' },
  })
  const save = useMutation({
    mutationFn: (input: OrganizationInput) => (org ? organizations.update(org.id, input) : organizations.create(input)),
    onSuccess: () => {
      toast.success(org ? 'Organization updated' : 'Organization created')
      qc.invalidateQueries({ queryKey: ['organizations'] })
      onOpenChange(false)
    },
    onError: (err) => handleFormError(form, err),
  })
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        <form onSubmit={form.handleSubmit((v) => save.mutate({ ...v, description: v.description || null }))} noValidate className="space-y-4">
          <DialogHeader>
            <DialogTitle>{org ? 'Edit organization' : 'New organization'}</DialogTitle>
            <DialogDescription>Organizations group projects. Each project has its own accounts and admins.</DialogDescription>
          </DialogHeader>
          <TextField control={form.control} name="name" label="Name" />
          <TextField control={form.control} name="description" label="Description" multiline />
          <SelectField control={form.control} name="status" label="Status" options={STATUS_OPTIONS} description="Inactive organizations are not monitored." />
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending && <Loader2 className="animate-spin" />}
              {org ? 'Save changes' : 'Create'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

export function OrganizationsPage() {
  const { can } = useAuth()
  const qc = useQueryClient()
  const { params, set } = useListParams({ sort: '-created_at' })
  const list = useQuery({ queryKey: ['organizations', params], queryFn: () => organizations.list(params) })
  const [editing, setEditing] = useState<Organization | null>(null)
  const [open, setOpen] = useState(false)
  const canManage = can('manage_orgs')

  const remove = async (org: Organization) => {
    try {
      await organizations.remove(org.id)
      toast.success(`Deleted ${org.name}`)
      qc.invalidateQueries({ queryKey: ['organizations'] })
    } catch (err) {
      toast.error(errorMessage(err))
      throw err
    }
  }

  return (
    <>
      <PageHeader
        title="Organizations"
        description="Companies or groups whose projects you monitor."
        actions={
          canManage && (
            <Button onClick={() => (setEditing(null), setOpen(true))}>
              <Plus /> New organization
            </Button>
          )
        }
      />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search organizations" />
        <FilterSelect label="Status" value={params.status as string} options={STATUS_OPTIONS} onChange={(v) => set('status', v)} />
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={Building2} title="No organizations" description={params.q ? 'Nothing matches your search.' : 'Create the first organization to add projects.'} />
      ) : (
        <Card>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Name</TableHead>
                  <TableHead className="hidden md:table-cell">Description</TableHead>
                  <TableHead className="text-right">Projects</TableHead>
                  <TableHead className="text-right">Accounts</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className="hidden lg:table-cell">Created</TableHead>
                  {canManage && <TableHead className="w-24 text-right">Actions</TableHead>}
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.data.data.map((org) => (
                  <TableRow key={org.id}>
                    <TableCell className="font-medium">{org.name}</TableCell>
                    <TableCell className="hidden max-w-xs truncate text-muted-foreground md:table-cell">{org.description}</TableCell>
                    <TableCell className="text-right tabular-nums">{org.project_count}</TableCell>
                    <TableCell className="text-right tabular-nums">{org.email_account_count}</TableCell>
                    <TableCell>
                      <StatusBadge status={org.status} />
                    </TableCell>
                    <TableCell className="hidden text-muted-foreground lg:table-cell">{formatDate(org.created_at)}</TableCell>
                    {canManage && (
                      <TableCell className="text-right">
                        <Button variant="ghost" size="icon-sm" aria-label={`Edit ${org.name}`} onClick={() => (setEditing(org), setOpen(true))}>
                          <Pencil />
                        </Button>
                        <ConfirmDialog
                          trigger={
                            <Button variant="ghost" size="icon-sm" aria-label={`Delete ${org.name}`}>
                              <Trash2 />
                            </Button>
                          }
                          title={`Delete ${org.name}?`}
                          description="Only organizations without projects can be deleted. To keep history, set it to inactive instead."
                          confirmLabel="Delete"
                          destructive
                          onConfirm={() => remove(org)}
                        />
                      </TableCell>
                    )}
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      )}
      <Pager meta={list.data?.meta} onPage={(p) => set('page', String(p))} />
      <OrganizationDialog org={editing} open={open} onOpenChange={setOpen} />
    </>
  )
}
