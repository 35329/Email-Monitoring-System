import { useState } from 'react'
import { useForm } from 'react-hook-form'
import { zodResolver } from '@hookform/resolvers/zod'
import { z } from 'zod'
import { Link } from 'react-router'
import { Loader2, MailCheck } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { auth } from '@/api/endpoints'
import { errorMessage } from '@/components/page'

const schema = z.object({ email: z.email('Enter your email address.').max(191) })
type Values = z.infer<typeof schema>

/** Asks for a reset link. The answer is the same whether or not the address has an account. */
export function ForgotPasswordPage() {
  const [sent, setSent] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const form = useForm<Values>({ resolver: zodResolver(schema), defaultValues: { email: '' } })

  async function onSubmit(values: Values) {
    setError(null)
    try {
      setSent((await auth.forgotPassword(values.email)).message)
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
            <CardTitle>Reset your password</CardTitle>
            <CardDescription>We email you a link to choose a new password.</CardDescription>
          </CardHeader>
          <CardContent>
            {sent ? (
              <div className="space-y-4">
                <p className="rounded-lg bg-success-soft px-3 py-2 text-sm text-success" role="status">{sent}</p>
                <p className="text-sm text-muted-foreground">Nothing arrived? Check the spam folder, or ask an administrator.</p>
              </div>
            ) : (
              <form onSubmit={form.handleSubmit(onSubmit)} noValidate className="space-y-4">
                <div className="space-y-1.5">
                  <Label htmlFor="email">Email</Label>
                  <Input id="email" type="email" autoComplete="username" aria-invalid={!!errors.email} {...form.register('email')} />
                  {errors.email && <p className="text-xs text-danger">{errors.email.message}</p>}
                </div>
                {error && (
                  <p className="rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger" role="alert">
                    {error}
                  </p>
                )}
                <Button type="submit" className="w-full" size="lg" disabled={isSubmitting}>
                  {isSubmitting && <Loader2 className="animate-spin" />}
                  Send reset link
                </Button>
              </form>
            )}
            <p className="mt-4 text-center text-sm">
              <Link to="/login" className="font-medium text-primary hover:underline">Back to sign in</Link>
            </p>
          </CardContent>
        </Card>
      </div>
    </div>
  )
}
