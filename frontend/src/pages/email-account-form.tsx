import { useEffect, useRef } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useNavigate, useParams, useSearchParams } from 'react-router'
import { useForm, useWatch } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { toast } from 'sonner'
import { ArrowLeft, Info, Loader2, ShieldCheck } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { emailAccounts, employees } from '@/api/endpoints'
import { ErrorState, LoadingState, PageHeader } from '@/components/page'
import { SelectField, SwitchField, TextField, handleFormError } from '@/components/form'
import type { EmailAccount, EmailAccountInput, Provider, ProviderPreset } from '@/types/api'
import { useProjectOptions } from './projects'

// Hostname: letters, digits, hyphens and dots, at least one dot. No IPs, no localhost, no
// ports or schemes. The backend repeats this check and also refuses private addresses (SSRF).
const hostname = z
  .string()
  .trim()
  .toLowerCase()
  .min(1, 'Required.')
  .max(253)
  .regex(/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/, 'Enter a server name such as mail.example.com (no http://, no port).')

const ALLOWED_PORTS = { smtp: [465, 587], imap: [993] }

function serverSchema(kind: 'smtp' | 'imap', isNew: boolean) {
  return z
    .object({
      hostname,
      port: z.number({ error: 'Required.' }).int(),
      encryption: z.enum(['ssl', 'starttls']),
      username: z.string().trim().min(1, 'Required.').max(254),
      password: z.string().max(512).optional().nullable(),
    })
    .superRefine((v, ctx) => {
      if (!ALLOWED_PORTS[kind].includes(v.port)) {
        ctx.addIssue({ code: 'custom', path: ['port'], message: `Allowed ports: ${ALLOWED_PORTS[kind].join(', ')}.` })
      }
      if (kind === 'imap' && v.encryption !== 'ssl') ctx.addIssue({ code: 'custom', path: ['encryption'], message: 'IMAP on 993 uses SSL/TLS.' })
      if (kind === 'smtp' && v.port === 465 && v.encryption !== 'ssl') ctx.addIssue({ code: 'custom', path: ['encryption'], message: 'Port 465 uses SSL/TLS.' })
      if (kind === 'smtp' && v.port === 587 && v.encryption !== 'starttls') ctx.addIssue({ code: 'custom', path: ['encryption'], message: 'Port 587 uses STARTTLS.' })
      if (isNew && !v.password) ctx.addIssue({ code: 'custom', path: ['password'], message: 'Required for a new account.' })
    })
}

function makeSchema(isNew: boolean) {
  return z.object({
    project_id: z.number().int().positive('Choose a project.'),
    employee_id: z.number().int().positive('Choose an employee.'),
    email_address: z.email('Enter a valid email address.').max(254),
    provider: z.enum(['hostinger', 'hostgator', 'custom']),
    provider_label: z.string().trim().max(100).nullable().optional(),
    smtp: serverSchema('smtp', isNew),
    imap: serverSchema('imap', isNew),
    connection_timeout_s: z.number().int().min(5, 'At least 5 seconds.').max(60, 'At most 60 seconds.'),
    delivery_timeout_s: z.number().int().min(60, 'At least 60 seconds.').max(3600, 'At most 1 hour.'),
    is_active: z.boolean(),
    save_sent_copy: z.boolean(),
  })
}

const ENCRYPTION_OPTIONS = [
  { value: 'ssl', label: 'SSL/TLS' },
  { value: 'starttls', label: 'STARTTLS' },
]
const PROVIDER_OPTIONS = [
  { value: 'hostinger', label: 'Hostinger Email' },
  { value: 'hostgator', label: 'HostGator (cPanel) Email' },
  { value: 'custom', label: 'Custom SMTP / IMAP' },
]

function emptyValues(projectId: number): EmailAccountInput {
  return {
    project_id: projectId,
    employee_id: 0,
    email_address: '',
    provider: 'hostinger',
    provider_label: null,
    smtp: { hostname: 'smtp.hostinger.com', port: 465, encryption: 'ssl', username: '', password: '' },
    imap: { hostname: 'imap.hostinger.com', port: 993, encryption: 'ssl', username: '', password: '' },
    connection_timeout_s: 20,
    delivery_timeout_s: 300,
    is_active: true,
    save_sent_copy: false,
  }
}

