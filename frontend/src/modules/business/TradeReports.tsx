import { ArrowLeft } from 'lucide-react'
import { Button, Field, Select } from '../../components/ui'
import { useI18n } from '../../lib/i18n'
import { PartyPicker, useName, type Named } from './accounting'
import { useCompany, useMe } from './data'
import { ReportPage, useFilters, useReport, type Column, type Filters, type Line } from './Reports'
import { movementNames } from './Sales'

type Item = { id: number | string; sku: string; name: string; name_ar: string | null; unit: string | null }
export const cut = (d: { complete: boolean }) => (d.complete ? undefined : 'The list is too long, so only the first 2000 lines are shown. Choose a shorter period or one branch.')
export const money = (...headers: string[]): Column[] => headers.map((header) => ({ header, kind: 'money' }))
export const numbers = (...headers: string[]): Column[] => headers.map((header) => ({ header, kind: 'number' }))

export function Choice({ label, options, value, onChange }: { label: string; options: Record<string, string>; value: string; onChange: (v: string) => void }) {
  const { t } = useI18n()
  return <Field label={label}>{(id) => <Select id={id} className="w-44!" value={value} onChange={(e) => onChange(e.target.value)}>{Object.entries(options).map(([k, v]) => <option key={k} value={k}>{t(v)}</option>)}</Select>}</Field>
}

/** The branch column only helps when the figures come from more than one branch. */
export const useManyBranches = (f: Filters) => !f.branch && f.branches.length > 1

const percent = (profit: string, net: string) => (Number(net) ? Math.round((Number(profit) / Number(net)) * 1000) / 10 : null)
const billPages: Record<string, string> = { invoice: '/sales-invoices', till: '/sales', return: '/sales-returns', note: '/credit-notes' }
export function BillProfit() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const many = useManyBranches(f)
  const order = f.params.get('order') ?? 'newest'
  type Sums = Record<'net' | 'cost' | 'profit', string>
  const { data: d, isLoading, error } = useReport<{ rows: (Sums & { kind: string; document_id: number; number: string; day: string; customer: string; customer_ar: string | null; seller: string; branch: string })[]; totals: Sums; complete: boolean }>('bills', f, { order })
  const figures = (r: Sums) => [r.net, r.cost, r.profit, percent(r.profit, r.net)]
  const branch = (v: string | null) => (many ? [v] : [])
  return <ReportPage title="Profit per Bill" subtitle="What you earned on every bill. Returns are shown with a minus." filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show first" options={{ newest: 'Newest', lowest: 'Lowest profit' }} value={order} onChange={(v) => f.set({ order: v })} />}
    sheet={d && {
      columns: [{ header: 'Number' }, { header: 'Date', kind: 'date' }, { header: 'Customer' }, { header: 'Cashier or seller' }, ...(many ? [{ header: 'Branch' }] : []), ...money('Before tax', 'Cost', 'Profit'), ...numbers('Profit %')],
      lines: [...d.rows.map((r): Line => ({ id: `${r.kind}-${r.document_id}`, cells: [r.number, r.day, name({ name: r.customer, name_ar: r.customer_ar }), r.seller, ...branch(r.branch), ...figures(r)], to: can('sales.view') ? `${billPages[r.kind]}/${r.document_id}` : undefined })),
        ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, ...branch(null), ...figures(d.totals)], style: 'grand' } as Line] : [])], note: cut(d),
    }} />
}

