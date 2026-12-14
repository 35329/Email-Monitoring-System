import {
  CircleAlert,
  CircleCheck,
  CircleDashed,
  CircleHelp,
  CircleMinus,
  CircleX,
  Clock,
  Loader,
  type LucideIcon,
} from 'lucide-react'
import { cn } from '@/lib/utils'
import { titleCase } from '@/lib/format'

type Tone = 'success' | 'warning' | 'danger' | 'info' | 'neutral'

const toneClass: Record<Tone, string> = {
  success: 'bg-success-soft text-success ring-success/20',
  warning: 'bg-warning-soft text-warning ring-warning/25',
  danger: 'bg-danger-soft text-danger ring-danger/20',
  info: 'bg-info-soft text-info ring-info/20',
  neutral: 'bg-neutral-soft text-muted-foreground ring-border',
}

// Every status the API can send, with a colour, an icon and a plain-English label.
// Colour is never the only signal: each badge also has an icon and text.
const STATUS: Record<string, { tone: Tone; icon: LucideIcon; label?: string }> = {
  // overall
  HEALTHY: { tone: 'success', icon: CircleCheck },
  DEGRADED: { tone: 'warning', icon: CircleAlert },
  FAILED: { tone: 'danger', icon: CircleX },
  UNKNOWN: { tone: 'neutral', icon: CircleHelp, label: 'No results yet' },
  INCONCLUSIVE: { tone: 'info', icon: CircleDashed },
  // direction
  PASS: { tone: 'success', icon: CircleCheck, label: 'Working' },
  DELAYED: { tone: 'warning', icon: Clock },
  PENDING: { tone: 'neutral', icon: Clock },
  RUNNING: { tone: 'info', icon: Loader },
  NOT_CONFIGURED: { tone: 'neutral', icon: CircleMinus },
  // delivery
  QUEUED: { tone: 'neutral', icon: Clock },
  SMTP_CONNECTED: { tone: 'info', icon: Loader, label: 'Connected' },
  AUTHENTICATED: { tone: 'info', icon: Loader },
  SMTP_ACCEPTED: { tone: 'info', icon: Clock, label: 'Accepted by server' },
  DELIVERY_PENDING: { tone: 'info', icon: Clock, label: 'Awaiting arrival' },
  DELIVERED: { tone: 'success', icon: CircleCheck },
  BOUNCED: { tone: 'danger', icon: CircleX },
  // runs
  COMPLETED: { tone: 'success', icon: CircleCheck },
  PARTIAL: { tone: 'warning', icon: CircleAlert },
  // mailbox / notifications
  OK: { tone: 'success', icon: CircleCheck },
  FAILING: { tone: 'danger', icon: CircleX },
  UNTESTED: { tone: 'neutral', icon: CircleHelp },
  SENT: { tone: 'success', icon: CircleCheck },
  SUPPRESSED: { tone: 'neutral', icon: CircleMinus, label: 'Suppressed (duplicate)' },
  // severity
  LOW: { tone: 'neutral', icon: CircleMinus },
  MEDIUM: { tone: 'warning', icon: CircleAlert },
  HIGH: { tone: 'danger', icon: CircleAlert },
  CRITICAL: { tone: 'danger', icon: CircleX },
  // certainty
  CONFIRMED: { tone: 'danger', icon: CircleX },
  SUSPECTED: { tone: 'warning', icon: CircleAlert },
  TEMPORARY: { tone: 'warning', icon: Clock },
  // generic
  active: { tone: 'success', icon: CircleCheck, label: 'Active' },
  inactive: { tone: 'neutral', icon: CircleMinus, label: 'Inactive' },
}

export function statusLabel(status: string): string {
  return STATUS[status]?.label ?? titleCase(status)
}

export function StatusBadge({ status, className, prefix }: { status: string; className?: string; prefix?: string }) {
  const meta = STATUS[status] ?? { tone: 'neutral' as Tone, icon: CircleHelp }
  const Icon = meta.icon
  return (
    <span
      className={cn(
        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
        toneClass[meta.tone],
        className,
      )}
    >
      <Icon className="size-3.5 shrink-0" aria-hidden />
      {prefix && <span className="font-normal opacity-80">{prefix}</span>}
      {statusLabel(status)}
    </span>
  )
}

export function statusTone(status: string): Tone {
  return STATUS[status]?.tone ?? 'neutral'
}
