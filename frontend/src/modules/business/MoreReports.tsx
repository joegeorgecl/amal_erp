import { useI18n } from '../../lib/i18n'
import { useName } from './accounting'
import { useCompany, useMe } from './data'
import { sourceOf } from './Journal'
import { ReportPage, useFilters, useReport, type Line } from './Reports'
import { Choice, cut, money, numbers, useManyBranches } from './TradeReports'

const transferStatus: Record<string, string> = { sent: 'On the way', received: 'Received', cancelled: 'Cancelled' }
export function TransferReport() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const status = f.params.get('status') ?? 'all'
  type Row = { id: number; document_id: number; number: string; day: string; status: string; from_branch: string; to_branch: string; name: string; name_ar: string | null; unit: string; quantity: string; received: string | null; missing: string | null; value: string }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: { value: string }; complete: boolean }>('transfers', f, { status: status === 'all' ? undefined : status })
  return <ReportPage title="Stock Transfers" subtitle="What was sent from one branch to another, and what arrived" filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show" options={{ all: 'All except cancelled', ...transferStatus }} value={status} onChange={(v) => f.set({ status: v })} />}
    sheet={d && {
      columns: [{ header: 'Number' }, { header: 'Date', kind: 'date' }, { header: 'From branch' }, { header: 'To branch' }, { header: 'Status' }, { header: 'Product' }, { header: 'Unit' }, ...numbers('Sent', 'Received', 'Missing'), ...money('Value')],
      lines: [...d.rows.map((r): Line => ({ id: r.id, cells: [r.number, r.day, r.from_branch, r.to_branch, t(transferStatus[r.status]), name(r), r.unit, r.quantity, r.received, r.missing, r.value], to: can('inventory.view') ? `/transfers/${r.document_id}` : undefined })),
        ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, null, null, null, null, null, null, d.totals.value], style: 'grand' } as Line] : [])], note: cut(d),
    }} />
}

export function AwaitedOrders() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const many = useManyBranches(f)
  type Row = { id: number; document_id: number; number: string; expected_date: string | null; days_late: number | null; vendor: string; vendor_ar: string | null; branch: string; name: string; name_ar: string | null; unit: string; ordered: string; received: string; missing: string; value: string }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: { value: string }; complete: boolean }>('awaited', f)
  const branch = (v: string | null) => (many ? [v] : [])
  return <ReportPage title="Orders Not Received" subtitle="Goods you ordered from vendors that have not arrived yet" period="none" empty="Everything you ordered has arrived." filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Number' }, { header: 'Vendor' }, ...branch('').map(() => ({ header: 'Branch' })), { header: 'Expected', kind: 'date' }, { header: 'Product' }, { header: 'Unit' }, ...numbers('Days late', 'Ordered', 'Received', 'Still to come'), ...money('Value')],
    lines: [...d.rows.map((r): Line => ({ id: r.id, cells: [r.number, name({ name: r.vendor, name_ar: r.vendor_ar }), ...branch(r.branch), r.expected_date, name(r), r.unit, r.days_late, r.ordered, r.received, r.missing, r.value], to: can('purchases.view') ? `/purchase-orders/${r.document_id}` : undefined })),
      ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, ...branch(null), null, null, null, null, null, null, null, d.totals.value], style: 'grand' } as Line] : [])],
    note: cut(d) ?? 'The value is before tax. Only approved orders are shown. Close an order if the rest will not come.',
  }} />
}

export function PurchasesAndSales() {
  const { t, lang } = useI18n()
  const f = useFilters('year')
  type Sums = Record<'sales' | 'cost' | 'purchases' | 'difference', string>
  const { data: d, isLoading, error } = useReport<{ rows: (Sums & { month: string })[]; totals: Sums }>('months', f)
  const month = (m: string) => new Date(`${m}-01T12:00`).toLocaleDateString(lang === 'ar' ? 'ar' : 'en', { month: 'long', year: 'numeric' })
  const figures = (r: Sums) => [r.sales, r.cost, r.purchases, r.difference]
  return <ReportPage title="Purchases and Sales" subtitle="What you sold and what you bought in every month, before tax" filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Month' }, ...money('Sales', 'Cost of goods sold', 'Purchases', 'Sales less purchases')],
    lines: [...d.rows.map((r): Line => ({ id: r.month, cells: [month(r.month), ...figures(r)] })), ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), ...figures(d.totals)], style: 'grand' } as Line] : [])],
    note: '"Sales less purchases" is not your profit, because goods you bought may still be on the shelf. For the profit, open Profit and Loss.',
  }} />
}

