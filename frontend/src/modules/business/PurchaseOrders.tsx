import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams, useSearchParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { Badge, Button, ErrorNote, Field, Input, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, decimalsOf, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { useCompany, useMe } from './data'
import { BranchField, date, emptyPricing, Facts, PricingEditor, today, useBranchChoice, usePricing, VendorField, type PickProduct, type Pricing } from './documents'
import { pieces, SerialFields, SerialList } from '../../components/Serials'
import { BatchFields, BatchList, batchesReady, batchPayload, type Batch, type BatchInput } from './Expiry'
import { Both, PrintSheet } from './PrintSheet'
import { Records, when } from './Sales'

type OrderRow = { id: number; number: string; order_date: string; expected_date: string | null; total: string; status: string; vendor: string; branch: string; progress: 'none' | 'part' | 'all' }
type Order = {
  id: number; number: string; status: string; order_date: string; expected_date: string | null; with_tax: boolean; prices_include_tax: boolean; discount: string; net: string; tax: string; total: string; note: string | null
  branch_id: number; branch: string; user: string; purchase_request_id: number | null; request_number: string | null; vendor: { id: number; name: string }
  lines: { id: number; product_id: number; product_unit_id: number | null; name: string; name_ar: string | null; unit_name: string; quantity: string; unit_price: string; discount: string; tax_rate: string; total: string; received: string; tracks_expiry: boolean; tracks_serials: boolean; factor: number }[]
  receipts: { id: number; number: string; created_at: string; cancelled: boolean }[]
  can: Record<'edit' | 'approve' | 'receive' | 'cancel' | 'close', boolean>
}

const progressOf = (o: Order): OrderRow['progress'] =>
  o.lines.every((l) => Number(l.received) >= Number(l.quantity)) ? 'all' : o.lines.some((l) => Number(l.received) > 0) ? 'part' : 'none'

export function OrderBadge({ status, progress }: { status: string; progress?: OrderRow['progress'] }) {
  const { t } = useI18n()
  if (status === 'approved' && progress === 'all') return <Badge tone="green">{t('Received')}</Badge>
  if (status === 'approved' && progress === 'part') return <Badge tone="amber">{t('Partly received')}</Badge>
  const [tone, label] = ({ draft: ['slate', 'Draft'], approved: ['violet', 'Approved'], closed: ['green', 'Closed'], cancelled: ['red', 'Cancelled'] } as const)[status as 'draft'] ?? ['slate', status]
  return <Badge tone={tone}>{t(label)}</Badge>
}

export function PurchaseOrders() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  return (
      <Records<OrderRow> path="purchase-orders" title="Purchase Orders" subtitle="What you asked vendors to deliver. Stock changes only when the goods arrive." params={{ company_id: company.id }}
        action={can('purchases.manage') ? 'New Order' : undefined} onAction={() => open('/purchase-orders/new')} columns={[
          { header: 'Number', cell: (o) => <span className="font-mono">{o.number}</span> },
          { header: 'Date', cell: (o) => date(o.order_date) },
          { header: 'Vendor', cell: (o) => <><p>{o.vendor}</p><p className="text-xs text-slate-500">{o.branch}</p></> },
          { header: 'Expected', cell: (o) => date(o.expected_date) },
          { header: 'Total', cell: (o) => <span dir="ltr" className="font-medium whitespace-nowrap">{money(company.currency, o.total)}</span> },
          { header: 'Status', cell: (o) => <OrderBadge status={o.status} progress={o.progress} /> },
          { header: '', cell: (o) => <Button variant="ghost" onClick={() => open(`/purchase-orders/${o.id}`)}>{t('Open')}</Button> },
        ]} />
  )
}

/** What was asked for and is not ordered yet. `unit` is null when it cannot be ordered any more. */
type Asked = { id: number; number: string; note: string | null; needed_by: string | null; branch_id: number; branch: string; lines: { product: PickProduct; unit: number | null; name: string; quantity: string }[] }

