import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { toast } from 'sonner'
import { Link } from 'react-router'
import { Loader2, Pencil, Plus, Trash2, Users } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { employees, type EmployeeInput } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, errorMessage } from '@/components/page'
import { FilterSelect, Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { SelectField, TextField, handleFormError } from '@/components/form'
import { ConfirmDialog } from '@/components/confirm-dialog'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import type { Employee } from '@/types/api'
import { STATUS_OPTIONS } from './organizations'
import { useProjectOptions } from './projects'

const schema = z.object({
  project_id: z.number().int().positive('Choose a project.'),
  full_name: z.string().trim().min(2, 'At least 2 characters.').max(150),
  department: z.string().trim().max(100).nullable(),
  designation: z.string().trim().max(100).nullable(),
  status: z.enum(['active', 'inactive']),
})

function EmployeeDialog({ employee, open, onOpenChange }: { employee: Employee | null; open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient()
  const projectOptions = useProjectOptions()
  const form = useForm<EmployeeInput>({
    resolver: zodResolver(schema),
    values: {
      project_id: employee?.project_id ?? 0,
      full_name: employee?.full_name ?? '',
      department: employee?.department ?? '',
      designation: employee?.designation ?? '',
      status: employee?.status ?? 'active',
    },
  })
  const save = useMutation({
    mutationFn: (input: EmployeeInput) => (employee ? employees.update(employee.id, input) : employees.create(input)),
    onSuccess: () => {
      toast.success(employee ? 'Employee updated' : 'Employee added')
      qc.invalidateQueries({ queryKey: ['employees'] })
      onOpenChange(false)
    },
    onError: (err) => handleFormError(form, err),
  })
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        <form
          onSubmit={form.handleSubmit((v) => save.mutate({ ...v, department: v.department || null, designation: v.designation || null }))}
          noValidate
          className="space-y-4"
        >
          <DialogHeader>
            <DialogTitle>{employee ? 'Edit employee' : 'New employee'}</DialogTitle>
            <DialogDescription>An employee can have several monitored email accounts.</DialogDescription>
          </DialogHeader>
          <SelectField control={form.control} name="project_id" label="Project" options={projectOptions} numeric />
          <TextField control={form.control} name="full_name" label="Full name" />
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField control={form.control} name="department" label="Department" />
            <TextField control={form.control} name="designation" label="Designation" />
          </div>
          <SelectField control={form.control} name="status" label="Status" options={STATUS_OPTIONS} description="Accounts of inactive employees are not monitored." />
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending && <Loader2 className="animate-spin" />}
              {employee ? 'Save changes' : 'Add employee'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

export function EmployeesPage() {
  const { can } = useAuth()
  const qc = useQueryClient()
  const { params, set } = useListParams({ sort: '-created_at' })
  const list = useQuery({ queryKey: ['employees', params], queryFn: () => employees.list(params) })
  const projectOptions = useProjectOptions()
  const [editing, setEditing] = useState<Employee | null>(null)
  const [open, setOpen] = useState(false)

  const remove = async (e: Employee) => {
    try {
      await employees.remove(e.id)
      toast.success(`Removed ${e.full_name}`)
      qc.invalidateQueries({ queryKey: ['employees'] })
    } catch (err) {
      toast.error(errorMessage(err))
      throw err
    }
  }

  return (
    <>
      <PageHeader
        title="Employees"
        description="People whose mailboxes are monitored."
        actions={
          can('edit') && (
            <Button onClick={() => (setEditing(null), setOpen(true))}>
              <Plus /> New employee
            </Button>
          )
        }
      />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search name or department" />
        <FilterSelect label="Project" value={params.project_id as string} options={projectOptions} onChange={(v) => set('project_id', v)} />
        <FilterSelect label="Status" value={params.status as string} options={STATUS_OPTIONS} onChange={(v) => set('status', v)} />
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={Users} title="No employees" description={params.q ? 'Nothing matches your search.' : 'Add employees, then their email accounts.'} />
      ) : (
        <Card>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Name</TableHead>
                  <TableHead className="hidden md:table-cell">Department</TableHead>
                  <TableHead className="hidden lg:table-cell">Designation</TableHead>
                  <TableHead className="hidden md:table-cell">Project</TableHead>
                  <TableHead className="text-right">Accounts</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className="w-24 text-right">
                    <span className="sr-only">Actions</span>
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.data.data.map((e) => (
                  <TableRow key={e.id}>
                    <TableCell className="font-medium">{e.full_name}</TableCell>
                    <TableCell className="hidden md:table-cell">{e.department ?? '—'}</TableCell>
                    <TableCell className="hidden lg:table-cell">{e.designation ?? '—'}</TableCell>
                    <TableCell className="hidden md:table-cell">{e.project_name}</TableCell>
                    <TableCell className="text-right tabular-nums">
                      <Link to={`/email-accounts?q=${encodeURIComponent(e.full_name)}`} className="text-primary underline-offset-4 hover:underline">
                        {e.email_account_count}
                      </Link>
                    </TableCell>
                    <TableCell>
                      <StatusBadge status={e.status} />
                    </TableCell>
                    <TableCell className="text-right">
                      {can('edit', e.project_id) && (
                        <>
                          <Button variant="ghost" size="icon-sm" aria-label={`Edit ${e.full_name}`} onClick={() => (setEditing(e), setOpen(true))}>
                            <Pencil />
                          </Button>
                          <ConfirmDialog
                            trigger={
                              <Button variant="ghost" size="icon-sm" aria-label={`Delete ${e.full_name}`}>
                                <Trash2 />
                              </Button>
                            }
                            title={`Delete ${e.full_name}?`}
                            description="Only employees without email accounts can be deleted. To keep history, set them to inactive instead."
                            confirmLabel="Delete"
                            destructive
                            onConfirm={() => remove(e)}
                          />
                        </>
                      )}
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      )}
      <Pager meta={list.data?.meta} onPage={(p) => set('page', String(p))} />
      <EmployeeDialog employee={editing} open={open} onOpenChange={setOpen} />
    </>
  )
}
