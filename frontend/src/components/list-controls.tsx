import { useEffect, useState, type ReactNode } from 'react'
import { useSearchParams } from 'react-router'
import { ChevronLeft, ChevronRight, Search } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import type { ListParams } from '@/types/api'

/**
 * List state (page, search, filters) lives in the URL so filtered views can be shared and
 * survive a reload. Returns the params to send to the API and setters.
 */
export function useListParams(defaults: ListParams = {}) {
  const [search, setSearch] = useSearchParams()
  const params: ListParams = { per_page: 25, ...defaults }
  for (const [key, value] of search.entries()) params[key] = value
  params.page = Number(search.get('page') ?? 1)

  function set(key: string, value: string | undefined) {
    setSearch(
      (prev) => {
        const next = new URLSearchParams(prev)
        if (value === undefined || value === '' || value === 'all') next.delete(key)
        else next.set(key, value)
        if (key !== 'page') next.delete('page')
        return next
      },
      { replace: true },
    )
  }
  return { params, set }
}

export function SearchInput({ value, onChange, placeholder = 'Search…' }: { value?: string; onChange: (v: string) => void; placeholder?: string }) {
  const [text, setText] = useState(value ?? '')
  useEffect(() => setText(value ?? ''), [value])
  useEffect(() => {
    if (text === (value ?? '')) return
    const t = setTimeout(() => onChange(text), 300)
    return () => clearTimeout(t)
  }, [text, value, onChange])
  return (
    <div className="relative w-full sm:w-72">
      <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden />
      <Input
        type="search"
        value={text}
        onChange={(e) => setText(e.target.value)}
        placeholder={placeholder}
        aria-label={placeholder}
        className="pl-8"
      />
    </div>
  )
}

export interface Option {
  value: string
  label: string
}

export function FilterSelect({
  label,
  value,
  options,
  onChange,
  allLabel = 'All',
}: {
  label: string
  value?: string
  options: Option[]
  onChange: (v: string) => void
  allLabel?: string
}) {
  const items = [{ value: 'all', label: `${label}: ${allLabel}` }, ...options.map((o) => ({ ...o, label: `${label}: ${o.label}` }))]
  return (
    <Select items={items} value={value ?? 'all'} onValueChange={(v) => onChange(String(v))}>
      <SelectTrigger aria-label={label} className="w-full min-w-36 sm:w-auto">
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {items.map((o) => (
          <SelectItem key={o.value} value={o.value}>
            {o.label}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}

export function Toolbar({ children }: { children: ReactNode }) {
  return <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center">{children}</div>
}

export function Pager({ meta, onPage }: { meta?: { page: number; per_page: number; total: number }; onPage: (page: number) => void }) {
  if (!meta || meta.total <= meta.per_page) {
    return meta ? <p className="mt-3 text-xs text-muted-foreground">{meta.total} total</p> : null
  }
  const pages = Math.ceil(meta.total / meta.per_page)
  const first = (meta.page - 1) * meta.per_page + 1
  const last = Math.min(meta.page * meta.per_page, meta.total)
  return (
    <nav className="mt-3 flex items-center justify-between gap-2 text-sm" aria-label="Pagination">
      <p className="text-muted-foreground">
        {first}–{last} of {meta.total}
      </p>
      <div className="flex items-center gap-1">
        <Button variant="outline" size="sm" disabled={meta.page <= 1} onClick={() => onPage(meta.page - 1)}>
          <ChevronLeft /> Previous
        </Button>
        <span className="px-2 text-muted-foreground">
          {meta.page} / {pages}
        </span>
        <Button variant="outline" size="sm" disabled={meta.page >= pages} onClick={() => onPage(meta.page + 1)}>
          Next <ChevronRight />
        </Button>
      </div>
    </nav>
  )
}
