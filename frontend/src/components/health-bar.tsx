import type { HealthCounts } from '@/types/api'

const SEGMENTS: { key: keyof HealthCounts; label: string; className: string }[] = [
  { key: 'healthy', label: 'healthy', className: 'bg-success' },
  { key: 'degraded', label: 'degraded', className: 'bg-chart-2' },
  { key: 'failed', label: 'failed', className: 'bg-danger' },
  { key: 'inconclusive', label: 'inconclusive', className: 'bg-info' },
  { key: 'unknown', label: 'not tested', className: 'bg-muted-foreground/30' },
]

/** Stacked bar of account health with a text equivalent for screen readers. */
export function HealthBar({ health }: { health: HealthCounts }) {
  const total = SEGMENTS.reduce((n, s) => n + health[s.key], 0)
  const text = SEGMENTS.filter((s) => health[s.key]).map((s) => `${health[s.key]} ${s.label}`).join(', ')
  if (!total) return <span className="text-xs text-muted-foreground">No accounts</span>
  return (
    <div>
      <div className="flex h-2 overflow-hidden rounded-full bg-muted" aria-hidden>
        {SEGMENTS.map((s) =>
          health[s.key] ? <div key={s.key} className={s.className} style={{ width: `${(health[s.key] / total) * 100}%` }} /> : null,
        )}
      </div>
      <p className="mt-1 text-xs text-muted-foreground">{text}</p>
    </div>
  )
}
