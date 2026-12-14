import type { ReactNode } from 'react'
import { Controller, type Control, type FieldPath, type FieldValues, type UseFormReturn } from 'react-hook-form'
import { toast } from 'sonner'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { Textarea } from '@/components/ui/textarea'
import { ApiError } from '@/api/client'
import { errorMessage } from '@/components/page'
import { cn } from '@/lib/utils'

/** Puts 422 field errors from the API onto the matching inputs; anything else becomes a toast. */
export function handleFormError<T extends FieldValues>(form: UseFormReturn<T>, err: unknown) {
  if (err instanceof ApiError && err.status === 422 && Object.keys(err.fields).length) {
    for (const [field, messages] of Object.entries(err.fields)) {
      form.setError(field as FieldPath<T>, { type: 'server', message: messages[0] })
    }
    toast.error(err.message)
    return
  }
  toast.error(errorMessage(err))
}

interface BaseProps<T extends FieldValues> {
  control: Control<T>
  name: FieldPath<T>
  label: string
  description?: ReactNode
  className?: string
}

function FieldShell({ id, label, description, error, children, className }: { id: string; label: string; description?: ReactNode; error?: string; children: ReactNode; className?: string }) {
  return (
    <div className={cn('space-y-1.5', className)}>
      <Label htmlFor={id}>{label}</Label>
      {children}
      {description && !error && <p className="text-xs text-muted-foreground">{description}</p>}
      {error && (
        <p id={`${id}-error`} className="text-xs text-danger">
          {error}
        </p>
      )}
    </div>
  )
}

export function TextField<T extends FieldValues>({
  control,
  name,
  label,
  description,
  className,
  type = 'text',
  placeholder,
  autoComplete,
  multiline,
}: BaseProps<T> & { type?: string; placeholder?: string; autoComplete?: string; multiline?: boolean }) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => {
        const id = `f-${name}`
        const common = {
          id,
          'aria-invalid': !!fieldState.error,
          'aria-describedby': fieldState.error ? `${id}-error` : undefined,
          placeholder,
        }
        return (
          <FieldShell id={id} label={label} description={description} error={fieldState.error?.message} className={className}>
            {multiline ? (
              <Textarea {...common} {...field} value={field.value ?? ''} rows={3} />
            ) : (
              <Input
                {...common}
                type={type}
                autoComplete={autoComplete}
                name={field.name}
                ref={field.ref}
                onBlur={field.onBlur}
                value={field.value ?? ''}
                onChange={(e) => field.onChange(type === 'number' ? (e.target.value === '' ? '' : Number(e.target.value)) : e.target.value)}
              />
            )}
          </FieldShell>
        )
      }}
    />
  )
}

export function SelectField<T extends FieldValues>({
  control,
  name,
  label,
  description,
  className,
  options,
  placeholder = 'Select…',
  numeric,
}: BaseProps<T> & { options: { value: string; label: string }[]; placeholder?: string; numeric?: boolean }) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field, fieldState }) => {
        const id = `f-${name}`
        return (
          <FieldShell id={id} label={label} description={description} error={fieldState.error?.message} className={className}>
            <Select
              items={options}
              value={field.value === undefined || field.value === null || field.value === 0 ? null : String(field.value)}
              onValueChange={(v) => field.onChange(numeric ? Number(v) : v)}
            >
              <SelectTrigger id={id} className="w-full" aria-invalid={!!fieldState.error} onBlur={field.onBlur}>
                <SelectValue placeholder={placeholder} />
              </SelectTrigger>
              <SelectContent>
                {options.map((o) => (
                  <SelectItem key={o.value} value={o.value}>
                    {o.label}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </FieldShell>
        )
      }}
    />
  )
}

export function SwitchField<T extends FieldValues>({ control, name, label, description, className }: BaseProps<T>) {
  return (
    <Controller
      control={control}
      name={name}
      render={({ field }) => {
        const id = `f-${name}`
        return (
          <div className={cn('flex items-start justify-between gap-4 rounded-lg border p-3', className)}>
            <div>
              <Label htmlFor={id}>{label}</Label>
              {description && <p className="mt-0.5 text-xs text-muted-foreground">{description}</p>}
            </div>
            <Switch id={id} checked={!!field.value} onCheckedChange={field.onChange} />
          </div>
        )
      }}
    />
  )
}
