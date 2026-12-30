import { useQuery } from '@tanstack/react-query'
import { CreditCard } from 'lucide-react'
import { PlainPrint, Panel, useOpen } from '../../components/DocPage'
import { cycleNames, PaymentReceipt, payMethods } from '../../components/PaymentReceipt'
import { Badge, Button, ErrorNote, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Seller, Standing, SubscriptionPayment } from '../../lib/types'
import { useMe } from './data'
import { date, Facts } from './documents'

type Limits = { companies: number | null; branches: number | null; users: number | null }
type PlanInfo = Standing & { shop_id: number; business: string; plan: string; billing_cycle: string; limits: Limits; usage: { companies: number; branches: number; users: number }; seller: Seller; payments: SubscriptionPayment[] }
const states = { trial: ['Free trial', 'violet'], active: ['Active', 'green'], grace: ['Payment late', 'amber'], expired: ['Ended', 'red'], cancelled: ['Cancelled', 'slate'] } as const

/** On top of every page: for the owner when the plan ends soon, for everybody once nothing can be changed. */
export function PlanBanner() {
  const { t } = useI18n()
  const open = useOpen()
  const { me } = useMe()
  const s = me.subscription
  if (s.usable && !(s.remind && me.is_owner)) return null
  const ends = date(s.ends_on ?? null)
  return (
    <div role="status" className={`mb-6 flex flex-wrap items-center gap-3 rounded-xl border px-4 py-3 text-sm ${s.usable && s.state !== 'grace' ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-red-200 bg-red-50 text-red-900'}`}>
      <CreditCard size={18} />
      <span className="font-semibold">
        {!s.usable ? t('The subscription has expired. You can view your data but not change it.')
          : s.state === 'grace' ? <>{t('Your plan has ended. Please pay now. You can keep selling until')} {date(s.works_until ?? null)}.</>
          : <>{t(s.state === 'trial' ? 'Your free trial ends on' : 'Your plan ends on')} {ends}.</>}
      </span>
      {me.is_owner && <Button className="ms-auto h-9!" onClick={() => open('/my-plan')}>{t('How to pay')}</Button>}
    </div>
  )
}

export function MyPlan() {
  const { t } = useI18n()
  const { data: p, error } = useQuery({ queryKey: ['subscription'], queryFn: async () => (await api.get<PlanInfo>('subscription')).data })
  const used = (label: string, key: keyof Limits) => p && <div className="rounded-lg border border-slate-200 bg-white p-4"><p className="text-sm text-slate-500">{t(label)}</p><p className="mt-1 text-xl font-bold" dir="ltr">{p.usage[key]} / {p.limits[key] ?? '∞'}</p></div>
  const contact = p && [p.seller.phone, p.seller.email].filter(Boolean)
  return (
    <>
      <PageHeader title="My Plan" subtitle="What you pay for this software, and until when." />
      <ErrorNote message={error ? readError(error).message : undefined} />
      {p && <div className="space-y-6">
        <Panel title="Plan">
          <Facts items={[['Plan', p.plan], ['Status', <Badge tone={states[p.state][1]}>{t(states[p.state][0])}</Badge>], [p.days_left < 0 ? 'Ended on' : 'Ends on', date(p.ends_on)], ['Billing', t(cycleNames[p.billing_cycle])], ['Shop ID', p.shop_id]]} />
          <div className="mt-5 grid gap-4 sm:grid-cols-3">{used('Companies', 'companies')}{used('Branches', 'branches')}{used('Users', 'users')}</div>
        </Panel>
        <Panel title="How to pay">
          <p className="text-sm font-medium whitespace-pre-line" dir="auto">{p.seller.payment_instructions || t('Contact us to pay or to change your plan.')}</p>
          {(p.seller.business_name || !!contact?.length) && <p className="mt-3 text-sm text-slate-600"><b>{p.seller.business_name}</b> <bdi>{contact?.join(' · ')}</bdi></p>}
          <p className="mt-3 text-sm text-slate-600">{t('Write your Shop ID with the payment. Your plan is extended when we have received it. Contact us for a bigger plan.')}</p>
        </Panel>
        <section><h2 className="mb-3 font-semibold">{t('Your payments')}</h2>
          <Table rows={p.payments} columns={[
            { header: 'Number', cell: (x) => <span className="font-mono">{x.number}</span> },
            { header: 'Date', cell: (x) => date(x.paid_on) },
            { header: 'Plan', cell: (x) => <>{x.plan} · {t(cycleNames[x.billing_cycle])}</> },
            { header: 'Period', cell: (x) => <span className="whitespace-nowrap">{date(x.period_from)} – {date(x.period_to)}</span> },
            { header: 'Payment method', cell: (x) => t(payMethods[x.method]) },
            { header: 'Amount', cell: (x) => <span dir="ltr" className={`font-medium whitespace-nowrap ${x.cancelled ? 'text-slate-400 line-through' : ''}`}>{money(x.currency, x.amount)}</span> },
            { header: '', cell: (x) => (x.cancelled ? <Badge>{t('Cancelled')}</Badge> : <PlainPrint><PaymentReceipt payment={x} seller={p.seller} customer={p.business} shopId={p.shop_id} /></PlainPrint>) },
          ]} />
        </section>
      </div>}
    </>
  )
}
