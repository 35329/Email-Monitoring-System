import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { Bell, Loader2, Settings2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Textarea } from '@/components/ui/textarea'
import { notifications } from '@/api/endpoints'
import { EmptyState, ErrorState, LoadingState, PageHeader, errorMessage } from '@/components/page'
import { FilterSelect, Pager, Toolbar, useListParams } from '@/components/list-controls'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import type { Id, Level, NotificationType, ProjectNotificationSettings } from '@/types/api'
import { formatDateTime, titleCase } from '@/lib/format'
import { useProjectOptions } from './projects'

const TYPE_LABEL: Record<NotificationType, string> = {
  ACCOUNT_FAILED: 'An account fails',
  INCOMING_FAILED: 'Incoming email stops working',
  OUTGOING_FAILED: 'Outgoing email stops working',
  CREDENTIALS_REJECTED: 'Credentials are rejected',
  PROVIDER_FAILURES: 'A provider has repeated failures',
  MONITORING_INFRASTRUCTURE: 'Monitoring itself fails',
  RECOVERED: 'An account recovers',
  DAILY_REPORT: 'Daily report',
}
const STATUS_OPTIONS = ['SENT', 'FAILED', 'PENDING', 'SUPPRESSED'].map((s) => ({ value: s, label: titleCase(s) }))
const LEVELS: Level[] = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL']
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/

