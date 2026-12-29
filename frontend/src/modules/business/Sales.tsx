import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useOpen } from '../../components/DocPage'
import { FormSheet, type Values } from '../../components/FormSheet'
import { Badge, Button, PageHeader, Pager, SearchBox, Select, Sheet, Table, type Column } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Paginated } from '../../lib/types'
import { methodNames, type Method } from '../pos/types'
import { useBranches, useCompany, useMe } from './data'
import { BatchList, type Batch } from './Expiry'

export const when = (v: string) => <span dir="ltr">{new Date(v).toLocaleString('en-GB', { dateStyle: 'short', timeStyle: 'short' })}</span>

/** A searchable list of finished records. */
export function Records<T extends { id: number | string }>({ path, title, subtitle, columns, params, tools, summary, searchable = true, action, onAction }: { path: string; summary?: (search: string) => React.ReactNode; title: string; subtitle: string; action?: string; onAction?: () => void; columns: Column<T>[]; params: Record<string, unknown>; tools?: React.ReactNode; searchable?: boolean }) {
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useQuery({ queryKey: ['records', path, params, search, page], placeholderData: keepPreviousData, queryFn: async () => (await api.get<Paginated<T>>(path, { params: { ...params, search, page } })).data })
  return (
    <>
      <PageHeader title={title} subtitle={subtitle} action={action} onAction={onAction} />
      {summary?.(search)}
      <div className="mb-4 flex flex-wrap items-center justify-between gap-4"><div>{tools}</div>{searchable && <SearchBox value={search} onChange={(v) => { setSearch(v); setPage(1) }} />}</div>
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={columns} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </>
  )
}

type ReturnRow = { id: number; number: string; sale_number: string; returned_at: string; total: string; reason: string; customer: string; branch: string; user: string; methods: Method[] }
/** Goods that came back, or credit notes, which only lower the price. */
export function SalesReturns({ kind }: { kind: 'return' | 'note' }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const open = useOpen()
  const { can } = useMe()
  const note = kind === 'note'
  const base = note ? '/credit-notes' : '/sales-returns'
  return (
    <Records<ReturnRow> path="sale-returns" title={note ? 'Credit Notes' : 'Sales Returns'} subtitle={note ? 'Invoices you made cheaper afterwards, without goods coming back' : 'Goods customers brought back'} params={{ company_id: company.id, kind }}
      action={!can('sales.return') || (note && !can('sales.discount.override')) ? undefined : note ? 'New Credit Note' : 'New Sales Return'} onAction={() => open(`${base}/new`)} columns={[
      { header: 'Number', cell: (r) => <><p className="font-mono">{r.number}</p><p className="text-xs text-slate-500">{r.sale_number}</p></> },
      { header: 'Date', cell: (r) => when(r.returned_at) },
      { header: 'Customer', cell: (r) => <><p>{r.customer}</p><p className="text-xs text-slate-500">{r.branch} · {r.user}</p></> },
      { header: 'Reason', cell: (r) => r.reason },
      { header: 'Refund by', cell: (r) => r.methods.map((m) => t(methodNames[m])).join(' + ') },
      { header: 'Total', cell: (r) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, r.total)}</span> },
      { header: '', cell: (r) => <Button variant="ghost" onClick={() => open(`${base}/${r.id}`)}>{t('Open')}</Button> },
    ]} />
  )
}

