import { useQuery, useQueryClient } from '@tanstack/react-query'
import { CalendarClock, Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useOpen } from '../../components/DocPage'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, Input, Select } from '../../components/ui'
import { api } from '../../lib/api'
import { money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Paginated } from '../../lib/types'
import { scale, unscale } from '../pos/cart'
import { useBranches, useCompany } from './data'
import { date, today } from './documents'
import { Chips } from './ListTotals'
import { Records } from './Sales'

/** Goods of one product that expire on the same day, as typed on a document. */
export type BatchInput = { key: number; expiry_date: string; number: string; quantity: string }
/** The same, as the server tells it. */
export type Batch = { id: number; number: string; expiry_date: string; quantity: number }

let nextKey = 1
const empty = (quantity = ''): BatchInput => ({ key: nextKey++, expiry_date: '', number: '', quantity })
const first = [{ ...empty(), key: 0 }]
const entered = (rows: BatchInput[]) => rows.reduce((sum, b) => sum + scale(b.quantity, 3), 0n)

export const batchPayload = (rows?: BatchInput[]) => {
  const list = rows?.filter((b) => b.expiry_date) ?? []
  return list.length ? list.map((b) => ({ expiry_date: b.expiry_date, number: b.number || null, quantity: rows!.length > 1 ? b.quantity : null })) : undefined
}
/** Every row has a date, and together they are the whole quantity. */
export const batchesReady = (rows: BatchInput[] | undefined, total: string, required = true) => {
  if (!rows?.some((b) => b.expiry_date || b.number || b.quantity)) return !required
  return rows.every((b) => b.expiry_date) && (rows.length === 1 || (rows.every((b) => scale(b.quantity, 3) > 0n) && entered(rows) === scale(total, 3)))
}

/** Expiry date and batch number of one line. Goods with different dates are split over several rows. */
export function BatchFields({ name, value = first, total, onChange, past, required = true }: { name: string; value?: BatchInput[]; total: string; onChange: (rows: BatchInput[]) => void; past?: boolean; required?: boolean }) {
  const { t } = useI18n()
  const change = (key: number, patch: Partial<BatchInput>) => onChange(value.map((b) => (b.key === key ? { ...b, ...patch } : b)))
  const many = value.length > 1
  const missing = scale(total, 3) - entered(value)
  return (
    <div className="space-y-2">
      {value.map((b) => (
        <div key={b.key} className="flex flex-wrap items-center gap-2">
          <CalendarClock size={16} className="text-brand" />
          <label className="flex items-center gap-2 text-xs text-slate-600">{t('Expiry date')}{required && <span className="text-red-500">*</span>}
            <Input type="date" className="h-9! w-40!" required={required || many} min={past ? undefined : today()} aria-label={`${t('Expiry date')} ${name}`} value={b.expiry_date} onChange={(e) => change(b.key, { expiry_date: e.target.value })} /></label>
          <Input className="h-9! w-44!" maxLength={60} placeholder={t('Batch number (optional)')} aria-label={`${t('Batch number')} ${name}`} value={b.number} onChange={(e) => change(b.key, { number: e.target.value })} />
          {many && <Input type="number" min={0} step="any" required className="h-9! w-24!" placeholder={t('Quantity')} aria-label={`${t('Quantity with this date')} ${name}`} value={b.quantity} onChange={(e) => change(b.key, { quantity: e.target.value })} />}
          {many && <Button variant="ghost" className="px-2! text-red-600!" aria-label={t('Remove')} onClick={() => onChange(value.filter((x) => x.key !== b.key))}><Trash2 size={16} /></Button>}
        </div>
      ))}
      <div className="flex flex-wrap items-center gap-3">
        <button type="button" className="inline-flex items-center gap-1 text-xs font-semibold text-brand hover:underline" onClick={() => onChange([...value, empty(many && missing > 0n ? plain(unscale(missing, 3)) : '')])}><Plus size={14} /> {t('Some have another date')}</button>
        {many && missing !== 0n && <span className="text-xs text-red-600">{t(missing > 0n ? 'Still without a date' : 'Too many')}: {plain(unscale(missing < 0n ? -missing : missing, 3))}</span>}
      </div>
    </div>
  )
}

