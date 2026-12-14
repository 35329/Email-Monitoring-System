import { useQuery } from '@tanstack/react-query'
import { Link, useParams } from 'react-router'
import { ArrowLeft, CircleCheck, Lightbulb, ListChecks, RotateCw, Stethoscope, Terminal, TriangleAlert } from 'lucide-react'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { diagnostics } from '@/api/endpoints'
import { EmptyState, ErrorState, Field, LoadingState, PageHeader } from '@/components/page'
import { FilterSelect, Pager, SearchInput, Toolbar, useListParams } from '@/components/list-controls'
import { StatusBadge } from '@/components/status-badge'
import type { Diagnostic, DiagnosticCategory } from '@/types/api'
import { formatDateTime, formatDuration, formatRelative, titleCase } from '@/lib/format'
import { useProjectOptions } from './projects'

const CATEGORY_LABEL: Record<DiagnosticCategory, string> = {
  HEALTHY: 'Healthy',
  AUTHENTICATION_FAILURE: 'Login rejected',
  DNS_FAILURE: 'Server name not found',
  CONNECTION_FAILURE: 'Cannot connect',
  TLS_FAILURE: 'Secure connection failed',
  SMTP_FAILURE: 'Sending server error',
  IMAP_FAILURE: 'Mailbox server error',
  DELIVERY_FAILURE: 'Delivery not confirmed',
  MAILBOX_UNAVAILABLE: 'Mailbox unavailable',
  MAILBOX_FULL: 'Mailbox full',
  CONFIGURATION_ERROR: 'Configuration error',
  TEMPORARY_PROVIDER_FAILURE: 'Temporary provider problem',
  RATE_LIMITED: 'Rate limited',
  MONITORING_INFRASTRUCTURE_FAILURE: 'Monitoring system problem',
  NOT_CONFIGURED: 'Not configured',
  UNKNOWN_ERROR: 'Unknown error',
}

export function categoryLabel(c: DiagnosticCategory) {
  return CATEGORY_LABEL[c] ?? titleCase(c)
}

const CATEGORY_OPTIONS = (Object.keys(CATEGORY_LABEL) as DiagnosticCategory[])
  .filter((c) => c !== 'HEALTHY')
  .map((c) => ({ value: c, label: CATEGORY_LABEL[c] }))
const SEVERITY_OPTIONS = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL'].map((s) => ({ value: s, label: titleCase(s) }))

/** Compact list used on the diagnostics page and the project dashboard. */
export function DiagnosticList({ items }: { items: Diagnostic[] }) {
  return (
    <ul className="divide-y">
      {items.map((d) => (
        <li key={d.id}>
          <Link to={`/diagnostics/${d.id}`} className="-mx-2 flex flex-col gap-2 rounded-lg px-2 py-3 hover:bg-muted/60 sm:flex-row sm:items-start sm:justify-between">
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-2">
                <span className="font-medium">{categoryLabel(d.category)}</span>
                <span className="text-sm text-muted-foreground">· {d.operation}</span>
              </div>
              <p className="truncate text-sm text-muted-foreground">
                {d.email_address ?? 'Monitoring system'} · {d.project_name}
              </p>
              <p className="mt-1 line-clamp-2 text-sm">{d.explanation}</p>
            </div>
            <div className="flex shrink-0 flex-wrap items-center gap-2 sm:flex-col sm:items-end">
              <StatusBadge status={d.severity} />
              <span className="text-xs text-muted-foreground">{formatRelative(d.created_at)}</span>
            </div>
          </Link>
        </li>
      ))}
    </ul>
  )
}

export function DiagnosticsPage() {
  const { params, set } = useListParams()
  const list = useQuery({ queryKey: ['diagnostics', params], queryFn: () => diagnostics.list(params) })
  const projectOptions = useProjectOptions()
  return (
    <>
      <PageHeader title="Diagnostics" description="Why tests failed, in plain English, with what to do next." />
      <Toolbar>
        <SearchInput value={params.q as string} onChange={(v) => set('q', v)} placeholder="Search address or test ID" />
        <FilterSelect label="Project" value={params.project_id as string} options={projectOptions} onChange={(v) => set('project_id', v)} />
        <FilterSelect label="Problem" value={params.category as string} options={CATEGORY_OPTIONS} onChange={(v) => set('category', v)} />
        <FilterSelect label="Severity" value={params.severity as string} options={SEVERITY_OPTIONS} onChange={(v) => set('severity', v)} />
      </Toolbar>
      {params.email_account_id && (
        <p className="mb-3 text-sm text-muted-foreground">
          Showing one account only.{' '}
          <button type="button" className="font-medium text-primary underline-offset-4 hover:underline" onClick={() => set('email_account_id', undefined)}>
            Show all
          </button>
        </p>
      )}
      {list.isPending ? (
        <LoadingState />
      ) : list.isError ? (
        <ErrorState error={list.error} onRetry={() => list.refetch()} />
      ) : list.data.data.length === 0 ? (
        <EmptyState icon={CircleCheck} title="No diagnostics" description="No failed, delayed or inconclusive tests match these filters." />
      ) : (
        <Card>
          <CardContent>
            <DiagnosticList items={list.data.data} />
          </CardContent>
        </Card>
      )}
      <Pager meta={list.data?.meta} onPage={(p) => set('page', String(p))} />
    </>
  )
}

