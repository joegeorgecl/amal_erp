import { useQuery } from '@tanstack/react-query'
import { Download } from 'lucide-react'
import type { ReactNode } from 'react'
import { useSearchParams } from 'react-router'
import { PrintAction, useOpen } from '../../components/DocPage'
import { Button, ErrorNote, Field, Input, PageHeader, Select } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { PartyPicker, useName, type Named } from './accounting'
import { useBranches, useCompany, useMe } from './data'
import { today } from './documents'

/** One description of a report serves the screen, the printed page and the Excel file. Figures are the last columns. */
export type Column = { header: string; kind?: 'money' | 'number' | 'date' }
export type Line = { id: string | number; cells: (string | number | null | undefined)[]; style?: 'head' | 'total' | 'grand'; to?: string }
type Sheet = { columns: Column[]; lines: Line[]; note?: string }

const iso = (d: Date) => d.toLocaleDateString('en-CA')
/** The financial year may start in another month than January. */
function periods(startMonth: number) {
  const now = new Date()
  const [y, m] = [now.getFullYear(), now.getMonth()]
  const year = m + 1 >= startMonth ? y : y - 1
  const quarter = Math.floor(m / 3) * 3
  return {
    today: ['Today', today(), today()], month: ['This month', iso(new Date(y, m, 1)), today()], lastMonth: ['Last month', iso(new Date(y, m - 1, 1)), iso(new Date(y, m, 0))],
    quarter: ['This quarter', iso(new Date(y, quarter, 1)), today()], lastQuarter: ['Last quarter', iso(new Date(y, quarter - 3, 1)), iso(new Date(y, quarter, 0))],
    year: ['This year', iso(new Date(year, startMonth - 1, 1)), today()], lastYear: ['Last year', iso(new Date(year - 1, startMonth - 1, 1)), iso(new Date(year, startMonth - 1, 0))],
  } as const
}

/** Period and branch, kept in the address so a report can be linked and reloaded. */
export function useFilters(start: 'today' | 'month' | 'year' | 'quarter' = 'month') {
  const { company, canHere } = useCompany()
  const { data } = useBranches()
  const [params, setParams] = useSearchParams()
  const ranges = periods((company as { financial_year_start_month?: number }).financial_year_start_month ?? 1)
  const whole = canHere('reports.company.view')
  const branches = data?.filter((b) => b.company_id === company.id) ?? []
  const set = (patch: Record<string, string | number>) => setParams((p) => { for (const [k, v] of Object.entries(patch)) { if (v === '' || v === 0) p.delete(k); else p.set(k, String(v)) } return p }, { replace: true })
  const [from, to] = [params.get('from') || ranges[start][1], params.get('to') || ranges[start][2]]
  const branch = Number(params.get('branch')) || (whole ? 0 : branches[0]?.id ?? 0)
  return { params, set, ranges, whole, branches, from, to, branch, ready: whole || !!branch, query: { company_id: company.id, branch_id: branch || undefined, from, to } }
}
export type Filters = ReturnType<typeof useFilters>

export function useReport<T>(path: string, f: Filters, more: Record<string, unknown> = {}, enabled = true) {
  const params = { ...f.query, ...more }
  return useQuery({ queryKey: ['report', path, params], enabled: f.ready && enabled, queryFn: async () => (await api.get<T>(`reports/${path}`, { params })).data })
}

const text = (v: Line['cells'][number], c: Column, currency: string) =>
  v === null || v === undefined || v === '' ? '' : c.kind === 'money' ? amount(currency, v) : c.kind === 'number' ? Number(v).toLocaleString('en') : c.kind === 'date' ? String(v).slice(0, 10).split('-').reverse().join('/') : String(v)

