import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { toast } from 'sonner'
import { Link } from 'react-router'
import { FolderKanban, Loader2, Pencil, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { organizations, projects, type ProjectInput } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader } from '@/components/page'
import { FilterSelect, Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { SelectField, SwitchField, TextField, handleFormError } from '@/components/form'
import { HealthBar } from '@/components/health-bar'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import type { Project } from '@/types/api'
import { COMMON_TIMEZONES, formatRelative } from '@/lib/format'
import { STATUS_OPTIONS } from './organizations'

const schema = z.object({
  organization_id: z.number({ error: 'Choose an organization.' }).int().positive('Choose an organization.'),
  name: z.string().trim().min(2, 'At least 2 characters.').max(150),
  description: z.string().trim().max(500).nullable(),
  timezone: z.string().min(1, 'Choose a timezone.'),
  monitoring_enabled: z.boolean(),
  monitoring_time: z.string().regex(/^([01]\d|2[0-3]):[0-5]\d$/, 'Use HH:MM, 24-hour.'),
  status: z.enum(['active', 'inactive']),
})

export function useOrganizationOptions() {
  const q = useQuery({ queryKey: ['organizations', { per_page: 100 }], queryFn: () => organizations.list({ per_page: 100, sort: 'name' }) })
  return (q.data?.data ?? []).map((o) => ({ value: String(o.id), label: o.name }))
}

export function useProjectOptions() {
  const q = useQuery({ queryKey: ['projects', { per_page: 100 }], queryFn: () => projects.list({ per_page: 100, sort: 'name' }) })
  return (q.data?.data ?? []).map((p) => ({ value: String(p.id), label: p.name }))
}

export function ProjectDialog({ project, open, onOpenChange }: { project: Project | null; open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient()
  const orgOptions = useOrganizationOptions()
  const form = useForm<ProjectInput>({
    resolver: zodResolver(schema),
    values: {
      organization_id: project?.organization_id ?? 0,
      name: project?.name ?? '',
      description: project?.description ?? '',
      timezone: project?.timezone ?? 'Asia/Karachi',
      monitoring_enabled: project?.monitoring_enabled ?? true,
      monitoring_time: project?.monitoring_time ?? '09:00',
      status: project?.status ?? 'active',
    },
  })
  const save = useMutation({
    mutationFn: (input: ProjectInput) => (project ? projects.update(project.id, input) : projects.create(input)),
    onSuccess: () => {
      toast.success(project ? 'Project updated' : 'Project created')
      qc.invalidateQueries({ queryKey: ['projects'] })
      qc.invalidateQueries({ queryKey: ['dashboard'] })
      onOpenChange(false)
    },
    onError: (err) => handleFormError(form, err),
  })
  const tzOptions = COMMON_TIMEZONES.map((t) => ({ value: t, label: t }))
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg">
        <form onSubmit={form.handleSubmit((v) => save.mutate({ ...v, description: v.description || null }))} noValidate className="space-y-4">
          <DialogHeader>
            <DialogTitle>{project ? 'Edit project' : 'New project'}</DialogTitle>
            <DialogDescription>Each project has its own schedule, accounts and notification settings.</DialogDescription>
          </DialogHeader>
          <SelectField control={form.control} name="organization_id" label="Organization" options={orgOptions} numeric />
          <TextField control={form.control} name="name" label="Project name" />
          <TextField control={form.control} name="description" label="Description" multiline />
          <div className="grid gap-4 sm:grid-cols-2">
            <SelectField control={form.control} name="timezone" label="Timezone" options={tzOptions} />
            <TextField control={form.control} name="monitoring_time" label="Daily check time" type="time" description="In the project's timezone." />
          </div>
          <SwitchField control={form.control} name="monitoring_enabled" label="Daily monitoring" description="Run the automatic daily test for all active accounts." />
          <SelectField control={form.control} name="status" label="Status" options={STATUS_OPTIONS} />
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending && <Loader2 className="animate-spin" />}
              {project ? 'Save changes' : 'Create'}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

export function ProjectsPage() {
  const { can } = useAuth()
  const { params, set } = useListParams({ sort: '-created_at' })
  const list = useQuery({ queryKey: ['projects', params], queryFn: () => projects.list(params) })
  const orgOptions = useOrganizationOptions()
  const [editing, setEditing] = useState<Project | null>(null)
  const [open, setOpen] = useState(false)

  return (
    <>
      <PageHeader
        title="Projects"
        description="Teams or sites whose mailboxes are monitored together."
        actions={
          can('edit') && (
            <Button onClick={() => (setEditing(null), setOpen(true))}>
              <Plus /> New project
            </Button>
          )
        }
      />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search projects" />
        <FilterSelect label="Organization" value={params.organization_id as string} options={orgOptions} onChange={(v) => set('organization_id', v)} />
        <FilterSelect label="Status" value={params.status as string} options={STATUS_OPTIONS} onChange={(v) => set('status', v)} />
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={FolderKanban} title="No projects" description={params.q ? 'Nothing matches your search.' : 'Create a project to add employees and mailboxes.'} />
      ) : (
        <Card>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Project</TableHead>
                  <TableHead className="hidden md:table-cell">Organization</TableHead>
                  <TableHead className="hidden lg:table-cell">Schedule</TableHead>
                  <TableHead className="text-right">Accounts</TableHead>
                  <TableHead className="w-1/4">Health</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className="w-12" />
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.data.data.map((p) => (
                  <TableRow key={p.id}>
                    <TableCell>
                      <Link to={`/projects/${p.id}`} className="font-medium text-primary underline-offset-4 hover:underline">
                        {p.name}
                      </Link>
                      <p className="text-xs text-muted-foreground">Last run {formatRelative(p.last_run_at)}</p>
                    </TableCell>
                    <TableCell className="hidden md:table-cell">{p.organization_name}</TableCell>
                    <TableCell className="hidden text-muted-foreground lg:table-cell">
                      {p.monitoring_enabled ? `Daily ${p.monitoring_time}` : 'Off'}
                      <p className="text-xs">{p.timezone}</p>
                    </TableCell>
                    <TableCell className="text-right tabular-nums">{p.email_account_count}</TableCell>
                    <TableCell>
                      <HealthBar health={p.health} />
                    </TableCell>
                    <TableCell>
                      <StatusBadge status={p.status} />
                    </TableCell>
                    <TableCell>
                      {can('edit', p.id, p.organization_id) && (
                        <Button variant="ghost" size="icon-sm" aria-label={`Edit ${p.name}`} onClick={() => (setEditing(p), setOpen(true))}>
                          <Pencil />
                        </Button>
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
      <ProjectDialog project={editing} open={open} onOpenChange={setOpen} />
    </>
  )
}
