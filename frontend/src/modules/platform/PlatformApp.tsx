import { useQuery } from '@tanstack/react-query'
import { Building2, CreditCard, LayoutDashboard, ScrollText } from 'lucide-react'
import { Navigate, Route, Routes } from 'react-router'
import { Shell } from '../../components/Shell'
import { PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import type { Paginated, Tenant } from '../../lib/types'
import { Plans } from './Plans'
import { StatusBadge, Tenants } from './Tenants'

type Stats = {
  tenants: { total: number; active: number; suspended: number; failed: number }
  trials: number
  expiring_soon: number
  monthly_revenue: Record<string, string>
  recent_tenants: Pick<Tenant, 'id' | 'name' | 'status' | 'created_at'>[]
}

function Dashboard() {
  const { data, error } = useQuery({ queryKey: ['dashboard'], queryFn: async () => (await api.get<Stats>('platform/dashboard')).data })
  const revenue = Object.entries(data?.monthly_revenue ?? {}).map(([c, v]) => `${c} ${v}`).join(' · ') || '0'
  const cards: [string, string | number][] = [
    ['Total tenants', data?.tenants.total ?? '–'], ['Active', data?.tenants.active ?? '–'], ['Suspended', data?.tenants.suspended ?? '–'],
    ['Setup failed', data?.tenants.failed ?? '–'], ['On trial', data?.trials ?? '–'], ['Expiring in 14 days', data?.expiring_soon ?? '–'], ['Monthly recurring revenue', data ? revenue : '–'],
  ]
  return (
    <>
      <PageHeader title="Dashboard" subtitle="Your platform at a glance" />
      <div className="mb-8 grid grid-cols-2 gap-4 lg:grid-cols-4">
        {cards.map(([label, value]) => <div key={label} className="rounded-lg border border-brand-line bg-brand-soft/60 p-4"><p className="text-sm text-slate-500">{label}</p><p className="mt-1 text-2xl font-bold">{value}</p></div>)}
      </div>
      <h2 className="mb-3 font-semibold">Recent tenants</h2>
      <Table rows={data?.recent_tenants} loading={!data} error={error ? readError(error).message : undefined} columns={[
        { header: 'Name', cell: (x) => <span className="font-medium">{x.name}</span> },
        { header: 'Status', cell: (x) => <StatusBadge status={x.status} /> },
        { header: 'Created', cell: (x) => new Date(x.created_at).toLocaleDateString() },
      ]} />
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

export function PlatformApp({ name }: { name: string }) {
  const { data: admin } = useQuery({ queryKey: ['me'], queryFn: async () => (await api.get<{ name: string }>('platform/user')).data })
  return (
    <Routes>
      <Route element={<Shell title={name} userName={admin?.name ?? ''} logoutPath="platform/logout" nav={[
        { to: '/', label: 'Dashboard', icon: LayoutDashboard }, { to: '/tenants', label: 'Tenants', icon: Building2 },
        { to: '/plans', label: 'Plans', icon: CreditCard }, { to: '/activity', label: 'Activity', icon: ScrollText },
      ]} />}>
        <Route index element={<Dashboard />} />
        <Route path="tenants" element={<Tenants />} />
        <Route path="plans" element={<Plans />} />
        <Route path="activity" element={<ActivityPage />} />
        <Route path="*" element={<Navigate to="/" replace />} />
      </Route>
    </Routes>
  )
}