export function NewPurchaseOrder() {
  const open = useOpen()
  const { t } = useI18n()
  const id = Number(useSearchParams()[0].get('request'))
  const { data, error } = useQuery({ queryKey: ['purchase-request', id, 'form'], enabled: id > 0, gcTime: 0, staleTime: Infinity, queryFn: async () => (await api.get<Asked>(`purchase-requests/${id}/form`)).data })
  if (error) return <ErrorNote message={readError(error).message} />
  if (id && !data) return <p className="p-6 text-sm text-slate-500">{t('Loading…')}</p>
  return <OrderForm key={id} asked={id ? data : undefined} onClose={() => open(id ? `/purchase-requests/${id}` : '/purchase-orders')} onSaved={(saved, print) => open(`/purchase-orders/${saved}`, print)} />
}

function OrderForm({ order, asked, onClose, onSaved }: { order?: Order; asked?: Asked; onClose: () => void; onSaved: (id: number, print: boolean) => void }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const branchId = order?.branch_id ?? asked?.branch_id ?? choice.branch?.id ?? 0
  const [vendor, setVendor] = useState(order?.vendor.id ?? 0)
  const [orderDate, setOrderDate] = useState(order?.order_date.slice(0, 10) ?? today())
  const [expected, setExpected] = useState(order?.expected_date?.slice(0, 10) ?? (asked?.needed_by && asked.needed_by.slice(0, 10) >= today() ? asked.needed_by.slice(0, 10) : ''))
  const [note, setNote] = useState(order?.note ?? '')
  const initial: Pricing = order ? {
    withTax: order.with_tax, includeTax: order.prices_include_tax, discount: Number(order.discount) ? plain(order.discount) : '', rounding: '',
    lines: order.lines.flatMap((l) => (l.product_unit_id === null ? [] : [{
      key: -l.id, unit: l.product_unit_id, quantity: plain(l.quantity), price: plain(l.unit_price), discount: Number(l.discount) ? plain(l.discount) : '',
      product: { id: l.product_id, name: l.name, name_ar: l.name_ar, tax_rate: Number(l.tax_rate), units: [{ id: l.product_unit_id, name: l.unit_name, factor: 1 }] },
    }])),
  } : asked ? { ...emptyPricing, lines: asked.lines.flatMap((l, i) => {
    const unit = l.unit !== null && l.product.units.find((u) => u.id === l.unit)
    return unit ? [{ key: -i - 1, product: l.product, unit: unit.id, quantity: plain(l.quantity), price: plain((Number(l.product.cost_price ?? 0) * unit.factor).toFixed(decimalsOf(company.currency))), discount: '' }] : []
  }) } : emptyPricing
  const gone = asked?.lines.filter((l) => l.unit === null).map((l) => l.name) ?? []
  const [first] = useState(initial)
  const pricing = usePricing(first)
  const save = useMutation({
    mutationFn: async (print: boolean) => {
      const body = { ...pricing.payload, uuid, branch_id: branchId, purchase_request_id: asked?.id, vendor_id: vendor, order_date: orderDate, expected_date: expected || null, note: note || null, lines: pricing.value.lines.map((l) => ({ product_unit_id: l.unit, quantity: l.quantity, unit_price: l.price, discount: l.discount || '0' })) }
      const saved = (await (order ? api.put<Order>(`purchase-orders/${order.id}`, body) : api.post<Order>('purchase-orders', body))).data
      return { id: saved.id, print }
    },
    onSuccess: async (o) => { await client.invalidateQueries(); onSaved(o.id, o.print) },
  })
  const error = save.error ? readError(save.error) : null
  return (
    <DocPage title={order ? 'Edit Order' : 'New Order'} description={order?.number ?? asked?.number} onClose={onClose} actions={<SaveButtons form="order" label="Save draft" print={!order} disabled={!pricing.ready || !vendor || save.isPending} />}>
      <DocForm id="order" dirty={!save.isSuccess && (pricing.value !== first || vendor !== (order?.vendor.id ?? 0))} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={error?.message} />
        {gone.length > 0 && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('No longer available')}: {gone.join(', ')}</p>}
        {asked && <Panel><Facts items={[['Purchase request', asked.number], ['Deliver to', asked.branch], ['Note', asked.note]]} /><p className="mt-3 text-sm text-slate-500">{t('Remove what you buy from another vendor. It stays on the request for the next order.')}</p></Panel>}
        <Panel title="Order details"><div className="grid gap-4 sm:grid-cols-2">
          <VendorField value={vendor} onChange={(v) => { setVendor(v?.id ?? 0); if (v) pricing.set({ withTax: !!v.vat_number }) }} />
          {!order && !asked && <BranchField choice={choice} label="Deliver to" />}
          <Field label="Order date" required error={error?.fields.order_date}>{(id) => <Input id={id} type="date" required value={orderDate} onChange={(e) => setOrderDate(e.target.value)} />}</Field>
          <Field label="Expected" error={error?.fields.expected_date}>{(id) => <Input id={id} type="date" min={orderDate} value={expected} onChange={(e) => setExpected(e.target.value)} />}</Field>
        </div></Panel>
        <PricingEditor pricing={pricing} branchId={branchId} />
        <Field label="Note">{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </DocForm>
    </DocPage>
  )
}

