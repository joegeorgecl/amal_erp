import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams, useSearchParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, Field, Input, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { unscale } from '../pos/cart'
import { livePayments } from './accounting'
import { useCompany, useMe } from './data'
import { pieces, SerialFields, SerialList } from '../../components/Serials'
import { BranchField, date, dueAfter, emptyPricing, Facts, piecesOf, PricingEditor, serialsReady, Sum, today, useBranchChoice, usePricing, VendorField, type Pricing } from './documents'
import { PriceNoteForm } from './PriceNote'
import { Both, PrintSheet } from './PrintSheet'
import type { Receipt } from './PurchaseOrders'
import { Records, when } from './Sales'
import { BatchFields, BatchList, batchesReady, batchPayload, type Batch } from './Expiry'
import { Chips, ListTotals, periodChips, statusChips, type Period, type Status } from './ListTotals'

type PurchaseRow = { id: number; number: string; vendor_invoice_number: string; invoice_date: string; due_date: string | null; total: string; due: string; returned: string | null; vendor: string; branch: string; overdue: boolean }
type Purchase = {
  id: number; number: string; vendor_invoice_number: string; invoice_date: string; due_date: string | null; discount: string; net: string; tax: string; rounding: string; total: string; due: string; tax_recoverable: boolean
  note: string | null; vendor: { id: number; name: string }; branch: string; user: string; receipt_number: string | null
  lines: { id: number; name: string; unit_name: string; quantity: string; unit_price: string; total: string; returned: string; credited: string; batches: Batch[]; factor: number; tracks_serials: boolean; serials: string[]; serials_here: string[] }[]
  charges: { id: number; name: string; tax_rate: string; net: string; tax: string; total: string }[]
  payments: { id: number; method: 'cash' | 'bank'; amount: string; paid_on: string; reference: string | null; voucher_id: number | null }[]
  returns: { id: number; kind: 'return' | 'note'; number: string; created_at: string; reason: string; total: string }[]
  can: { pay: boolean; return: boolean }
}
const methods = { cash: 'Cash', bank: 'Bank transfer' }

function DueBadge({ due, total, overdue }: { due: string; total: string; overdue?: boolean }) {
  const { t } = useI18n()
  const open = Number(due)
  if (open < 0) return <Badge tone="violet">{t('Vendor owes you')}</Badge>
  if (!open) return <Badge tone="green">{t('Settled')}</Badge>
  return <Badge tone={overdue ? 'red' : 'amber'}>{t(overdue ? 'Overdue' : open < Number(total) ? 'Partly paid' : 'Not paid')}</Badge>
}

export function Purchases() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const [status, setStatus] = useState<Status>('')
  const [period, setPeriod] = useState<Period>('')
  const open = useOpen()
  const filters = { company_id: company.id, status, period }
  return (
      <Records<PurchaseRow> key={status + period} path="purchases" title="Purchase Invoices" subtitle="Vendor bills. Goods bought without an order are added to stock here." params={filters}
        summary={(search) => <ListTotals path="purchases" params={filters} search={search} countLabel="Invoices" dueLabel="Still to pay" />}
        action={can('purchases.manage') ? 'New Purchase' : undefined} onAction={() => open('/purchases/new')}
        tools={<div className="flex flex-wrap items-center gap-3"><Chips label="Status" value={status} options={statusChips} onChange={setStatus} /><Chips label="Date" value={period} options={periodChips} onChange={setPeriod} /></div>}
        columns={[
          { header: 'Number', cell: (p) => <><p className="font-mono">{p.number}</p><p className="text-xs text-slate-500">{p.vendor_invoice_number}</p></> },
          { header: 'Date', cell: (p) => date(p.invoice_date) },
          { header: 'Vendor', cell: (p) => <><p>{p.vendor}</p><p className="text-xs text-slate-500">{p.branch}</p></> },
          { header: 'Total', cell: (p) => <span dir="ltr" className="font-medium whitespace-nowrap">{money(company.currency, p.total)}</span> },
          { header: 'Still to pay', cell: (p) => <><p dir="ltr" className="whitespace-nowrap">{money(company.currency, p.due)}</p>{p.due_date && Number(p.due) > 0 && <p className="text-xs text-slate-500">{date(p.due_date)}</p>}</> },
          { header: 'Status', cell: (p) => <DueBadge {...p} /> },
          { header: '', cell: (p) => <Button variant="ghost" onClick={() => open(`/purchases/${p.id}`)}>{t('Open')}</Button> },
        ]} />
  )
}

