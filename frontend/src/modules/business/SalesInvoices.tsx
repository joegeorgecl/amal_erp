import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams, useSearchParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, Field, Input, Select, Switch, Table } from '../../components/ui'
import { chosenPayload, chosenReady, pieces, SerialFields, SerialList } from '../../components/Serials'
import { api, readError } from '../../lib/api'
import { amount, decimalsOf, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { rounding, scale, unscale } from '../pos/cart'
import { Receipt } from '../pos/Receipt'
import { methodNames, type Method, type ReturnDetail, type SaleDetail } from '../pos/types'
import { livePayments } from './accounting'
import { useCompany, useMe } from './data'
import { date, Facts, Sum, today } from './documents'
import { PriceNoteForm } from './PriceNote'
import { Both, PrintSheet } from './PrintSheet'
import { Records, when } from './Sales'
import { received } from './SalesForm'
import { Chips, ListTotals, periodChips, statusChips, type Period, type Status } from './ListTotals'

type SaleRow = { id: number; number: string; sold_at: string; total: string; due: string; due_date: string | null; overdue: boolean; reference: string | null; returned: string | null; goods_back: boolean; customer: string; branch: string; cashier: string; methods: Method[] }

function SaleBadge({ total, due, returned, overdue, goods_back = true }: { total: string; due: string; returned?: string | null; overdue?: boolean; goods_back?: boolean }) {
  const { t } = useI18n()
  if (goods_back && Number(returned) >= Number(total) && Number(total) > 0) return <Badge tone="amber">{t('Returned')}</Badge>
  if (Number(due) > 0) return <Badge tone={overdue ? 'red' : 'violet'}>{t(overdue ? 'Overdue' : Number(due) < Number(total) ? 'Partly paid' : 'Not paid')}</Badge>
  return goods_back && Number(returned) ? <Badge tone="amber">{t('Partly returned')}</Badge> : <Badge tone="green">{t('Paid')}</Badge>
}

/** Invoices written here, or the bills from the till. */
export function SalesList({ kind }: { kind: 'invoice' | 'till' }) {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  const [status, setStatus] = useState<Status>('')
  const [period, setPeriod] = useState<Period>('')
  const invoice = kind === 'invoice'
  const base = invoice ? '/sales-invoices' : '/sales'
  const [params, setParams] = useSearchParams()
  const filters = { company_id: company.id, kind, status: invoice ? status : '', period }
  if (invoice && can('sales.invoice') && params.has('drafts')) return <Drafts onClose={() => setParams({})} />
  return (
    <Records<SaleRow> key={status + period} path="sales" params={filters}
      summary={(search) => <ListTotals path="sales" params={filters} search={search} countLabel={invoice ? 'Invoices' : 'Bills'} dueLabel={invoice ? 'Still to receive' : undefined} />} title={invoice ? 'Sales Invoices' : 'POS Sales'} subtitle={invoice ? 'Invoices for customers who order, take delivery or pay later' : 'Finished bills from the billing screen'}
      action={invoice && can('sales.invoice') ? 'New Invoice' : undefined} onAction={() => open('/sales-invoices/new')}
      tools={<div className="flex flex-wrap items-center gap-3">
        {invoice && <Chips label="Status" value={status} options={statusChips} onChange={setStatus} />}
        <Chips label="Date" value={period} options={periodChips} onChange={setPeriod} />
        {invoice && can('sales.invoice') && <Button onClick={() => setParams({ drafts: '' })}>{t('Unfinished invoices')}</Button>}
      </div>}
      columns={[
        { header: 'Number', cell: (s) => <><p className="font-mono">{s.number}</p>{s.reference && <p className="text-xs text-slate-500">{s.reference}</p>}</> },
        { header: 'Date', cell: (s) => when(s.sold_at) },
        { header: 'Customer', cell: (s) => <><p>{s.customer}</p><p className="text-xs text-slate-500">{s.branch} · {s.cashier}</p></> },
        ...(invoice ? [] : [{ header: 'Payment', cell: (s: SaleRow) => s.methods.map((m) => t(methodNames[m])).join(' + ') || '–' }]),
        { header: 'Total', cell: (s) => <span dir="ltr" className="font-medium whitespace-nowrap">{money(company.currency, s.total)}</span> },
        ...(invoice ? [{ header: 'Still to receive', cell: (s: SaleRow) => <><p dir="ltr" className="whitespace-nowrap">{money(company.currency, s.due)}</p>{s.due_date && Number(s.due) > 0 && <p className="text-xs text-slate-500">{date(s.due_date)}</p>}</> }] : []),
        { header: 'Status', cell: (s) => <SaleBadge {...s} /> },
        { header: '', cell: (s) => <Button variant="ghost" onClick={() => open(`${base}/${s.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

type Draft = { id: number; created_at: string; customer: string | null; branch: string; user: string; reference: string | null; total: string }
function Drafts({ onClose }: { onClose: () => void }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const open = useOpen()
  return (
    <Records<Draft> path="sales-documents" params={{ company_id: company.id, type: 'draft' }} title="Unfinished invoices" subtitle="Saved to finish later. They have no number and change neither stock nor money." action="New Invoice" onAction={() => open('/sales-invoices/new')}
      tools={<Button onClick={onClose}>{t('Back to invoices')}</Button>}
      columns={[
        { header: 'Date', cell: (d) => when(d.created_at) },
        { header: 'Customer', cell: (d) => <><p>{d.customer ?? t('Not chosen yet')}</p><p className="text-xs text-slate-500">{d.branch} · {d.user}</p></> },
        { header: "Customer's order number", cell: (d) => d.reference ?? '–' },
        { header: 'Total', cell: (d) => <span dir="ltr" className="font-medium whitespace-nowrap">{money(company.currency, d.total)}</span> },
        { header: '', cell: (d) => <Button variant="ghost" onClick={() => open(`/sales-invoices/new?from=${d.id}`)}>{t('Continue')}</Button> },
      ]} />
  )
}

const buyer = (customer: SaleDetail['customer']) => ({ label: 'Customer', name: customer.name, lines: [customer.name_ar, [customer.building_number, customer.street, customer.district, customer.city, customer.postal_code].filter(Boolean).join(', '), customer.mobile, customer.vat_number && `VAT ${customer.vat_number}`] })
const day = (v: string) => v.slice(0, 10).split('-').reverse().join('/')
const moment = (v: string) => new Date(v).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' })

const rounded = (value: string, cash: (v: string) => string): [string, string][] => (Number(value) ? [['Rounding', cash(value)]] : [])

export function InvoiceA4({ sale }: { sale: SaleDetail }) {
  const { company, branch, customer } = sale
  const cash = (v: string) => amount(company.currency, v)
  return (
    <PrintSheet title={company.vat_number ? (customer.type === 'B2B' ? 'Tax Invoice' : 'Simplified Tax Invoice') : 'Invoice'} branch={branch.name} number={sale.number} company={company} address={[branch.name, branch.address, branch.city, branch.phone]}
      party={buyer(customer)}
      facts={[['Date', moment(sale.sold_at)], ['Pay before', sale.due_date && day(sale.due_date)], ["Customer's order number", sale.reference], ['Delivery note', sale.delivery_number], ['Salesperson', sale.salesperson]]}
      rows={sale.lines} columns={[
        { header: 'Product', cell: (l) => <><Both line={l} />{l.exemption_reason && <span className="block text-slate-600">{l.exemption_reason}</span>}</> },
        { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true },
        { header: 'Price', cell: (l) => <>{cash(l.unit_price)}{l.price_includes_tax && Number(l.tax_rate) > 0 && <span className="block text-[10px] text-slate-600">incl. VAT</span>}</>, number: true },
        { header: 'Discount', cell: (l) => cash(l.discount), number: true },
        { header: 'Before tax', cell: (l) => cash(l.net), number: true },
        { header: 'Tax', cell: (l) => <>{cash(l.tax)} <span className="text-slate-600">({Number(l.tax_rate)}%)</span></>, number: true },
        { header: 'Total', cell: (l) => cash(l.total), number: true },
      ]}
      totals={[
        ...(Number(sale.discount) > 0 ? [['Discount', cash(sale.discount)] as [string, string]] : []), ['Before tax', cash(sale.net)], ['Tax', cash(sale.tax)], ...rounded(sale.rounding, cash),
        ['Total', `${company.currency} ${cash(sale.total)}`], ...(Number(sale.due) > 0 ? [['Still to pay', cash(sale.due)] as [string, string]] : []),
      ]}
      note={[sale.note, branch.receipt_footer].filter(Boolean).join('\n')} terms={sale.terms} bank={company} sign={['Received by', 'Signature']} />
  )
}

function CreditNoteA4({ note }: { note: ReturnDetail }) {
  const { sale } = note
  const cash = (v: string) => amount(sale.company.currency, v)
  return (
    <PrintSheet title="Credit Note" branch={sale.branch.name} number={note.number} company={sale.company} address={[sale.branch.name, sale.branch.address, sale.branch.city, sale.branch.phone]} party={buyer(sale.customer)}
      facts={[['Date', moment(note.returned_at)], ['For invoice', sale.number], ['Invoice date', moment(sale.sold_at)], ['Reason', note.reason], ['Created by', note.user]]}
      rows={note.lines} columns={[
        { header: 'Product', cell: (l) => <><Both line={l} />{l.exemption_reason && <span className="block text-slate-600">{l.exemption_reason}</span>}</> },
        ...(note.kind === 'note' ? [] : [{ header: 'Quantity', cell: (l: ReturnDetail['lines'][number]) => `${plain(l.quantity)} ${l.unit_name}`, number: true }]),
        { header: 'Before tax', cell: (l) => cash(l.net), number: true },
        { header: 'Tax', cell: (l) => <>{cash(l.tax)} <span className="text-slate-600">({Number(l.tax_rate)}%)</span></>, number: true },
        { header: 'Total', cell: (l) => cash(l.total), number: true },
      ]}
      totals={[['Before tax', cash(note.net)], ['Tax', cash(note.tax)], ...rounded(note.rounding, cash), ['Total', `${sale.company.currency} ${cash(note.total)}`], ...note.refunds.map((r) => [refundNames[r.method], cash(r.amount)] as [string, string])]} sign={['Received by', 'Signature']} />
  )
}
const refundNames: Record<Method, string> = { cash: 'Cash given back', card: 'Refunded to card', bank: 'Refunded by bank transfer', credit: 'Taken off what was owed' }

export function ReturnPage() {
  const { t } = useI18n()
  const id = Number(useParams().id)
  const open = useOpen()
  const { data: r, error } = useQuery({ queryKey: ['sale-return', id], queryFn: async () => (await api.get<ReturnDetail>(`sale-returns/${id}`)).data })
  const cash = (v: string) => money(r!.sale.company.currency, v)
  return (
    <DocPage title={r?.number ?? '…'} onClose={() => open(r?.kind === 'note' ? '/credit-notes' : '/sales-returns')} actions={r && <>
      <Button onClick={() => open(`${r.sale.is_invoice ? '/sales-invoices' : '/sales'}/${r.sale.id}`)}>{t('Open invoice')}</Button>
      {r.sale.can_print && <PrintAction label="Print receipt" auto={!r.sale.is_invoice}><Receipt sale={r.sale} note={r} /></PrintAction>}
      {r.sale.can_print && <PrintAction label="Print credit note" auto={r.sale.is_invoice}><CreditNoteA4 note={r} /></PrintAction>}
    </>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {r && <>
        <Panel><Facts items={[['Customer', r.sale.customer.name], ['For invoice', r.sale.number], ['Date', when(r.returned_at)], ['Branch', r.sale.branch.name], ['Created by', r.user], ['Reason', r.reason]]} /></Panel>
        <Table rows={r.lines} columns={[
          { header: 'Product', cell: (l) => <><p>{l.name}</p>{l.name_ar && <p className="text-xs text-slate-500"><bdi>{l.name_ar}</bdi></p>}<SerialList serials={l.serials} /></> },
          ...(r.kind === 'note' ? [] : [{ header: 'Quantity', cell: (l: ReturnDetail['lines'][number]) => `${plain(l.quantity)} ${l.unit_name}` }]),
          { header: 'Tax', cell: (l) => <span dir="ltr">{cash(l.tax)}</span> },
          { header: 'Total', cell: (l) => <span dir="ltr" className="font-medium">{cash(l.total)}</span> },
        ]} />
        <div className="ms-auto w-full max-w-md space-y-2 text-sm">
          <Sum label="Before tax" value={cash(r.net)} />
          <Sum label="Tax" value={cash(r.tax)} />
          {Number(r.rounding) !== 0 && <Sum label="Rounding" value={cash(r.rounding)} />}
          <Sum strong label="Total" value={cash(r.total)} />
          {r.refunds.map((x) => <Sum key={x.method} label={refundNames[x.method]} value={cash(x.amount)} />)}
        </div>
      </>}
    </DocPage>
  )
}

export function SalePage({ base }: { base: string }) {
  const { t } = useI18n()
  const { can } = useMe()
  const id = Number(useParams().id)
  const client = useQueryClient()
  const open = useOpen()
  const [params] = useSearchParams()
  const [mode, setMode] = useState<'view' | 'pay' | 'return' | 'credit'>(params.get('do') === 'return' ? 'return' : params.get('do') === 'credit' ? 'credit' : 'view')
  const [uuid, setUuid] = useState('')
  const { data: sale, error } = useQuery({ queryKey: ['sale', id], queryFn: async () => (await api.get<SaleDetail>(`sales/${id}`)).data })
  if (!sale) return <DocPage title="…" onClose={() => open(base)}><ErrorNote message={error ? readError(error).message : undefined} /></DocPage>
  if (mode === 'return' && sale.can_return) return <ReturnGoods sale={sale} onClose={() => setMode('view')} />
  if (mode === 'credit' && sale.can_credit) return (
    <PriceNoteForm title="Credit Note" save="Save credit note" description={`${sale.number} · ${sale.customer.name}`} help="The customer keeps the goods and pays less. Enter how much to take off each product." currency={sale.company.currency} lines={sale.lines}
      methods={(sale.is_invoice ? ['bank', 'cash', 'card'] as const : ['cash', 'card', 'bank'] as const).map((m) => [m, methodNames[m]])} onClose={() => setMode('view')}
      onSave={async (d, print) => open(`/credit-notes/${(await api.post<{ id: number }>(`sales/${sale.id}/credit-notes`, { ...d, lines: d.lines.map((l) => ({ sale_line_id: l.id, amount: l.amount })) })).data.id}`, print)} />
  )
  const cash = (v: string) => money(sale.company.currency, v)
  const left = sale.lines.some((l) => Number(l.returned) < Number(l.quantity))
  const returned = sale.returns.reduce((s, r) => s + Number(r.total), 0)
  return (
    <DocPage title={sale.number} status={<SaleBadge total={sale.total} due={sale.due} returned={String(returned)} goods_back={sale.returns.some((r) => r.kind === 'return')} />} onClose={() => open(base)} onNew={sale.is_invoice && can('sales.invoice') ? () => open('/sales-invoices/new') : undefined}
      actions={<>
        {sale.can_return && left && <Button onClick={() => setMode('return')}>{t('Return goods')}</Button>}
        {sale.can_credit && returned < Number(sale.total) && <Button onClick={() => setMode('credit')}>{t('Credit Note')}</Button>}
        {sale.can_print && <PrintAction label="Print receipt" auto={!sale.is_invoice}><Receipt sale={sale} /></PrintAction>}
        {sale.can_print && <PrintAction label="Print invoice" auto={sale.is_invoice}><InvoiceA4 sale={sale} /></PrintAction>}
        {sale.can_receive && <Button variant="primary" onClick={() => { setUuid(crypto.randomUUID()); setMode('pay') }}>{t('Record payment')}</Button>}
      </>}>
      <Panel><Facts items={[['Number on the receipt', sale.offline_number], ['Customer', sale.customer.name], ['VAT number', sale.customer.vat_number], ['Date', when(sale.sold_at)], ['Pay before', sale.due_date && date(sale.due_date)], ['Branch', sale.branch.name], ['Salesperson', sale.salesperson], ['Created by', sale.cashier], ["Customer's order number", sale.reference], ['Order', sale.document_number], ['Delivery note', sale.delivery_number], ['Note', sale.note]]} /></Panel>
      <Table rows={sale.lines} columns={[
        { header: 'Product', cell: (l) => <><p>{l.name}</p>{l.name_ar && <p className="text-xs text-slate-500"><bdi>{l.name_ar}</bdi></p>}<SerialList serials={l.serials} /></> },
        { header: 'Quantity', cell: (l) => <>{plain(l.quantity)} {l.unit_name}{Number(l.returned) > 0 && <p className="text-xs text-red-600">{t('Returned')}: {plain(l.returned)}</p>}</> },
        { header: 'Price', cell: (l) => <span dir="ltr">{cash(l.unit_price)}</span> },
        { header: 'Discount', cell: (l) => <span dir="ltr">{cash(l.discount)}</span> },
        { header: 'Tax', cell: (l) => <span dir="ltr">{cash(l.tax)}</span> },
        { header: 'Total', cell: (l) => <span dir="ltr" className="font-medium">{cash(l.total)}</span> },
      ]} />
      <div className="ms-auto w-full max-w-md space-y-2 text-sm">
        <Sum label="Before tax" value={cash(sale.net)} />
        <Sum label="Tax" value={cash(sale.tax)} />
        {Number(sale.rounding) !== 0 && <Sum label="Rounding" value={cash(sale.rounding)} />}
        <Sum strong label="Total" value={cash(sale.total)} />
        {livePayments(sale.received).map((p) => <div key={p.id} className="flex justify-between text-slate-600"><span>{t('Paid')} · {t(methodNames[p.method])} · {p.paid_on ? date(p.paid_on) : when(sale.sold_at)} {p.reference}</span><span dir="ltr">{cash(p.amount)}</span></div>)}
        {sale.returns.map((r) => <div key={r.id} className="flex justify-between text-slate-600"><span>{t(r.kind === 'note' ? 'Credit Note' : 'Returned')} · {can('sales.view') || can('sales.return') ? <button type="button" className="font-mono text-brand underline" onClick={() => open(`${r.kind === 'note' && can('sales.view') ? '/credit-notes' : '/sales-returns'}/${r.id}`)}>{r.number}</button> : <span className="font-mono">{r.number}</span>} · {r.reason}</span><span dir="ltr">{cash(r.total)}</span></div>)}
        <Sum strong label="Still to receive" value={cash(sale.due)} />
      </div>
      {sale.terms && <Panel title="Terms and conditions"><p dir="auto" className="text-sm whitespace-pre-line">{sale.terms}</p></Panel>}
      {mode === 'pay' && <FormSheet title="Record payment" description={`${sale.number} · ${sale.customer.name}`} initial={{ method: 'bank', amount: plain(sale.due), paid_on: today() }} onClose={() => setMode('view')}
        fields={[
          { name: 'method', label: 'Payment', type: 'select', required: true, options: received.map((m) => ({ value: m, label: t(methodNames[m]) })) },
          { name: 'amount', label: 'Amount', type: 'number', required: true },
          { name: 'paid_on', label: 'Date', type: 'date', required: true },
          { name: 'reference', label: 'Reference', placeholder: t('Cheque or transfer number') },
        ]}
        onSubmit={async (v) => { await api.post(`sales/${sale.id}/payments`, { ...v, uuid }); await client.invalidateQueries() }} />}
    </DocPage>
  )
}

function ReturnGoods({ sale, onClose }: { sale: SaleDetail; onClose: () => void }) {
  const { t } = useI18n()
  const client = useQueryClient()
  const open = useOpen()
  const [uuid] = useState(() => crypto.randomUUID())
  const [quantities, setQuantities] = useState<Record<number, string>>({})
  const [restock, setRestock] = useState(true)
  const [reason, setReason] = useState('')
  const [method, setMethod] = useState<Method>(sale.is_invoice ? 'bank' : 'cash')
  const [serials, setSerials] = useState<Record<number, string[]>>({})
  const lines = sale.lines.filter((l) => Number(quantities[l.id]) > 0)
  const need = (l: SaleDetail['lines'][number]) => pieces(quantities[l.id], l.factor)
  const numbered = lines.filter((l) => l.serials_out.length > 0)
  // For display only. The server works out the exact refund.
  const goods = lines.reduce((s, l) => s + ((Number(l.total) - Number(l.credited)) * Number(quantities[l.id])) / (Number(l.quantity) - Number(l.returned)), 0)
  const places = decimalsOf(sale.company.currency)
  const gone = scale((goods + sale.lines.reduce((s, l) => s + Number(l.credited), 0)).toFixed(4), places)
  const target = gone >= scale(sale.net, places) + scale(sale.tax, places) ? scale(sale.total, places) : gone + rounding(gone, sale.company, places)
  const refund = Math.max(0, Math.min(Number(unscale(target, places)), Number(sale.total)) - sale.returns.reduce((s, r) => s + Number(r.total), 0))
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<{ id: number }>(`sales/${sale.id}/returns`, { uuid, reason, method, lines: lines.map((l) => ({ sale_line_id: l.id, quantity: quantities[l.id], restock, serials: chosenPayload(serials[l.id], need(l), l.serials_out) })) })).data.id }),
    onSuccess: async ({ id, print }) => { await client.invalidateQueries(); open(`/sales-returns/${id}`, print) },
  })
  const left = (l: SaleDetail['lines'][number]) => Math.round((Number(l.quantity) - Number(l.returned)) * 1000) / 1000
  return (
    <DocPage title="Return goods" description={`${sale.number} · ${sale.customer.name}`} onClose={onClose} actions={<SaveButtons form="return" label="Save return" disabled={!lines.length || numbered.some((l) => !chosenReady(serials[l.id], need(l), l.serials_out)) || save.isPending} />}>
      <DocForm id="return" dirty={lines.length > 0 && !save.isSuccess} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        <Table rows={sale.lines} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Sold', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Can be returned', cell: (l) => left(l) },
          { header: 'Return now', cell: (l) => <Input type="number" min={0} max={left(l)} step="any" disabled={left(l) <= 0} placeholder="0" aria-label={`${t('Quantity')} ${l.name}`} className="w-28!" value={quantities[l.id] ?? ''} onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))} /> },
          { header: 'Total', cell: (l) => <span dir="ltr">{money(sale.company.currency, l.total)}</span> },
        ]} />
        {numbered.map((l) => <Panel key={l.id} title={`${t('Serial numbers that come back')} · ${l.name}`}><SerialFields name={l.name} choices={l.serials_out} value={serials[l.id]} need={need(l)} onChange={(s) => setSerials((all) => ({ ...all, [l.id]: s }))} /></Panel>)}
        <div className="grid items-start gap-6 lg:grid-cols-2">
          <Panel>
            <div className="space-y-4">
              <Field label="Reason" required>{(f) => <Input id={f} required maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />}</Field>
              <Field label="Refund by" required hint={t('An unpaid credit bill is reduced first. Only money already paid is handed back.')}>{(f) => <Select id={f} value={method} onChange={(e) => setMethod(e.target.value as Method)}>{received.map((m) => <option key={m} value={m}>{t(methodNames[m])}</option>)}</Select>}</Field>
            </div>
          </Panel>
          <Panel>
            <div className="mb-4 flex items-center justify-between"><div><p className="text-sm font-semibold">{t('Put back into stock')}</p><p className="text-xs text-slate-500">{t('Turn off if the goods are damaged and cannot be sold again')}</p></div><Switch checked={restock} onChange={setRestock} label={t('Put back into stock')} /></div>
            <Sum strong label="Total" value={money(sale.company.currency, refund)} />
          </Panel>
        </div>
      </DocForm>
    </DocPage>
  )
}