export function PurchaseOrderPage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { can } = useMe()
  const onClose = () => open('/purchase-orders')
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [params] = useSearchParams()
  const [mode, setMode] = useState<'view' | 'edit' | 'receive'>(params.get('do') === 'receive' ? 'receive' : 'view')
  const { data: order, error } = useQuery({ queryKey: ['purchase-order', id], queryFn: async () => (await api.get<Order>(`purchase-orders/${id}`)).data })
  const act = useMutation({ mutationFn: (action: string) => api.post(`purchase-orders/${id}/status`, { action }), onSettled: () => client.invalidateQueries() })
  if (order && mode === 'edit') return <OrderForm order={order} onClose={() => setMode('view')} onSaved={() => setMode('view')} />
  if (order?.can.receive && mode === 'receive') return <ReceiveForm order={order} onClose={() => setMode('view')} />
  const ask = (action: string, question: string) => confirm(t(question)) && act.mutate(action)
  return (
    <DocPage title={order?.number ?? '…'} status={order && <OrderBadge status={order.status} progress={progressOf(order)} />} onClose={onClose} onNew={can('purchases.manage') ? () => open('/purchase-orders/new') : undefined} actions={order && <>
      <PrintAction auto><OrderPrint order={order} /></PrintAction>
      {order.can.cancel && <Button variant="danger" disabled={act.isPending} onClick={() => ask('cancel', 'Cancel this order?')}>{t('Cancel order')}</Button>}
      {order.can.close && <Button disabled={act.isPending} onClick={() => ask('close', 'Close this order? The missing goods will no longer be expected.')}>{t('Close order')}</Button>}
      {order.can.edit && <Button onClick={() => setMode('edit')}>{t('Edit')}</Button>}
      {order.can.approve && <Button variant="primary" disabled={act.isPending} onClick={() => act.mutate('approve')}>{t('Approve')}</Button>}
      {order.can.receive && <Button variant="primary" onClick={() => setMode('receive')}>{t('Receive goods')}</Button>}
    </>}>
      <ErrorNote message={error || act.error ? readError(error ?? act.error).message : undefined} />
      {order && <>
        <Panel><Facts items={[['Vendor', order.vendor.name], ['Deliver to', order.branch], ['Order date', date(order.order_date)], ['Expected', order.expected_date && date(order.expected_date)], ['Purchase request', order.request_number && <button type="button" className="font-mono text-brand hover:underline" onClick={() => open(`/purchase-requests/${order.purchase_request_id}`)}>{order.request_number}</button>], ['Created by', order.user], ['Note', order.note]]} /></Panel>
        <Table rows={order.lines} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Ordered', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Received', cell: (l) => <span className={Number(l.received) >= Number(l.quantity) ? 'font-medium text-green-700' : ''}>{plain(l.received)}</span> },
          { header: 'Price', cell: (l) => <span dir="ltr">{money(company.currency, l.unit_price)}</span> },
          { header: 'Total', cell: (l) => <span dir="ltr">{money(company.currency, l.total)}</span> },
        ]} />
        <p className="text-end text-sm text-slate-600">{t('Tax')} <span dir="ltr">{money(company.currency, order.tax)}</span> · <span className="text-lg font-bold text-slate-900">{t('Total')} <span dir="ltr">{money(company.currency, order.total)}</span></span></p>
        {order.receipts.length > 0 && <section><h3 className="mb-2 font-semibold">{t('Goods Received')}</h3>{order.receipts.map((r) => <p key={r.id} className={`border-b border-slate-100 py-2 text-sm ${r.cancelled ? 'text-slate-400 line-through' : ''}`}><span className="font-mono">{r.number}</span> · {when(r.created_at)}</p>)}</section>}
      </>}
    </DocPage>
  )
}

