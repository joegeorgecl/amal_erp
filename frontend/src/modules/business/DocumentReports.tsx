import { PrintAction } from '../../components/DocPage'
import { ErrorNote, Field, Input, PageHeader } from '../../components/ui'
import { readError } from '../../lib/api'
import { amount, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { PartyPicker, useName, type Named } from './accounting'
import { useCompany, useMe } from './data'
import { ReportPage, taxCategories, useFilters, useReport, type Line } from './Reports'
import { Choice, cut, money, numbers, useManyBranches } from './TradeReports'

type Name = { name: string | null; name_ar: string | null }

const expensesBy = { category: 'Category', day: 'Day', payee: 'Paid to', branch: 'Branch', each: 'Every expense' }
export function ExpenseReport() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const many = useManyBranches(f)
  const by = (f.params.get('by') ?? 'category') as keyof typeof expensesBy
  type Sums = Record<'expenses' | 'net' | 'tax' | 'total', string>
  type Row = Sums & Name & { id: number | string | null; document_id: number; number: string; day: string; payee: string | null; description: string | null; branch: string }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: Sums; complete: boolean }>('expenses', f, { by })
  const label = (r: Row) => (r.name ? name({ name: r.name, name_ar: r.name_ar }) : t('Nobody named'))
  const sums = (r: Sums) => [r.net, r.tax, r.total]
  const branch = (v: string | null) => (many ? [v] : [])
  const each = by === 'each'
  return <ReportPage title="Expense Report" subtitle="What you spent, and on what. Cancelled expenses are left out." filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show by" options={expensesBy} value={by} onChange={(v) => f.set({ by: v })} />}
    sheet={d && {
      columns: [...(each ? [{ header: 'Number' }, { header: 'Date', kind: 'date' as const }, { header: 'Category' }, { header: 'Paid to' }, { header: 'Description' }, ...(many ? [{ header: 'Branch' }] : [])] : [{ header: expensesBy[by], kind: by === 'day' ? 'date' as const : undefined }, ...numbers('Expenses')]), ...money('Before tax', 'Tax', 'Total')],
      lines: [...d.rows.map((r): Line => (each
        ? { id: r.id!, cells: [r.number, r.day, label(r), r.payee, r.description, ...branch(r.branch), ...sums(r)], to: can('expenses.view') ? `/expenses/${r.document_id}` : undefined }
        : { id: r.id ?? 'none', cells: [label(r), r.expenses, ...sums(r)] })),
      ...(d.rows.length ? [{ id: 'total', cells: [...(each ? [t('Total'), null, null, null, null, ...branch(null)] : [by === 'day' ? null : t('Total'), d.totals.expenses]), ...sums(d.totals)], style: 'grand' } as Line] : [])], note: cut(d),
    }} />
}

const taxPages: Record<string, [title: string, page: string, permission: string]> = {
  invoice: ['Invoice', '/sales-invoices', 'sales.view'], till: ['POS sale', '/sales', 'sales.view'], return: ['Sales return', '/sales-returns', 'sales.view'], note: ['Credit note', '/credit-notes', 'sales.view'],
  purchase: ['Purchase', '/purchases', 'purchases.view'], purchase_return: ['Purchase return', '/purchase-returns', 'purchases.view'], purchase_note: ['Debit note', '/debit-notes', 'purchases.view'],
  expense: ['Expense', '/expenses', 'expenses.view'], expense_cancelled: ['Cancelled expense', '/expenses', 'expenses.view'],
}
export function VatDetails() {
  const { t } = useI18n()
  const { can } = useMe()
  const name = useName()
  const f = useFilters('quarter')
  const side = f.params.get('side') ?? 'output'
  const type = side === 'output' ? f.params.get('type') ?? 'all' : 'all'
  type Sums = Record<'net' | 'tax' | 'total', string>
  type Row = Sums & { page: string; document_id: number; number: string; reference: string | null; day: string; party: string | null; party_ar: string | null; vat_number: string | null; rate: string; category: string }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: Sums; complete: boolean }>('vat-details', f, { side, type: type === 'all' ? undefined : type })
  const rate = (r: Row) => (r.category && r.category !== 'S' ? t(taxCategories[r.category]) : `${plain(r.rate)}%`)
  const page = (r: Row) => taxPages[r.page]
  const theirs = (v: string | null) => (side === 'input' ? [v] : [])
  return <ReportPage title="VAT Details" subtitle="Every document behind the VAT report" filters={f} loading={isLoading} error={error}
    extra={<>
      <Choice label="Show" options={{ output: 'Sales', input: 'Purchases and expenses' }} value={side} onChange={(v) => f.set({ side: v, type: '' })} />
      {side === 'output' && <Choice label="Customers" options={{ all: 'All customers', B2B: 'Business customers', B2C: 'Private customers' }} value={type} onChange={(v) => f.set({ type: v })} />}
    </>}
    sheet={d && {
      columns: [{ header: 'Number' }, { header: 'Date', kind: 'date' }, { header: 'Document' }, { header: side === 'output' ? 'Customer' : 'Vendor or payee' }, { header: 'VAT number' }, ...(side === 'input' ? [{ header: 'Their number' }] : []), { header: 'VAT %' }, ...money('Before tax', 'VAT', 'Total')],
      lines: [...d.rows.map((r): Line => ({ id: `${r.page}-${r.document_id}-${r.rate}-${r.category}`, cells: [r.number, r.day, t(page(r)[0]), r.party && name({ name: r.party, name_ar: r.party_ar }), r.vat_number, ...theirs(r.reference), rate(r), r.net, r.tax, r.total], to: can(page(r)[2]) ? `${page(r)[1]}/${r.document_id}` : undefined })),
        ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, null, ...theirs(null), null, d.totals.net, d.totals.tax, d.totals.total], style: 'grand' } as Line] : [])],
      note: cut(d) ?? (side === 'input' ? '"Their number" is the number on the vendor\'s own invoice.' : undefined),
    }} />
}