type ShiftRow = { id: number; user: string; branch: string; opened_at: string; closed_at: string | null; opening_cash: string; expected_cash: string; counted_cash: string | null; note: string | null; can_close: boolean }
export function Shifts() {
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [closing, setClosing] = useState<ShiftRow | null>(null)
  const cash = (v: string | number | null) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, v)}</span>
  return (
    <>
      <Records<ShiftRow> path="shifts" title="Shifts" subtitle="Cash counted by each cashier" searchable={false} params={{ company_id: company.id }} columns={[
        { header: 'Cashier', cell: (s) => <><p className="font-medium">{s.user}</p><p className="text-xs text-slate-500">{s.branch}</p></> },
        { header: 'Opened', cell: (s) => when(s.opened_at) },
        { header: 'Closed', cell: (s) => (s.closed_at ? when(s.closed_at) : <Badge tone="green">{t('Open now')}</Badge>) },
        { header: 'Cash expected', cell: (s) => cash(s.expected_cash) },
        { header: 'Cash counted', cell: (s) => cash(s.counted_cash) },
        { header: 'Difference', cell: (s) => { const d = s.counted_cash === null ? null : Number(s.counted_cash) - Number(s.expected_cash); return <span className={d ? 'font-semibold text-red-600' : ''}>{cash(d)}</span> } },
        { header: '', cell: (s) => s.can_close && <Button variant="ghost" onClick={() => setClosing(s)}>{t('Close shift')}</Button> },
      ]} />
      {closing && <FormSheet title="Close shift" description={`${closing.user} · ${closing.branch}`} submitLabel="Close shift" initial={{}} onClose={() => setClosing(null)}
        fields={[{ name: 'counted_cash', label: 'Cash counted', type: 'number', required: true }, { name: 'note', label: 'Note' }]}
        onSubmit={async (v) => { await api.post(`shifts/${closing.id}/close`, v); await client.invalidateQueries() }} />}
    </>
  )
}

type StockRow = { id: number; sku: string; name: string; name_ar: string | null; unit: string; quantity: number; value: string; cost_price: string; reorder_level: string | null; max_stock: string | null; tracks_expiry: boolean; tracks_serials: boolean }
export const movementNames: Record<string, string> = {
  opening: 'Opening stock', count: 'Stock count', damage: 'Damaged or lost', sale: 'Sale', return: 'Sales return', purchase: 'Purchase', purchase_return: 'Purchase return', receipt: 'Goods received',
  return_damaged: 'Returned damaged', transfer_missing: 'Missing on arrival', receipt_cancelled: 'Receipt cancelled', transfer_out: 'Sent to branch', transfer_in: 'Came from branch', transfer_cancelled: 'Transfer cancelled', delivery: 'Sent to customer', delivery_cancelled: 'Delivery cancelled', revaluation: 'Price correction',
}
type Movement = { batches: Batch[]; id: number; type: string; quantity: number; balance: number; value: string; note: string | null; number: string | null; user: string | null; created_at: string }
function History({ product, branch, onClose }: { product: StockRow; branch: { id: number; name: string }; onClose: () => void }) {
  const { t } = useI18n()
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useQuery({ queryKey: ['records', 'movements', branch.id, product.id, page], placeholderData: keepPreviousData, queryFn: async () => (await api.get<Paginated<Movement>>(`stock/${product.id}/movements`, { params: { branch_id: branch.id, page } })).data })
  return (
    <Sheet open wide onClose={onClose} title={product.name} description={branch.name}>
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Date', cell: (m) => when(m.created_at) },
        { header: 'Movement', cell: (m) => <><p>{t(movementNames[m.type] ?? m.type)}</p><p className="font-mono text-xs text-slate-500">{m.number}</p>{m.note && <p className="text-xs text-slate-500">{m.note}</p>}<BatchList batches={m.batches} /></> },
        { header: 'Quantity', cell: (m) => <span dir="ltr" className={m.quantity < 0 ? 'text-red-600' : m.quantity > 0 ? 'text-green-700' : ''}>{m.quantity > 0 ? '+' : ''}{m.quantity}</span> },
        { header: 'Balance', cell: (m) => <span className="font-semibold">{m.balance}</span> },
        { header: 'By', cell: (m) => m.user ?? '–' },
      ]} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </Sheet>
  )
}

