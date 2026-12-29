import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Search, Trash2 } from 'lucide-react'
import { useMemo, useState } from 'react'
import { useParams } from 'react-router'
import { DocForm, DocPage, Panel, SaveButtons, useOpen } from '../../components/DocPage'
import { Badge, Button, ErrorNote, Field, Input, Select, Switch } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, decimalsOf, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { rounding, scale, unscale } from '../pos/cart'
import { useAll, useBranches, useCompany } from './data'
import { date, today } from './documents'
import { Records } from './Sales'

const states = { running: ['Running now', 'green'], upcoming: ['Not started yet', 'violet'], ended: ['Ended', 'slate'], stopped: ['Stopped', 'red'] } as const
type State = keyof typeof states
type Row = { id: number; name: string; starts_on: string; ends_on: string; lines_count: number; branch: string | null; user: string; status: State }
type Unit = { product_unit_id: number; product_id: number; name: string; name_ar: string | null; sku: string; unit: string; usual: string; min_price: string | null; barcode: string | null }
type Found = { id: number; sku: string; name: string; name_ar: string | null; units: Unit[] }
type Line = Unit & { price: string }
type Offer = { id: number; name: string; branch_id: number | null; starts_on: string; ends_on: string; is_active: boolean; status: State; can_manage: boolean; lines: Line[] }

