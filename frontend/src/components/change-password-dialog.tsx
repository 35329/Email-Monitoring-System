import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Loader2 } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { auth } from '@/api/endpoints'
import { handleFormError } from '@/components/form'

const schema = z
  .object({
    current_password: z.string().min(1, 'Enter your current password.'),
    password: z.string().min(12, 'Use at least 12 characters.').max(500),
    password_confirmation: z.string(),
  })
  .refine((v) => v.password === v.password_confirmation, { path: ['password_confirmation'], error: 'The passwords do not match.' })
  .refine((v) => v.password !== v.current_password, { path: ['password'], error: 'Choose a password different from the current one.' })
type Values = z.infer<typeof schema>

const FIELDS = [
  ['current_password', 'Current password', 'current-password'],
  ['password', 'New password', 'new-password'],
  ['password_confirmation', 'Repeat new password', 'new-password'],
] as const

/** Changes the signed-in user's password. Other signed-in devices are signed out. */
export function ChangePasswordDialog({ open, onOpenChange, email }: { open: boolean; onOpenChange: (open: boolean) => void; email: string }) {
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { current_password: '', password: '', password_confirmation: '' } })
  const { errors, isSubmitting } = form.formState

  async function onSubmit(values: Values) {
    try {
      await auth.changePassword(values)
      form.reset()
      onOpenChange(false)
      toast.success('Password changed', { description: 'Other devices were signed out.' })
    } catch (err) {
      handleFormError(form, err)
    }
  }

  return (
    <Dialog
      open={open}
      onOpenChange={(o) => {
        if (!o) form.reset()
        onOpenChange(o)
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Change password</DialogTitle>
          <DialogDescription>At least 12 characters. You stay signed in here; other devices are signed out.</DialogDescription>
        </DialogHeader>
        <form id="change-password" onSubmit={form.handleSubmit(onSubmit)} noValidate className="space-y-4">
          <input type="email" value={email} autoComplete="username" readOnly hidden />
          {FIELDS.map(([name, label, autoComplete]) => (
            <div key={name} className="space-y-1.5">
              <Label htmlFor={`cp-${name}`}>{label}</Label>
              <Input id={`cp-${name}`} type="password" autoComplete={autoComplete} aria-invalid={!!errors[name]} {...form.register(name)} />
              {errors[name] && <p className="text-xs text-danger">{errors[name]?.message}</p>}
            </div>
          ))}
          {errors.root && <p className="text-sm text-danger" role="alert">{errors.root.message}</p>}
        </form>
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)}>Cancel</Button>
          <Button type="submit" form="change-password" disabled={isSubmitting}>
            {isSubmitting && <Loader2 className="animate-spin" />}
            Change password
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
