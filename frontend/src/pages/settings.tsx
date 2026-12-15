import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { toast } from 'sonner'
import { Loader2, Pencil, PlugZap, Plus } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { settings } from '@/api/endpoints'
import { ErrorState, Field, LoadingState, PageHeader, errorMessage } from '@/components/page'
import { SelectField, TextField, handleFormError } from '@/components/form'
import { StatusBadge } from '@/components/status-badge'
import { useAuth } from '@/auth/auth'
import type { MonitoringMailbox, MonitoringMailboxInput, MonitoringSettings } from '@/types/api'
import { COMMON_TIMEZONES, formatRelative } from '@/lib/format'

const settingsSchema = z.object({
  default_timezone: z.string().min(1),
  default_monitoring_time: z.string().regex(/^([01]\d|2[0-3]):[0-5]\d$/, 'Use HH:MM, 24-hour.'),
  connection_timeout_s: z.number().int().min(5).max(60),
  delivery_timeout_s: z.number().int().min(60).max(3600),
  max_retries: z.number().int().min(0).max(2, 'At most 2 retries (shared hosting limits).'),
  max_concurrent_connections: z.number().int().min(1).max(5, 'At most 5 on shared hosting.'),
  batch_size: z.number().int().min(1).max(50),
  history_retention_days: z.number().int().min(30).max(730),
  cron_interval_minutes: z.number(),
  last_cron_run_at: z.string().nullable(),
})

function MonitoringSettingsCard({ data, editable }: { data: MonitoringSettings; editable: boolean }) {
  const qc = useQueryClient()
  const form = useForm<MonitoringSettings>({ resolver: zodResolver(settingsSchema), values: data })
  const save = useMutation({
    mutationFn: settings.saveMonitoring,
    onSuccess: () => {
      toast.success('Settings saved')
      qc.invalidateQueries({ queryKey: ['settings'] })
    },
    onError: (err) => handleFormError(form, err),
  })
  return (
    <Card>
      <CardHeader>
        <CardTitle>Monitoring defaults</CardTitle>
        <CardDescription>
          Applied to new projects and all tests. The scheduler runs every {data.cron_interval_minutes} minutes, which is what the hosting allows; each pass handles a bounded batch.
        </CardDescription>
        <CronStatus lastRun={data.last_cron_run_at} interval={data.cron_interval_minutes} />
      </CardHeader>
      <CardContent>
        <form onSubmit={form.handleSubmit((v) => save.mutate(v))} noValidate className="space-y-4">
          <fieldset disabled={!editable} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <SelectField control={form.control} name="default_timezone" label="Default timezone" options={COMMON_TIMEZONES.map((t) => ({ value: t, label: t }))} />
            <TextField control={form.control} name="default_monitoring_time" label="Default daily time" type="time" />
            <TextField control={form.control} name="connection_timeout_s" label="Connection timeout (s)" type="number" />
            <TextField control={form.control} name="delivery_timeout_s" label="Delivery wait (s)" type="number" />
            <TextField control={form.control} name="max_retries" label="Retries for temporary errors" type="number" description="Wrong passwords are never retried." />
            <TextField control={form.control} name="max_concurrent_connections" label="Parallel connections" type="number" />
            <TextField control={form.control} name="batch_size" label="Accounts per scheduler pass" type="number" />
            <TextField control={form.control} name="history_retention_days" label="Keep history (days)" type="number" />
          </fieldset>
          {editable && (
            <div className="flex justify-end">
              <Button type="submit" disabled={save.isPending}>
                {save.isPending && <Loader2 className="animate-spin" />}
                Save settings
              </Button>
            </div>
          )}
        </form>
      </CardContent>
    </Card>
  )
}

const mailboxSchema = z.object({
  project_id: z.number().nullable(),
  email_address: z.email('Enter a valid email address.'),
  smtp: z.object({
    hostname: z.string().trim().min(3, 'Enter the server name, e.g. mail.yourdomain.com.').max(253),
    port: z.number().int(),
    encryption: z.enum(['ssl', 'starttls']),
    username: z.string().trim().min(1, 'Required.'),
    password: z.string().optional().nullable(),
  }),
  imap: z.object({
    hostname: z.string().trim().min(3, 'Enter the server name, e.g. mail.yourdomain.com.').max(253),
    port: z.number().int(),
    encryption: z.enum(['ssl', 'starttls']),
    username: z.string().trim().min(1, 'Required.'),
    password: z.string().optional().nullable(),
  }),
})