const purchasesBy = { day: 'Day', product: 'Product', category: 'Category', vendor: 'Vendor', branch: 'Branch' }
export function PurchaseReport() {
  const { t } = useI18n()
  const name = useName()
  const f = useFilters()
  const by = (f.params.get('by') ?? 'vendor') as keyof typeof purchasesBy
  type Sums = Record<'bills' | 'quantity' | 'net' | 'tax' | 'total', string>
  const { data: d, isLoading, error } = useReport<{ rows: (Sums & { id: string | null; name: string | null; name_ar: string | null })[]; totals: Sums; complete: boolean }>('purchases', f, { by })
  const figures = (r: Sums) => [r.bills, r.quantity, r.net, r.tax, r.total]
  return <ReportPage title="Purchase Report" subtitle="What you bought, less what you sent back" filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show by" options={purchasesBy} value={by} onChange={(v) => f.set({ by: v })} />}
    sheet={d && {
      columns: [{ header: purchasesBy[by], kind: by === 'day' ? 'date' : undefined }, ...numbers('Invoices', 'Quantity'), ...money('Before tax', 'Tax', 'Total')],
      lines: [...d.rows.map((r): Line => ({ id: r.id ?? 'none', cells: [r.name ? name({ name: r.name, name_ar: r.name_ar }) : t('Freight, other charges and rounding'), ...figures(r)] })),
        ...(d.rows.length ? [{ id: 'total', cells: [by === 'day' ? null : t('Total'), ...figures(d.totals)], style: 'grand' } as Line] : [])], note: cut(d),
    }} />
}

const sources: Record<string, [page: string, permission: string]> = {
  sale: ['/sales', 'sales.view'], sale_return: ['/sales-returns', 'sales.view'], delivery: ['/deliveries', 'sales.view'], purchase: ['/purchases', 'purchases.view'], purchase_return: ['/purchase-returns', 'purchases.view'],
  goods_receipt: ['/goods-receipts', 'purchases.view'], stock_transfer: ['/transfers', 'inventory.view'], stock_adjustment: ['/adjustments', 'inventory.view'],
}
export function StockMovement() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const many = useManyBranches(f)
  const id = Number(f.params.get('product'))
  const { data: products } = useReport<{ data: Named[] }>('parties', f, { kind: 'product' })
  type Row = Item & Record<'opening' | 'bought' | 'sold' | 'moved' | 'adjusted' | 'closing' | 'value', string>
  const all = useReport<{ rows: Row[]; totals: { value: string }; complete: boolean }>('stock-movement', f, {}, !id)
  type Move = { id: number; day: string; type: string; number: string | null; note: string | null; source_type: string; source_id: number | null; branch: string; quantity: string; balance: string }
  const one = useReport<{ rows: Move[]; opening: string; came: string; went: string; closing: string; complete: boolean }>('stock-movement', f, { product_id: id }, id > 0)
  const shown = id ? one : all
  const chosen = products?.data.find((p) => p.id === id)
  const link = (r: Move) => { const s = sources[r.source_type]; return s && r.source_id && can(s[1]) ? `${s[0]}/${r.source_id}` : undefined }
  const branch = (v: string | null) => (many ? [v] : [])
  const open = (product: number | string) => `/reports/stock-movement?product=${product}&from=${f.from}&to=${f.to}${f.branch ? `&branch=${f.branch}` : ''}`
  const [a, o] = [all.data, one.data]
  return <ReportPage title="Stock Movement" subtitle="What came in, what went out and what is left. Click a product to see every movement." heading={chosen && name(chosen)} filters={f} loading={shown.isLoading} error={shown.error}
    extra={<>
      {id > 0 && <Button onClick={() => f.set({ product: 0 })}><ArrowLeft size={16} className="rtl:rotate-180" /> {t('All products')}</Button>}
      <div className="w-64"><PartyPicker label="Product" parties={products?.data} value={id} onChange={(v) => f.set({ product: v })} /></div>
    </>}
    sheet={id ? o && {
      columns: [{ header: 'Number' }, { header: 'Date', kind: 'date' }, { header: 'Movement' }, ...(many ? [{ header: 'Branch' }] : []), ...numbers('In', 'Out', 'Balance')],
      lines: [
        { id: 'opening', cells: [t('Opening balance'), null, null, ...branch(null), null, null, o.opening], style: 'head' },
        ...o.rows.map((r): Line => ({ id: r.id, cells: [r.number ?? '–', r.day, [t(movementNames[r.type] ?? r.type), r.note].filter(Boolean).join(' · '), ...branch(r.branch), Number(r.quantity) > 0 ? r.quantity : null, Number(r.quantity) < 0 ? r.quantity.slice(1) : null, r.balance], to: link(r) })),
        { id: 'closing', cells: [t('Closing balance'), null, null, ...branch(null), o.came, o.went, o.closing], style: 'grand' },
      ], note: cut(o),
    } : a && {
      columns: [{ header: 'Product' }, { header: 'SKU' }, { header: 'Unit' }, ...numbers('Opening stock', 'Bought', 'Sold', 'Transfers', 'Adjustments', 'Closing stock'), ...money('Stock value')],
      lines: [...a.rows.map((r): Line => ({ id: r.id, cells: [name(r), r.sku, r.unit, r.opening, r.bought, r.sold, r.moved, r.adjusted, r.closing, r.value], to: open(r.id) })),
        ...(a.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, null, null, null, null, null, a.totals.value], style: 'grand' } as Line] : [])], note: cut(a),
    }} />
}