export function Stock() {
  const { t } = useI18n()
  const { me } = useMe()
  const { company } = useCompany()
  const client = useQueryClient()
  const { data: all } = useBranches()
  const branches = all?.filter((b) => b.company_id === company.id && b.is_active) ?? []
  const [chosen, setChosen] = useState(0)
  const [show, setShow] = useState('')
  const [editing, setEditing] = useState<StockRow | null>(null)
  const [history, setHistory] = useState<StockRow | null>(null)
  const open = useOpen()
  const every = chosen === -1
  const branch = branches.find((b) => b.id === chosen) ?? branches[0]
  if (!branch) return <PageHeader title="Stock" subtitle="What each branch has on its shelves" />
  const save = async (v: Values) => { await api.post('stock/adjust', { ...v, branch_id: branch.id, product_id: editing!.id }); await client.invalidateQueries() }
  return (
    <>
      <Records<StockRow> key={`${every ? 'all' : branch.id}-${show}`} path="stock" title="Stock" subtitle="What each branch has on its shelves" params={{ ...(every ? { company_id: company.id } : { branch_id: branch.id }), [show || 'low']: show ? 1 : 0 }}
        tools={<div className="flex items-center gap-4">
          <Select aria-label={t('Branch')} value={every ? -1 : branch.id} onChange={(e) => { setChosen(Number(e.target.value)); if (e.target.value === '-1' && show === 'over') setShow('') }} className="w-56!">{branches.length > 1 && <option value={-1}>{t('All branches')}</option>}{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>
          <Select aria-label={t('Status')} value={show} onChange={(e) => setShow(e.target.value)} className="w-52!"><option value="">{t('All products')}</option><option value="low">{t('Low stock only')}</option>{!every && <option value="over">{t('Above the maximum')}</option>}</Select>
        </div>}
        columns={[
          { header: 'SKU', cell: (r) => <span className="font-mono">{r.sku}</span> },
          { header: 'Name', cell: (r) => <><p className="font-medium">{r.name}</p>{r.name_ar && <p className="text-xs text-slate-500"><bdi>{r.name_ar}</bdi></p>}</> },
          { header: 'Quantity', cell: (r) => <span className="font-semibold">{r.quantity} <span className="font-normal text-slate-500">{r.unit}</span></span> },
          { header: 'Value at cost', cell: (r) => <span dir="ltr">{money(company.currency, r.value)}</span> },
          { header: 'Status', cell: (r) => r.quantity <= 0 ? <Badge tone="red">{t('Out of stock')}</Badge> : r.quantity <= Number(r.reorder_level ?? 0) ? <Badge tone="amber">{t('Low')}</Badge> : !every && r.max_stock !== null && r.quantity > Number(r.max_stock) ? <Badge tone="violet">{t('Above the maximum')}</Badge> : <Badge tone="green">{t('In stock')}</Badge> },
          ...(every ? [] : [{ header: '', cell: (r: StockRow) => <div className="flex justify-end"><Button variant="ghost" onClick={() => setHistory(r)}>{t('History')}</Button>{me.permissions.includes('inventory.adjust') && <Button variant="ghost" onClick={() => (r.tracks_serials ? open('/adjustments/new') : setEditing(r))}>{t('Set quantity')}</Button>}</div> }]),
        ]} />
      {history && <History product={history} branch={branch} onClose={() => setHistory(null)} />}
      {editing && <FormSheet title="Set quantity" description={`${editing.name} · ${branch.name} · ${editing.quantity} ${editing.unit}`} onSubmit={save} onClose={() => setEditing(null)}
        initial={{ type: editing.quantity > 0 ? 'count' : 'opening', quantity: null, unit_cost: editing.quantity > 0 ? null : plain(editing.cost_price) }}
        fields={[
          { name: 'type', label: 'Reason', type: 'select', required: true, options: [{ value: 'opening', label: t('Opening stock (first time)') }, { value: 'count', label: t('Stock count') }, { value: 'damage', label: t('Damaged or lost') }] },
          { name: 'quantity', label: 'Quantity now on the shelf', type: 'number', required: true, hint: editing.unit },
          { name: 'unit_cost', label: 'Cost price', type: 'number', hint: 'Per basic unit, for goods you are adding. Leave empty to keep the current average.', show: (v) => v.type !== 'damage' },
          { name: 'expiry_date', label: 'Expiry date', type: 'date', half: true, hint: t('Of the goods you are adding'), show: (v) => editing.tracks_expiry && v.type !== 'damage' && Number(v.quantity) > editing.quantity },
          { name: 'batch_number', label: 'Batch number', half: true, show: (v) => editing.tracks_expiry && v.type !== 'damage' && Number(v.quantity) > editing.quantity },
          { name: 'note', label: 'Note' },
        ]} />}
    </>
  )
}
