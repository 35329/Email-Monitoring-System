import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { useNavigate, useSearchParams, Link } from 'react-router'
import { useQueryClient } from '@tanstack/react-query'
import { Loader2, MailCheck } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { auth } from '@/api/endpoints'
import { DEMO_MODE } from '@/api/client'
import { errorMessage } from '@/components/page'
import { meQueryKey } from '@/auth/auth'

const schema = z.object({
  email: z.email('Enter a valid email address.'),
  password: z.string().min(1, 'Enter your password.'),
})
type Values = z.infer<typeof schema>

/** Only same-app paths are accepted as a post-login target (no open redirect). */
function safeNext(next: string | null) {
  return next && next.startsWith('/') && !next.startsWith('//') ? next : '/'
}

export function LoginPage() {
  const navigate = useNavigate()
  const [search] = useSearchParams()
  const qc = useQueryClient()
  const [error, setError] = useState<string | null>(null)
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { email: '', password: '' } })

  async function onSubmit(values: Values) {
    setError(null)
    try {
      const user = await auth.login(values.email, values.password)
      qc.setQueryData(meQueryKey(), user)
      navigate(safeNext(search.get('next')), { replace: true })
    } catch (err) {
      setError(errorMessage(err))
    }
  }

  const { errors, isSubmitting } = form.formState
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
            <CardTitle>Sign in</CardTitle>
            <CardDescription>Administrator access to mailbox monitoring.</CardDescription>
          </CardHeader>
          <CardContent>
            <form onSubmit={form.handleSubmit(onSubmit)} noValidate className="space-y-4">
              <div className="space-y-1.5">
                <Label htmlFor="email">Email</Label>
                <Input id="email" type="email" autoComplete="username" aria-invalid={!!errors.email} {...form.register('email')} />
                {errors.email && <p className="text-xs text-danger">{errors.email.message}</p>}
              </div>
              <div className="space-y-1.5">
                <div className="flex items-center justify-between">
                  <Label htmlFor="password">Password</Label>
                  <Link to="/forgot-password" className="text-xs font-medium text-primary hover:underline">
                    Forgot password?
                  </Link>
                </div>
                <Input id="password" type="password" autoComplete="current-password" aria-invalid={!!errors.password} {...form.register('password')} />
                {errors.password && <p className="text-xs text-danger">{errors.password.message}</p>}
              </div>
              {error && (
                <p className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger" role="alert">
                  {error}
                </p>
              )}
              <Button type="submit" className="w-full" size="lg" disabled={isSubmitting}>
                {isSubmitting && <Loader2 className="animate-spin" />}
                Sign in
              </Button>
            </form>
            {DEMO_MODE && (
              <p className="mt-4 rounded-lg bg-warning-soft px-3 py-2 text-xs text-warning">
                Demo mode: any email and a password of 8+ characters signs you in. Data is synthetic.
              </p>
            )}
          </CardContent>
        </Card>
      </div>
    </div>
  )
}