export function NotInvoiced() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const many = useManyBranches(f)
  const kind = f.params.get('kind') ?? 'customer'
  const customer = kind === 'customer'
  type Row = { id: number; number: string; day: string; days: number; name: string; name_ar: string | null; branch: string; order_number: string; cost: string; net: string }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: { cost: string; net: string }; complete: boolean }>('not-invoiced', f, { kind })
  const branch = (v: string | null) => (many ? [v] : [])
  const figures = (r: { cost: string; net: string }) => (customer ? [r.cost, r.net] : [r.cost])
  return <ReportPage title="Not Invoiced Yet" subtitle="Goods that were delivered or received and still have no invoice" period="none" empty="Everything has an invoice." filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show" options={{ customer: 'Sent to customers', vendor: 'Received from vendors' }} value={kind} onChange={(v) => f.set({ kind: v })} />}
    sheet={d && {
      columns: [{ header: 'Number' }, { header: 'Date', kind: 'date' }, { header: customer ? 'Customer' : 'Vendor' }, { header: 'Order' }, ...(many ? [{ header: 'Branch' }] : []), ...numbers('Days waiting'), ...money('Cost'), ...(customer ? money('To invoice before tax') : [])],
      lines: [...d.rows.map((r): Line => ({ id: r.id, cells: [r.number, r.day, name(r), r.order_number, ...branch(r.branch), r.days, ...figures(r)], to: can(customer ? 'sales.view' : 'purchases.view') ? `/${customer ? 'deliveries' : 'goods-receipts'}/${r.id}` : undefined })),
        ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, ...branch(null), null, ...figures(d.totals)], style: 'grand' } as Line] : [])], note: cut(d),
    }} />
}

const offers = { quotation: ['Quotations', '/quotations'], proforma: ['Proforma Invoices', '/proformas'], order: ['Sales Orders', '/sales-orders'] } as const
const results = { sold: 'Became a sale', open: 'Not decided yet', lost: 'Lost' }
export function OfferResults() {
  const { t } = useI18n()
  const name = useName()
  const { can } = useMe()
  const f = useFilters()
  const many = useManyBranches(f)
  const type = (f.params.get('type') ?? 'quotation') as keyof typeof offers
  type Row = { id: number; number: string; day: string; name: string; name_ar: string | null; seller: string; branch: string; total: string; invoiced: string; result: keyof typeof results }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: { documents: number; sold: number; total: string; invoiced: string }; complete: boolean }>('offers', f, { type })
  const branch = (v: string | null) => (many ? [v] : [])
  return <ReportPage title="Quotations to Sales" subtitle="Which quotations, proforma invoices and orders became a sale" filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show" options={Object.fromEntries(Object.entries(offers).map(([k, v]) => [k, v[0]]))} value={type} onChange={(v) => f.set({ type: v })} />}
    sheet={d && {
      columns: [{ header: 'Number' }, { header: 'Date', kind: 'date' }, { header: 'Customer' }, { header: 'Salesperson' }, ...(many ? [{ header: 'Branch' }] : []), { header: 'Result' }, ...money('Offered', 'Invoiced')],
      lines: [...d.rows.map((r): Line => ({ id: r.id, cells: [r.number, r.day, name(r), r.seller, ...branch(r.branch), t(results[r.result]), r.total, r.invoiced], to: can('sales.view') ? `${offers[type][1]}/${r.id}` : undefined })),
        ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, null, null, ...branch(null), `${t(results.sold)}: ${d.totals.sold} / ${d.totals.documents} (${Math.round((d.totals.sold / d.totals.documents) * 100)}%)`, d.totals.total, d.totals.invoiced], style: 'grand' } as Line] : [])],
      note: cut(d) ?? '"Lost" is cancelled or past its last day. Both amounts include tax. Later returns are not taken off.',
    }} />
}

