import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type ReactNode } from 'react'
import { useParams, useSearchParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, Field, Input, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { pieces, SerialFields, SerialList } from '../../components/Serials'
import { useCompany, useMe } from './data'
import { date, Facts, Sum } from './documents'
import { Both, PrintSheet } from './PrintSheet'
import { Records, when } from './Sales'

type Type = 'quotation' | 'proforma' | 'order'
const words = {
  quotation: { base: '/quotations', title: 'Quotations', subtitle: 'Prices you offered. Turn one into an order or invoice when the customer agrees.', add: 'New Quotation', paper: 'Quotation', date: 'Quotation date', target: 'Valid until', cancel: 'Cancel this quotation?' },
  proforma: { base: '/proformas', title: 'Proforma Invoices', subtitle: 'A bill in advance, for example for a bank or for approval. It is not a tax invoice.', add: 'New Proforma Invoice', paper: 'Proforma Invoice', date: 'Date', target: 'Valid until', cancel: 'Cancel this proforma invoice?' },
  order: { base: '/sales-orders', title: 'Sales Orders', subtitle: 'What customers ordered. Stock changes when you send the goods or make the invoice.', add: 'New Sales Order', paper: 'Sales Order', date: 'Order date', target: 'Deliver by', cancel: 'Cancel this order?' },
}

type Row = { id: number; number: string; document_date: string; target_date: string | null; reference: string | null; total: string; customer: string; branch: string; user: string; status: string }
type Party = { id: number; name: string; name_ar: string | null; vat_number: string | null; mobile: string | null; building_number: string | null; street: string | null; district: string | null; city: string | null; postal_code: string | null }
type Document = Omit<Row, 'customer'> & {
  type: Type; branch_id: number; note: string | null; terms: string | null; salesperson: string; discount: string; net: string; tax: string; rounding: string; created_at: string; source_id: number | null; source_number: string | null; source_type: Type | null; customer: Party
  lines: { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; unit_price: string; discount: string; tax_rate: string; price_includes_tax: boolean; net: string; tax: string; total: string; done: string; product_id: number; factor: number; tracks_serials: boolean }[]
  deliveries: { id: number; number: string; created_at: string; status: string }[]
  sales: { id: number; number: string; total: string; sold_at: string }[]
  can: Record<'edit' | 'proforma' | 'order' | 'invoice' | 'deliver' | 'cancel' | 'close', boolean>
}

function Status({ type, status }: { type: Type | 'delivery'; status: string }) {
  const { t } = useI18n()
  const looks: Record<string, ['green' | 'red' | 'amber' | 'violet' | 'slate', string]> = {
    open: type === 'delivery' ? ['amber', 'Not invoiced'] : ['violet', 'Open'], partly: ['amber', 'Partly sent'], done: ['green', 'Completed'], accepted: ['green', 'Accepted'],
    expired: ['red', 'Expired'], closed: ['slate', 'Closed'], cancelled: ['red', 'Cancelled'], invoiced: ['green', 'Invoiced'],
  }
  const [tone, label] = looks[status] ?? ['slate', status]
  return <Badge tone={tone}>{t(label)}</Badge>
}

export function SalesDocuments({ type }: { type: Type }) {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  const [live, setLive] = useState(false)
  const w = words[type]
  return (
    <Records<Row> key={String(live)} path="sales-documents" params={{ company_id: company.id, type, open: live ? 1 : 0 }} title={w.title} subtitle={w.subtitle} action={can('sales.quote') ? w.add : undefined} onAction={() => open(`${w.base}/new`)}
      tools={<label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-brand" checked={live} onChange={(e) => setLive(e.target.checked)} /> {t('Only open ones')}</label>}
      columns={[
        { header: 'Number', cell: (d) => <><p className="font-mono">{d.number}</p>{d.reference && <p className="text-xs text-slate-500">{d.reference}</p>}</> },
        { header: 'Date', cell: (d) => date(d.document_date) },
        { header: 'Customer', cell: (d) => <><p>{d.customer}</p><p className="text-xs text-slate-500">{d.branch} · {d.user}</p></> },
        { header: w.target, cell: (d) => date(d.target_date) },
        { header: 'Total', cell: (d) => <span dir="ltr" className="font-medium whitespace-nowrap">{money(company.currency, d.total)}</span> },
        { header: 'Status', cell: (d) => <Status type={type} status={d.status} /> },
        { header: '', cell: (d) => <Button variant="ghost" onClick={() => open(`${w.base}/${d.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

export function SalesDocumentPage({ type }: { type: Type }) {
  const id = Number(useParams().id)
  const w = words[type]
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  const client = useQueryClient()
  const [params] = useSearchParams()
  const [sending, setSending] = useState(params.get('do') === 'send')
  const { data: d, error } = useQuery({ queryKey: ['sales-document', id], queryFn: async () => (await api.get<Document>(`sales-documents/${id}`)).data })
  const act = useMutation({ mutationFn: (action: string) => api.post(`sales-documents/${id}/status`, { action }), onSettled: () => client.invalidateQueries() })
  if (d?.can.deliver && sending) return <SendGoods order={d} onClose={() => setSending(false)} />
  const cash = (v: string) => <span dir="ltr">{money(company.currency, v)}</span>
  return (
    <DocPage title={d?.number ?? '…'} status={d && <Status type={type} status={d.status} />} onClose={() => open(w.base)} onNew={can('sales.quote') ? () => open(`${w.base}/new`) : undefined} actions={d && <>
      <PrintAction auto><DocumentPrint document={d} /></PrintAction>
      {d.can.cancel && <Button variant="danger" disabled={act.isPending} onClick={() => confirm(t(w.cancel)) && act.mutate('cancel')}>{t('Cancel')}</Button>}
      {d.can.close && <Button disabled={act.isPending} onClick={() => confirm(t('Close this order? The rest will not be sent.')) && act.mutate('close')}>{t('Close order')}</Button>}
      {d.can.edit && <Button onClick={() => open(`${w.base}/new?edit=${d.id}`)}>{t('Edit')}</Button>}
      {d.can.deliver && <Button variant={d.can.invoice ? 'outline' : 'primary'} onClick={() => setSending(true)}>{t('Send goods')}</Button>}
      {d.can.proforma && <Button onClick={() => open(`/proformas/new?from=${d.id}`)}>{t('Make proforma')}</Button>}
      {d.can.order && <Button onClick={() => open(`/sales-orders/new?from=${d.id}`)}>{t('Make order')}</Button>}
      {d.can.invoice && <Button variant="primary" onClick={() => open(`/sales-invoices/new?from=${d.id}`)}>{t('Make invoice')}</Button>}
    </>}>
      <ErrorNote message={error || act.error ? readError(error ?? act.error).message : undefined} />
      {d && <>
        {d.status === 'expired' && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t(type === 'proforma' ? 'This proforma invoice has expired. Edit it and choose a new date to use it again.' : 'This quotation has expired. Edit it and choose a new date to use it again.')}</p>}
        <Panel><Facts items={[['Customer', d.customer.name], ['VAT number', d.customer.vat_number], [w.date, date(d.document_date)], [w.target, d.target_date && date(d.target_date)], ['Branch', d.branch], ['Salesperson', d.salesperson], ['Created by', d.user], ["Customer's order number", d.reference], [d.source_type ? words[d.source_type].paper : 'Quotation', d.source_number], ['Note', d.note]]} /></Panel>
        <Table rows={d.lines} columns={[
          { header: 'Product', cell: (l) => <><p>{l.name}</p>{l.name_ar && <p className="text-xs text-slate-500"><bdi>{l.name_ar}</bdi></p>}</> },
          { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          ...(type === 'order' ? [{ header: 'Sent', cell: (l: Document['lines'][number]) => <span className={Number(l.done) >= Number(l.quantity) ? 'font-medium text-green-700' : ''}>{plain(l.done)}</span> }] : []),
          { header: 'Price', cell: (l) => cash(l.unit_price) },
          { header: 'Discount', cell: (l) => cash(l.discount) },
          { header: 'Tax', cell: (l) => cash(l.tax) },
          { header: 'Total', cell: (l) => <span className="font-medium">{cash(l.total)}</span> },
        ]} />
        <div className="ms-auto w-full max-w-md space-y-2 text-sm">
          {Number(d.discount) > 0 && <Sum label="Discount on the whole bill" value={money(company.currency, d.discount)} />}
          <Sum label="Before tax" value={money(company.currency, d.net)} />
          <Sum label="Tax" value={money(company.currency, d.tax)} />
          {Number(d.rounding) !== 0 && <Sum label="Rounding" value={money(company.currency, d.rounding)} />}
          <Sum strong label="Total" value={money(company.currency, d.total)} />
        </div>
        {d.terms && <Panel title="Terms and conditions"><p dir="auto" className="text-sm whitespace-pre-line">{d.terms}</p></Panel>}
        {d.deliveries.length > 0 && <Linked title="Delivery Notes" rows={d.deliveries.map((x) => ({ id: x.id, number: x.number, at: x.created_at, extra: <Status type="delivery" status={x.status} /> }))} onOpen={(x) => open(`/deliveries/${x}`)} />}
        {d.sales.length > 0 && <Linked title="Sales Invoices" rows={d.sales.map((x) => ({ id: x.id, number: x.number, at: x.sold_at, extra: cash(x.total) }))} onOpen={can('sales.view') ? (x) => open(`/sales-invoices/${x}`) : undefined} />}
      </>}
    </DocPage>
  )
}

function Linked({ title, rows, onOpen }: { title: string; rows: { id: number; number: string; at: string; extra: React.ReactNode }[]; onOpen?: (id: number) => void }) {
  const { t } = useI18n()
  return (
    <section>
      <h2 className="mb-2 font-semibold">{t(title)}</h2>
      {rows.map((r) => <div key={r.id} className="flex items-center gap-3 border-b border-slate-100 py-2 text-sm"><span className="font-mono">{r.number}</span>{when(r.at)}{r.extra}{onOpen && <Button variant="ghost" className="ms-auto" onClick={() => onOpen(r.id)}>{t('Open')}</Button>}</div>)}
    </section>
  )
}

const partyOf = (c: Party) => ({ label: 'Customer', name: c.name, lines: [c.name_ar, [c.building_number, c.street, c.district, c.city, c.postal_code].filter(Boolean).join(', '), c.mobile, c.vat_number && `VAT ${c.vat_number}`] })

function DocumentPrint({ document: d }: { document: Document }) {
  const { company } = useCompany()
  const w = words[d.type]
  const cash = (v: string) => amount(company.currency, v)
  return (
    <PrintSheet title={w.paper} branch={d.branch} remark={d.type === 'proforma' ? 'This is not a tax invoice' : undefined} number={d.number} party={partyOf(d.customer)} facts={[[w.date, date(d.document_date)], [w.target, d.target_date && date(d.target_date)], ["Customer's order number", d.reference], ['Branch', d.branch], ['Salesperson', d.salesperson]]}
      rows={d.lines} columns={[
        { header: 'Product', cell: (l) => <Both line={l} /> },
        { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true },
        { header: 'Price', cell: (l) => <>{cash(l.unit_price)}{l.price_includes_tax && Number(l.tax_rate) > 0 && <span className="block text-[10px] text-slate-600">incl. VAT</span>}</>, number: true },
        { header: 'Discount', cell: (l) => cash(l.discount), number: true },
        { header: 'Tax', cell: (l) => <>{cash(l.tax)} <span className="text-slate-600">({Number(l.tax_rate)}%)</span></>, number: true },
        { header: 'Total', cell: (l) => cash(l.total), number: true },
      ]}
      totals={[...(Number(d.discount) > 0 ? [['Discount', cash(d.discount)] as [string, string]] : []), ['Before tax', cash(d.net)], ['Tax', cash(d.tax)], ...(Number(d.rounding) ? [['Rounding', cash(d.rounding)] as [string, string]] : []), ['Total', `${company.currency} ${cash(d.total)}`]]} note={d.note} terms={d.terms} bank={company} sign={['Approved by', 'Signature']} />
  )
}

const transportFields = [
  { name: 'driver', label: 'Driver', max: 100 }, { name: 'driver_phone', label: "Driver's mobile", max: 30 }, { name: 'vehicle_number', label: 'Vehicle number', max: 30 },
  { name: 'carrier', label: 'Transport company', max: 100 }, { name: 'waybill', label: 'Waybill number', max: 60 }, { name: 'ship_to', label: 'Deliver to', max: 255 },
] as const
type Transport = Record<(typeof transportFields)[number]['name'], string>
const noTransport = Object.fromEntries(transportFields.map((f) => [f.name, ''])) as Transport

function SendGoods({ order, onClose }: { order: Document; onClose: () => void }) {
  const { t } = useI18n()
  const client = useQueryClient()
  const open = useOpen()
  const [uuid] = useState(() => crypto.randomUUID())
  const left = order.lines.map((l) => ({ ...l, left: Math.round((Number(l.quantity) - Number(l.done)) * 1000) / 1000 })).filter((l) => l.left > 0)
  const [quantities, setQuantities] = useState<Record<number, string>>(() => Object.fromEntries(left.map((l) => [l.id, String(l.left)])))
  const [transport, setTransport] = useState<Transport>(noTransport)
  const [note, setNote] = useState('')
  const [serials, setSerials] = useState<Record<number, string[]>>({})
  const lines = left.filter((l) => Number(quantities[l.id]) > 0)
  const numbered = lines.filter((l) => l.tracks_serials)
  const need = (l: { id: number; factor: number }) => pieces(quantities[l.id], l.factor)
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<{ id: number }>(`sales-documents/${order.id}/deliveries`, { uuid, ...transport, note: note || null, lines: lines.map((l) => ({ line_id: l.id, quantity: quantities[l.id], serials: l.tracks_serials ? serials[l.id] : undefined })) })).data.id }),
    onSuccess: async ({ id, print }) => { await client.invalidateQueries(); open(`/deliveries/${id}`, print) },
  })
  return (
    <DocPage title="Send goods" description={`${order.number} · ${order.customer.name}`} onClose={onClose} actions={<SaveButtons form="send" label="Save delivery note" disabled={!lines.length || numbered.some((l) => (serials[l.id]?.length ?? 0) !== need(l)) || save.isPending} />}>
      <DocForm id="send" dirty={!save.isSuccess} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        <p className="text-sm text-slate-600">{t('Enter what leaves the shop now. You can send the rest later. The invoice is made from the delivery note.')}</p>
        <Table rows={left} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Ordered', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Still to send', cell: (l) => l.left },
          { header: 'Send now', cell: (l) => <Input type="number" min={0} max={l.left} step="any" className="w-28!" aria-label={`${t('Quantity')} ${l.name}`} value={quantities[l.id]} onChange={(e) => setQuantities((q) => ({ ...q, [l.id]: e.target.value }))} /> },
        ]} />
        {numbered.map((l) => <Panel key={l.id} title={`${t('Serial numbers')} · ${l.name}`}><SerialFields name={l.name} branchId={order.branch_id} productId={l.product_id} value={serials[l.id]} need={need(l)} onChange={(s) => setSerials((all) => ({ ...all, [l.id]: s }))} /></Panel>)}
        <Panel title="Transport details"><p className="-mt-2 mb-3 text-xs text-slate-500">{t('Optional. You can also enter or change them later on the delivery note.')}</p>
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{transportFields.map((f) => <Field key={f.name} label={f.label}>{(id) => <Input id={id} maxLength={f.max} value={transport[f.name]} onChange={(e) => setTransport({ ...transport, [f.name]: e.target.value })} />}</Field>)}</div></Panel>
        <Field label="Note">{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </DocForm>
    </DocPage>
  )
}

type DeliveryRow = { id: number; number: string; created_at: string; driver: string | null; vehicle_number: string | null; customer: string; branch: string; user: string; order_number: string; sale_number: string | null; status: string }
export function Deliveries() {
  const { t } = useI18n()
  const { company } = useCompany()
  const open = useOpen()
  const { can } = useMe()
  const [live, setLive] = useState(false)
  return (
    <Records<DeliveryRow> key={String(live)} path="deliveries" title="Delivery Notes" subtitle="Goods sent to customers" action={can('sales.deliver') ? 'New Delivery Note' : undefined} onAction={() => open('/deliveries/new')} params={{ company_id: company.id, open: live ? 1 : 0 }}
      tools={<label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-brand" checked={live} onChange={(e) => setLive(e.target.checked)} /> {t('Only without invoice')}</label>}
      columns={[
        { header: 'Number', cell: (d) => <><p className="font-mono">{d.number}</p><p className="font-mono text-xs text-slate-500">{d.order_number}</p></> },
        { header: 'Date', cell: (d) => when(d.created_at) },
        { header: 'Customer', cell: (d) => <><p>{d.customer}</p><p className="text-xs text-slate-500">{d.branch} · {d.user}</p></> },
        { header: 'Driver', cell: (d) => d.driver || d.vehicle_number ? <><p>{d.driver}</p><p className="text-xs text-slate-500"><bdi>{d.vehicle_number}</bdi></p></> : '–' },
        { header: 'Invoice', cell: (d) => <span className="font-mono">{d.sale_number ?? '–'}</span> },
        { header: 'Status', cell: (d) => <Status type="delivery" status={d.status} /> },
        { header: '', cell: (d) => <Button variant="ghost" onClick={() => open(`/deliveries/${d.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

type Delivery = Omit<DeliveryRow, 'customer'> & Record<keyof Transport, string | null> & { note: string | null; reference: string | null; sales_document_id: number; sale_id: number | null; customer: Party; lines: { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; serials: string[] }[]; can: { cancel: boolean; invoice: boolean; transport: boolean } }
export function DeliveryPage() {
  const id = Number(useParams().id)
  const { t } = useI18n()
  const { can } = useMe()
  const open = useOpen()
  const client = useQueryClient()
  const { data: d, error } = useQuery({ queryKey: ['delivery', id], queryFn: async () => (await api.get<Delivery>(`deliveries/${id}`)).data })
  const [editing, setEditing] = useState(false)
  const travel = d ? transportFields.map((f): [string, ReactNode] => [f.label, d[f.name] && <bdi>{d[f.name]}</bdi>]) : []
  const cancel = useMutation({ mutationFn: () => api.post(`deliveries/${id}/cancel`), onSettled: () => client.invalidateQueries() })
  return (
    <DocPage title={d?.number ?? '…'} status={d && <Status type="delivery" status={d.status} />} onClose={() => open('/deliveries')} actions={d && <>
      <PrintAction auto><PrintSheet title="Delivery Note" branch={d.branch} number={d.number} party={partyOf(d.customer)} facts={[['Date', when(d.created_at)], ['Order', d.order_number], ["Customer's order number", d.reference], ['Branch', d.branch], ...travel, ['Created by', d.user]]}
        rows={d.lines} columns={[{ header: 'Product', cell: (l) => <Both line={l} /> }, { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true }]} note={d.note} sign={['Delivered by', 'Received by', 'Signature']} /></PrintAction>
      {d.can.cancel && <Button variant="danger" disabled={cancel.isPending} onClick={() => confirm(t('Cancel this delivery? The goods go back into stock.')) && cancel.mutate()}>{t('Cancel delivery')}</Button>}
      {d.can.transport && <Button onClick={() => setEditing(true)}>{t('Transport details')}</Button>}
      <Button onClick={() => open(`/sales-orders/${d.sales_document_id}`)}>{t('Open order')}</Button>
      {d.sale_id !== null && can('sales.view') && <Button onClick={() => open(`/sales-invoices/${d.sale_id}`)}>{t('Open invoice')}</Button>}
      {d.can.invoice && <Button variant="primary" onClick={() => open(`/sales-invoices/new?delivery=${d.id}`)}>{t('Make invoice')}</Button>}
    </>}>
      <ErrorNote message={error || cancel.error ? readError(error ?? cancel.error).message : undefined} />
      {d && <>
        <Panel><Facts items={[['Customer', d.customer.name], ['Date', when(d.created_at)], ['Order', d.order_number], ['Invoice', d.sale_number], ['Branch', d.branch], ['Created by', d.user], ['Note', d.note]]} /></Panel>
        {travel.some(([, v]) => v) && <Panel title="Transport details"><Facts items={travel} /></Panel>}
        <Table rows={d.lines} columns={[{ header: 'Product', cell: (l) => <><p>{l.name}</p>{l.name_ar && <p className="text-xs text-slate-500"><bdi>{l.name_ar}</bdi></p>}<SerialList serials={l.serials} /></> }, { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` }]} />
      </>}
      {editing && d && <FormSheet title="Transport details" initial={Object.fromEntries(transportFields.map((f) => [f.name, d[f.name] ?? '']))} fields={transportFields.map((f) => ({ name: f.name, label: f.label }))}
        onSubmit={async (v) => { await api.put(`deliveries/${id}/transport`, v); await client.invalidateQueries() }} onClose={() => setEditing(false)} />}
    </DocPage>
  )
}