export function NewPurchase() {
  const open = useOpen()
  const receiptId = Number(useSearchParams()[0].get('receipt'))
  const { data: receipt, error } = useQuery({ queryKey: ['goods-receipt', receiptId], enabled: receiptId > 0, queryFn: async () => (await api.get<Receipt>(`goods-receipts/${receiptId}`)).data })
  const close = () => open(receiptId ? `/goods-receipts/${receiptId}` : '/purchases')
  if (receiptId && !receipt) return <DocPage title="Enter vendor invoice" onClose={close}><ErrorNote message={error ? readError(error).message : undefined} /></DocPage>
  return <PurchaseForm receipt={receipt} onClose={close} onSaved={(id, print) => open(`/purchases/${id}`, print)} />
}

/** A vendor invoice: for a goods receipt, or for goods that arrive together with the invoice. */
function PurchaseForm({ receipt, onClose, onSaved }: { receipt?: Receipt; onClose: () => void; onSaved: (id: number, print: boolean) => void }) {
  const { t } = useI18n()
  const { can } = useMe()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const branchId = receipt?.branch_id ?? choice.branch?.id ?? 0
  const [vendor, setVendor] = useState(receipt?.vendor.id ?? 0)
  const [number, setNumber] = useState('')
  const [invoiceDate, setInvoiceDate] = useState(today())
  const [days, setDays] = useState<number | null>(null)
  const [typedDue, setDueDate] = useState<string | null>(null)
  const dueDate = typedDue ?? dueAfter(invoiceDate, days)
  const [method, setMethod] = useState('')
  const [paid, setPaid] = useState('')
  const initial: Pricing = receipt ? {
    withTax: receipt.with_tax, includeTax: receipt.prices_include_tax, discount: Number(receipt.discount) ? plain(receipt.discount) : '', rounding: '',
    lines: receipt.lines.map((l) => ({ key: l.id, unit: l.id, quantity: l.quantity, price: plain(l.unit_price), discount: Number(l.discount) ? plain(l.discount) : '', product: { id: l.id, name: l.name, name_ar: l.name_ar, tax_rate: l.tax_rate, units: [{ id: l.id, name: l.unit_name, factor: 1 }] } })),
  } : emptyPricing
  const [first] = useState(initial)
  const pricing = usePricing(first)
  const total = unscale(pricing.total, pricing.places)
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<Purchase>('purchases', {
      ...pricing.payload, uuid, branch_id: branchId, ...(receipt ? { goods_receipt_id: receipt.id } : { vendor_id: vendor }), vendor_invoice_number: number, invoice_date: invoiceDate, due_date: dueDate || null,
      rounding: pricing.value.rounding || '0', charges: pricing.charges, ...(method && { payment: { method, amount: paid || total } }),
      lines: pricing.value.lines.map((l) => ({ ...(receipt ? { goods_receipt_line_id: l.key } : { product_unit_id: l.unit, quantity: l.quantity, batches: l.product.tracks_expiry ? batchPayload(l.batches) : undefined, serials: l.product.tracks_serials ? l.serials : undefined }), unit_price: l.price, discount: l.discount || '0' })),
    })).data.id }),
    onSuccess: async (p) => { await client.invalidateQueries(); onSaved(p.id, p.print) },
  })
  const error = save.error ? readError(save.error) : null
  const dated = !!receipt || pricing.value.lines.every((l) => (!l.product.tracks_expiry || batchesReady(l.batches, l.quantity)) && serialsReady(l))
  return (
    <DocPage title={receipt ? 'Enter vendor invoice' : 'New Purchase'} description={receipt && `${receipt.number} · ${receipt.vendor.name}`} onClose={onClose} actions={<SaveButtons form="purchase" label={receipt ? 'Save invoice' : 'Save and add to stock'} disabled={!pricing.ready || !dated || !vendor || !number || save.isPending} />}>
      <DocForm id="purchase" dirty={!save.isSuccess && (pricing.value !== first || !!number || vendor !== (receipt?.vendor.id ?? 0))} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={error?.message} />
        <Panel title="Invoice details"><div className="grid gap-4 sm:grid-cols-2">
          {!receipt && <><VendorField value={vendor} onChange={(v) => { setVendor(v?.id ?? 0); setDays(v?.credit_days ?? null); if (v) pricing.set({ withTax: !!v.vat_number }) }} /><BranchField choice={choice} label="Received at" /></>}
          <Field label="Vendor's invoice number" required error={error?.fields.vendor_invoice_number}>{(id) => <Input id={id} required maxLength={60} value={number} onChange={(e) => setNumber(e.target.value)} />}</Field>
          <Field label="Invoice date" required error={error?.fields.invoice_date}>{(id) => <Input id={id} type="date" required max={today()} value={invoiceDate} onChange={(e) => setInvoiceDate(e.target.value)} />}</Field>
        </div></Panel>
        <PricingEditor pricing={pricing} branchId={branchId} locked={!!receipt} invoice detail={(l, change) => receipt ? null : l.product.tracks_serials ? <SerialFields name={l.product.name} value={l.serials} need={piecesOf(l)} onChange={(serials) => change({ serials })} /> : l.product.tracks_expiry && <BatchFields name={l.product.name} value={l.batches} total={l.quantity} onChange={(batches) => change({ batches })} />} />
        <Panel title="Payment"><div className="grid gap-4 sm:grid-cols-3">
          {can('purchases.pay') && <Field label="Payment" hint={method === 'cash' ? t("Not from a cashier's drawer") : undefined}>{(id) => (
            <Select id={id} value={method} onChange={(e) => setMethod(e.target.value)}><option value="">{t('Pay later')}</option>{Object.entries(methods).map(([k, v]) => <option key={k} value={k}>{t(v)}</option>)}</Select>
          )}</Field>}
          {method && <Field label="Amount paid">{(id) => <Input id={id} type="number" min={0} step="any" placeholder={total} value={paid} onChange={(e) => setPaid(e.target.value)} />}</Field>}
          <Field label="Pay before" error={error?.fields.due_date}>{(id) => <Input id={id} type="date" min={invoiceDate} value={dueDate} onChange={(e) => setDueDate(e.target.value)} />}</Field>
        </div></Panel>
      </DocForm>
    </DocPage>
  )
}