export function Reorder() {
  const name = useName()
  const f = useFilters()
  const many = useManyBranches(f)
  type Row = Item & Record<'stock' | 'reorder_level' | 'coming' | 'short', string> & { branch: string; vendor: string | null }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; complete: boolean }>('reorder', f)
  return <ReportPage title="Items to Reorder" subtitle="Products that reached their reorder level. Set the level on the product." period="none" empty="No product has reached its reorder level." filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Product' }, { header: 'SKU' }, { header: 'Unit' }, ...(many ? [{ header: 'Branch' }] : []), ...numbers('In stock', 'Reorder level', 'On the way', 'To order'), { header: 'Last vendor' }],
    lines: d.rows.map((r): Line => ({ id: r.id, cells: [name(r), r.sku, r.unit, ...(many ? [r.branch] : []), r.stock, r.reorder_level, r.coming, r.short, r.vendor] })),
    note: cut(d) ?? '"On the way" is on approved purchase orders or on a transfer to the branch. "To order" fills up to the maximum stock, or to the reorder level if there is no maximum.',
  }} />
}

export function FastSlow() {
  const name = useName()
  const f = useFilters()
  const show = f.params.get('show') ?? 'fast'
  type Row = Item & Record<'quantity' | 'net' | 'stock' | 'value', string> & { last_sold: string | null; days_left: string | null }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; complete: boolean }>('speed', f, { show })
  return <ReportPage title="Fast and Slow Items" subtitle="What sells quickly, and what stays on the shelf" filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show" options={{ fast: 'Fast selling', slow: 'Slow selling' }} value={show} onChange={(v) => f.set({ show: v })} />}
    sheet={d && {
      columns: [{ header: 'Product' }, { header: 'SKU' }, { header: 'Unit' }, ...numbers('Sold'), ...money('Sales before tax'), { header: 'Last sold', kind: 'date' }, ...numbers('In stock'), ...money('Stock value'), ...numbers('Days until empty')],
      lines: d.rows.map((r): Line => ({ id: r.id, cells: [name(r), r.sku, r.unit, r.quantity, r.net, r.last_sold, r.stock, r.value, r.days_left] })),
      note: cut(d) ?? '"Days until empty" is how long the stock lasts if it keeps selling as fast as in this period. It is empty when nothing was sold.',
    }} />
}

export function DamageReport() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const many = useManyBranches(f)
  const type = f.params.get('type') ?? 'damage'
  type Row = Omit<Item, 'id'> & { id: number; day: string; document_id: number | null; number: string | null; type: string; branch: string; quantity: string; value: string; note: string | null; user_name: string | null }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: { value: string }; complete: boolean }>('adjustments', f, { type: type === 'all' ? undefined : type })
  const branch = (v: string | null) => (many ? [v] : [])
  return <ReportPage title="Damage and Adjustments" subtitle="Goods that were damaged, lost or counted again, and what they cost" filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show" options={{ damage: 'Damaged or lost', count: 'Stock count', opening: 'Opening stock', all: 'All' }} value={type} onChange={(v) => f.set({ type: v })} />}
    sheet={d && {
      columns: [{ header: 'Number' }, { header: 'Date', kind: 'date' }, { header: 'Reason' }, { header: 'Product' }, { header: 'Unit' }, ...(many ? [{ header: 'Branch' }] : []), { header: 'Note' }, { header: 'By' }, ...numbers('Quantity'), ...money('Value')],
      lines: [...d.rows.map((r): Line => ({ id: r.id, cells: [r.number ?? '–', r.day, t(movementNames[r.type]), name(r), r.unit, ...branch(r.branch), r.note, r.user_name, r.quantity, r.value], to: r.document_id && can('inventory.view') ? `/adjustments/${r.document_id}` : undefined })),
        ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, null, ...branch(null), null, null, null, d.totals.value], style: 'grand' } as Line] : [])], note: cut(d),
    }} />
}