const NEW_MAILBOX: MonitoringMailboxInput = {
  project_id: null,
  email_address: '',
  smtp: { hostname: '', port: 465, encryption: 'ssl', username: '', password: '' },
  imap: { hostname: '', port: 993, encryption: 'ssl', username: '', password: '' },
}

/** Edits a mailbox, or creates the shared one when box is null. */
function MailboxDialog({ box, open, onOpenChange }: { box: MonitoringMailbox | null; open: boolean; onOpenChange: (o: boolean) => void }) {
  const qc = useQueryClient()
  const strip = ({ password_set: _ignored, ...rest }: MonitoringMailbox['smtp']) => ({ ...rest, password: '' })
  const form = useForm<MonitoringMailboxInput>({
    resolver: zodResolver(mailboxSchema),
    values: box ? { project_id: box.project_id, email_address: box.email_address, smtp: strip(box.smtp), imap: strip(box.imap) } : NEW_MAILBOX,
  })
  const save = useMutation({
    mutationFn: (v: MonitoringMailboxInput) =>
      settings.saveMailbox(box?.id ?? null, { ...v, smtp: { ...v.smtp, password: v.smtp.password || null }, imap: { ...v.imap, password: v.imap.password || null } }),
    onSuccess: () => {
      toast.success('Monitoring mailbox saved', { description: 'Run the connection test to confirm it works.' })
      qc.invalidateQueries({ queryKey: ['settings', 'mailboxes'] })
      onOpenChange(false)
    },
    onError: (err) => handleFormError(form, err),
  })
  const enc = [
    { value: 'ssl', label: 'SSL/TLS' },
    { value: 'starttls', label: 'STARTTLS' },
  ]
  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="sm:max-w-2xl">
        <form
          onSubmit={form.handleSubmit((v) => {
            // A new mailbox has no stored password to fall back on.
            const missing = box ? [] : (['smtp', 'imap'] as const).filter((k) => !v[k].password)
            missing.forEach((k) => form.setError(`${k}.password`, { message: 'Enter the mailbox password.' }))
            if (!missing.length) save.mutate(v)
          })}
          noValidate
          className="space-y-4"
        >
          <DialogHeader>
            <DialogTitle>Monitoring mailbox</DialogTitle>
            <DialogDescription>
              The mailbox that receives outgoing tests and sends incoming ones. Prefer one hosted with a different provider than the employee mailboxes.
            </DialogDescription>
          </DialogHeader>
          <TextField
            control={form.control}
            name="email_address"
            label="Email address"
            type="email"
            description="A mailbox used only by this platform: test messages are sent to it and deleted from it. Never an employee's mailbox."
          />
          <div className="grid gap-4 md:grid-cols-2">
            {(['smtp', 'imap'] as const).map((k) => (
              <div key={k} className="space-y-3 rounded-lg border p-3">
                <p className="text-sm font-medium">{k === 'smtp' ? 'SMTP (sending)' : 'IMAP (receiving)'}</p>
                <TextField control={form.control} name={`${k}.hostname`} label="Server name" />
                <div className="grid grid-cols-2 gap-3">
                  <TextField control={form.control} name={`${k}.port`} label="Port" type="number" />
                  <SelectField control={form.control} name={`${k}.encryption`} label="Encryption" options={enc} />
                </div>
                <TextField control={form.control} name={`${k}.username`} label="Username" autoComplete="off" />
                <TextField
                  control={form.control}
                  name={`${k}.password`}
                  label="Password"
                  type="password"
                  autoComplete="new-password"
                  description={box?.[k].password_set ? 'Leave empty to keep the stored password.' : 'Required.'}
                />
              </div>
            ))}
          </div>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
              Cancel
            </Button>
            <Button type="submit" disabled={save.isPending}>
              {save.isPending && <Loader2 className="animate-spin" />}
              Save
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  )
}