function OrderPrint({ order }: { order: Order }) {
  const { company } = useCompany()
  const cash = (v: string) => amount(company.currency, v)
  return (
    <PrintSheet title="Purchase Order" branch={order.branch} number={order.number} party={{ label: 'Vendor', name: order.vendor.name }} facts={[['Order date', date(order.order_date)], ['Expected', order.expected_date && date(order.expected_date)], ['Deliver to', order.branch], ['Created by', order.user]]}
      rows={order.lines} columns={[
        { header: 'Product', cell: (l) => <Both line={l} /> }, { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true }, { header: 'Price', cell: (l) => cash(l.unit_price), number: true },
        { header: 'Discount', cell: (l) => cash(l.discount), number: true }, { header: 'Tax %', cell: (l) => `${Number(l.tax_rate)}%`, number: true }, { header: 'Total', cell: (l) => cash(l.total), number: true },
      ]}
      totals={[['Before tax', cash(order.net)], ['Tax', cash(order.tax)], ['Total', `${company.currency} ${cash(order.total)}`]]} note={order.note} sign={['Approved by', 'Signature']} />
  )
}

function ReceiveForm({ order, onClose }: { order: Order; onClose: () => void }) {
  const { t } = useI18n()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const open = order.lines.map((l) => ({ ...l, left: Math.round((Number(l.quantity) - Number(l.received)) * 1000) / 1000 })).filter((l) => l.left > 0)
  const [quantities, setQuantities] = useState<Record<number, string>>(() => Object.fromEntries(open.map((l) => [l.id, String(l.left)])))
  const [note, setNote] = useState('')
  const [batches, setBatches] = useState<Record<number, BatchInput[]>>({})
  const lines = open.filter((l) => Number(quantities[l.id]) > 0)
  const [serials, setSerials] = useState<Record<number, string[]>>({})
  const need = (l: { id: number; factor: number }) => pieces(quantities[l.id], l.factor)
  const dated = lines.every((l) => (!l.tracks_expiry || batchesReady(batches[l.id], quantities[l.id])) && (!l.tracks_serials || (serials[l.id]?.length ?? 0) === need(l)))
  const save = useMutation({
    mutationFn: () => api.post(`purchase-orders/${order.id}/receipts`, { uuid, delivery_note: note || null, lines: lines.map((l) => ({ purchase_order_line_id: l.id, quantity: quantities[l.id], batches: l.tracks_expiry ? batchPayload(batches[l.id]) : undefined, serials: l.tracks_serials ? serials[l.id] : undefined })) }),
    onSuccess: async () => { await client.invalidateQueries(); onClose() },
  })
  return (
    <DocPage title="Receive goods" description={`${order.number} · ${order.vendor.name}`} onClose={onClose} actions={<SaveButtons form="receive" label="Add to stock" print={false} disabled={!lines.length || !dated || save.isPending} />}>
      <DocForm id="receive" dirty={!save.isSuccess} onSave={() => save.mutate()}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        <p className="text-sm text-slate-600">{t('Enter what really arrived. You can receive the rest later.')}</p>
        <Table rows={open} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Ordered', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Still expected', cell: (l) => l.left },
          { header: 'Arrived', cell: (l) => <Input type="number" min={0} max={l.left} step="any" className="w-28!" aria-label={`${t('Quantity')} ${l.name}`} value={quantities[l.id]} onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))} /> },
          ...(open.some((l) => l.tracks_expiry) ? [{ header: 'Expiry date', cell: (l: (typeof open)[number]) => l.tracks_expiry && Number(quantities[l.id]) > 0 && <BatchFields name={l.name} value={batches[l.id]} total={quantities[l.id]} onChange={(b) => setBatches((all) => ({ ...all, [l.id]: b }))} /> }] : []),
        ]} />
        {lines.filter((l) => l.tracks_serials).map((l) => <Panel key={l.id} title={`${t('Serial numbers')} · ${l.name}`}><SerialFields name={l.name} value={serials[l.id]} need={need(l)} onChange={(s) => setSerials((all) => ({ ...all, [l.id]: s }))} /></Panel>)}
        <Field label="Vendor's delivery note number">{(id) => <Input id={id} maxLength={100} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </DocForm>
    </DocPage>
  )
}

