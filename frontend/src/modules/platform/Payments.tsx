import { useQuery, useQueryClient } from '@tanstack/react-query'
import { MessageCircle } from 'lucide-react'
import { useState } from 'react'
import { PlainPrint } from '../../components/DocPage'
import { FormSheet, type FieldDef, type Values } from '../../components/FormSheet'
import { cycleNames, PaymentReceipt, payMethods } from '../../components/PaymentReceipt'
import { Badge, Button, ErrorNote, Input, PageHeader, Pager, SearchBox, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { currencies, decimalsOf, money } from '../../lib/countries'
import type { Paginated, Seller, Standing, SubscriptionPayment, Tenant } from '../../lib/types'
import { date, Facts, today } from '../business/documents'
import { usePlans } from './Plans'

export type PlatformPayment = SubscriptionPayment & { note: string | null; void_reason: string | null; tenant_id: string; customer: string; shop_id: number; recorded_by: string | null }
type PlatformSettings = Seller & { grace_days: number }
export const totalsText = (totals?: Record<string, string>) => Object.entries(totals ?? {}).map(([c, v]) => money(c, v)).join(' · ') || '0'
export const useSettings = () => useQuery({ queryKey: ['platform-settings'], queryFn: async () => (await api.get<PlatformSettings>('platform/settings')).data })

const states = { trial: ['Free trial', 'violet'], active: ['Paid', 'green'], grace: ['Payment late', 'amber'], expired: ['Ended', 'red'], cancelled: ['Cancelled', 'slate'] } as const
export function StateBadge({ of: { state, remind } }: { of: Standing }) {
  const [label, tone] = state === 'active' && remind ? ['Ends soon', 'amber'] as const : states[state]
  return <Badge tone={tone}>{label}</Badge>
}
export const daysText = (days: number) => (days > 1 ? `in ${days} days` : days === 1 ? 'tomorrow' : days === 0 ? 'today' : days === -1 ? 'yesterday' : `${-days} days ago`)

/** The same day some months later, or the last day of a shorter month. */
function later(start: string, months: number) {
  const [y, m, d] = start.split('-').map(Number)
  const last = new Date(Date.UTC(y, m - 1 + months + 1, 0))
  return new Date(Date.UTC(last.getUTCFullYear(), last.getUTCMonth(), Math.min(d, last.getUTCDate()))).toISOString().slice(0, 10)
}

export function RecordPayment({ tenant, onClose }: { tenant: Tenant; onClose: () => void }) {
  const client = useQueryClient()
  const { data: plans } = usePlans()
  const sub = tenant.subscription!
  if (!plans) return null
  const start = sub.usable ? sub.ends_on : today() > sub.ends_on ? today() : sub.ends_on
  // The end and the amount follow the plan and the number of months, until they are typed over.
  const derive = (name: string, v: Values): Values => {
    if (!['plan_id', 'billing_cycle', 'periods'].includes(name)) return v
    const plan = plans.find((p) => p.id === v.plan_id)
    const count = Math.max(1, Math.min(60, Math.trunc(Number(v.periods)) || 1))
    const annual = v.billing_cycle === 'annual'
    return { ...v, paid_until: later(start, count * (annual ? 12 : 1)), ...(plan && { currency: plan.currency, amount: (Number(annual ? plan.annual_price : plan.monthly_price) * count).toFixed(decimalsOf(plan.currency)) }) }
  }
  const fields = (v: Values): FieldDef[] => [
    { name: 'plan_id', label: 'Plan', type: 'select', required: true, options: plans.filter((p) => p.is_active || p.id === sub.plan_id).map((p) => ({ value: p.id, label: p.name })) },
    { name: 'billing_cycle', label: 'Billing', type: 'select', required: true, half: true, options: Object.entries(cycleNames).map(([value, label]) => ({ value, label })) },
    { name: 'periods', label: v.billing_cycle === 'annual' ? 'How many years' : 'How many months', type: 'number', required: true, half: true },
    { name: 'amount', label: 'Amount received', type: 'number', required: true, half: true, hint: 'Change it if you agreed on another price.' },
    { name: 'currency', label: 'Currency', type: 'select', required: true, half: true, options: currencies },
    { name: 'paid_on', label: 'Received on', type: 'date', required: true, half: true },
    { name: 'method', label: 'Payment method', type: 'select', required: true, half: true, options: Object.entries(payMethods).map(([value, label]) => ({ value, label })) },
    { name: 'paid_until', label: 'New end date', type: 'date', required: true, half: true, hint: 'The customer can work until this day.' },
    { name: 'reference', label: 'Reference', half: true, hint: 'Transfer or cheque number' },
    { name: 'note', label: 'Note', type: 'textarea', hint: 'Only you see this.' },
  ]
  return (
    <FormSheet title="Record payment" submitLabel="Save payment" onClose={onClose} fields={fields} derive={derive}
      description={`${tenant.name} · Shop ID ${tenant.shop_id} · ${sub.days_left < 0 ? 'ended' : 'ends'} ${sub.ends_on.split('-').reverse().join('/')} (${daysText(sub.days_left)})`}
      initial={derive('plan_id', { plan_id: sub.plan_id, billing_cycle: sub.billing_cycle, periods: 1, paid_on: today(), method: 'bank' })}
      onSubmit={async ({ periods: _, ...v }) => { await api.post(`platform/tenants/${tenant.id}/payments`, { ...v, current_end: sub.ends_on }); await client.invalidateQueries() }} />
  )
}

/** Opens WhatsApp with a reminder already written. Nothing is sent until the user sends it there. */
export function Remind({ tenant }: { tenant: Tenant }) {
  const { data: seller } = useSettings()
  const phone = tenant.contact_phone?.trim() ?? ''
  const sub = tenant.subscription
  if (!sub || !/^(\+|00)/.test(phone)) return null
  const text = [
    `Hello ${tenant.contact_name},`, `your ${sub.state === 'trial' ? 'free trial' : `${sub.plan} plan`} for ${tenant.name} (Shop ID ${tenant.shop_id}) ${sub.days_left < 0 ? 'ended' : 'ends'} on ${sub.ends_on.split('-').reverse().join('/')}.`,
    'Please pay to keep working without a break.', seller?.payment_instructions && `\nHow to pay:\n${seller.payment_instructions}`, seller?.business_name && `\n${seller.business_name}`,
  ].filter(Boolean).join('\n')
  return <a className="inline-flex h-10 items-center gap-2 rounded-lg px-3 text-sm font-semibold text-brand hover:bg-brand-soft" target="_blank" rel="noreferrer" href={`https://wa.me/${phone.replace(/\D/g, '').replace(/^00/, '')}?text=${encodeURIComponent(text)}`}><MessageCircle size={16} /> WhatsApp</a>
}

/** Print and cancel, with the form that asks why. */
function PaymentActions({ payment }: { payment: PlatformPayment }) {
  const client = useQueryClient()
  const { data: seller } = useSettings()
  const [cancelling, setCancelling] = useState(false)
  return (
    <span className="flex justify-end">
      <PlainPrint disabled={!seller}>{seller && <PaymentReceipt payment={payment} seller={seller} customer={payment.customer} shopId={payment.shop_id} />}</PlainPrint>
      {!payment.cancelled && <Button variant="ghost" className="text-red-600!" onClick={() => setCancelling(true)}>Cancel payment</Button>}
      {cancelling && <FormSheet title={`Cancel ${payment.number}?`} description="Use this for a mistake, a returned cheque or a refund. The payment stays in the list as cancelled, and the plan goes back to what it was before." submitLabel="Cancel payment" initial={{ reason: '' }} fields={[{ name: 'reason', label: 'Reason', required: true }]} onClose={() => setCancelling(false)}
        onSubmit={async (v) => {
          const { data } = await api.post<{ subscription_restored: boolean }>(`platform/payments/${payment.id}/cancel`, v)
          await client.invalidateQueries()
          if (!data.subscription_restored) alert(`The payment is cancelled. The end date of ${payment.customer} was not changed, because the plan was changed after this payment. Open the customer and correct the date with Edit.`)
        }} />}
    </span>
  )
}

const columns = (withCustomer: boolean): Column<PlatformPayment>[] => [
  { header: 'Number', cell: (p) => <><p className="font-mono">{p.number}</p><p className="text-xs text-slate-500">{date(p.paid_on)}</p></> },
  ...(withCustomer ? [{ header: 'Customer', cell: (p: PlatformPayment) => <><p className="font-medium">{p.customer}</p><p className="text-xs text-slate-500">Shop ID {p.shop_id}</p></> }] : []),
  { header: 'Plan', cell: (p) => <><p>{p.plan} · {cycleNames[p.billing_cycle]}</p><p className="text-xs whitespace-nowrap text-slate-500">{date(p.period_from)} – {date(p.period_to)}</p></> },
  { header: 'Amount', cell: (p) => <><p className={`font-medium whitespace-nowrap ${p.cancelled ? 'text-slate-400 line-through' : ''}`}>{money(p.currency, p.amount)}</p><p className="text-xs text-slate-500">{[payMethods[p.method], p.reference].filter(Boolean).join(' · ')}</p>{p.cancelled && <p className="text-xs text-red-600">Cancelled: {p.void_reason}</p>}</> },
  { header: '', cell: (p) => <PaymentActions payment={p} /> },
]

export function CustomerPayments({ tenantId }: { tenantId: string }) {
  const { data, error } = useQuery({ queryKey: ['payments', tenantId], queryFn: async () => (await api.get<Paginated<PlatformPayment>>('platform/payments', { params: { tenant_id: tenantId } })).data })
  return <Table rows={data?.data} loading={!data} error={error ? readError(error).message : undefined} columns={columns(false)} />
}

export function Payments() {
  const [search, setSearch] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [page, setPage] = useState(1)
  const params = { search, from: from || undefined, to: to || undefined, page }
  const { data, error, isLoading } = useQuery({ queryKey: ['payments', params], queryFn: async () => (await api.get<Paginated<PlatformPayment> & { totals: Record<string, string> }>('platform/payments', { params })).data })
  return (
    <>
      <PageHeader title="Payments" subtitle="What your customers paid you. To add one, open the customer and choose Record payment." />
      <div className="mb-4 flex flex-wrap items-center gap-3">
        <SearchBox value={search} onChange={(v) => { setSearch(v); setPage(1) }} />
        <Input type="date" aria-label="From" className="w-40!" value={from} onChange={(e) => { setFrom(e.target.value); setPage(1) }} /> – <Input type="date" aria-label="To" className="w-40!" value={to} onChange={(e) => { setTo(e.target.value); setPage(1) }} />
        <p className="ms-auto text-sm">Total received: <b>{data ? totalsText(data.totals) : '–'}</b></p>
      </div>
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={columns(true)} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </>
  )
}

export function PlatformSettingsPage() {
  const client = useQueryClient()
  const { data, error } = useSettings()
  const [editing, setEditing] = useState(false)
  return (
    <>
      <PageHeader title="Settings" subtitle="Your own business. Customers see this on their plan page and on receipts." tools={<Button variant="primary" disabled={!data} onClick={() => setEditing(true)}>Edit</Button>} />
      <ErrorNote message={error ? readError(error).message : undefined} />
      {data && <div className="space-y-5">
        {!data.business_name && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">Fill in your business name and how customers can pay you.</p>}
        <Facts items={[['Business name', data.business_name], ['Address', data.address], ['Phone', data.phone], ['Email', data.email], ['VAT number', data.vat_number], ['Extra days after the end', data.grace_days]]} />
        {data.payment_instructions && <div className="text-sm"><p className="text-slate-500">How to pay</p><p className="font-medium whitespace-pre-line">{data.payment_instructions}</p></div>}
      </div>}
      {editing && data && <FormSheet title="Settings" onClose={() => setEditing(false)} initial={{ ...data }} onSubmit={async (v) => { await api.put('platform/settings', v); await client.invalidateQueries() }} fields={[
        { name: 'business_name', label: 'Business name', required: true },
        { name: 'address', label: 'Address' },
        { name: 'phone', label: 'Phone', half: true, hint: 'With the country code, for example +968…' }, { name: 'email', label: 'Email', type: 'email', half: true },
        { name: 'vat_number', label: 'VAT number', half: true, hint: 'Leave empty if you have none' },
        { name: 'grace_days', label: 'Extra days after the end', type: 'number', required: true, half: true, hint: 'A paying customer can still sell for these days when the payment is late. Free trials get none.' },
        { name: 'payment_instructions', label: 'How to pay', type: 'textarea', hint: 'For example your bank name, account name and IBAN. Customers see this.' },
      ]} />}
    </>
  )
}