/** Which goods are damaged. Without a choice, expired and older ones go first. */
export function BatchSelect({ name, batches, value, onChange }: { name: string; batches: Batch[]; value: number; onChange: (id: number) => void }) {
  const { t } = useI18n()
  return (
    <label className="flex items-center gap-2 text-xs text-slate-600">{t('Expiry date')}
      <Select className="h-9! w-72!" aria-label={`${t('Expiry date')} ${name}`} value={value} onChange={(e) => onChange(Number(e.target.value))}>
        <option value={0}>{t('The oldest first')}</option>
        {batches.map((b) => <option key={b.id} value={b.id}>{b.expiry_date.split('-').reverse().join('/')}{b.number && ` · ${b.number}`} ({b.quantity})</option>)}
      </Select>
    </label>
  )
}

/** Small lines under a product, on a page or on paper. */
export function BatchList({ batches }: { batches?: Batch[] }) {
  const { t } = useI18n()
  return batches?.map((b) => <p key={b.id} className="text-xs text-slate-500">{t('Expires')} {date(b.expiry_date)}{b.number && <> · <bdi>{b.number}</bdi></>}{batches.length > 1 && <> · {b.quantity}</>}</p>)
}

type Sum = { count: number; value: string }
type Summary = Record<'expired' | 'soon' | 'undated', Sum>
type Row = { id: string; branch_id: number; product_id: number; batch_id: number | null; number: string | null; expiry_date: string | null; quantity: number; value: string; name: string; name_ar: string | null; sku: string; branch: string; unit: string; days: number | null; can_adjust: boolean }

function DaysBadge({ days }: { days: number | null }) {
  const { t } = useI18n()
  if (days === null) return <Badge tone="slate">{t('No date yet')}</Badge>
  if (days < 0) return <Badge tone="red">{t('Expired')}</Badge>
  return <Badge tone={days <= 30 ? 'amber' : 'green'}>{days === 0 ? t('Last day') : `${days} ${t(days === 1 ? 'day left' : 'days left')}`}</Badge>
}

export const useSummary = (params: Record<string, number>) => useQuery({ queryKey: ['records', 'stock/expiry', 'summary', params], queryFn: async () => (await api.get<Paginated<Row> & { summary: Summary }>('stock/expiry', { params })).data.summary }).data

/** On the dashboard, only when something needs attention. */
export function ExpiryWarning() {
  const { t } = useI18n()
  const open = useOpen()
  const { company } = useCompany()
  const summary = useSummary({ company_id: company.id })
  if (!summary || (!summary.expired.count && !summary.soon.count)) return null
  const bad = summary.expired.count > 0
  return (
    <div role="status" className={`mb-5 flex flex-wrap items-center gap-3 rounded-xl border px-4 py-3 text-sm ${bad ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-800'}`}>
      <CalendarClock size={18} />
      {bad && <span className="font-semibold">{t('Expired goods in stock')}: {summary.expired.count}</span>}
      {summary.soon.count > 0 && <span>{t('Expire within 30 days')}: {summary.soon.count}</span>}
      <Button className="ms-auto h-9!" onClick={() => open('/expiry')}>{t('Show')}</Button>
    </div>
  )
}