export function PurchasePage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { can } = useMe()
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [params] = useSearchParams()
  const [mode, setMode] = useState<'view' | 'pay' | 'return' | 'debit'>(params.get('do') === 'return' ? 'return' : params.get('do') === 'debit' ? 'debit' : 'view')
  const [uuid, setUuid] = useState(() => crypto.randomUUID())
  const { data: p, error } = useQuery({ queryKey: ['purchase', id], queryFn: async () => (await api.get<Purchase>(`purchases/${id}`)).data })
  const cash = (v: string) => <span dir="ltr">{money(company.currency, v)}</span>
  if (p?.can.return && mode === 'return') return <ReturnForm purchase={p} onClose={() => setMode('view')} />
  if (p?.can.return && mode === 'debit') return (
    <PriceNoteForm title="Debit Note" save="Save debit note" description={`${p.number} · ${p.vendor.name}`} help="The vendor charges less and the goods stay with you. Enter how much to take off each product." currency={company.currency} lines={p.lines} onClose={() => setMode('view')}
      onSave={async (d, print) => open(`/debit-notes/${(await api.post<{ id: number }>(`purchases/${p.id}/debit-notes`, { uuid: d.uuid, reason: d.reason, lines: d.lines.map((l) => ({ purchase_line_id: l.id, amount: l.amount })) })).data.id}`, print)} />
  )
  const refund = !!p && Number(p.due) < 0
  return (
    <DocPage title={p?.number ?? '…'} status={p && <DueBadge due={p.due} total={p.total} />} onClose={() => open('/purchases')} onNew={can('purchases.manage') ? () => open('/purchases/new') : undefined} actions={p && <>
      <PrintAction auto><PurchasePrint p={p} /></PrintAction>
      {p.can.return && p.lines.some((l) => Number(l.returned) < Number(l.quantity)) && <Button onClick={() => setMode('return')}>{t('Return goods')}</Button>}
      {p.can.return && p.lines.some((l) => Number(l.credited) < Number(l.total)) && <Button onClick={() => setMode('debit')}>{t('Debit Note')}</Button>}
      {p.can.pay && Number(p.due) !== 0 && <Button variant="primary" onClick={() => { setUuid(crypto.randomUUID()); setMode('pay') }}>{t(refund ? 'Record refund' : 'Record payment')}</Button>}
    </>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {p && <>
        <Panel><Facts items={[['Vendor', p.vendor.name], ["Vendor's invoice number", p.vendor_invoice_number], ['Invoice date', date(p.invoice_date)], ['Pay before', p.due_date && date(p.due_date)], ['Branch', p.branch], ['Goods Received', p.receipt_number], ['Created by', p.user]]} /></Panel>
        <Table rows={p.lines} columns={[
          { header: 'Product', cell: (l) => <>{l.name}<BatchList batches={l.batches} /><SerialList serials={l.serials} /></> },
          { header: 'Quantity', cell: (l) => <>{plain(l.quantity)} {l.unit_name}{Number(l.returned) > 0 && <p className="text-xs text-red-600">{t('Returned')}: {plain(l.returned)}</p>}</> },
          { header: 'Price', cell: (l) => cash(l.unit_price) },
          { header: 'Total', cell: (l) => cash(l.total) },
        ]} />
        <div className="ms-auto w-full max-w-sm space-y-2 text-sm">
          {p.charges.map((c) => <div key={c.id} className="flex justify-between text-slate-600"><bdi>{c.name}</bdi><span dir="ltr">{money(company.currency, c.net)}</span></div>)}
          <Sum label="Before tax" value={money(company.currency, p.net)} />
          <Sum label="Tax" value={money(company.currency, p.tax)} />
          {Number(p.rounding) !== 0 && <Sum label="Rounding" value={money(company.currency, p.rounding)} />}
          <Sum strong label="Total" value={money(company.currency, p.total)} />
          {livePayments(p.payments).map((x) => <div key={x.id} className="flex justify-between text-slate-600"><span>{t(Number(x.amount) < 0 ? 'Refund' : 'Paid')} · {t(methods[x.method])} · {date(x.paid_on)} {x.reference}</span><span dir="ltr">{money(company.currency, x.amount)}</span></div>)}
          {p.returns.map((r) => <div key={r.id} className="flex justify-between text-slate-600"><span>{t(r.kind === 'note' ? 'Debit Note' : 'Returned')} · <button type="button" className="font-mono text-brand underline" onClick={() => open(`${r.kind === 'note' ? '/debit-notes' : '/purchase-returns'}/${r.id}`)}>{r.number}</button></span><span dir="ltr">{money(company.currency, r.total)}</span></div>)}
          <Sum strong label={refund ? 'Vendor owes you' : 'Still to pay'} value={money(company.currency, Math.abs(Number(p.due)))} />
        </div>
      </>}
      {p && mode === 'pay' && <FormSheet title={refund ? 'Record refund' : 'Record payment'} description={`${p.number} · ${p.vendor.name}`} initial={{ method: 'bank', amount: plain(p.due.replace('-', '')), paid_on: today() }} onClose={() => setMode('view')}
        fields={[
          { name: 'method', label: 'Payment', type: 'select', required: true, options: Object.entries(methods).map(([value, label]) => ({ value, label: t(label) })) },
          { name: 'amount', label: 'Amount', type: 'number', required: true },
          { name: 'paid_on', label: 'Date', type: 'date', required: true },
          { name: 'reference', label: 'Reference', placeholder: t('Cheque or transfer number') },
        ]}
        onSubmit={async (v) => { await api.post(`purchases/${p.id}/payments`, { ...v, uuid, refund }); await client.invalidateQueries() }} />}
    </DocPage>
  )
}

