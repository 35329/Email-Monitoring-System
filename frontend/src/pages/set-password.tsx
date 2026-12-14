import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { Loader2, MailCheck } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { auth } from '@/api/endpoints'
import { errorMessage } from '@/components/page'

const schema = z
  .object({
    password: z.string().min(12, 'Use at least 12 characters.').max(500),
    confirm: z.string(),
  })
  .refine((v) => v.password === v.confirm, { path: ['confirm'], error: 'The passwords do not match.' })
type Values = z.infer<typeof schema>

/** Opened from an invitation or password reset email: /set-password?token=...&email=...[&reset=1] */
export function SetPasswordPage() {
  const navigate = useNavigate()
  const [search] = useSearchParams()
  const token = search.get('token') ?? ''
  const email = search.get('email') ?? ''
  const isReset = search.get('reset') === '1'
  const [error, setError] = useState<string | null>(null)
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { password: '', confirm: '' } })

  async function onSubmit(values: Values) {
    setError(null)
    try {
      await auth.setPassword({ email, token, password: values.password, password_confirmation: values.confirm })
      form.reset() // the password leaves memory as soon as it is sent
      toast.success('Password set', { description: 'Sign in with your new password.' })
      navigate('/login', { replace: true })
    } catch (err) {
      setError(errorMessage(err))
    }
  }

  const { errors, isSubmitting } = form.formState
  const linkBroken = !token || !email
  return (
    <div className="flex min-h-svh items-center justify-center bg-muted/40 p-4">
      <div className="w-full max-w-sm">
        <div className="mb-6 flex items-center justify-center gap-2">
          <div className="flex size-9 items-center justify-center rounded-lg bg-primary text-primary-foreground">
            <MailCheck className="size-5" aria-hidden />
          </div>
          <span className="text-lg font-semibold">Email Health Monitor</span>
        </div>
        <Card>
          <CardHeader>
            <CardTitle>{isReset ? 'Choose a new password' : 'Set your password'}</CardTitle>
            <CardDescription>{linkBroken ? 'This link is incomplete.' : `For ${email}`}</CardDescription>
          </CardHeader>
          <CardContent>
            {linkBroken ? (
              <p className="text-sm text-muted-foreground">
                Open the link from your email again, or{' '}
                <Link to="/forgot-password" className="font-medium text-primary hover:underline">request a new one</Link>.{' '}
                <Link to="/login" className="font-medium text-primary hover:underline">Back to sign in</Link>
              </p>
            ) : (
              <form onSubmit={form.handleSubmit(onSubmit)} noValidate className="space-y-4">
                {/* Lets password managers save the new password for the right account. */}
                <input type="email" value={email} autoComplete="username" readOnly hidden />
                <div className="space-y-1.5">
                  <Label htmlFor="password">New password</Label>
                  <Input id="password" type="password" autoComplete="new-password" aria-invalid={!!errors.password} {...form.register('password')} />
                  {errors.password && <p className="text-xs text-danger">{errors.password.message}</p>}
                </div>
                <div className="space-y-1.5">
                  <Label htmlFor="confirm">Repeat password</Label>
                  <Input id="confirm" type="password" autoComplete="new-password" aria-invalid={!!errors.confirm} {...form.register('confirm')} />
                  {errors.confirm && <p className="text-xs text-danger">{errors.confirm.message}</p>}
                </div>
                {error && (
                  <p className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger" role="alert">
                    {error}
                  </p>
                )}
                <Button type="submit" className="w-full" size="lg" disabled={isSubmitting}>
                  {isSubmitting && <Loader2 className="animate-spin" />}
                  Set password
                </Button>
              </form>
            )}
          </CardContent>
        </Card>
      </div>
    </div>
  )
}