const lists = { customer: 'Customers', vendor: 'Vendors', product: 'Products' }
export function MasterLists() {
  const { t } = useI18n()
  const name = useName()
  const f = useFilters()
  const kind = (f.params.get('kind') ?? 'customer') as keyof typeof lists
  type Row = { id: number; code: string; name: string; name_ar: string | null; is_active: boolean; amount: string | null; mobile?: string | null; email?: string | null; city?: string | null; vat_number?: string | null; type?: string; credit_limit?: string | null
    category?: string | null; category_ar?: string | null; unit?: string | null; barcode?: string | null; price?: string | null; stock?: string | null }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: { n: number; amount: string }; complete: boolean }>('lists', f, { kind })
  const status = (r: Row) => t(r.is_active ? 'Active' : 'Inactive')
  const sheet = d && (kind === 'product' ? {
    columns: [{ header: 'SKU' }, { header: 'Product' }, { header: 'Category' }, { header: 'Unit' }, { header: 'Barcode' }, { header: 'Status' }, ...money('Selling price'), ...numbers('In stock'), ...money('Stock value')],
    lines: d.rows.map((r): Line => ({ id: r.id, cells: [r.code, name(r), r.category && name({ name: r.category, name_ar: r.category_ar ?? null }), r.unit, r.barcode, status(r), r.price, r.stock, r.amount] })),
  } : {
    columns: [{ header: 'Code' }, { header: kind === 'customer' ? 'Customer' : 'Vendor' }, { header: 'Mobile' }, { header: 'Email' }, { header: 'City' }, { header: 'VAT number' }, { header: 'Status' }, ...(kind === 'customer' ? money('Credit limit') : []), ...money(kind === 'customer' ? 'Owes you' : 'You owe')],
    lines: d.rows.map((r): Line => ({ id: r.id, cells: [r.code, name(r), r.mobile, r.email, r.city, r.vat_number, status(r), ...(kind === 'customer' ? [r.credit_limit] : []), r.amount] })),
  })
  const total: Line[] = d?.rows.length && sheet ? [{ id: 'total', cells: [`${t('Total')}: ${d.totals.n}`, ...sheet.columns.slice(2).map(() => null), d.totals.amount], style: 'grand' }] : []
  return <ReportPage title="Lists" subtitle="All customers, vendors or products, to print or open in Excel" period="none" empty="Nothing here yet." filters={f} loading={isLoading} error={error}
    extra={<Choice label="Show" options={lists} value={kind} onChange={(v) => f.set({ kind: v })} />} sheet={sheet && d && { ...sheet, lines: [...sheet.lines, ...total], note: cut(d) }} />
}

