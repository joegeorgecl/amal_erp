import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Search, Truck, UserPlus } from 'lucide-react'
import { useState } from 'react'
import { useSearchParams } from 'react-router'
import { DocForm, DocPage, Panel, SaveButtons, useOpen } from '../../components/DocPage'
import { FormSheet } from '../../components/FormSheet'
import { Button, ErrorNote, Field, Input, Select, Textarea } from '../../components/ui'
import { SerialFields } from '../../components/Serials'
import { api, readError } from '../../lib/api'
import { amount, decimalsOf, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { belowMinimum, calculate, lowest, rounding, scale, unscale } from '../pos/cart'
import { methodNames, type Method } from '../pos/types'
import { useCompany, useMe } from './data'
import { addLine, BranchField, dueAfter, LineTable, piecesOf, ProductPicker, serialsReady, Sum, today, useBranchChoice, type DocLine, type PickProduct, type PickUnit } from './documents'
import { customerDefaults, customerFields } from './masters/Parties'

export const received: Method[] = ['cash', 'card', 'bank']

type Customer = { id: number; name: string; name_ar: string | null; mobile: string | null; vat_number: string | null; price_level: string; credit_limit: string | null; credit_days: number | null; is_walk_in: boolean; owed: string }
function CustomerField({ branchId, value, onChange, disabled }: { branchId: number; value: Customer | null; onChange: (c: Customer) => void; disabled?: boolean }) {
  const { t, lang } = useI18n()
  const { company } = useCompany()
  const { can } = useMe()
  const [text, setText] = useState<string | null>(null) // null: not searching
  const [adding, setAdding] = useState(false)
  const { data } = useQuery({ queryKey: ['invoice-customers', branchId, text], enabled: text !== null && branchId > 0, queryFn: async () => (await api.get<{ data: Customer[] }>('sales-invoices/customers', { params: { branch_id: branchId, search: text } })).data.data })
  const name = (c: Customer) => (lang === 'ar' && c.name_ar) || c.name
  return (
    <>
      <Field label="Customer" required hint={value ? [value.vat_number && `${t('VAT number')}: ${value.vat_number}`, Number(value.owed) > 0 && `${t('Already owes')}: ${money(company.currency, value.owed)}`, value.credit_limit !== null && `${t('Credit limit')}: ${money(company.currency, value.credit_limit)}`].filter(Boolean).join(' · ') : undefined}>{(id) => (
        <div className="flex gap-2">
          <div className="relative flex-1">
            <Search size={16} className="absolute start-3 top-3 text-slate-400" />
            <Input id={id} disabled={disabled} className="ps-9" autoComplete="off" placeholder={t('Search by name, mobile or VAT number')} value={text ?? (value ? name(value) : '')} onFocus={() => setText('')} onBlur={() => setText(null)} onChange={(e) => setText(e.target.value)} />
            {text !== null && !!data && (
              <ul className="absolute inset-x-0 top-11 z-10 max-h-72 overflow-y-auto rounded-md border border-slate-200 bg-white shadow-lg">
                {data.map((c) => (
                  <li key={c.id}><button type="button" onMouseDown={(e) => e.preventDefault()} onClick={() => { onChange(c); setText(null); (document.activeElement as HTMLElement | null)?.blur() }} className="flex w-full justify-between gap-4 px-3 py-2 text-start text-sm hover:bg-brand-soft">
                    <bdi>{name(c)}</bdi><span className="text-xs text-slate-500">{c.mobile}</span>
                  </button></li>
                ))}
                {!data.length && <li className="px-3 py-2 text-sm text-slate-500">{t('Not found')}</li>}
              </ul>
            )}
          </div>
          {!disabled && can('customers.manage') && <Button aria-label={t('Add Customer')} title={t('Add Customer')} onClick={() => setAdding(true)}><UserPlus size={16} /></Button>}
        </div>
      )}</Field>
      {adding && <FormSheet title="Add Customer" fields={customerFields} initial={{ is_active: true, ...customerDefaults(company.country_code) }} onClose={() => setAdding(false)}
        onSubmit={async (v) => { const c = (await api.post<Customer>('customers', { ...v, company_id: company.id })).data; onChange({ ...c, credit_limit: c.credit_limit ?? null, credit_days: c.credit_days ? Number(c.credit_days) : null, vat_number: c.vat_number ?? null, is_walk_in: false, owed: '0' }) }} />}
    </>
  )
}

const usual = (unit: PickUnit, customer: Customer | null) => plain(lowest((customer?.price_level === 'wholesale' && unit.wholesale_price) || unit.selling_price || '0', unit.special_price))

type Kind = 'invoice' | 'quotation' | 'proforma' | 'order'
type Source = {
  type: 'quotation' | 'proforma' | 'order' | 'draft'; branch_id: number; number: string | null; customer: Customer | null; document_date: string; target_date: string | null; reference: string | null; note: string | null; terms: string | null; salesperson_id: number | null; discount: string
  lines: { product: PickProduct; unit: number | null; name: string; quantity: string; price: string; discount: string }[]
}
const text = {
  invoice: { base: '/sales-invoices', title: 'New Invoice', panel: 'Invoice details', save: 'Save invoice', date: 'Invoice date', target: 'Pay before' },
  quotation: { base: '/quotations', title: 'New Quotation', panel: 'Quotation details', save: 'Save quotation', date: 'Quotation date', target: 'Valid until' },
  proforma: { base: '/proformas', title: 'New Proforma Invoice', panel: 'Proforma details', save: 'Save proforma', date: 'Date', target: 'Valid until' },
  order: { base: '/sales-orders', title: 'New Sales Order', panel: 'Order details', save: 'Save order', date: 'Order date', target: 'Deliver by' },
}

/** A new invoice, quotation or order. The address says what to start from: ?from= a document, ?delivery= a delivery note, or ?edit= to change one. */
export function SalesFormPage({ kind }: { kind: Kind }) {
  const [params] = useSearchParams()
  const open = useOpen()
  const edit = Number(params.get('edit')) || null
  const from = Number(params.get('from')) || null
  const delivery = kind === 'invoice' ? Number(params.get('delivery')) || null : null
  const path = delivery ? `deliveries/${delivery}/form` : edit || from ? `sales-documents/${edit ?? from}/form` : ''
  const { data, error } = useQuery({ queryKey: ['sales-form', path], enabled: path !== '', gcTime: 0, staleTime: Infinity, queryFn: async () => (await api.get<Source>(path)).data })
  if (path && !data) return <DocPage title={text[kind].title} onClose={() => open(text[kind].base)}><ErrorNote message={error ? readError(error).message : undefined} /></DocPage>
  return <SalesForm key={`${kind}${path}`} kind={kind} source={path ? data : undefined} edit={edit} from={from} delivery={delivery} />
}

const first = (v?: string | null) => (v && Number(v) ? plain(v) : '')

function SalesForm({ kind, source, edit, from, delivery }: { kind: Kind; source?: Source; edit: number | null; from: number | null; delivery: number | null }) {
  const { t } = useI18n()
  const { me, can } = useMe()
  const { company } = useCompany()
  const client = useQueryClient()
  const open = useOpen()
  const words = text[kind]
  const invoice = kind === 'invoice'
  const places = decimalsOf(company.currency)
  const [uuid] = useState(() => crypto.randomUUID())
  const [draftUuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice(source?.branch_id)
  const branchId = source?.branch_id ?? choice.branch?.id ?? 0
  const draft = source?.type === 'draft'
  const [customer, setCustomer] = useState<Customer | null>(source?.customer ?? null)
  const [start] = useState<DocLine[]>(() => source?.lines.flatMap((l, i) => (l.unit === null ? [] : [{ key: -i - 1, product: l.product, unit: l.unit, quantity: plain(l.quantity), price: plain(l.price), discount: first(l.discount) }])) ?? [])
  const [lines, setLines] = useState<DocLine[]>(start)
  const gone = source?.lines.filter((l) => l.unit === null).map((l) => l.name) ?? []
  const [discount, setDiscount] = useState(first(source?.discount))
  const [reference, setReference] = useState(source?.reference ?? '')
  const [note, setNote] = useState(source?.note ?? '')
  const [terms, setTerms] = useState(source ? (source.terms ?? '') : (company.sales_terms ?? ''))
  const { data: options } = useQuery({ queryKey: ['invoice-options', branchId], enabled: branchId > 0, queryFn: async () => (await api.get<{ sellers: { id: number; name: string }[]; delivery: PickProduct | null }>('sales-invoices/options', { params: { branch_id: branchId } })).data })
  const [chosenSeller, setSeller] = useState(source?.salesperson_id ?? me.id)
  const seller = options?.sellers.some((s) => s.id === chosenSeller) ? chosenSeller : null
  const [docDate, setDocDate] = useState((edit && source?.document_date.slice(0, 10)) || today())
  const keptDate = edit || draft ? (source?.target_date?.slice(0, 10) ?? '') : ''
  const [typedTarget, setTarget] = useState<string | null>((invoice && keptDate < today() ? '' : keptDate) || null)
  const target = typedTarget ?? (invoice ? dueAfter(today(), customer?.credit_days) : '')
  const [chosenMethod, setMethod] = useState<string | null>(null)
  const [paid, setPaid] = useState('')
  const mayDiscount = can('sales.discount.override')
  const mayReceive = can('sales.receive_payment')
  // Without a credit limit the customer has to pay now.
  const credit = !!customer && customer.credit_limit !== null && !customer.is_walk_in
  const method = !invoice ? '' : credit || !mayReceive ? (chosenMethod ?? '') : chosenMethod || 'cash'

  const exact = calculate(lines.map((l) => ({ price: l.price, quantity: l.quantity, discount: l.discount || '0', rate: String(l.product.tax_rate), includesTax: !!l.product.includes_tax })), discount || '0', places)
  const extra = rounding(exact.total, company, places)
  const totals = { ...exact, total: exact.total + extra }
  const total = unscale(totals.total, places)
  const show = (v: bigint) => amount(company.currency, unscale(v, places))
  const index = new Map(lines.map((l, i) => [l.key, i]))
  const unpaid = totals.total - (method ? scale(paid || total, places) : 0n)
  const unitOf = (l: DocLine) => l.product.units.find((u) => u.id === l.unit)!
  const cheap = (l: DocLine) => (delivery || !totals.valid ? null : belowMinimum(totals.lines[index.get(l.key)!], l.quantity, usual(unitOf(l), customer), unitOf(l).min_price, places))
  const short = (l: DocLine) => !delivery && typeof l.product.stock === 'number' && Number(l.quantity) * unitOf(l).factor > l.product.stock

  const delivery_charge = options?.delivery
  const addDelivery = () => {
    const unit = delivery_charge!.units[0]
    setLines((all) => (all.some((l) => l.unit === unit.id) ? all : addLine(all, delivery_charge!, unit, first(unit.selling_price))))
  }

  const choose = (c: Customer) => {
    // Prices that were typed in stay as they are.
    setLines(lines.map((l) => (l.price === usual(unitOf(l), customer) ? { ...l, price: usual(unitOf(l), c) } : l)))
    setCustomer(c)
  }
  const common = {
    branch_id: branchId, customer_id: customer?.id ?? null, reference: reference || null, note: note || null, terms: terms || null, salesperson_id: seller, discount: discount || '0', expected_total: total,
    lines: lines.map((l) => ({ product_unit_id: l.unit, quantity: l.quantity, unit_price: l.price, discount: l.discount || '0', ...(invoice && !delivery && l.product.tracks_serials && { serials: l.serials }) })),
  }
  const save = useMutation({
    mutationFn: async (print: boolean) => {
      const done = invoice
        ? await api.post<{ id: number }>('sales-invoices', {
            ...common, uuid, document_id: delivery ? null : from, delivery_id: delivery, due_date: unpaid > 0n ? target || null : null,
            ...(method && totals.total > 0n && { payment: { method, amount: paid || total } }),
          })
        : await api[edit ? 'put' : 'post']<{ id: number }>(edit ? `sales-documents/${edit}` : 'sales-documents', { ...common, document_date: docDate, target_date: target || null, ...(!edit && { uuid, type: kind, ...(from && { source_id: from }) }) })
      return { id: done.data.id, print }
    },
    onSuccess: async ({ id, print }) => { await client.invalidateQueries(); open(`${words.base}/${id}`, print) },
  })
  const keep = useMutation({
    mutationFn: () => api[draft ? 'put' : 'post'](draft ? `sales-documents/${from}` : 'sales-documents', { ...common, document_date: today(), target_date: target || null, ...(!draft && { uuid: draftUuid, type: 'draft' }) }),
    onSuccess: async () => { await client.invalidateQueries(); open('/sales-invoices?drafts', false) },
  })
  const remove = useMutation({ mutationFn: () => api.delete(`sales-documents/${from}`), onSuccess: async () => { await client.invalidateQueries(); open('/sales-invoices?drafts', false) } })
  const failed = save.error ?? keep.error ?? remove.error
  const error = failed ? readError(failed) : null
  const busy = save.isPending || keep.isPending || remove.isPending
  const complete = lines.length > 0 && totals.valid && lines.every((l) => scale(l.quantity, 3) > 0n && l.price !== '')
  const ready = complete && (!invoice || !!delivery || lines.every(serialsReady)) && !!customer && unpaid >= 0n && !(delivery && gone.length)
  const saved = save.isSuccess || keep.isSuccess || remove.isSuccess
  const title = edit ? { order: 'Edit Order', proforma: 'Edit Proforma Invoice', quotation: 'Edit Quotation', invoice: words.title }[kind] : draft ? 'Unfinished invoice' : words.title
  const back = edit ? `${words.base}/${edit}` : draft ? '/sales-invoices?drafts' : delivery ? `/deliveries/${delivery}` : from ? `${text[source && source.type !== 'draft' ? source.type : 'quotation'].base}/${from}` : words.base
  return (
    <DocPage title={title} description={source?.number ?? undefined} onClose={() => open(back)} actions={<>
      {draft && <Button variant="danger" disabled={busy} onClick={() => confirm(t('Delete this unfinished invoice?')) && remove.mutate()}>{t('Delete')}</Button>}
      {invoice && (draft || !source) && <Button disabled={!complete || busy} onClick={() => keep.mutate()}>{t('Finish later')}</Button>}
      <SaveButtons form="sales-form" label={words.save} print={!edit} disabled={!ready || busy} />
    </>}>
      <DocForm id="sales-form" dirty={!saved && (lines !== start || customer !== (source?.customer ?? null))} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={error?.message} />
        {gone.length > 0 && <ErrorNote message={`${t('No longer sold in this unit, so it is left out')}: ${gone.join(', ')}`} />}
        <Panel title={words.panel}>
          <div className="grid gap-4 md:grid-cols-3">
            <div className="md:col-span-2"><CustomerField branchId={branchId} value={customer} onChange={choose} disabled={invoice && source?.type === 'order'} /></div>
            <BranchField choice={choice} disabled={!!source || lines.length > 0} />
            <Field label={words.date} error={error?.fields.document_date}>{(id) => <Input id={id} type="date" required disabled={invoice} value={invoice ? today() : docDate} onChange={(e) => setDocDate(e.target.value)} />}</Field>
            {!invoice && <Field label={words.target} error={error?.fields.target_date}>{(id) => <Input id={id} type="date" min={docDate} value={target} onChange={(e) => setTarget(e.target.value)} />}</Field>}
            <Field label="Customer's order number">{(id) => <Input id={id} maxLength={100} value={reference} onChange={(e) => setReference(e.target.value)} />}</Field>
            <Field label="Salesperson">{(id) => <Select id={id} value={seller ?? ''} onChange={(e) => setSeller(Number(e.target.value))}>{options?.sellers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</Select>}</Field>
          </div>
        </Panel>
        <section className="space-y-3">
          {!delivery && <ProductPicker source="sales-invoices/products" branchId={branchId} onPick={(p, u) => setLines((all) => addLine(all, p, u, usual(u, customer)))} />}
          <LineTable lines={lines} setLines={setLines} detail={(l, change) => invoice && !delivery && l.product.tracks_serials && <SerialFields name={l.product.name} branchId={branchId} productId={l.product.id} value={l.serials} need={piecesOf(l)} onChange={(serials) => change({ serials })} />} locked={!!delivery} free={(l) => l.product.id === delivery_charge?.id && !start.some((s) => s.key === l.key)} onUnit={(_, u) => ({ price: usual(u, customer) })} cells={[
            ...(delivery ? [] : [{ header: 'In stock', cell: (l: DocLine) => <span className={short(l) ? 'font-semibold text-red-600' : 'text-slate-500'}>{typeof l.product.stock === 'number' ? Math.floor((l.product.stock / unitOf(l).factor) * 1000) / 1000 : '–'}</span> }]),
            { header: 'Price', cell: (l, change) => <><Input type="number" min={0} step="any" required disabled={!mayDiscount} className="w-28!" aria-label={`${t('Price')} ${l.product.name}`} value={l.price} onChange={(e) => change({ price: e.target.value })} /><p className="mt-0.5 text-xs text-slate-400">{t(l.product.includes_tax ? 'Includes VAT' : 'Before VAT')}</p>{unitOf(l).special_price && l.price === plain(unitOf(l).special_price!) && <p className="text-xs text-rose-700">{t('Special price')}</p>}{cheap(l) !== null && <p role="alert" className="text-xs whitespace-nowrap text-red-600">{t('Lowest price')} <span dir="ltr">{amount(company.currency, cheap(l)!)}</span></p>}</> },
            { header: 'Discount', cell: (l, change) => <Input type="number" min={0} step="any" disabled={!mayDiscount} placeholder="0" className="w-24!" aria-label={`${t('Discount')} ${l.product.name}`} value={l.discount} onChange={(e) => change({ discount: e.target.value })} /> },
            { header: 'Tax %', cell: (l) => `${l.product.tax_rate}%` },
            { header: 'Tax', cell: (l) => <span dir="ltr">{show(totals.lines[index.get(l.key)!]?.tax ?? 0n)}</span> },
            { header: 'Total', cell: (l) => <span dir="ltr" className="font-medium whitespace-nowrap">{show(totals.lines[index.get(l.key)!]?.total ?? 0n)}</span> },
          ]} />
          {delivery_charge && !lines.some((l) => l.product.id === delivery_charge.id) && <Button onClick={addDelivery}><Truck size={16} /> {t('Add delivery charge')}</Button>}
        </section>
        <div className="grid items-start gap-6 lg:grid-cols-2">
          <Panel title={invoice ? 'Payment' : undefined}>
            {invoice && <div className="mb-4 space-y-3">
              <div className="grid gap-4 sm:grid-cols-2">
                {mayReceive && <Field label="Payment" hint={method === 'cash' ? t("Not counted in a cashier's drawer") : undefined}>{(id) => (
                  <Select id={id} value={method} onChange={(e) => setMethod(e.target.value)}>{credit && <option value="">{t('Pay later')}</option>}{received.map((m) => <option key={m} value={m}>{t(methodNames[m])}</option>)}</Select>
                )}</Field>}
                {method && <Field label="Amount paid">{(id) => <Input id={id} type="number" min={0} step="any" placeholder={total} value={paid} onChange={(e) => setPaid(e.target.value)} />}</Field>}
                {unpaid > 0n && credit && <Field label={words.target} error={error?.fields.due_date}>{(id) => <Input id={id} type="date" min={today()} value={target} onChange={(e) => setTarget(e.target.value)} />}</Field>}
              </div>
              {customer && !credit && <p className="text-sm text-slate-500">{t('To let this customer pay later, set a credit limit under Masters > Customers.')}</p>}
              {unpaid < 0n && <p role="alert" className="text-sm text-red-600">{t('The payment is more than the total.')}</p>}
            </div>}
            <div className="space-y-4">
              <Field label="Note" hint={t(invoice ? 'Printed on the invoice' : 'Printed on the document')}>{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
              <Field label="Terms and conditions" hint={t('Printed at the bottom. Set the usual text in the company profile.')}>{(id) => <Textarea id={id} dir="auto" maxLength={2000} value={terms} onChange={(e) => setTerms(e.target.value)} />}</Field>
            </div>
            {!invoice && <p className="mt-3 text-sm text-slate-500">{t(kind === 'order' ? 'Stock changes only when you send the goods or make the invoice.' : kind === 'proforma' ? 'A proforma invoice changes neither stock nor money.' : 'A quotation changes neither stock nor money.')}</p>}
          </Panel>
          <Panel>
            <div className="space-y-2 text-sm">
              <div className="flex items-center justify-between"><label htmlFor="bill-discount">{t('Discount on the whole bill')}</label><Input id="bill-discount" type="number" min={0} step="any" disabled={!mayDiscount} placeholder="0" className="w-28!" value={discount} onChange={(e) => setDiscount(e.target.value)} /></div>
              <Sum label="Products" value={String(lines.length)} />
              <Sum label="Before tax" value={show(totals.net)} />
              <Sum label="Tax" value={show(totals.tax)} />
              {extra !== 0n && <Sum label="Rounding" value={show(extra)} />}
              <Sum strong label="Total" value={`${company.currency} ${show(totals.total)}`} />
              {invoice && unpaid > 0n && <Sum label="Still to receive" value={show(unpaid)} />}
              {!totals.valid && <p role="alert" className="text-xs text-red-600">{t('The discount is larger than the amount.')}</p>}
            </div>
          </Panel>
        </div>
      </DocForm>
    </DocPage>
  )
}
