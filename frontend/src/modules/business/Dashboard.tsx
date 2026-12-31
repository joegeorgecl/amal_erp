import { useQuery } from '@tanstack/react-query'
import { BellRing, CalendarClock, CalendarX, CircleCheck, UserRoundMinus, UserRoundPlus, type LucideIcon } from 'lucide-react'
import type { ReactNode } from 'react'
import { Link } from 'react-router'
import { PageHeader } from '../../components/ui'
import { api } from '../../lib/api'
import { money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Paginated } from '../../lib/types'
import { useName } from './accounting'
import { useBranches, useCompany, useMe } from './data'
import { ExpiryWarning, useSummary } from './Expiry'
import { OfflineBillsWaiting } from './OfflineBills'
import { PurchaseRequestsWaiting } from './PurchaseRequests'
import { useFilters, useReport } from './Reports'
import { RequestsWaiting } from './StockRequests'

type Day = { day: string; bills: number; total: string; profit: string }
type Figures = {
  days: Day[]
  best: { id: number; name: string; name_ar: string | null; unit: string | null; quantity: string; total: string }[]
  customers: { balance: string; late: number }
  vendors: { balance: string; late: number }
  reorder: number
  money: string | null
}

/** The first page. Who may see reports gets the figures of the business, everybody else a short count. */
export function Dashboard() {
  const { t } = useI18n()
  const { me, can } = useMe()
  const { canHere } = useCompany()
  const reports = canHere('reports.company.view') || can('reports.branch.view')
  return (
    <>
      <PageHeader title="Dashboard" subtitle={`${t('Welcome')}, ${me.name}`} />
      {can('sales.view') && <OfflineBillsWaiting />}
      {can('inventory.transfer') && <RequestsWaiting />}
      {(can('purchases.approve') || can('purchases.manage')) && <PurchaseRequestsWaiting />}
      {reports ? <Overview /> : <>{can('inventory.view') && <ExpiryWarning />}<Simple /></>}
    </>
  )
}

function Tile({ label, value, note, tone = 'text-slate-500', to }: { label: string; value: string | number; note?: ReactNode; tone?: string; to?: string }) {
  const { t } = useI18n()
  const inside = <><p className="text-sm text-slate-600">{t(label)}</p><p className="mt-1.5 text-2xl font-bold"><bdi dir="ltr">{value}</bdi></p>{note && <p className={`mt-1 text-xs font-medium ${tone}`}>{note}</p>}</>
  const look = 'block rounded-xl border border-slate-200 bg-white p-4'
  return to ? <Link to={to} className={`${look} hover:border-brand focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:outline-none`}>{inside}</Link> : <div className={look}>{inside}</div>
}

const Box = ({ title, link, children }: { title: string; link?: { to: string; label: string }; children: ReactNode }) => {
  const { t } = useI18n()
  return (
    <section className="min-w-0 rounded-xl border border-slate-200 p-4">
      <div className="mb-3 flex items-baseline justify-between gap-2"><h2 className="font-semibold">{t(title)}</h2>{link && <Link to={link.to} className="text-sm font-medium text-brand hover:underline">{t(link.label)}</Link>}</div>
      {children}
    </section>
  )
}

function Overview() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const { company } = useCompany()
  const f = useFilters()
  const { data: d, error } = useReport<Figures>('dashboard', f)
  if (error) return <Simple />
  if (!d) return <div aria-busy="true" className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">{[0, 1, 2, 3].map((i) => <div key={i} className="h-27 animate-pulse rounded-xl bg-slate-100" />)}</div>
  const [yesterday, today] = d.days.slice(-2)
  const before = Number(yesterday.total)
  const change = before > 0 ? Math.round(((Number(today.total) - before) / before) * 100) : null
  const cash = (v: string) => money(company.currency, v)
  return (
    <div className="space-y-4">
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Tile label="Sales today" value={cash(today.total)} to={`/reports/sales?from=${today.day}&to=${today.day}`} tone={change === null || change === 0 ? undefined : change > 0 ? 'text-green-700' : 'text-red-700'}
          note={change === null ? `${t('Yesterday')}: ${cash(yesterday.total)}` : <><bdi dir="ltr">{change > 0 ? '▲' : change < 0 ? '▼' : ''} {Math.abs(change)}%</bdi> {t(change < 0 ? 'less than yesterday' : 'more than yesterday')}</>} />
        <Tile label="Profit today" value={cash(today.profit)} to={`/reports/bill-profit?from=${today.day}&to=${today.day}`} note={`${t('Bills today')}: ${today.bills}`} />
        <Tile label="Customers owe you" value={cash(d.customers.balance)} to="/reports/receivable" note={d.customers.late ? `${t('Customers paying late')}: ${d.customers.late}` : t('Nobody is late')} tone={d.customers.late ? 'text-red-700' : undefined} />
        {d.money !== null
          ? <Tile label="Cash and Bank" value={cash(d.money)} to="/reports/cash-book" note={`${t('You owe vendors')}: ${cash(d.vendors.balance)}`} />
          : <Tile label="You owe vendors" value={cash(d.vendors.balance)} to="/reports/payable" />}
      </div>
      <Box title="Sales in the last 7 days" link={{ to: `/reports/sales?from=${d.days[0].day}&to=${today.day}&by=day`, label: 'Show report' }}><Week days={d.days} /></Box>
      <div className="grid gap-4 lg:grid-cols-2">
        <Box title="Best sellers in 7 days">
          {d.best.length ? <ul className="divide-y divide-slate-100 text-sm">{d.best.map((p) => <li key={p.id} className="flex items-baseline gap-3 py-2"><span className="min-w-0 flex-1 truncate">{name(p)}</span><span className="text-slate-500"><bdi>{plain(p.quantity)} {p.unit}</bdi></span><span dir="ltr" className="w-28 text-end font-medium">{cash(p.total)}</span></li>)}</ul>
            : <p className="py-6 text-center text-sm text-slate-500">{t('No sales in the last 7 days.')}</p>}
        </Box>
        <Box title="Needs your attention"><Attention figures={d} goods={can('inventory.view')} /></Box>
      </div>
    </div>
  )
}