function fromAccount(a: EmailAccount): EmailAccountInput {
  const strip = ({ password_set: _ignored, ...rest }: EmailAccount['smtp']) => ({ ...rest, password: '' })
  return {
    project_id: a.project_id,
    employee_id: a.employee_id,
    email_address: a.email_address,
    provider: a.provider,
    provider_label: a.provider_label,
    smtp: strip(a.smtp),
    imap: strip(a.imap),
    connection_timeout_s: a.connection_timeout_s,
    delivery_timeout_s: a.delivery_timeout_s,
    is_active: a.is_active,
    save_sent_copy: a.save_sent_copy,
  }
}

function AccountForm({ account, presets, initialProjectId }: { account: EmailAccount | null; presets: ProviderPreset[]; initialProjectId: number }) {
  const navigate = useNavigate()
  const qc = useQueryClient()
  const isNew = !account
  const form = useForm<EmailAccountInput>({
    resolver: zodResolver(makeSchema(isNew)) as never,
    defaultValues: account ? fromAccount(account) : emptyValues(initialProjectId),
  })
  const projectOptions = useProjectOptions()
  const [projectId, provider, address] = useWatch({ control: form.control, name: ['project_id', 'provider', 'email_address'] })
  const staff = useQuery({
    queryKey: ['employees', { project_id: projectId, per_page: 100 }],
    queryFn: () => employees.list({ project_id: projectId, per_page: 100, status: 'active' }),
    enabled: projectId > 0,
  })
  const employeeOptions = (staff.data?.data ?? []).map((e) => ({ value: String(e.id), label: e.full_name }))
  const preset = presets.find((p) => p.provider === provider)

  // When the provider changes on a new account, apply its defaults. Hostnames are only filled
  // in when the provider has a single published one (Hostinger); never guessed.
  function applyPreset(next: Provider) {
    const p = presets.find((x) => x.provider === next)
    if (!p) return
    form.setValue('smtp.hostname', p.smtp_hostname ?? '')
    form.setValue('smtp.port', p.smtp_port)
    form.setValue('smtp.encryption', p.smtp_encryption)
    form.setValue('imap.hostname', p.imap_hostname ?? '')
    form.setValue('imap.port', p.imap_port)
    form.setValue('imap.encryption', p.imap_encryption)
  }

  // New account: switching provider applies that provider's ports, encryption and (where it
  // has a single published one) hostnames. Editing never overwrites saved settings.
  const lastProvider = useRef(provider)
  useEffect(() => {
    if (!isNew || provider === lastProvider.current) return
    lastProvider.current = provider
    applyPreset(provider)
  })

  // Usernames default to the address but can differ, so only fill them while empty.
  useEffect(() => {
    if (!isNew || !address) return
    for (const key of ['smtp.username', 'imap.username'] as const) {
      if (!form.getFieldState(key).isDirty) form.setValue(key, address)
    }
  }, [address, isNew, form])

  const save = useMutation({
    mutationFn: (input: EmailAccountInput) => {
      const clean: EmailAccountInput = {
        ...input,
        smtp: { ...input.smtp, password: input.smtp.password || null },
        imap: { ...input.imap, password: input.imap.password || null },
      }
      return account ? emailAccounts.update(account.id, clean) : emailAccounts.create(clean)
    },
    onSuccess: (saved) => {
      // passwords are cleared from memory as soon as the request is done
      form.setValue('smtp.password', '')
      form.setValue('imap.password', '')
      toast.success(account ? 'Account updated' : 'Account added', { description: 'Run a complete test to check the new settings.' })
      qc.invalidateQueries({ queryKey: ['email-accounts'] })
      navigate(`/email-accounts/${saved.id}`)
    },
    onError: (err) => handleFormError(form, err),
  })

  const passwordHint = (set?: boolean) => (isNew ? undefined : set ? 'Leave empty to keep the stored password.' : 'No password stored yet.')

  return (
    <form onSubmit={form.handleSubmit((v) => save.mutate(v))} noValidate className="space-y-6">
      <Card>
        <CardHeader>
          <CardTitle>Mailbox</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-4 md:grid-cols-2">
          <SelectField
            control={form.control}
            name="project_id"
            label="Project"
            options={projectOptions}
            numeric
          />
          <SelectField
            control={form.control}
            name="employee_id"
            label="Employee"
            options={employeeOptions}
            numeric
            placeholder={projectId ? (staff.isPending ? 'Loading…' : employeeOptions.length ? 'Select…' : 'No active employees in this project') : 'Choose a project first'}
          />
          <TextField control={form.control} name="email_address" label="Email address" type="email" autoComplete="off" className="md:col-span-2" />
          <SelectField control={form.control} name="provider" label="Provider" options={PROVIDER_OPTIONS} />
          {provider === 'custom' && <TextField control={form.control} name="provider_label" label="Provider name" placeholder="e.g. Company mail server" />}
          {preset && (
            <p className="flex gap-2 rounded-lg bg-info-soft p-3 text-sm text-info md:col-span-2">
              <Info className="mt-0.5 size-4 shrink-0" aria-hidden /> {preset.note}
            </p>
          )}
        </CardContent>
      </Card>

      <div className="grid gap-6 lg:grid-cols-2">
        {(['smtp', 'imap'] as const).map((kind) => (
          <Card key={kind}>
            <CardHeader>
              <CardTitle>{kind === 'smtp' ? 'Sending server (SMTP)' : 'Receiving server (IMAP)'}</CardTitle>
              <CardDescription>{kind === 'smtp' ? 'Used to send the outgoing test.' : 'Used to find the incoming test message. Nothing else in the mailbox is read or changed.'}</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
              <TextField control={form.control} name={`${kind}.hostname`} label="Server name" className="sm:col-span-2" placeholder={kind === 'smtp' ? 'smtp.example.com' : 'imap.example.com'} />
              <SelectField
                control={form.control}
                name={`${kind}.port`}
                label="Port"
                options={ALLOWED_PORTS[kind].map((p) => ({ value: String(p), label: String(p) }))}
                numeric
              />
              <SelectField control={form.control} name={`${kind}.encryption`} label="Encryption" options={ENCRYPTION_OPTIONS} />
              <TextField control={form.control} name={`${kind}.username`} label="Username" autoComplete="off" className="sm:col-span-2" />
              <TextField
                control={form.control}
                name={`${kind}.password`}
                label="Password"
                type="password"
                autoComplete="new-password"
                className="sm:col-span-2"
                description={passwordHint(account?.[kind].password_set)}
              />
            </CardContent>
          </Card>
        ))}
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Test settings</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-4 md:grid-cols-3">
          <TextField control={form.control} name="connection_timeout_s" label="Connection timeout (seconds)" type="number" />
          <TextField control={form.control} name="delivery_timeout_s" label="Delivery wait (seconds)" type="number" description="How long to wait for the test message to arrive before it counts as delayed." />
          <SwitchField control={form.control} name="is_active" label="Monitor this account" />
          <SwitchField
            control={form.control}
            name="save_sent_copy"
            label="Save outgoing tests in Sent"
            description="Adds a copy of each outgoing test email to this mailbox's Sent folder, marked as read, so you can see it there. Off by default: otherwise nothing in this mailbox is ever changed."
            className="md:col-span-3"
          />
        </CardContent>
      </Card>

      <p className="flex items-start gap-2 text-sm text-muted-foreground">
        <ShieldCheck className="mt-0.5 size-4 shrink-0 text-success" aria-hidden />
        Passwords are sent once over HTTPS, stored encrypted on the server, and never shown again. TLS certificates are always verified; there is no plaintext fallback.
      </p>

      <div className="flex justify-end gap-2">
        <Button type="button" variant="outline" onClick={() => navigate(-1)}>
          Cancel
        </Button>
        <Button type="submit" disabled={save.isPending}>
          {save.isPending && <Loader2 className="animate-spin" />}
          {isNew ? 'Add account' : 'Save changes'}
        </Button>
      </div>
    </form>
  )
}

export function EmailAccountFormPage() {
  const { id } = useParams()
  const [search] = useSearchParams()
  const isNew = !id
  const account = useQuery({ queryKey: ['email-accounts', Number(id)], queryFn: () => emailAccounts.get(Number(id)), enabled: !isNew })
  const presets = useQuery({ queryKey: ['provider-presets'], queryFn: emailAccounts.presets, staleTime: Infinity })

  const loading = presets.isPending || (!isNew && account.isPending)
  const error = presets.error ?? (isNew ? null : account.error)
  return (
    <>
      <PageHeader title={isNew ? 'Add email account' : 'Edit email account'} description={isNew ? 'Add an employee mailbox to monitoring.' : account.data?.email_address}>
        <Link to={isNew ? '/email-accounts' : `/email-accounts/${id}`} className="mb-2 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
          <ArrowLeft className="size-4" /> Back
        </Link>
      </PageHeader>
      {loading ? (
        <LoadingState rows={8} />
      ) : error ? (
        <ErrorState error={error} />
      ) : (
        <AccountForm account={account.data ?? null} presets={presets.data!} initialProjectId={Number(search.get('project_id') ?? 0)} />
      )}
    </>
  )
}