function SettingsDialog({ projectId, open, onOpenChange }: { projectId: Id; open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient()
  const q = useQuery({ queryKey: ['notification-settings', projectId], queryFn: () => notifications.settings(projectId), enabled: open })
  const [draft, setDraft] = useState<ProjectNotificationSettings | null>(null)
  const [recipients, setRecipients] = useState('')
  useEffect(() => {
    if (q.data) {
      setDraft(q.data)
      setRecipients(q.data.recipients.join('\n'))
    }
  }, [q.data])
  const list = recipients.split(/[\s,;]+/).filter(Boolean)
  const invalid = list.filter((r) => !EMAIL.test(r))
  const save = useMutation({
    mutationFn: () => notifications.saveSettings({ ...draft!, recipients: list }),
    onSuccess: () => {
      toast.success('Notification settings saved')
      qc.invalidateQueries({ queryKey: ['notification-settings', projectId] })
      onOpenChange(false)
    },
    onError: (err) => toast.error(errorMessage(err)),
  })
  const toggleType = (t: NotificationType, on: boolean) =>
    setDraft((d) => d && { ...d, types: on ? [...new Set([...d.types, t])] : d.types.filter((x) => x !== t) })

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Notification settings</DialogTitle>
          <DialogDescription>One alert per incident, and one message when it recovers. Repeats are suppressed.</DialogDescription>
        </DialogHeader>
        {q.isPending || !draft ? (
          q.isError ? <ErrorState error={q.error} /> : <LoadingState rows={4} />
        ) : (
          <div className="space-y-4">
            <div className="flex items-center justify-between rounded-lg border p-3">
              <Label htmlFor="n-enabled">Send notifications</Label>
              <Switch id="n-enabled" checked={draft.enabled} onCheckedChange={(v) => setDraft({ ...draft, enabled: v })} />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="n-recipients">Recipients</Label>
              <Textarea id="n-recipients" rows={3} value={recipients} onChange={(e) => setRecipients(e.target.value)} aria-invalid={invalid.length > 0} />
              <p className={invalid.length ? 'text-xs text-danger' : 'text-xs text-muted-foreground'}>
                {invalid.length ? `Not valid: ${invalid.join(', ')}` : 'One address per line.'}
              </p>
            </div>
            <fieldset className="space-y-2">
              <legend className="text-sm font-medium">Notify when</legend>
              {(Object.keys(TYPE_LABEL) as NotificationType[])
                .filter((t) => t !== 'DAILY_REPORT')
                .map((t) => (
                  <label key={t} className="flex items-center gap-2 text-sm">
                    <Checkbox checked={draft.types.includes(t)} onCheckedChange={(v) => toggleType(t, v === true)} />
                    {TYPE_LABEL[t]}
                  </label>
                ))}
            </fieldset>
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-1.5">
                <Label htmlFor="n-severity">Minimum severity</Label>
                <Select
                  items={LEVELS.map((l) => ({ value: l, label: titleCase(l) }))}
                  value={draft.min_severity}
                  onValueChange={(v) => setDraft({ ...draft, min_severity: v as Level })}
                >
                  <SelectTrigger id="n-severity" className="w-full">
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    {LEVELS.map((l) => (
                      <SelectItem key={l} value={l}>
                        {titleCase(l)}
                      </SelectItem>
                    ))}
                  </SelectContent>
                </Select>
              </div>
              <div className="flex items-center justify-between rounded-lg border p-3 sm:mt-6">
                <Label htmlFor="n-daily">Daily report email</Label>
                <Switch id="n-daily" checked={draft.daily_report} onCheckedChange={(v) => setDraft({ ...draft, daily_report: v })} />
              </div>
            </div>
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button disabled={!draft || invalid.length > 0 || save.isPending} onClick={() => save.mutate()}>
            {save.isPending && <Loader2 className="animate-spin" />}
            Save
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export function NotificationsPage() {
  const { can } = useAuth()
  const { params, set } = useListParams()
  const list = useQuery({ queryKey: ['notifications', params], queryFn: () => notifications.list(params) })
  const projectOptions = useProjectOptions()
  const [settingsFor, setSettingsFor] = useState<string | null>(null)
  const [pick, setPick] = useState<string | null>(null)

  return (
    <>
      <PageHeader
        title="Notifications"
        description="Alerts sent to administrators, including failed sends."
        actions={
          can('edit') && (
            <div className="flex gap-2">
              <Select items={projectOptions} value={pick} onValueChange={(v) => setPick(v as string)}>
                <SelectTrigger className="w-48" aria-label="Project for settings">
                  <SelectValue placeholder="Choose project" />
                </SelectTrigger>
                <SelectContent>
                  {projectOptions.map((o) => (
                    <SelectItem key={o.value} value={o.value}>
                      {o.label}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
              <Button variant="outline" disabled={!pick} onClick={() => setSettingsFor(pick)}>
                <Settings2 /> Settings
              </Button>
            </div>
          )
        }
      />
      <Toolbar>
        <FilterSelect label="Project" value={params.project_id as string} options={projectOptions} onChange={(v) => set('project_id', v)} />
        <FilterSelect label="Status" value={params.status as string} options={STATUS_OPTIONS} onChange={(v) => set('status', v)} />
      </Toolbar>
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={Bell} title="No notifications" />
      ) : (
        <Card>
          <CardHeader className="sr-only">
            <CardTitle>Sent notifications</CardTitle>
            <CardDescription>Newest first</CardDescription>
          </CardHeader>
          <CardContent>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Notification</TableHead>
                  <TableHead className="hidden md:table-cell">Recipient</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className="hidden lg:table-cell">Created</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {list.data.data.map((n) => (
                  <TableRow key={n.id}>
                    <TableCell className="max-w-md">
                      <p className="truncate font-medium">{n.subject}</p>
                      <p className="text-xs text-muted-foreground">
                        {TYPE_LABEL[n.notification_type]}
                        {n.project_name && ` · ${n.project_name}`}
                      </p>
                    </TableCell>
                    <TableCell className="hidden md:table-cell">{n.recipient}</TableCell>
                    <TableCell>
                      <StatusBadge status={n.status} />
                      {n.error && <p className="mt-1 text-xs text-danger">{n.error}</p>}
                    </TableCell>
                    <TableCell className="hidden text-muted-foreground lg:table-cell">{formatDateTime(n.created_at)}</TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </CardContent>
        </Card>
      )}
      <Pager meta={list.data?.meta} onPage={(p) => set('page', String(p))} />
      {settingsFor && <SettingsDialog projectId={Number(settingsFor)} open={!!settingsFor} onOpenChange={(o) => !o && setSettingsFor(null)} />}
    </>
  )
}