function MailboxCard({ box, editable }: { box: MonitoringMailbox; editable: boolean }) {
  const qc = useQueryClient()
  const [open, setOpen] = useState(false)
  const test = useMutation({
    mutationFn: () => settings.testMailbox(box.id),
    onSuccess: (b) => {
      if (b.status === 'OK') toast.success('Monitoring mailbox works', { description: 'SMTP and IMAP login succeeded.' })
      else toast.error('Monitoring mailbox test failed', { description: b.last_error ?? 'SMTP or IMAP login failed.' })
      qc.invalidateQueries({ queryKey: ['settings', 'mailboxes'] })
    },
    onError: (err) => toast.error(errorMessage(err)),
  })
  return (
    <div className="rounded-xl border p-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p className="font-medium">{box.email_address}</p>
          <p className="text-xs text-muted-foreground">{box.project_id ? `Project ${box.project_id}` : 'Shared by all projects'} · checked {formatRelative(box.last_checked_at)}</p>
        </div>
        <StatusBadge status={box.status} />
      </div>
      {box.status === 'FAILING' && box.last_error && (
        <p className="mt-2 rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive">{box.last_error}</p>
      )}
      <dl className="mt-3 grid gap-3 sm:grid-cols-2">
        <Field label="SMTP">
          {box.smtp.hostname}:{box.smtp.port} ({box.smtp.encryption === 'ssl' ? 'SSL/TLS' : 'STARTTLS'})
        </Field>
        <Field label="IMAP">
          {box.imap.hostname}:{box.imap.port} ({box.imap.encryption === 'ssl' ? 'SSL/TLS' : 'STARTTLS'})
        </Field>
      </dl>
      {editable && (
        <div className="mt-3 flex gap-2">
          <Button variant="outline" size="sm" onClick={() => setOpen(true)}>
            <Pencil /> Edit
          </Button>
          <Button variant="outline" size="sm" disabled={test.isPending} onClick={() => test.mutate()}>
            {test.isPending ? <Loader2 className="animate-spin" /> : <PlugZap />} Test connection
          </Button>
        </div>
      )}
      <MailboxDialog box={box} open={open} onOpenChange={setOpen} />
    </div>
  )
}

export function SettingsPage() {
  const { can } = useAuth()
  const editable = can('manage_settings')
  const s = useQuery({ queryKey: ['settings', 'monitoring'], queryFn: settings.monitoring })
  const boxes = useQuery({ queryKey: ['settings', 'mailboxes'], queryFn: settings.mailboxes, enabled: editable })

  return (
    <>
      <PageHeader title="Settings" description={editable ? 'Platform-wide monitoring settings.' : 'Platform-wide monitoring settings (read only).'} />
      <div className="space-y-6">
        {s.isPending ? <LoadingState rows={4} /> : s.isError ? <ErrorState error={s.error} onRetry={() => s.refetch()} /> : <MonitoringSettingsCard data={s.data} editable={editable} />}
        {editable && (
          <Card>
            <CardHeader>
              <CardTitle>Monitoring mailbox</CardTitle>
              <CardDescription>Checked before every run. If it is down, results are marked inconclusive instead of failing every account.</CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
              {boxes.isPending ? (
                <LoadingState rows={2} />
              ) : boxes.isError ? (
                <ErrorState error={boxes.error} onRetry={() => boxes.refetch()} />
              ) : (
                <>
                  {boxes.data.map((b) => (
                    <MailboxCard key={b.id} box={b} editable={editable} />
                  ))}
                  {!boxes.data.some((b) => b.project_id === null) && <AddMailbox empty={boxes.data.length === 0} />}
                </>
              )}
            </CardContent>
          </Card>
        )}
      </div>
    </>
  )
}

function AddMailbox({ empty }: { empty: boolean }) {
  const [open, setOpen] = useState(false)
  return (
    <div className="rounded-xl border border-dashed p-4">
      {empty && (
        <p className="mb-3 text-sm text-muted-foreground">
          No monitoring mailbox yet, so every test ends inconclusive. Add a mailbox that belongs to this platform: employee accounts send
          their outgoing test to it, and it sends the incoming test to them.
        </p>
      )}
      <Button size="sm" onClick={() => setOpen(true)}>
        <Plus /> Add monitoring mailbox
      </Button>
      <MailboxDialog box={null} open={open} onOpenChange={setOpen} />
    </div>
  )
}

/** Shows when cron last ran; warns when it is overdue (cron job missing or failing). */
function CronStatus({ lastRun, interval }: { lastRun: string | null; interval: number }) {
  const overdue = !lastRun || Date.now() - new Date(lastRun).getTime() > 2 * interval * 60_000 + 15 * 60_000
  return (
    <p className={overdue ? 'rounded-md bg-destructive/10 px-3 py-2 text-sm text-destructive' : 'text-sm text-muted-foreground'}>
      {lastRun ? `Last monitoring pass ${formatRelative(lastRun)}.` : 'The monitoring cron job has not run yet.'}
      {overdue && ' Tests will not run until the cron job works: check it in cPanel > Cron Jobs.'}
    </p>
  )
}