function PurchasePrint({ p }: { p: Purchase }) {
  const { company } = useCompany()
  const cash = (v: string) => amount(company.currency, v)
  return (
    <PrintSheet title="Purchase Invoice" branch={p.branch} number={p.number} party={{ label: 'Vendor', name: p.vendor.name }} facts={[["Vendor's invoice number", p.vendor_invoice_number], ['Invoice date', date(p.invoice_date)], ['Pay before', p.due_date && date(p.due_date)], ['Branch', p.branch], ['Created by', p.user]]}
      rows={p.lines} columns={[
        { header: 'Product', cell: (l) => <><Both line={l} /><BatchList batches={l.batches} /></> }, { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true }, { header: 'Price', cell: (l) => cash(l.unit_price), number: true }, { header: 'Total', cell: (l) => cash(l.total), number: true },
      ]}
      totals={[...p.charges.map((c) => [c.name, cash(c.net)] as [string, string]), ['Before tax', cash(p.net)], ['Tax', cash(p.tax)], ...(Number(p.rounding) ? [['Rounding', cash(p.rounding)] as [string, string]] : []), ['Total', `${company.currency} ${cash(p.total)}`]]} note={p.note} sign={['Received by', 'Signature']} />
  )
}

function ReturnForm({ purchase, onClose }: { purchase: Purchase; onClose: () => void }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const [quantities, setQuantities] = useState<Record<number, string>>({})
  const [reason, setReason] = useState('')
  const [serials, setSerials] = useState<Record<number, string[]>>({})
  const lines = purchase.lines.filter((l) => Number(quantities[l.id]) > 0)
  const numbered = lines.filter((l) => l.tracks_serials)
  const need = (l: Purchase['lines'][number]) => pieces(quantities[l.id], l.factor)
  const left = (l: Purchase['lines'][number]) => Math.round((Number(l.quantity) - Number(l.returned)) * 1000) / 1000
  // For display only. The server works out the exact amount.
  const credit = lines.reduce((s, l) => s + ((Number(l.total) - Number(l.credited)) * Number(quantities[l.id])) / (Number(l.quantity) - Number(l.returned)), 0)
  const save = useMutation({
    mutationFn: () => api.post(`purchases/${purchase.id}/returns`, { uuid, reason, lines: lines.map((l) => ({ purchase_line_id: l.id, quantity: quantities[l.id], serials: l.tracks_serials ? serials[l.id] : undefined })) }),
    onSuccess: async () => { await client.invalidateQueries(); onClose() },
  })
  return (
    <DocPage title="Return goods" description={`${purchase.number} · ${purchase.vendor.name}`} onClose={onClose} actions={<SaveButtons form="preturn" label="Save return" print={false} disabled={!lines.length || !reason || numbered.some((l) => (serials[l.id]?.length ?? 0) !== need(l)) || save.isPending} />}>
      <DocForm id="preturn" dirty={lines.length > 0 && !save.isSuccess} onSave={() => save.mutate()}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        <p className="text-sm text-slate-600">{t('The goods leave your stock and you owe the vendor less.')}</p>
        <Table rows={purchase.lines} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Can be returned', cell: (l) => left(l) },
          { header: 'Return now', cell: (l) => <Input type="number" min={0} max={left(l)} step="any" disabled={left(l) <= 0} placeholder="0" className="w-28!" aria-label={`${t('Quantity')} ${l.name}`} value={quantities[l.id] ?? ''} onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))} /> },
        ]} />
        {numbered.map((l) => <Panel key={l.id} title={`${t('Serial numbers that go back')} · ${l.name}`}><SerialFields name={l.name} value={serials[l.id]} need={need(l)} suggestions={l.serials_here} onChange={(s) => setSerials((all) => ({ ...all, [l.id]: s }))} /></Panel>)}
        <Field label="Reason" required>{(id) => <Input id={id} required maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />}</Field>
        <div className="ms-auto w-full max-w-sm"><Sum strong label="Total" value={money(company.currency, credit)} /></div>
      </DocForm>
    </DocPage>
  )
}

