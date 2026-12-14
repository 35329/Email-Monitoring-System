import { createContext, useContext, type ReactNode } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Navigate, useLocation } from 'react-router'
import { Loader2 } from 'lucide-react'
import { auth } from '@/api/endpoints'
import { ApiError } from '@/api/client'
import type { CurrentUser, Id, Role } from '@/types/api'

interface AuthValue {
  user: CurrentUser
  /** UI hint only: the backend enforces every permission. */
  can: (action: 'manage_orgs' | 'manage_users' | 'manage_settings' | 'edit' | 'test', projectId?: Id, organizationId?: Id) => boolean
  signOut: () => Promise<void>
}

const AuthContext = createContext<AuthValue | null>(null)
const RANK: Record<Role, number> = { viewer: 0, project_admin: 1, org_admin: 2, super_admin: 3 }

export function meQueryKey() {
  return ['auth', 'me'] as const
}

export function useMe() {
  return useQuery({
    queryKey: meQueryKey(),
    queryFn: auth.me,
    retry: (count, err) => !(err instanceof ApiError && err.status === 401) && count < 2,
    staleTime: 5 * 60_000,
  })
}

/** Renders children only for a signed-in user; otherwise redirects to /login. */
export function RequireAuth({ children }: { children: ReactNode }) {
  const me = useMe()
  const location = useLocation()
  const qc = useQueryClient()

  if (me.isPending) {
    return (
      <div className="flex min-h-svh items-center justify-center text-muted-foreground" role="status">
        <Loader2 className="mr-2 size-5 animate-spin" /> Loading…
      </div>
    )
  }
  if (me.isError) {
    const next = encodeURIComponent(location.pathname + location.search)
    return <Navigate to={`/login?next=${next}`} replace />
  }

  const user = me.data
  const value: AuthValue = {
    user,
    can(action, projectId, organizationId) {
      if (user.is_super_admin) return true
      if (action === 'manage_orgs' || action === 'manage_settings') return false
      const needed: Role = action === 'manage_users' ? 'org_admin' : 'project_admin'
      return user.memberships.some(
        (m) =>
          RANK[m.role] >= RANK[needed] &&
          (projectId === undefined || m.project_id === projectId || (m.project_id === null && (organizationId === undefined || m.organization_id === organizationId))),
      )
    },
    async signOut() {
      try {
        await auth.logout()
      } finally {
        qc.clear()
        window.location.assign('/login')
      }
    },
  }
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

export function useAuth(): AuthValue {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth outside RequireAuth')
  return ctx
}