function Attention({ figures, goods }: { figures: Figures; goods: boolean }) {
  return goods ? <WithExpiry figures={figures} /> : <Tasks figures={figures} />
}
function WithExpiry({ figures }: { figures: Figures }) {
  const { company } = useCompany()
  const expiry = useSummary({ company_id: company.id })
  return <Tasks figures={figures} expired={expiry?.expired.count} soon={expiry?.soon.count} />
}
function Tasks({ figures: d, expired = 0, soon = 0 }: { figures: Figures; expired?: number; soon?: number }) {
  const { t } = useI18n()
  const all: [LucideIcon, string, number, string, boolean][] = [
    [CalendarX, 'Expired goods in stock', expired, '/expiry', true],
    [UserRoundPlus, 'Customers paying late', d.customers.late, '/reports/receivable', true],
    [UserRoundMinus, 'Vendors you should have paid', d.vendors.late, '/reports/payable', true],
    [BellRing, 'Items to Reorder', d.reorder, '/reports/reorder', false],
    [CalendarClock, 'Expire within 30 days', soon, '/expiry', false],
  ]
  const open = all.filter(([, , n]) => n > 0)
  if (!open.length) return <p className="flex items-center justify-center gap-2 py-6 text-sm text-green-700"><CircleCheck size={18} /> {t('Everything is in order.')}</p>
  return (
    <ul className="divide-y divide-slate-100 text-sm">
      {open.map(([Icon, label, count, to, urgent]) => (
        <li key={label}><Link to={to} className="flex items-center gap-3 rounded py-2 hover:text-brand"><Icon size={17} className={urgent ? 'text-red-600' : 'text-amber-600'} /><span className="flex-1">{t(label)}</span><span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${urgent ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'}`}>{count < 2000 ? count : '2000+'}</span></Link></li>
      ))}
    </ul>
  )
}

/** One bar for each day. Point at a bar, or move to it with Tab, to read its figures. */
function Week({ days }: { days: Day[] }) {
  const { t, lang } = useI18n()
  const { company } = useCompany()
  const most = Math.max(...days.map((d) => Number(d.total)), 0)
  const weekday = (day: string) => new Date(`${day}T12:00`).toLocaleDateString(lang === 'ar' ? 'ar' : 'en', { weekday: 'short' })
  return (
    <ul className="grid grid-cols-7 gap-2 pt-9 sm:gap-4">
      {days.map((d) => {
        const total = Number(d.total)
        const label = `${weekday(d.day)}: ${money(company.currency, d.total)}, ${t('Bills')}: ${d.bills}`
        return (
          <li key={d.day} tabIndex={0} aria-label={label} className="group relative text-center outline-none">
            <div className="flex h-32 items-end justify-center border-b border-slate-300 group-hover:bg-slate-50 group-focus-visible:bg-slate-50">
              <div className={`relative w-full max-w-12 rounded-t bg-brand group-hover:bg-brand-dark ${total > 0 ? 'min-h-1' : ''}`} style={{ height: `${most > 0 ? Math.max(0, (total / most) * 100) : 0}%` }}>
                {total > 0 && total === most && <span dir="ltr" className="absolute bottom-full left-1/2 mb-1 -translate-x-1/2 text-xs font-medium whitespace-nowrap text-slate-700">{money(company.currency, d.total)}</span>}
                <div role="presentation" className="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 hidden -translate-x-1/2 rounded-md border border-slate-200 bg-white px-2.5 py-1.5 text-xs whitespace-nowrap shadow-lg group-hover:block group-focus-visible:block"><p dir="ltr" className="font-semibold">{money(company.currency, d.total)}</p><p className="text-slate-500">{t('Bills')}: {d.bills}</p></div>
              </div>
            </div>
            <span className="mt-1.5 block text-xs text-slate-600">{weekday(d.day)}</span>
          </li>
        )
      })}
    </ul>
  )
}

/** For people who may not see reports: only what they work with. */
function Simple() {
  const { can } = useMe()
  const { company } = useCompany()
  const { data: branches } = useBranches()
  return (
    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
      {(can('sales.view') || can('sales.view_own')) && <Today />}
      {can('products.view') && <Count label="Products" path="products" />}
      {can('customers.view') && <Count label="Customers" path="customers" />}
      {can('suppliers.view') && <Count label="Vendors" path="vendors" />}
      <Tile label="Branches" value={branches?.filter((b) => b.company_id === company.id).length ?? '–'} />
    </div>
  )
}
function Today() {
  const { company } = useCompany()
  const { data } = useQuery({ queryKey: ['records', 'summary', company.id], queryFn: async () => (await api.get<{ count: number; sales: string; returns: string }>('sales/summary', { params: { company_id: company.id } })).data })
  return <><Tile label="Sales today" value={money(company.currency, data?.sales)} /><Tile label="Bills today" value={data?.count ?? '–'} /><Tile label="Returns today" value={money(company.currency, data?.returns)} /></>
}
function Count({ label, path }: { label: string; path: string }) {
  const { company } = useCompany()
  const { data } = useQuery({ queryKey: ['master', company.id, path, 'count'], queryFn: async () => (await api.get<Paginated<unknown>>(path, { params: { company_id: company.id } })).data.total })
  return <Tile label={label} value={data ?? '–'} to={`/${path}`} />
}
