import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useFieldArray, useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { toast } from 'sonner'
import { Loader2, Pencil, Plus, Trash2, UserCog, X } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { users, type UserInput } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, errorMessage } from '@/components/page'
import { Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { SelectField, TextField, handleFormError } from '@/components/form'
import { ConfirmDialog } from '@/components/confirm-dialog'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import type { Role, User } from '@/types/api'
import { formatRelative } from '@/lib/format'
import { STATUS_OPTIONS } from './organizations'
import { useOrganizationOptions, useProjectOptions } from './projects'

const ROLE_LABEL: Record<Role, string> = {
  super_admin: 'Super admin',
  org_admin: 'Organization admin',
  project_admin: 'Project admin',
  viewer: 'Read-only viewer',
}
const ROLE_OPTIONS = (['org_admin', 'project_admin', 'viewer'] as Role[]).map((r) => ({ value: r, label: ROLE_LABEL[r] }))

const schema = z.object({
  full_name: z.string().trim().min(2, 'At least 2 characters.').max(150),
  email: z.email('Enter a valid email address.'),
  status: z.enum(['active', 'inactive']),
  memberships: z
    .array(
      z
        .object({
          role: z.enum(['super_admin', 'org_admin', 'project_admin', 'viewer']),
          organization_id: z.number().nullable(),
          project_id: z.number().nullable(),
        })
        .superRefine((m, ctx) => {
          if (m.role === 'org_admin' && !m.organization_id) ctx.addIssue({ code: 'custom', path: ['organization_id'], message: 'Choose an organization.' })
          if ((m.role === 'project_admin' || m.role === 'viewer') && !m.project_id) ctx.addIssue({ code: 'custom', path: ['project_id'], message: 'Choose a project.' })
        }),
    )
    .min(1, 'Give the user access to at least one organization or project.'),
})

function UserDialog({ user, open, onOpenChange }: { user: User | null; open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient()
  const orgOptions = useOrganizationOptions()
  const projectOptions = useProjectOptions()
  const form = useForm<UserInput>({
    resolver: zodResolver(schema),
    values: {
      full_name: user?.full_name ?? '',
      email: user?.email ?? '',
      status: user?.status ?? 'active',
      memberships: user?.memberships.map(({ role, organization_id, project_id }) => ({ role, organization_id, project_id })) ?? [
        { role: 'viewer', organization_id: null, project_id: null },
      ],
    },
  })
  const memberships = useFieldArray({ control: form.control, name: 'memberships' })
  const roles = form.watch('memberships')
  const save = useMutation({
    mutationFn: (input: UserInput) => (user ? users.update(user.id, input) : users.create(input)),
    onSuccess: () => {
      toast.success(user ? 'User updated' : 'User invited', { description: user ? undefined : 'They receive an email to set their password.' })
      qc.invalidateQueries({ queryKey: ['users'] })
      onOpenChange(false)
    },
    onError: (err) => handleFormError(form, err),
  })
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-xl">
        <form onSubmit={form.handleSubmit((v) => save.mutate(v))} noValidate className="space-y-4">
          <DialogHeader>
            <DialogTitle>{user ? 'Edit user' : 'Invite user'}</DialogTitle>
            <DialogDescription>Access is granted per organization or project. The server enforces it on every request.</DialogDescription>
          </DialogHeader>
          <div className="grid gap-4 sm:grid-cols-2">
            <TextField control={form.control} name="full_name" label="Full name" />
            <TextField control={form.control} name="email" label="Email" type="email" autoComplete="off" />
          </div>
          <SelectField control={form.control} name="status" label="Status" options={STATUS_OPTIONS} description="Inactive users cannot sign in." />
          <fieldset className="space-y-3">
            <legend className="text-sm font-medium">Access</legend>
            {memberships.fields.map((field, i) => (
              <div key={field.id} className="grid items-start gap-2 rounded-lg border p-3 sm:grid-cols-[1fr_1fr_auto]">
                <SelectField control={form.control} name={`memberships.${i}.role`} label="Role" options={ROLE_OPTIONS} />
                {roles[i]?.role === 'org_admin' ? (
                  <SelectField control={form.control} name={`memberships.${i}.organization_id`} label="Organization" options={orgOptions} numeric />
                ) : (
                  <SelectField control={form.control} name={`memberships.${i}.project_id`} label="Project" options={projectOptions} numeric />
                )}
                <Button type="button" variant="ghost" size="icon-sm" className="sm:mt-6" aria-label="Remove access" onClick={() => memberships.remove(i)}>
                  <X />
                </Button>
              </div>
            ))}
            {form.formState.errors.memberships?.root?.message || form.formState.errors.memberships?.message ? (
              <p className="text-xs text-danger">{form.formState.errors.memberships?.root?.message ?? form.formState.errors.memberships?.message}</p>
            ) : null}
            <Button type="button" variant="outline" size="sm" onClick={() => memberships.append({ role: 'viewer', organization_id: null, project_id: null })}>
              <Plus /> Add access
            </Button>
          </fieldset>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending && <Loader2 className="animate-spin" />}
              {user ? 'Save changes' : 'Send invitation'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

export function UsersPage() {
  const { user: me, can } = useAuth()
  const qc = useQueryClient()
  const { params, set } = useListParams({ sort: '-created_at' })
  const list = useQuery({ queryKey: ['users', params], queryFn: () => users.list(params) })
  const [editing, setEditing] = useState<User | null>(null)
  const [open, setOpen] = useState(false)

  if (!can('manage_users')) return <ErrorState error={new Error('Only organization admins and super admins can manage users.')} />

  const remove = async (u: User) => {
    try {
      await users.remove(u.id)
      toast.success(`Removed ${u.full_name}`)
      qc.invalidateQueries({ queryKey: ['users'] })
    } catch (err) {
      toast.error(errorMessage(err))
      throw err
    }
  }

  return (
    <>
      <PageHeader
        title="User management"
        description="Administrators and viewers, and what each can see."
        actions={
          <Button onClick={() => (setEditing(null), setOpen(true))}>
            <Plus /> Invite user
          </Button>
        }
      />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search name or email" />
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={UserCog} title="No users" />
      ) : (
        <Card>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>User</TableHead>
                  <TableHead>Access</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className="hidden lg:table-cell">Last sign-in</TableHead>
                  <TableHead className="w-24 text-right">
                    <span className="sr-only">Actions</span>
                  </TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.data.data.map((u) => (
                  <TableRow key={u.id}>
                    <TableCell>
                      <p className="font-medium">{u.full_name}</p>
                      <p className="text-xs text-muted-foreground">{u.email}</p>
                    </TableCell>
                    <TableCell className="text-sm">
                      {u.is_super_admin ? (
                        'Super admin (everything)'
                      ) : (
                        <ul>
                          {u.memberships.map((m, i) => (
                            <li key={i}>
                              {ROLE_LABEL[m.role]} · <span className="text-muted-foreground">{m.project_name ?? m.organization_name}</span>
                            </li>
                          ))}
                        </ul>
                      )}
                    </TableCell>
                    <TableCell>
                      <StatusBadge status={u.status} />
                    </TableCell>
                    <TableCell className="hidden text-muted-foreground lg:table-cell">{formatRelative(u.last_login_at)}</TableCell>
                    <TableCell className="text-right">
                      {!u.is_super_admin && u.id !== me.id && (
                        <>
                          <Button variant="ghost" size="icon-sm" aria-label={`Edit ${u.full_name}`} onClick={() => (setEditing(u), setOpen(true))}>
                            <Pencil />
                          </Button>
                          <ConfirmDialog
                            trigger={
                              <Button variant="ghost" size="icon-sm" aria-label={`Remove ${u.full_name}`}>
                                <Trash2 />
                              </Button>
                            }
                            title={`Remove ${u.full_name}?`}
                            description="They lose access immediately. Their past actions stay in the audit log."
                            confirmLabel="Remove"
                            destructive
                            onConfirm={() => remove(u)}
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
      <UserDialog user={editing} open={open} onOpenChange={setOpen} />
    </>
  )
}