const words = {
  en: { title: 'Balance Confirmation', to: 'To', date: 'Date', dear: 'Dear Sir or Madam,', owes: 'According to our books, on {date} you owe us:', owed: 'According to our books, on {date} we owe you:', none: 'According to our books, on {date} nothing is owed between us.',
    ask: 'Please check this balance, sign below and send this letter back to us. If your books show another amount, please write it here and send us a statement.', agree: 'We agree with this balance', differ: 'Our books show', signed: 'Name, signature and stamp', us: 'For' },
  ar: { title: 'مصادقة رصيد', to: 'إلى', date: 'التاريخ', dear: 'السادة المحترمون،', owes: 'وفقاً لدفاترنا، الرصيد المستحق لنا عليكم بتاريخ {date} هو:', owed: 'وفقاً لدفاترنا، الرصيد المستحق لكم علينا بتاريخ {date} هو:', none: 'وفقاً لدفاترنا، لا يوجد رصيد مستحق بيننا بتاريخ {date}.',
    ask: 'يرجى مراجعة هذا الرصيد والتوقيع أدناه وإعادة هذا الخطاب إلينا. إذا كانت دفاتركم تظهر مبلغاً آخر، فيرجى كتابته هنا وإرسال كشف حساب إلينا.', agree: 'نوافق على هذا الرصيد', differ: 'الرصيد في دفاترنا', signed: 'الاسم والتوقيع والختم', us: 'عن' },
}
/** A letter that asks a customer or vendor to confirm the balance, as accountants need it at the end of a year. */
export function BalanceConfirmation() {
  const { t } = useI18n()
  const { company } = useCompany()
  const f = useFilters()
  const kind = (f.params.get('kind') ?? 'customer') as 'customer' | 'vendor'
  const id = Number(f.params.get('id'))
  // The letter is about the whole company, so somebody who sees one branch only gets a letter for that branch.
  const { data: parties } = useReport<{ data: Named[] }>('parties', f, { kind })
  const { data, error } = useReport<{ closing: string }>('ledger', f, { kind, id, from: f.to }, id > 0)
  const party = parties?.data.find((p) => p.id === id)
  const net = Number(data?.closing ?? 0)
  const day = f.to.split('-').reverse().join('/')
  const branch = f.branches.find((b) => b.id === f.branch)?.name
  const letter = party && data && (
    <div className="print-a4 bg-white text-[13px] leading-relaxed text-black">
      {(['en', 'ar'] as const).map((l) => {
        const w = words[l]
        const own = (x: { name: string; name_ar?: string | null }) => (l === 'ar' && x.name_ar) || x.name
        return (
          <section key={l} dir={l === 'ar' ? 'rtl' : 'ltr'} className="break-inside-avoid border-b border-slate-400 py-5 first:pt-0 last:border-0">
            <div className="flex justify-between gap-6"><div><p className="text-lg font-bold"><bdi>{own(company)}</bdi></p>{branch && <p><bdi>{branch}</bdi></p>}</div><div className="text-end"><p className="text-lg font-bold">{w.title}</p><p>{w.date}: <bdi dir="ltr">{day}</bdi></p></div></div>
            <p className="mt-3">{w.to}: <b><bdi>{own(party)}</bdi></b></p>
            <p className="mt-3">{w.dear}</p>
            <p>{(net > 0 ? w.owes : net < 0 ? w.owed : w.none).replace('{date}', day)}</p>
            {net !== 0 && <p className="my-2 text-xl font-bold"><bdi dir="ltr">{company.currency} {amount(company.currency, data.closing.replace('-', ''))}</bdi></p>}
            <p>{w.ask}</p>
            <div className="mt-4 grid grid-cols-2 gap-10">
              <div><p>☐ {w.agree}</p><p>☐ {w.differ}: ____________</p><p className="mt-10 border-t border-black pt-1">{w.signed}</p></div>
              <div className="flex flex-col justify-end"><p className="border-t border-black pt-1">{w.us} <bdi>{own(company)}</bdi></p></div>
            </div>
          </section>
        )
      })}
    </div>
  )
  return (
    <>
      <PageHeader title="Balance Confirmation" subtitle="A letter that asks a customer or vendor to confirm what is owed" />
      <div className="mb-5 flex flex-wrap items-end gap-3">
        <Choice label="Letter to" options={{ customer: 'Customer', vendor: 'Vendor' }} value={kind} onChange={(v) => f.set({ kind: v, id: 0 })} />
        <div className="w-64"><PartyPicker key={kind} label={kind === 'customer' ? 'Customer' : 'Vendor'} parties={parties?.data} value={id} onChange={(v) => f.set({ id: v })} /></div>
        <Field label="On">{(x) => <Input id={x} type="date" className="w-40!" value={f.to} onChange={(e) => e.target.value && f.set({ to: e.target.value, ...(e.target.value < f.from && { from: e.target.value }) })} />}</Field>
        {letter && <div className="ms-auto"><PrintAction>{letter}</PrintAction></div>}
      </div>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {letter ? <div className="mx-auto max-w-3xl rounded-lg border border-slate-200 p-8">{letter}</div> : <p className="rounded-lg border border-dashed border-slate-300 px-6 py-12 text-center text-sm text-slate-500">{t('Choose a customer or vendor.')}</p>}
    </>
  )
}