function download(name: string, sheet: Sheet, t: (s: string) => string) {
  // A text that begins like a formula must not run when the file is opened in Excel.
  const cell = (v: Line['cells'][number], c: Column) => { const s = v === null || v === undefined ? '' : String(v); return `"${(c.kind !== 'money' && c.kind !== 'number' && /^[=+\-@\t\r]/.test(s) ? `'${s}` : s).replaceAll('"', '""')}"` }
  const csv = [sheet.columns.map((c) => cell(t(c.header), {} as Column)), ...sheet.lines.map((l) => sheet.columns.map((c, i) => cell(l.cells[i], c)))].map((r) => r.join(',')).join('\r\n')
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob(['﻿', csv], { type: 'text/csv;charset=utf-8' }))
  link.download = `${name}.csv`
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 1000)
}

const styles = { head: 'bg-slate-50 font-semibold', total: 'border-t border-slate-300 font-semibold', grand: 'border-y-2 border-slate-400 bg-brand-soft/60 text-base font-bold' }

export function ReportPage({ title, subtitle, filters: f, period = 'range', empty = 'Nothing in this period.', extra, sheet, loading, error, heading, children }: { title: string; subtitle: string; filters: Filters; period?: 'range' | 'date' | 'none'; empty?: string; extra?: ReactNode; sheet?: Sheet; loading: boolean; error: unknown; heading?: string; children?: ReactNode }) {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  const preset = Object.entries(f.ranges).find(([, r]) => r[1] === f.from && r[2] === f.to)?.[0] ?? ''
  const numeric = (c: Column) => c.kind === 'money' || c.kind === 'number'
  const branch = f.branches.find((b) => b.id === f.branch)?.name
  const span = period === 'none' ? today() : period === 'date' ? f.to : `${f.from}_${f.to}`
  return (
    <>
      <PageHeader title={title} subtitle={subtitle} />
      <div className="mb-5 flex flex-wrap items-end gap-3">
        {extra}
        {period === 'range' && <>
          <Field label="Period">{(id) => <Select id={id} className="w-36!" value={preset} onChange={(e) => { const r = f.ranges[e.target.value as keyof typeof f.ranges]; if (r) f.set({ from: r[1], to: r[2] }) }}><option value="">{t('Own dates')}</option>{Object.entries(f.ranges).map(([k, r]) => <option key={k} value={k}>{t(r[0])}</option>)}</Select>}</Field>
          <Field label="From">{(id) => <Input id={id} type="date" className="w-40!" max={f.to} value={f.from} onChange={(e) => e.target.value && f.set({ from: e.target.value })} />}</Field>
        </>}
        {period !== 'none' && <Field label={period === 'date' ? 'On' : 'To'}>{(id) => <Input id={id} type="date" className="w-40!" value={f.to} onChange={(e) => e.target.value && f.set({ to: e.target.value, ...(e.target.value < f.from && { from: e.target.value }) })} />}</Field>}
        {(f.branches.length > 1 || !f.whole) && <Field label="Branch">{(id) => <Select id={id} className="w-44!" value={f.branch} onChange={(e) => f.set({ branch: e.target.value })}>{f.whole && <option value={0}>{t('All branches')}</option>}{f.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}</Field>}
        {sheet && <div className="ms-auto flex gap-2">
          {can('reports.export') && <Button onClick={() => download(`${title} ${span}`, sheet, t)}><Download size={16} /> Excel</Button>}
          <PrintAction><PrintReport title={title} heading={heading} sheet={sheet} facts={[period === 'range' ? `${text(f.from, { header: '', kind: 'date' }, '')} – ${text(f.to, { header: '', kind: 'date' }, '')}` : text(period === 'date' ? f.to : today(), { header: '', kind: 'date' }, ''), branch]} /></PrintAction>
        </div>}
      </div>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {children}
      {sheet && (
        <div className="overflow-x-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500"><tr>{sheet.columns.map((c) => <th key={c.header} scope="col" className={`px-4 py-3 font-semibold whitespace-nowrap ${numeric(c) ? 'text-end' : 'text-start'}`}>{t(c.header)}</th>)}</tr></thead>
            <tbody>
              {sheet.lines.map((l) => (
                <tr key={l.id} className={`border-t border-slate-200 ${l.style ? styles[l.style] : ''} ${l.to ? 'cursor-pointer hover:bg-brand-soft/60' : ''}`} onClick={l.to ? () => open(l.to!) : undefined}>
                  {sheet.columns.map((c, i) => {
                    const shown = text(l.cells[i], c, company.currency)
                    return <td key={c.header} className={`px-4 py-2.5 ${numeric(c) ? 'text-end whitespace-nowrap tabular-nums' : c.header === 'Number' ? 'whitespace-nowrap' : ''} ${numeric(c) && Number(l.cells[i]) < 0 ? 'text-red-600' : ''}`}>{numeric(c) || c.kind === 'date' ? <span dir="ltr">{shown}</span> : l.to && i === 0 ? <button type="button" className="text-start text-brand hover:underline"><bdi>{shown}</bdi></button> : <bdi>{shown}</bdi>}</td>
                  })}
                </tr>
              ))}
              {!sheet.lines.length && <tr><td colSpan={sheet.columns.length} className="px-4 py-10 text-center text-slate-500">{t(empty)}</td></tr>}
            </tbody>
          </table>
        </div>
      )}
      {loading && <p className="py-10 text-center text-sm text-slate-500">{t('Loading…')}</p>}
      {sheet?.note && <p className="mt-3 text-sm text-slate-500">{t(sheet.note)}</p>}
    </>
  )
}

function PrintReport({ title, heading, sheet, facts }: { title: string; heading?: string; sheet: Sheet; facts: (string | undefined)[] }) {
  const { t, lang } = useI18n()
  const { company } = useCompany()
  const numeric = (c: Column) => c.kind === 'money' || c.kind === 'number'
  return (
    <div dir={lang === 'ar' ? 'rtl' : 'ltr'} className="print-a4 bg-white text-[11px] leading-normal text-black">
      <header className="mb-4 flex items-start justify-between gap-6 border-b-2 border-black pb-3">
        <div><p className="text-lg font-bold">{(lang === 'ar' && company.name_ar) || company.name}</p>{company.vat_number && <p>{t('VAT number')}: {company.vat_number}</p>}</div>
        <div className="text-end"><p className="text-lg font-bold">{t(title)}</p>{heading && <p className="font-semibold">{heading}</p>}{facts.filter(Boolean).map((x) => <p key={x}><bdi>{x}</bdi></p>)}<p>{company.currency}</p></div>
      </header>
      <table className="w-full border-collapse">
        <thead><tr className="border-y border-black bg-slate-100">{sheet.columns.map((c) => <th key={c.header} className={`p-1.5 ${numeric(c) ? 'text-end' : 'text-start'}`}>{t(c.header)}</th>)}</tr></thead>
        <tbody>{sheet.lines.map((l) => <tr key={l.id} className={`break-inside-avoid border-b border-slate-300 ${l.style ? 'font-bold' : ''} ${l.style === 'grand' ? 'border-y-2 border-black' : ''}`}>{sheet.columns.map((c, i) => <td key={c.header} className={`p-1.5 ${numeric(c) ? 'text-end whitespace-nowrap tabular-nums' : ''}`}><bdi dir={numeric(c) ? 'ltr' : undefined}>{text(l.cells[i], c, company.currency)}</bdi></td>)}</tr>)}</tbody>
      </table>
      {sheet.note && <p className="mt-3">{t(sheet.note)}</p>}
    </div>
  )
}

type AccountRow = { id: number | string; code: string; name: string; name_ar: string | null; amount: string }
const ledgerLink = (kind: string, id: number | string, f: Filters, from = f.from) => `/reports/ledger?kind=${kind}&id=${id}&from=${from}&to=${f.to}${f.branch ? `&branch=${f.branch}` : ''}`

/** A heading, the accounts under it, and their total. */
function useSection(f: Filters, from?: string) {
  const { t } = useI18n()
  const name = useName()
  return (title: string, rows: AccountRow[], total: string, totalTitle: string): Line[] => [
    { id: `h-${title}`, cells: [t(title)], style: 'head' },
    ...rows.map((r): Line => ({ id: r.id, cells: [r.code ? `${r.code} · ${name(r)}` : name(r), r.amount], to: typeof r.id === 'number' ? ledgerLink('account', r.id, f, from) : undefined })),
    { id: `t-${title}`, cells: [t(totalTitle), total], style: 'total' },
  ]
}

export function ProfitLoss() {
  const { t } = useI18n()
  const f = useFilters()
  const section = useSection(f)
  const { data: d, isLoading, error } = useReport<{ income: AccountRow[]; cost: AccountRow[]; expense: AccountRow[]; totals: Record<'income' | 'cost' | 'gross' | 'expense' | 'net', string> }>('profit-loss', f)
  return <ReportPage title="Profit and Loss" subtitle="What you earned and what it cost" filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Account' }, { header: 'Amount', kind: 'money' }], lines: [
      ...section('Income', d.income, d.totals.income, 'Total income'), ...section('Cost of goods sold', d.cost, d.totals.cost, 'Total cost'), { id: 'gross', cells: [t('Gross profit'), d.totals.gross], style: 'grand' },
      ...section('Expenses', d.expense, d.totals.expense, 'Total expenses'), { id: 'net', cells: [t(Number(d.totals.net) < 0 ? 'Net loss' : 'Net profit'), d.totals.net], style: 'grand' },
    ] }} />
}

export function BalanceSheet() {
  const { t } = useI18n()
  const f = useFilters('year')
  const { data: d, isLoading, error } = useReport<{ asset: AccountRow[]; liability: AccountRow[]; equity: AccountRow[]; year_start: string; totals: Record<'asset' | 'liability' | 'equity' | 'liability_equity', string> }>('balance-sheet', f)
  const section = useSection(f, d?.year_start)
  return <ReportPage title="Balance Sheet" subtitle="What the business owns and owes on one day" period="date" filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Account' }, { header: 'Amount', kind: 'money' }], lines: [
      ...section('Assets', d.asset, d.totals.asset, 'Total assets'), ...section('Liabilities', d.liability, d.totals.liability, 'Total liabilities'), ...section('Equity', d.equity, d.totals.equity, 'Total equity'),
      { id: 'both', cells: [t('Liabilities and equity'), d.totals.liability_equity], style: 'grand' },
    ] }} />
}

export function TrialBalance() {
  const { t } = useI18n()
  const name = useName()
  const f = useFilters('year')
  type Row = Named & { opening: string; debit: string; credit: string; closing: string }
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: Record<string, string> }>('trial-balance', f)
  const two = (v: string) => (Number(v) > 0 ? [v, null] : Number(v) < 0 ? [null, v.replace('-', '')] : [null, null])
  return <ReportPage title="Trial Balance" subtitle="All accounts. Total debit and total credit must be the same." filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Account' }, ...['Opening debit', 'Opening credit', 'Debit', 'Credit', 'Closing debit', 'Closing credit'].map((header) => ({ header, kind: 'money' as const }))],
    lines: [...d.rows.map((r): Line => ({ id: r.id, cells: [`${r.code} · ${name(r)}`, ...two(r.opening), r.debit, r.credit, ...two(r.closing)], to: ledgerLink('account', r.id, f) })),
      ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), d.totals.opening_debit, d.totals.opening_credit, d.totals.debit, d.totals.credit, d.totals.closing_debit, d.totals.closing_credit], style: 'grand' } as Line] : [])],
  }} />
}

type Kind = 'account' | 'customer' | 'vendor'
const kindNames = { account: 'Account', customer: 'Customer', vendor: 'Vendor' }
export function Ledger() {
  const { t } = useI18n()
  const name = useName()
  const { canHere } = useCompany()
  const f = useFilters('year')
  const kind = (f.params.get('kind') ?? 'customer') as Kind
  const id = Number(f.params.get('id'))
  const { data: parties } = useReport<{ data: (Named & { type?: string })[] }>('parties', f, { kind })
  type Row = { id: number; entry_id: number; number: string; entry_date: string; description: string; note: string | null; debit: string; credit: string; balance: string; party: string | null }
  const { data: d, isLoading, error } = useReport<{ opening: string; closing: string; debit: string; credit: string; rows: Row[]; complete: boolean }>('ledger', f, { kind, id }, id > 0)
  const chosen = parties?.data.find((p) => p.id === id)
  // Shown the usual way round: what you owe a vendor, and income, are positive.
  const flip = kind === 'vendor' || ['liability', 'equity', 'income'].includes(chosen?.type ?? '')
  const sign = (v: string) => (flip && Number(v) ? (v.startsWith('-') ? v.slice(1) : `-${v}`) : v)
  const details = (r: Row) => [r.description, r.note, kind === 'account' ? r.party : null].filter(Boolean).join(' · ')
  return <ReportPage title="Account Statement" subtitle="Every movement of one customer, vendor or account" heading={chosen && name(chosen)} filters={f} loading={isLoading} error={error}
    extra={<>
      <Field label="Statement of">{(x) => <Select id={x} className="w-36!" value={kind} onChange={(e) => f.set({ kind: e.target.value, id: 0 })}>{Object.entries(kindNames).map(([k, v]) => <option key={k} value={k}>{t(v)}</option>)}</Select>}</Field>
      <div className="w-64"><PartyPicker key={kind} label={kindNames[kind]} parties={parties?.data} value={id} onChange={(v) => f.set({ id: v })} /></div>
    </>}
    sheet={d && {
      columns: [{ header: 'Date', kind: 'date' }, { header: 'Entry' }, { header: 'Description' }, ...['Debit', 'Credit', 'Balance'].map((header) => ({ header, kind: 'money' as const }))],
      lines: [
        { id: 'opening', cells: [null, null, t('Opening balance'), null, null, sign(d.opening)], style: 'head' },
        ...d.rows.map((r): Line => ({ id: r.id, cells: [r.entry_date, r.number, details(r), Number(r.debit) ? r.debit : null, Number(r.credit) ? r.credit : null, sign(r.balance)], to: canHere('accounting.view') ? `/journal/${r.entry_id}` : undefined })),
        { id: 'closing', cells: [null, null, t('Closing balance'), d.debit, d.credit, sign(d.closing)], style: 'grand' },
      ], note: d.complete ? undefined : 'Only the first 2000 movements are shown. Choose a shorter period.',
    }}>
    {!id && <p className="rounded-lg border border-dashed border-slate-300 px-6 py-12 text-center text-sm text-slate-500">{t('Choose a customer, vendor or account.')}</p>}
  </ReportPage>
}

export function OpenInvoices({ kind }: { kind: 'customer' | 'vendor' }) {
  const { t } = useI18n()
  const name = useName()
  const f = useFilters('year')
  type Row = Named & { mobile: string | null } & Record<'d0' | 'd30' | 'd60' | 'd90' | 'older' | 'unused' | 'balance', string>
  const { data: d, isLoading, error } = useReport<{ rows: Row[]; totals: Omit<Row, 'id'> }>('open-invoices', f, { kind })
  const figures = (r: Omit<Row, 'id'>) => [r.d0, r.d30, r.d60, r.d90, r.older, Number(r.unused) ? (r.unused.startsWith('-') ? r.unused.slice(1) : `-${r.unused}`) : r.unused, r.balance]
  return <ReportPage title={kind === 'customer' ? 'Who Owes You' : 'Whom You Owe'} subtitle={kind === 'customer' ? 'Unpaid invoices of customers, by how many days they are late' : 'Unpaid invoices of vendors, by how many days they are late'} period="none" filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: kindNames[kind] }, { header: 'Mobile' }, ...['Not late', '1–30 days', '31–60 days', '61–90 days', 'Over 90 days', 'Without invoice', 'Balance'].map((header) => ({ header, kind: 'money' as const }))],
    lines: [...d.rows.map((r): Line => ({ id: r.id, cells: [name(r), r.mobile, ...figures(r)], to: ledgerLink(kind, r.id, f) })), ...(d.rows.length ? [{ id: 'total', cells: [t('Total'), null, ...figures(d.totals)], style: 'grand' } as Line] : [])],
    note: '"Without invoice" is money paid in advance (minus) or an amount entered by hand.',
  }} />
}

export const taxCategories: Record<string, string> = { S: 'Standard rate', Z: 'Zero rated', E: 'Exempt', O: 'Outside VAT' }
export function VatReport() {
  const { t } = useI18n()
  const f = useFilters('quarter')
  type Row = { id: string; kind: string; rate: string; category: string; net: string; tax: string }
  const { data: d, isLoading, error } = useReport<{ output: Row[]; input: Row[]; totals: Record<'output' | 'input' | 'due' | 'manual', string> }>('vat', f)
  const names: Record<string, string> = { sales: 'Sales', returns: 'Returns', purchases: 'Purchases', expenses: 'Expenses' }
  const rows = (list: Row[], side: string) => list.map((r): Line => ({ id: side + r.id, cells: [[t(names[r.kind]), r.category ? t(taxCategories[r.category]) : null, `${plain(r.rate)}%`].filter(Boolean).join(' · '), r.net, r.tax] }))
  return <ReportPage title="VAT Report" subtitle="The figures for your VAT return" filters={f} loading={isLoading} error={error} sheet={d && {
    columns: [{ header: 'Description' }, { header: 'Before tax', kind: 'money' }, { header: 'VAT', kind: 'money' }], lines: [
      { id: 'h1', cells: [t('VAT on what you sold')], style: 'head' }, ...rows(d.output, 'o'), { id: 't1', cells: [t('Total'), null, d.totals.output], style: 'total' },
      { id: 'h2', cells: [t('VAT on what you bought')], style: 'head' }, ...rows(d.input, 'i'), { id: 't2', cells: [t('Total'), null, d.totals.input], style: 'total' },
      { id: 'due', cells: [t(Number(d.totals.due) < 0 ? 'VAT to get back' : 'VAT to pay'), null, d.totals.due.replace('-', '')], style: 'grand' },
      ...(Number(d.totals.manual) ? [{ id: 'manual', cells: [t('Not included: changes to the VAT accounts made by hand'), null, d.totals.manual] } as Line] : []),
    ] }} />
}

const salesBy = { day: 'Day', product: 'Product', category: 'Category', customer: 'Customer', user: 'Cashier or seller', branch: 'Branch' }
export function SalesReport() {
  const { t } = useI18n()
  const name = useName()
  const f = useFilters()
  const by = (f.params.get('by') ?? 'day') as keyof typeof salesBy
  type Row = Record<'bills' | 'quantity' | 'net' | 'tax' | 'total' | 'cost' | 'profit', string>
  const { data: d, isLoading, error } = useReport<{ rows: (Row & { id: string; name: string | null; name_ar: string | null })[]; totals: Row }>('sales', f, { by })
  const figures = (r: Row) => [r.bills, r.quantity, r.net, r.tax, r.total, r.cost, r.profit]
  return <ReportPage title="Sales Report" subtitle="What you sold, less returns, and the profit on it" filters={f} loading={isLoading} error={error}
    extra={<Field label="Show by">{(id) => <Select id={id} className="w-40!" value={by} onChange={(e) => f.set({ by: e.target.value })}>{Object.entries(salesBy).map(([k, v]) => <option key={k} value={k}>{t(v)}</option>)}</Select>}</Field>}
    sheet={d && {
      columns: [{ header: salesBy[by], kind: by === 'day' ? 'date' : undefined }, { header: 'Bills', kind: 'number' }, { header: 'Quantity', kind: 'number' }, ...['Before tax', 'Tax', 'Total', 'Cost', 'Profit'].map((header) => ({ header, kind: 'money' as const }))],
      lines: [...d.rows.map((r): Line => ({ id: r.id ?? 'none', cells: [r.name ? name({ name: r.name, name_ar: r.name_ar }) : t('Rounding'), ...figures(r)] })), ...(d.rows.length ? [{ id: 'total', cells: [by === 'day' ? null : t('Total'), ...figures(d.totals)], style: 'grand' } as Line] : [])],
    }} />
}
