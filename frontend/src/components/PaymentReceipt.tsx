import { ar } from '../lib/i18n'
import { money } from '../lib/countries'
import type { Seller, SubscriptionPayment } from '../lib/types'

const day = (v: string) => v.split('-').reverse().join('/')
const both = (text: string) => <>{text}{ar[text] && <> <bdi className="font-normal">{ar[text]}</bdi></>}</>
export const payMethods: Record<string, string> = { cash: 'Cash', bank: 'Bank transfer', card: 'Card', other: 'Other' }
export const cycleNames: Record<string, string> = { monthly: 'Monthly', annual: 'Annual' }

/** What a customer gets for paying the software. In English and Arabic, on A4. */
export function PaymentReceipt({ payment: p, seller, customer, shopId }: { payment: SubscriptionPayment; seller: Seller; customer: string; shopId: number }) {
  const facts: [string, string | null][] = [
    ['Received from', `${customer} (${shopId})`], ['Plan', p.plan], ['Billing', cycleNames[p.billing_cycle]], ['Period', `${day(p.period_from)} – ${day(p.period_to)}`], ['Payment method', payMethods[p.method]], ['Reference', p.reference],
  ]
  return (
    <div dir="ltr" className="print-a4 bg-white text-[13px] leading-normal text-black">
      <header className="flex items-start justify-between gap-6 border-b-2 border-black pb-4">
        <div>
          <p className="text-xl font-bold">{seller.business_name}</p>
          <p>{[seller.address, seller.phone, seller.email].filter(Boolean).join(', ')}</p>
          {seller.vat_number && <p>{both('VAT number')}: {seller.vat_number}</p>}
        </div>
        <div className="text-end">
          <p className="text-xl font-bold">{both('Payment Receipt')}</p>
          <p className="font-mono">{p.number}</p>
          <p>{both('Date')}: {day(p.paid_on)}</p>
          {p.cancelled && <p className="text-lg font-bold">{both('Cancelled')}</p>}
        </div>
      </header>
      <table className="my-6 w-full"><tbody>{facts.filter(([, v]) => v).map(([k, v]) => <tr key={k} className="border-b border-slate-300"><td className="w-1/2 py-2 text-slate-600">{both(k)}</td><td className="py-2 font-semibold">{v}</td></tr>)}</tbody></table>
      <p className="flex justify-between border-y-2 border-black py-2 text-lg font-bold"><span>{both('Amount received')}</span><span>{money(p.currency, p.amount)}</span></p>
    </div>
  )
}