function Section({ icon: Icon, title, children }: { icon: typeof Stethoscope; title: string; children: React.ReactNode }) {
  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase">
          <Icon className="size-4" aria-hidden /> {title}
        </CardTitle>
      </CardHeader>
      <CardContent>{children}</CardContent>
    </Card>
  )
}

export function DiagnosticDetailPage() {
  const id = Number(useParams().id)
  const q = useQuery({ queryKey: ['diagnostics', id], queryFn: () => diagnostics.get(id) })
  if (q.isPending) return <LoadingState rows={8} />
  if (q.isError) return <ErrorState error={q.error} onRetry={() => q.refetch()} />
  const d = q.data
  const t = d.technical

  return (
    <>
      <PageHeader title={categoryLabel(d.category)} description={`${d.email_address ?? 'Monitoring system'} · ${d.project_name} · ${formatDateTime(d.created_at)}`}>
        <Link to="/diagnostics" className="mb-2 inline-flex items-center gap-1 text-sm text-muted-foreground hover:text-foreground">
          <ArrowLeft className="size-4" /> Diagnostics
        </Link>
        <div className="mb-2 flex flex-wrap gap-2">
          <StatusBadge status={d.status} />
          <StatusBadge status={d.severity} prefix="Severity" />
          <StatusBadge status={d.certainty} />
        </div>
      </PageHeader>

      {d.certainty === 'INCONCLUSIVE' && (
        <p className="mb-4 rounded-xl bg-info-soft p-4 text-sm text-info" role="note">
          This result is inconclusive: the monitor could not reach a reliable conclusion. It is not counted as a failure of this mailbox.
        </p>
      )}

      <div className="grid gap-4 lg:grid-cols-2">
        <Section icon={TriangleAlert} title="What failed">
          <p className="font-medium">{d.operation}</p>
          <p className="mt-1 text-sm text-muted-foreground">
            Stage: {d.error_stage} · Protocol: {d.protocol}
          </p>
        </Section>
        <Section icon={Stethoscope} title="Why it failed">
          <p>{d.explanation}</p>
        </Section>
        <Section icon={ListChecks} title="Possible causes">
          <ul className="list-disc space-y-1 pl-5 text-sm">
            {d.possible_causes.map((c) => (
              <li key={c}>{c}</li>
            ))}
          </ul>
        </Section>
        <Section icon={Lightbulb} title="Recommended action">
          <p>{d.recommended_action}</p>
          <div className="mt-4 grid grid-cols-2 gap-4">
            <Field label="Retry">
              <span className="inline-flex items-center gap-1">
                <RotateCw className="size-3.5" aria-hidden />
                {d.retry_recommended ? 'Recommended (automatic)' : 'Not useful until fixed'}
              </span>
            </Field>
            <Field label="Confidence">{titleCase(d.confidence)}</Field>
          </div>
        </Section>
      </div>

      <div className="mt-4">
        <Section icon={Terminal} title="Technical details">
          <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="Test ID">
              <code className="text-xs">{d.test_id ?? '—'}</code>
            </Field>
            <Field label="SMTP code">{t.smtp_response_code ?? '—'}</Field>
            <Field label="Enhanced status">{t.enhanced_status_code ?? '—'}</Field>
            <Field label="Exception">{t.exception_type ?? '—'}</Field>
            <Field label="DNS">{t.dns_result ?? '—'}</Field>
            <Field label="TLS">{t.tls_result ?? '—'}</Field>
            <Field label="Duration">{formatDuration(t.duration_ms)}</Field>
            <Field label="Retries">{t.retry_count}</Field>
          </dl>
          {(t.server_response || t.imap_response) && (
            <div className="mt-4 space-y-2">
              {t.server_response && (
                <Field label="Server response (sanitized)">
                  <pre className="overflow-x-auto rounded-lg bg-muted p-3 text-xs whitespace-pre-wrap">{t.server_response}</pre>
                </Field>
              )}
              {t.imap_response && (
                <Field label="IMAP response (sanitized)">
                  <pre className="overflow-x-auto rounded-lg bg-muted p-3 text-xs whitespace-pre-wrap">{t.imap_response}</pre>
                </Field>
              )}
            </div>
          )}
          {d.email_account_id && (
            <p className="mt-4 text-sm">
              <Link to={`/email-accounts/${d.email_account_id}`} className="font-medium text-primary underline-offset-4 hover:underline">
                Open the account
              </Link>
              {d.monitoring_run_id && (
                <>
                  {' · '}
                  <Link to={`/monitoring/runs/${d.monitoring_run_id}`} className="font-medium text-primary underline-offset-4 hover:underline">
                    Open the run
                  </Link>
                </>
              )}
            </p>
          )}
        </Section>
      </div>
    </>
  )
}
