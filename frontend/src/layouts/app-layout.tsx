import { Suspense, useState } from 'react'
import { NavLink, Outlet, useLocation } from 'react-router'
import {
  Activity,
  BarChart3,
  Bell,
  Building2,
  FolderKanban,
  LayoutDashboard,
  KeyRound,
  LogOut,
  Mail,
  MailCheck,
  ScrollText,
  Settings,
  Stethoscope,
  UserCog,
  Users,
} from 'lucide-react'
import {
  Sidebar,
  SidebarContent,
  SidebarFooter,
  SidebarGroup,
  SidebarGroupContent,
  SidebarGroupLabel,
  SidebarHeader,
  SidebarInset,
  SidebarMenu,
  SidebarMenuButton,
  SidebarMenuItem,
  SidebarProvider,
  SidebarTrigger,
} from '@/components/ui/sidebar'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuGroup,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { Avatar, AvatarFallback } from '@/components/ui/avatar'
import { Button } from '@/components/ui/button'
import { Separator } from '@/components/ui/separator'
import { useAuth } from '@/auth/auth'
import { DEMO_MODE } from '@/api/client'
import { LoadingState } from '@/components/page'
import { ChangePasswordDialog } from '@/components/change-password-dialog'

interface NavItem {
  to: string
  label: string
  icon: typeof Activity
  end?: boolean
  permission?: 'manage_users' | 'manage_settings'
}

const NAV: { label: string; items: NavItem[] }[] = [
  {
    label: 'Monitor',
    items: [
      { to: '/', label: 'Overview', icon: LayoutDashboard, end: true },
      { to: '/monitoring', label: 'Monitoring', icon: Activity },
      { to: '/diagnostics', label: 'Diagnostics', icon: Stethoscope },
      { to: '/deliveries', label: 'Delivery history', icon: MailCheck },
      { to: '/reports', label: 'Reports', icon: BarChart3 },
      { to: '/notifications', label: 'Notifications', icon: Bell },
    ],
  },
  {
    label: 'Manage',
    items: [
      { to: '/organizations', label: 'Organizations', icon: Building2 },
      { to: '/projects', label: 'Projects', icon: FolderKanban },
      { to: '/employees', label: 'Employees', icon: Users },
      { to: '/email-accounts', label: 'Email accounts', icon: Mail },
    ],
  },
  {
    label: 'Administration',
    items: [
      { to: '/users', label: 'User management', icon: UserCog, permission: 'manage_users' },
      { to: '/audit-log', label: 'Audit log', icon: ScrollText, permission: 'manage_settings' },
      { to: '/settings', label: 'Settings', icon: Settings },
    ],
  },
]

function initials(name: string) {
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase())
    .join('')
}

export function AppLayout() {
  const { user, can, signOut } = useAuth()
  const [changingPassword, setChangingPassword] = useState(false)
  const location = useLocation()

  return (
    <SidebarProvider>
      <Sidebar collapsible="icon">
        <SidebarHeader>
          <div className="flex items-center gap-2 px-1 py-1.5">
            <div className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary text-primary-foreground">
              <MailCheck className="size-4" aria-hidden />
            </div>
            <div className="min-w-0 group-data-[collapsible=icon]:hidden">
              <p className="truncate text-sm font-semibold">Email Health Monitor</p>
              <p className="truncate text-xs text-muted-foreground">Delivery diagnostics</p>
            </div>
          </div>
        </SidebarHeader>
        <SidebarContent>
          {NAV.map((group) => (
            <SidebarGroup key={group.label}>
              <SidebarGroupLabel>{group.label}</SidebarGroupLabel>
              <SidebarGroupContent>
                <SidebarMenu>
                  {group.items
                    .filter((item) => !item.permission || can(item.permission))
                    .map((item) => {
                      const active = item.end ? location.pathname === item.to : location.pathname.startsWith(item.to)
                      return (
                        <SidebarMenuItem key={item.to}>
                          <SidebarMenuButton isActive={active} tooltip={item.label} render={<NavLink to={item.to} end={item.end} />}>
                            <item.icon aria-hidden />
                            <span>{item.label}</span>
                          </SidebarMenuButton>
                        </SidebarMenuItem>
                      )
                    })}
                </SidebarMenu>
              </SidebarGroupContent>
            </SidebarGroup>
          ))}
        </SidebarContent>
        <SidebarFooter>
          <p className="px-2 text-[11px] leading-snug text-muted-foreground group-data-[collapsible=icon]:hidden">
            Independent monitoring tool. Not affiliated with Hostinger or HostGator.
          </p>
        </SidebarFooter>
      </Sidebar>

      <SidebarInset>
        {DEMO_MODE && (
          <div className="bg-warning-soft px-4 py-1.5 text-center text-xs font-medium text-warning" role="note">
            Demo mode: synthetic data, no real email tests are run.
          </div>
        )}
        <header className="sticky top-0 z-10 flex h-14 items-center gap-2 border-b bg-background/95 px-4 backdrop-blur">
          <SidebarTrigger aria-label="Toggle navigation" />
          <Separator orientation="vertical" className="mx-1 h-5" />
          <div className="flex-1" />
          <DropdownMenu>
            <DropdownMenuTrigger
              render={
                <Button variant="ghost" className="h-9 gap-2 px-2" aria-label="Account menu">
                  <Avatar className="size-7">
                    <AvatarFallback className="text-xs">{initials(user.full_name)}</AvatarFallback>
                  </Avatar>
                  <span className="hidden text-sm sm:inline">{user.full_name}</span>
                </Button>
              }
            />
            <DropdownMenuContent align="end" className="w-60">
              <DropdownMenuGroup>
                <DropdownMenuLabel>
                  <p className="font-medium text-foreground">{user.full_name}</p>
                  <p className="text-xs font-normal">{user.email}</p>
                  <p className="mt-1 text-xs font-normal">
                    {user.is_super_admin ? 'Super admin' : user.memberships.map((m) => m.role.replace('_', ' ')).join(', ') || 'No access'}
                  </p>
                </DropdownMenuLabel>
              </DropdownMenuGroup>
              <DropdownMenuSeparator />
              <DropdownMenuItem onClick={() => setChangingPassword(true)}>
                <KeyRound /> Change password
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => void signOut()}>
                <LogOut /> Sign out
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
          <ChangePasswordDialog open={changingPassword} onOpenChange={setChangingPassword} email={user.email} />
        </header>
        <main className="mx-auto w-full max-w-7xl flex-1 p-4 sm:p-6">
          <Suspense fallback={<LoadingState rows={6} />}>
            <Outlet />
          </Suspense>
        </main>
      </SidebarInset>
    </SidebarProvider>
  )
}
