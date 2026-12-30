import { useQuery } from '@tanstack/react-query'
import { Banknote, Building2, CreditCard, LayoutDashboard, ScrollText, Settings } from 'lucide-react'
import { useState } from 'react'
import { Navigate, Route, Routes } from 'react-router'
import { Shell } from '../../components/Shell'
import { Button, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import type { Paginated, Tenant } from '../../lib/types'
import { date } from '../business/documents'
import { Plans } from './Plans'
import { daysText, Payments, PlatformSettingsPage, RecordPayment, Remind, StateBadge, totalsText } from './Payments'
import { Tenants } from './Tenants'

type Stats = {
  tenants: { total: number; active: number; suspended: number; failed: number }
  trials: number
  expiring_soon: number
  monthly_revenue: Record<string, string>
  received_this_month: Record<string, string>
}

function Dashboard() {
  const { data, error } = useQuery({ queryKey: ['dashboard'], queryFn: async () => (await api.get<Stats>('platform/dashboard')).data })
  const { data: due, error: dueError } = useQuery({ queryKey: ['renewals'], queryFn: async () => (await api.get<{ data: Tenant[] }>('platform/renewals')).data.data })
  const [paying, setPaying] = useState<Tenant | null>(null)
  const revenue = Object.entries(data?.monthly_revenue ?? {}).map(([c, v]) => `${c} ${v}`).join(' · ') || '0'
  const cards: [string, string | number][] = [
    ['Total customers', data?.tenants.total ?? '–'], ['Active', data?.tenants.active ?? '–'], ['Suspended', data?.tenants.suspended ?? '–'],
    ['Setup failed', data?.tenants.failed ?? '–'], ['On trial', data?.trials ?? '–'], ['Expiring in 14 days', data?.expiring_soon ?? '–'], ['Expected per month', data ? revenue : '–'], ['Received this month', data ? totalsText(data.received_this_month) : '–'],
  ]
  return (
    <>
      <PageHeader title="Dashboard" subtitle="Your platform at a glance" />
      <div className="mb-8 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {cards.map(([label, value]) => <div key={label} className="rounded-lg border border-brand-line bg-brand-soft/60 p-4"><p className="text-sm text-slate-500">{label}</p><p className="mt-1 text-2xl font-bold">{value}</p></div>)}
      </div>
      <h2 className="font-semibold">Who has to pay soon</h2>
      <p className="mb-3 text-sm text-slate-500">Plans that end within 7 days (yearly plans: 30 days) or have already ended.</p>
      <Table rows={due} loading={!due} error={error ?? dueError ? readError(error ?? dueError).message : undefined} columns={[
        { header: 'Customer', cell: (x) => <><p className="font-medium">{x.name}</p><p className="text-xs text-slate-500">Shop ID {x.shop_id}</p></> },
        { header: 'Contact', cell: (x) => <><p>{x.contact_name}</p><p className="text-xs text-slate-500">{x.contact_phone ?? x.contact_email}</p></> },
        { header: 'Plan', cell: (x) => x.subscription?.plan },
        { header: 'Ends', cell: (x) => x.subscription && <><p>{date(x.subscription.ends_on)}</p><p className="text-xs text-slate-500">{daysText(x.subscription.days_left)}</p></> },
        { header: 'Payment', cell: (x) => x.subscription && <StateBadge of={x.subscription} /> },
        { header: '', cell: (x) => <span className="flex justify-end gap-1"><Remind tenant={x} /><Button onClick={() => setPaying(x)}>Record payment</Button></span> },
      ]} />
      {paying && <RecordPayment tenant={paying} onClose={() => setPaying(null)} />}
    </>
  )
}

type Activity = { id: number; action: string; tenant_id: string | null; details: Record<string, unknown> | null; created_at: string; admin: { name: string } | null }
function ActivityPage() {
  const { data, error, isLoading } = useQuery({ queryKey: ['activity'], queryFn: async () => (await api.get<Paginated<Activity>>('platform/activity')).data })
  return (
    <>
      <PageHeader title="Activity" subtitle="The latest 50 actions by platform staff" />
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Date', cell: (x) => new Date(x.created_at).toLocaleString() },
        { header: 'User', cell: (x) => x.admin?.name ?? '–' },
        { header: 'Action', cell: (x) => x.action },
        { header: 'Details', cell: (x) => <code className="text-xs break-all text-slate-500">{x.details ? JSON.stringify(x.details) : ''}</code> },
      ]} />
    </>
  )
}

export function PlatformApp() {
  const { data: admin } = useQuery({ queryKey: ['me'], queryFn: async () => (await api.get<{ name: string }>('platform/user')).data })
  return (
    <Routes>
      <Route element={<Shell title="Super Admin" userName={admin?.name ?? ''} logoutPath="platform/logout" nav={[
        { to: '/', label: 'Dashboard', icon: LayoutDashboard }, { to: '/customers', label: 'Customers', icon: Building2 }, { to: '/payments', label: 'Payments', icon: Banknote },
        { to: '/plans', label: 'Plans', icon: CreditCard }, { to: '/activity', label: 'Activity', icon: ScrollText }, { to: '/settings', label: 'Settings', icon: Settings },
      ]} />}>
        <Route index element={<Dashboard />} />
        <Route path="customers" element={<Tenants />} />
        <Route path="payments" element={<Payments />} />
        <Route path="settings" element={<PlatformSettingsPage />} />
        <Route path="plans" element={<Plans />} />
        <Route path="activity" element={<ActivityPage />} />
        <Route path="*" element={<Navigate to="/" replace />} />
      </Route>
    </Routes>
  )
}