type Show = 'dated' | 'expired' | '30' | '90' | 'undated'
export function ExpiryDates() {
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const { data: all } = useBranches()
  const branches = all?.filter((b) => b.company_id === company.id && b.is_active) ?? []
  const [branch, setBranch] = useState(0)
  const [show, setShow] = useState<Show>('dated')
  const [out, setOut] = useState<Row | null>(null)
  const [dating, setDating] = useState<Row | null>(null)
  const [uuid, setUuid] = useState('')
  const where: Record<string, number> = branch ? { branch_id: branch } : { company_id: company.id }
  const summary = useSummary(where)
  const filter = show === '30' || show === '90' ? { show: 'soon', days: Number(show) } : { show }
  const cards = [['Expired', summary?.expired, 'text-red-600', 'expired'], ['Expire within 30 days', summary?.soon, 'text-amber-700', '30'], ['Without a date', summary?.undated, '', 'undated']] as const
  return (
    <>
      <Records<Row> key={`${company.id}-${branch}-${show}`} path="stock/expiry" title="Expiry Dates" subtitle="The goods that expire first are sold first" params={{ ...where, ...filter }}
        summary={() => (
          <div className="mb-5 grid gap-3 sm:grid-cols-3">
            {cards.map(([label, sum, tone, kind]) => (
              <button key={kind} type="button" onClick={() => setShow(kind)} className="rounded-xl border border-slate-200 bg-white p-4 text-start hover:border-brand">
                <p className="text-sm text-slate-500">{t(label)}</p>
                <p className={`mt-1 text-xl font-bold ${sum?.count ? tone : ''}`}>{sum?.count ?? '–'}</p>
                <p className="text-xs text-slate-500">{t('Value at cost')}: <span dir="ltr">{money(company.currency, sum?.value)}</span></p>
              </button>
            ))}
          </div>
        )}
        tools={<div className="flex flex-wrap items-center gap-3">
          {branches.length > 1 && <Select aria-label={t('Branch')} className="w-48!" value={branch} onChange={(e) => setBranch(Number(e.target.value))}><option value={0}>{t('All branches')}</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}
          <Chips<Show> label="Expiry date" value={show} onChange={setShow} options={[['dated', 'All dates'], ['expired', 'Expired'], ['30', '30 days'], ['90', '90 days'], ['undated', 'Without a date']]} />
        </div>}
        columns={[
          { header: 'Product', cell: (r) => <><p className="font-medium">{r.name}</p>{r.name_ar && <p className="text-xs text-slate-500"><bdi>{r.name_ar}</bdi></p>}</> },
          ...(branches.length > 1 && !branch ? [{ header: 'Branch', cell: (r: Row) => r.branch }] : []),
          { header: 'Expiry date', cell: (r) => <>{date(r.expiry_date)}{r.number && <p className="text-xs text-slate-500"><bdi>{r.number}</bdi></p>}</> },
          { header: 'Status', cell: (r) => <DaysBadge days={r.days} /> },
          { header: 'Quantity', cell: (r) => <span className="font-semibold">{r.quantity} <span className="font-normal text-slate-500">{r.unit}</span></span> },
          { header: 'Value at cost', cell: (r) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, r.value)}</span> },
          { header: '', cell: (r) => r.can_adjust && <div className="flex justify-end">
            <Button variant="ghost" onClick={() => setDating(r)}>{t(r.batch_id ? 'Change date' : 'Enter date')}</Button>
            {r.batch_id && <Button variant="ghost" className="text-red-600!" onClick={() => { setUuid(crypto.randomUUID()); setOut(r) }}>{t('Take out')}</Button>}
          </div> },
        ]} />
      {dating && <FormSheet title={dating.batch_id ? 'Change date' : 'Enter date'} description={`${dating.name} · ${dating.branch} · ${dating.quantity} ${dating.unit}`} onClose={() => setDating(null)}
        initial={{ expiry_date: dating.expiry_date, number: dating.number || null, quantity: String(dating.quantity) }}
        fields={[
          { name: 'expiry_date', label: 'Expiry date', type: 'date', required: true },
          { name: 'number', label: 'Batch number', hint: t('As printed on the box. You can leave it empty.') },
          { name: 'quantity', label: 'Quantity with this date', type: 'number', required: true, hint: dating.unit },
        ]}
        onSubmit={async (v) => { await api.post('stock/expiry', { ...v, branch_id: dating.branch_id, product_id: dating.product_id, batch_id: dating.batch_id }); await client.invalidateQueries() }} />}
      {out && <FormSheet title="Take out" submitLabel="Take out of stock" description={`${out.name} · ${out.branch} · ${out.expiry_date?.split('-').reverse().join('/')}`} onClose={() => setOut(null)}
        initial={{ quantity: String(out.quantity), note: out.days !== null && out.days < 0 ? t('Expired') : null }}
        fields={[{ name: 'quantity', label: 'Quantity', type: 'number', required: true, hint: `${out.unit} · ${t('The value is booked as a loss')}` }, { name: 'note', label: 'Note' }]}
        onSubmit={async (v) => { await api.post('stock-adjustments', { uuid, branch_id: out.branch_id, type: 'damage', note: v.note, lines: [{ product_id: out.product_id, quantity: v.quantity, batch_id: out.batch_id }] }); await client.invalidateQueries() }} />}
    </>
  )
}