type ReceiptRow = { id: number; number: string; created_at: string; value: string; vendor: string; branch: string; user: string; order_number: string; purchase_number: string | null; status: string }
export type Receipt = Omit<ReceiptRow, 'vendor'> & {
  branch_id: number; delivery_note: string | null; vendor: { id: number; name: string; vat_number: string | null }; with_tax: boolean; prices_include_tax: boolean; discount: string; can_manage: boolean
  lines: { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; cost: string; unit_price: string; discount: string; tax_rate: number; batches: Batch[]; serials: string[] }[]
}
function ReceiptBadge({ status }: { status: string }) {
  const { t } = useI18n()
  return <Badge tone={status === 'open' ? 'amber' : status === 'invoiced' ? 'green' : 'red'}>{t(status === 'open' ? 'Invoice not entered' : status === 'invoiced' ? 'Invoiced' : 'Cancelled')}</Badge>
}

export function GoodsReceipts() {
  const { t } = useI18n()
  const { company } = useCompany()
  const open = useOpen()
  const { can } = useMe()
  return (
      <Records<ReceiptRow> path="goods-receipts" title="Goods Received" subtitle="Goods that arrived for your orders" action={can('purchases.manage') ? 'New Goods Received' : undefined} onAction={() => open('/goods-receipts/new')} params={{ company_id: company.id }} columns={[
        { header: 'Number', cell: (r) => <><p className="font-mono">{r.number}</p><p className="font-mono text-xs text-slate-500">{r.order_number}</p></> },
        { header: 'Date', cell: (r) => when(r.created_at) },
        { header: 'Vendor', cell: (r) => <><p>{r.vendor}</p><p className="text-xs text-slate-500">{r.branch} · {r.user}</p></> },
        { header: 'Value at cost', cell: (r) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, r.value)}</span> },
        { header: 'Status', cell: (r) => <ReceiptBadge status={r.status} /> },
        { header: '', cell: (r) => <Button variant="ghost" onClick={() => open(`/goods-receipts/${r.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

export function GoodsReceiptPage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const { data: r, error } = useQuery({ queryKey: ['goods-receipt', id], queryFn: async () => (await api.get<Receipt>(`goods-receipts/${id}`)).data })
  const cancel = useMutation({ mutationFn: () => api.post(`goods-receipts/${id}/cancel`), onSettled: () => client.invalidateQueries() })
  return (
    <DocPage title={r?.number ?? '…'} status={r && <ReceiptBadge status={r.status} />} onClose={() => open('/goods-receipts')} actions={r && <>
      <PrintAction><PrintSheet title="Goods Received Note" branch={r.branch} number={r.number} party={{ label: 'Vendor', name: r.vendor.name, lines: [r.vendor.vat_number && `VAT ${r.vendor.vat_number}`] }} facts={[['Date', when(r.created_at)], ['Order', r.order_number], ['Delivery note', r.delivery_note], ['Branch', r.branch], ['Created by', r.user]]}
        rows={r.lines} columns={[{ header: 'Product', cell: (l) => <><Both line={l} /><BatchList batches={l.batches} /></> }, { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true }]} sign={['Delivered by', 'Received by']} /></PrintAction>
      {r.status === 'open' && r.can_manage && <>
      <Button variant="danger" disabled={cancel.isPending} onClick={() => confirm(t('Cancel this receipt? The goods will be taken out of stock.')) && cancel.mutate()}>{t('Cancel receipt')}</Button>
      <Button variant="primary" onClick={() => open(`/purchases/new?receipt=${r.id}`)}>{t('Enter vendor invoice')}</Button></>}
    </>}>
      <ErrorNote message={error || cancel.error ? readError(error ?? cancel.error).message : undefined} />
      {r && <>
        <Panel><Facts items={[['Vendor', r.vendor.name], ['Branch', r.branch], ['Date', when(r.created_at)], ['Order', r.order_number], ['Invoice', r.purchase_number], ['Delivery note', r.delivery_note], ['Created by', r.user]]} /></Panel>
        <Table rows={r.lines} columns={[{ header: 'Product', cell: (l) => <>{l.name}<BatchList batches={l.batches} /><SerialList serials={l.serials} /></> }, { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` }, { header: 'Value at cost', cell: (l) => <span dir="ltr">{money(company.currency, l.cost)}</span> }]} />
      </>}
    </DocPage>
  )
}