export function CashBook() {
  const { t } = useI18n()
  const name = useName()
  const { canHere } = useCompany()
  const f = useFilters()
  const { data: accounts } = useReport<{ data: Named[] }>('parties', f, { kind: 'cash' })
  const id = Number(f.params.get('id')) || accounts?.data[0]?.id || 0
  type Row = { id: number; entry_id: number; number: string; entry_date: string; description: string; note: string | null; debit: string; credit: string; balance: string }
  const { data: d, isLoading, error } = useReport<{ opening: string; closing: string; debit: string; credit: string; rows: Row[]; complete: boolean }>('ledger', f, { kind: 'account', id }, id > 0)
  const chosen = accounts?.data.find((a) => a.id === id)
  return <ReportPage title="Cash and Bank Book" subtitle="Money that came in and went out, and what is left" heading={chosen && name(chosen)} filters={f} loading={isLoading} error={error}
    extra={accounts && <Choice label="Account" options={Object.fromEntries(accounts.data.map((a) => [a.id, name(a)]))} value={String(id)} onChange={(v) => f.set({ id: v })} />}
    sheet={d && {
      columns: [{ header: 'Entry' }, { header: 'Date', kind: 'date' }, { header: 'Description' }, ...money('Money in', 'Money out', 'Balance')],
      lines: [
        { id: 'opening', cells: [t('Opening balance'), null, null, null, null, d.opening], style: 'head' },
        ...d.rows.map((r): Line => ({ id: r.id, cells: [r.number, r.entry_date, [r.description, r.note].filter(Boolean).join(' · '), Number(r.debit) ? r.debit : null, Number(r.credit) ? r.credit : null, r.balance], to: canHere('accounting.view') ? `/journal/${r.entry_id}` : undefined })),
        { id: 'closing', cells: [t('Closing balance'), null, null, d.debit, d.credit, d.closing], style: 'grand' },
      ], note: cut(d),
    }} />
}

export function DayBook() {
  const { t } = useI18n()
  const name = useName()
  const { canHere } = useCompany()
  const f = useFilters('today')
  type Row = { id: number; entry_id: number; number: string; entry_date: string; description: string; code: string; name: string; name_ar: string | null; debit: string; credit: string; party: string | null }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; debit: string; credit: string; complete: boolean }>('day-book', f)
  // The number, date and description are written once, on the first line of an entry.
  const head = (r: Row, i: number) => (d?.rows[i - 1]?.entry_id === r.entry_id ? [null, null, null] : [r.number, r.entry_date, r.description])
  return <ReportPage title="Day Book" subtitle="Everything that was booked, day by day" filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Entry' }, { header: 'Date', kind: 'date' }, { header: 'Description' }, { header: 'Account' }, ...money('Debit', 'Credit')],
    lines: [...d.rows.map((r, i): Line => ({ id: r.id, cells: [...head(r, i), [`${r.code} · ${name(r)}`, r.party].filter(Boolean).join(' · '), Number(r.debit) ? r.debit : null, Number(r.credit) ? r.credit : null], to: canHere('accounting.view') ? `/journal/${r.entry_id}` : undefined })),
      ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, d.debit, d.credit], style: 'grand' } as Line] : [])], note: cut(d),
  }} />
}