export function MoneySummary() {
  const { t } = useI18n()
  const name = useName()
  const { canHere } = useCompany()
  const f = useFilters()
  const by = f.params.get('by') === 'reason' ? 'reason' : 'account'
  type Account = Record<'opening' | 'came' | 'went' | 'closing', string> & { id: number; name: string; name_ar: string | null }
  type Reason = Record<'came' | 'went' | 'change', string> & { reason: string }
  const a = useReport<{ rows: Account[]; totals: Account }>('money', f, { by: 'account' }, by === 'account')
  const r = useReport<{ rows: Reason[]; totals: Reason }>('money', f, { by: 'reason' }, by === 'reason')
  const shown = by === 'account' ? a : r
  const total = (cells: Line['cells']): Line => ({ id: 'total', cells: [t('Total'), ...cells], style: 'grand' })
  const accounts = (x: Account) => [x.opening, x.came, x.went, x.closing]
  const reasons = (x: Reason) => [x.came, x.went, x.change]
  const book = (id: number) => `/reports/cash-book?id=${id}&from=${f.from}&to=${f.to}${f.branch ? `&branch=${f.branch}` : ''}`
  return <ReportPage title="Receipts and Payments" subtitle="All money that came in and went out, in cash and at the bank" filters={f} loading={shown.isLoading} error={shown.error}
    extra={<Choice label="Show by" options={{ account: 'Account', reason: 'What it was for' }} value={by} onChange={(v) => f.set({ by: v })} />}
    sheet={by === 'account' ? a.data && {
      columns: [{ header: 'Account' }, ...money('Opening balance', 'Money in', 'Money out', 'Closing balance')],
      lines: [...a.data.rows.map((x): Line => ({ id: x.id, cells: [name(x), ...accounts(x)], to: canHere('reports.company.view') || f.branch ? book(x.id) : undefined })), total(accounts(a.data.totals))],
      note: 'Money you moved between your own accounts is in both columns: out of one account and into the other.',
    } : r.data && {
      columns: [{ header: 'What it was for' }, ...money('Money in', 'Money out', 'Difference')],
      lines: [...r.data.rows.map((x): Line => ({ id: x.reason, cells: [t(x.reason === 'voucher' ? 'Other Receipts & Payments' : sourceOf(x.reason)[0]), ...reasons(x)] })), ...(r.data.rows.length ? [total(reasons(r.data.totals))] : [])],
      note: 'Money you only moved between your own accounts is left out here.',
    }} />
}

/** One day on one page. Every figure comes from the report it belongs to, so they always agree. */
export function DaySummary() {
  const { t } = useI18n()
  const name = useName()
  const f = useFilters('today')
  const day = { from: f.to, to: f.to }
  type Trade = Record<'bills' | 'net' | 'tax' | 'total' | 'cost' | 'profit' | 'expenses', string | null>
  type Account = Record<'opening' | 'came' | 'went' | 'closing', string> & { id: number; name: string; name_ar: string | null }
  const sales = useReport<{ totals: Trade }>('sales', f, { ...day, by: 'day' })
  const bought = useReport<{ totals: Trade }>('purchases', f, { ...day, by: 'day' })
  const spent = useReport<{ totals: Trade }>('expenses', f, { ...day, by: 'category' })
  const cash = useReport<{ rows: Account[]; totals: Account }>('money', f, { ...day, by: 'account' })
  const all = [sales, bought, spent, cash]
  const head = (label: string): Line => ({ id: label, cells: [t(label), null, null], style: 'head' })
  const row = (id: string, label: string, value: string | null, count?: string | null, style?: Line['style']): Line => ({ id, cells: [t(label), count, value ?? '0'], style })
  const accounts = (column: 'came' | 'went' | 'closing', rows: Account[]) => rows.filter((a) => Number(a[column])).map((a): Line => ({ id: `${column}-${a.id}`, cells: [name(a), null, a[column]] }))
  const ready = sales.data && bought.data && spent.data && cash.data
  const lines = () => {
    const [s, b, e, c] = [sales.data!.totals, bought.data!.totals, spent.data!.totals, cash.data!]
    return [
      head('Trading'),
      row('net', 'Sales before tax, less returns', s.net), row('tax', 'Tax on sales', s.tax), row('total', 'Total sales', s.total, s.bills ?? '0', 'total'),
      row('cost', 'Cost of goods sold', s.cost), row('profit', 'Profit on sales', s.profit, null, 'total'),
      row('bought', 'Purchases with tax, less returns', b.total, b.bills ?? '0'), row('spent', 'Expenses with tax', e.total, e.expenses ?? '0'),
      head('Money in'), ...accounts('came', c.rows), row('came', 'Total', c.totals.came, null, 'total'),
      head('Money out'), ...accounts('went', c.rows), row('went', 'Total', c.totals.went, null, 'total'),
      head('Cash and Bank'), row('opening', 'At the start of the day', c.totals.opening), ...accounts('closing', c.rows), row('closing', 'At the end of the day', c.totals.closing, null, 'grand'),
    ]
  }
  return <ReportPage title="Day Summary" subtitle="Sales, purchases, expenses and money of one day" period="date" filters={f} loading={all.some((x) => x.isLoading)} error={all.find((x) => x.error)?.error}
    sheet={ready && { columns: [{ header: 'Description' }, ...numbers('Documents'), ...money('Amount')], lines: lines(), note: '"Profit on sales" is before expenses.' }} />
}
