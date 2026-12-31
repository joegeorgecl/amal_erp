import { Printer } from 'lucide-react'
import { createPortal } from 'react-dom'
import { Button } from '../../components/ui'
import { amount, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { methodNames, type ReturnDetail, type SaleDetail } from './types'

const Row = ({ label, value, strong }: { label: string; value: string; strong?: boolean }) => (
  <div className={`flex justify-between gap-2 ${strong ? 'text-base font-bold' : ''}`}><span><bdi>{label}</bdi></span><span dir="ltr">{value}</span></div>
)

/** What the printer can reach on a roll of this width. */
const widths: Record<number, string> = { 58: 'max-w-[48mm] text-[10px]', 80: 'max-w-[72mm] text-[12px]', 110: 'max-w-[104mm] text-[14px]' }

/** A receipt for 58, 80 or 110 mm printers, in both languages. With `note` it is the credit note of a return. */
export function Receipt({ sale, note }: { sale: SaleDetail; note?: ReturnDetail }) {
  const { company, branch, customer } = sale
  const money = (v: string) => amount(company.currency, v)
  const when = (v: string) => new Date(v).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' })
  return (
    <div dir="ltr" className={`mx-auto w-full bg-white leading-snug text-black ${widths[branch.receipt_width] ?? widths[80]}`}>
      <div className="text-center">
        <p className="text-base font-bold">{company.name}</p>
        {company.name_ar && <p dir="rtl" className="text-base font-bold">{company.name_ar}</p>}
        <p>{[branch.name, branch.address, branch.city].filter(Boolean).join(', ')}</p>
        {branch.phone && <p>{branch.phone}</p>}
        {company.vat_number && <p>VAT No. / <bdi>الرقم الضريبي</bdi> <bdi>{company.vat_number}</bdi></p>}
        {branch.receipt_header && <p>{branch.receipt_header}</p>}
        <p className="mt-2 font-bold">{note ? 'Credit Note / إشعار دائن' : !company.vat_number ? 'Receipt / إيصال' : customer.type === 'B2B' ? 'Tax Invoice / فاتورة ضريبية' : 'Simplified Tax Invoice / فاتورة ضريبية مبسطة'}</p>
      </div>
      <div className="my-2 border-y border-dashed border-black py-1">
        <Row label="No. / رقم" value={note?.number ?? sale.number} />
        {note && <Row label="For invoice / للفاتورة" value={sale.number} />}
        <Row label="Date / التاريخ" value={when(note?.returned_at ?? sale.sold_at)} />
        <Row label="Cashier / الكاشير" value={note?.user ?? sale.cashier} />
        {note && <Row label="Reason / السبب" value={note.reason} />}
        {!customer.is_walk_in && <Row label="Customer / العميل" value={customer.name} />}
        {customer.vat_number && <Row label="Customer VAT" value={customer.vat_number} />}
      </div>
      {note?.lines.map((l) => (
        <div key={l.id} className="mb-1.5">
          <p>{l.name}</p>
          {l.name_ar && <p dir="rtl">{l.name_ar}</p>}
          <Row label={note.kind === 'note' ? 'Price lowered / تخفيض السعر' : `${plain(l.quantity)} ${l.unit_name}`} value={money(l.total)} />
          {l.serials.length > 0 && <p className="break-words">S/N: {l.serials.join(', ')}</p>}
        </div>
      ))}
      {!note && sale.lines.map((l) => (
        <div key={l.id} className="mb-1.5">
          <p>{l.name}</p>
          {l.name_ar && <p dir="rtl">{l.name_ar}</p>}
          <Row label={`${plain(l.quantity)} ${l.unit_name} × ${money(l.unit_price)}`} value={money(l.total)} />
          {Number(l.discount) > 0 && <Row label="Discount / خصم" value={`−${money(l.discount)}`} />}
          {l.serials.length > 0 && <p className="break-words">S/N: {l.serials.join(', ')}</p>}
          {l.exemption_reason && <p>{l.exemption_reason}</p>}
        </div>
      ))}
      <div className="border-t border-dashed border-black pt-1">
        {!note && Number(sale.discount) > 0 && <Row label="Total discount / الخصم" value={money(sale.discount)} />}
        <Row label="Before VAT / قبل الضريبة" value={money((note ?? sale).net)} />
        <Row label="VAT / الضريبة" value={money((note ?? sale).tax)} />
        {Number((note ?? sale).rounding) !== 0 && <Row label="Rounding / التقريب" value={money((note ?? sale).rounding)} />}
        <Row strong label={`Total / الإجمالي ${company.currency}`} value={money((note ?? sale).total)} />
        {note?.refunds.map((p) => <Row key={p.method} label={`Refund / استرداد (${methodNames[p.method]})`} value={money(p.amount)} />)}
        {!note && sale.payments.map((p) => <Row key={p.method} label={methodNames[p.method]} value={money(p.amount)} />)}
        {!note && Number(sale.change) > 0 && <><Row label="Cash given / المدفوع نقداً" value={money(sale.tendered)} /><Row label="Change / الباقي" value={money(sale.change)} /></>}
      </div>
      <p className="mt-3 text-center">{branch.receipt_footer || 'Thank you / شكراً لكم'}</p>
    </div>
  )
}

/** Keeps a copy of the receipt beside the app. Only that copy is visible to the printer (see index.css). */
export function PrintButton({ sale, primary, hint }: { sale: SaleDetail; primary?: boolean; hint?: string }) {
  const { t } = useI18n()
  return (
    <>
      <Button variant={primary ? 'primary' : 'outline'} onClick={() => window.print()}><Printer size={16} /> {t('Print')}{hint && ` (${hint})`}</Button>
      {createPortal(<div className="print-area"><Receipt sale={sale} /></div>, document.body)}
    </>
  )
}