export function SpecialPrices() {
  const { t } = useI18n()
  const { company, canHere } = useCompany()
  const open = useOpen()
  const [status, setStatus] = useState('')
  return (
    <Records<Row> key={status} path="special-prices" title="Special Prices" subtitle="Lower prices for some days. They start and end by themselves." params={{ company_id: company.id, status: status || undefined }}
      action={canHere('products.manage') ? 'New Special Price' : undefined} onAction={() => open('/special-prices/new')}
      tools={<Select aria-label={t('Status')} className="w-48!" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('All')}</option>{Object.entries(states).map(([k, [label]]) => <option key={k} value={k}>{t(label)}</option>)}</Select>} columns={[
        { header: 'Name', cell: (r) => <><p className="font-medium"><bdi>{r.name}</bdi></p><p className="text-xs text-slate-500">{r.user}</p></> },
        { header: 'From', cell: (r) => date(r.starts_on) },
        { header: 'To', cell: (r) => date(r.ends_on) },
        { header: 'Branch', cell: (r) => r.branch ?? t('All branches') },
        { header: 'Prices', cell: (r) => r.lines_count },
        { header: 'Status', cell: (r) => <Badge tone={states[r.status][1]}>{t(states[r.status][0])}</Badge> },
        { header: '', cell: (r) => <Button variant="ghost" onClick={() => open(`/special-prices/${r.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

export function SpecialPricePage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { data, error } = useQuery({ queryKey: ['special-price', id], gcTime: 0, staleTime: Infinity, refetchOnWindowFocus: false, queryFn: async () => (await api.get<Offer>(`special-prices/${id}`)).data })
  if (!data) return <DocPage title="…" onClose={() => open('/special-prices')}><ErrorNote message={error ? readError(error).message : undefined} /></DocPage>
  return <SpecialPriceForm key={data.id} offer={data} />
}

export function SpecialPriceForm({ offer }: { offer?: Offer }) {
  const { t, lang } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const open = useOpen()
  const places = decimalsOf(company.currency)
  const branches = useBranches().data?.filter((b) => b.company_id === company.id && (b.is_active || b.id === offer?.branch_id)) ?? []
  const categories = useAll<{ id: number; name: string; name_ar: string | null }>('categories').data
  const [name, setName] = useState(offer?.name ?? '')
  const [branch, setBranch] = useState(offer?.branch_id ?? 0)
  const [from, setFrom] = useState(offer?.starts_on.slice(0, 10) ?? today())
  const [to, setTo] = useState(offer?.ends_on.slice(0, 10) ?? '')
  const [active, setActive] = useState(offer?.is_active ?? true)
  const [lines, setLines] = useState<Line[]>(() => offer?.lines.map((l) => ({ ...l, price: plain(l.price) })) ?? [])
  const [percent, setPercent] = useState('')
  const [touched, setTouched] = useState(false)
  const mayEdit = !offer || offer.can_manage
  const edit = <T,>(set: (v: T) => void) => (v: T) => { setTouched(true); set(v) }
  const named = (r: { name: string; name_ar: string | null }) => (lang === 'ar' && r.name_ar) || r.name

  /** The usual price less so many percent, in coins customers can pay with. */
  const less = (usual: string, off: string) => {
    const part = scale(off, 3)
    if (part <= 0n || part >= 100000n) return ''
    const price = (scale(usual, places) * (100000n - part) * 2n + 100000n) / 200000n
    return plain(unscale(price + rounding(price, company, places), places))
  }
  const add = (products: Found[]) => edit(setLines)([...lines, ...products.flatMap((p) => p.units).filter((u) => Number(u.usual) > 0 && !lines.some((l) => l.product_unit_id === u.product_unit_id)).map((u) => ({ ...u, price: less(u.usual, percent) }))])
  const wrong = (l: Line) => l.price !== '' && (scale(l.price, 3) <= 0n || scale(l.price, 3) >= scale(l.usual, 3))
  const off = (l: Line) => (l.price === '' || wrong(l) ? '–' : `${Math.round((1 - Number(l.price) / Number(l.usual)) * 1000) / 10}%`)

  const byCategory = useMutation({
    mutationFn: async (category: number) => (await api.get<{ data: Found[] }>('special-prices/products', { params: { company_id: company.id, category_id: category } })).data.data,
    onSuccess: add,
  })
  const save = useMutation({
    mutationFn: async () => {
      const body = { company_id: company.id, name, branch_id: branch || null, starts_on: from, ends_on: to, is_active: active, lines: lines.map((l) => ({ product_unit_id: l.product_unit_id, price: l.price })) }
      return offer ? api.put(`special-prices/${offer.id}`, body) : api.post('special-prices', body)
    },
    onSuccess: async () => { await client.invalidateQueries(); open('/special-prices') },
  })
  const over = !active || (to !== '' && to < today())
  const ready = name.trim() !== '' && from !== '' && to !== '' && to >= from && lines.length > 0 && lines.every((l) => l.price !== '' && (over || !wrong(l)))
  const failed = save.error ?? byCategory.error
  return (
    <DocPage title={offer ? offer.name : 'New Special Price'} status={offer && <Badge tone={states[offer.status][1]}>{t(states[offer.status][0])}</Badge>} onClose={() => open('/special-prices')}
      actions={mayEdit && <SaveButtons form="special-price" label="Save" print={false} disabled={!ready || save.isPending} />}>
      <DocForm id="special-price" dirty={touched && !save.isSuccess} onSave={() => ready && save.mutate()}>
        <ErrorNote message={failed ? readError(failed).message : undefined} />
        <fieldset disabled={!mayEdit} className="space-y-4">
          <Panel><div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Field label="Name" required>{(id) => <Input id={id} required maxLength={100} placeholder={t('For example: Ramadan offer')} value={name} onChange={(e) => edit(setName)(e.target.value)} />}</Field>
            <Field label="Branch" required>{(id) => <Select id={id} value={branch} onChange={(e) => edit(setBranch)(Number(e.target.value))}>{(branches.length !== 1 || branch === 0) && <option value={0}>{t('All branches')}</option>}{branches.length > 1 && branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}{branches.length === 1 && branch > 0 && <option value={branch}>{branches[0].name}</option>}</Select>}</Field>
            <Field label="First day" required>{(id) => <Input id={id} type="date" required value={from} onChange={(e) => edit(setFrom)(e.target.value)} />}</Field>
            <Field label="Last day" required error={to !== '' && to < from ? t('The last day is before the first day.') : undefined}>{(id) => <Input id={id} type="date" required min={from} value={to} onChange={(e) => edit(setTo)(e.target.value)} />}</Field>
          </div>
          {offer && <div className="mt-4 flex items-center justify-between rounded-lg border border-slate-200 px-4 py-3"><div><p className="text-sm font-semibold">{t('Active')}</p><p className="text-xs text-slate-500">{t('Turn off to stop these prices at once')}</p></div><Switch checked={active} onChange={edit(setActive)} label={t('Active')} /></div>}
          </Panel>
          {mayEdit && <Panel title="Add products"><div className="grid items-end gap-4 lg:grid-cols-[1fr_16rem_auto]">
            <Finder onPick={(p) => add([p])} />
            <Select aria-label={t('Add a whole category')} value="" disabled={byCategory.isPending} onChange={(e) => e.target.value && byCategory.mutate(Number(e.target.value))}><option value="">{t('Add a whole category')}</option>{categories?.map((c) => <option key={c.id} value={c.id}>{named(c)}</option>)}</Select>
            <div className="flex items-center gap-2"><label htmlFor="percent" className="text-sm whitespace-nowrap">{t('Percent off')}</label><Input id="percent" type="number" min={0} max={99} step="any" placeholder="20" className="w-20!" value={percent} onChange={(e) => setPercent(e.target.value)} />
              <Button disabled={!lines.length || less('100', percent) === ''} onClick={() => edit(setLines)(lines.map((l) => ({ ...l, price: less(l.usual, percent) })))}>{t('Apply to all')}</Button></div>
          </div></Panel>}
          <Prices lines={lines} currency={company.currency} mayEdit={mayEdit} wrong={(l) => !over && wrong(l)} off={off} named={named} onChange={edit(setLines)} />
        </fieldset>
      </DocForm>
    </DocPage>
  )
}

function Prices({ lines, currency, mayEdit, wrong, off, named, onChange }: { lines: Line[]; currency: string; mayEdit: boolean; wrong: (l: Line) => boolean; off: (l: Line) => string; named: (l: Line) => string; onChange: (l: Line[]) => void }) {
  const { t } = useI18n()
  if (!lines.length) return <p className="rounded-lg border border-dashed border-slate-300 py-8 text-center text-sm text-slate-500">{t('No products added yet')}</p>
  return (
    <div className="overflow-x-auto rounded-lg border border-slate-200">
      <table className="w-full text-sm">
        <thead className="bg-slate-50 text-slate-500"><tr>{['Product', 'Unit', 'Usual price', 'Special price', 'Percent off', ''].map((h) => <th key={h} scope="col" className="px-3 py-2 text-start font-semibold whitespace-nowrap">{t(h)}</th>)}</tr></thead>
        <tbody>{lines.map((l) => (
          <tr key={l.product_unit_id} className="border-t border-slate-200">
            <td className="min-w-40 px-3 py-2"><bdi>{named(l)}</bdi> <span className="font-mono text-xs text-slate-400">{l.sku}</span></td>
            <td className="px-3 py-2">{l.unit}</td>
            <td className="px-3 py-2"><span dir="ltr">{amount(currency, l.usual)}</span></td>
            <td className="px-3 py-2"><Input type="number" min={0} step="any" required className="w-28!" aria-label={`${t('Special price')} ${l.name} ${l.unit}`} value={l.price} onChange={(e) => onChange(lines.map((x) => (x === l ? { ...x, price: e.target.value } : x)))} />
              {wrong(l) && <p role="alert" className="mt-0.5 text-xs text-red-600">{t('Must be lower than the usual price')}</p>}
              {!wrong(l) && l.price !== '' && l.min_price !== null && Number(l.price) < Number(l.min_price) && <p className="mt-0.5 text-xs text-amber-700">{t('Below the lowest price')} <span dir="ltr">{amount(currency, l.min_price)}</span></p>}</td>
            <td className="px-3 py-2"><span dir="ltr">{off(l)}</span></td>
            <td className="px-2 text-end">{mayEdit && <Button variant="ghost" className="px-2! text-red-600!" aria-label={`${t('Remove')} ${l.name} ${l.unit}`} onClick={() => onChange(lines.filter((x) => x !== l))}><Trash2 size={16} /></Button>}</td>
          </tr>
        ))}</tbody>
      </table>
    </div>
  )
}

/** Finds products by name or barcode. All units of a product are added, the ones not wanted can be removed. */
function Finder({ onPick }: { onPick: (p: Found) => void }) {
  const { t, lang } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [text, setText] = useState('')
  const [missing, setMissing] = useState('')
  const search = text.trim()
  const find = useMemo(() => (s: string) => ({ queryKey: ['special-products', company.id, s], staleTime: 10_000, queryFn: async () => (await api.get<{ data: Found[] }>('special-prices/products', { params: { company_id: company.id, search: s } })).data.data }), [company.id])
  const { data } = useQuery({ ...find(search), enabled: search !== '' })
  const pick = (p: Found) => { onPick(p); setText(''); setMissing('') }
  const enter = async () => {
    if (!search) return
    const rows = await client.fetchQuery(find(search))
    const hit = rows.find((p) => p.units.some((u) => u.barcode === search)) ?? (rows.length === 1 ? rows[0] : undefined)
    if (hit) pick(hit)
    else if (!rows.length) setMissing(search)
  }
  return (
    <div className="relative">
      <Search size={16} className="absolute start-3 top-3 text-slate-400" />
      <Input className="ps-9" autoComplete="off" placeholder={t('Scan a barcode or search to add a product')} aria-label={t('Scan a barcode or search to add a product')} value={text}
        onChange={(e) => { setText(e.target.value); setMissing('') }} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void enter() } }} />
      {missing && <p role="alert" className="mt-1 text-xs text-red-600">{t('Not found')}: {missing}</p>}
      {search !== '' && !!data?.length && (
        <ul className="absolute inset-x-0 top-11 z-10 max-h-72 overflow-y-auto rounded-md border border-slate-200 bg-white shadow-lg">
          {data.map((p) => <li key={p.id}><button type="button" onClick={() => pick(p)} className="flex w-full justify-between gap-4 px-3 py-2 text-start text-sm hover:bg-brand-soft"><span><bdi>{(lang === 'ar' && p.name_ar) || p.name}</bdi> <span className="font-mono text-xs text-slate-400">{p.sku}</span></span></button></li>)}
        </ul>
      )}
    </div>
  )
}