type ReturnRow = { id: number; number: string; created_at: string; reason: string; total: string; purchase_id: number; purchase_number: string; vendor: string; branch: string; user: string }
/** Goods that went back, or debit notes, which only lower the price. */
export function PurchaseReturns({ kind }: { kind: 'return' | 'note' }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const open = useOpen()
  const { can } = useMe()
  const note = kind === 'note'
  const base = note ? '/debit-notes' : '/purchase-returns'
  return (
      <Records<ReturnRow> path="purchase-returns" title={note ? 'Debit Notes' : 'Purchase Returns'} subtitle={note ? 'Invoices a vendor made cheaper afterwards, without goods going back' : 'Goods you sent back to vendors'} action={!can('purchases.manage') ? undefined : note ? 'New Debit Note' : 'New Purchase Return'} onAction={() => open(`${base}/new`)} params={{ company_id: company.id, kind }} columns={[
        { header: 'Number', cell: (r) => <><p className="font-mono">{r.number}</p><p className="font-mono text-xs text-slate-500">{r.purchase_number}</p></> },
        { header: 'Date', cell: (r) => when(r.created_at) },
        { header: 'Vendor', cell: (r) => <><p>{r.vendor}</p><p className="text-xs text-slate-500">{r.branch} · {r.user}</p></> },
        { header: 'Reason', cell: (r) => r.reason },
        { header: 'Total', cell: (r) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, r.total)}</span> },
        { header: '', cell: (r) => <Button variant="ghost" onClick={() => open(`${base}/${r.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}
