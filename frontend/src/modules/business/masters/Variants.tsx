import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, X } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router'
import { DocForm, DocPage, Panel, SaveButtons, useOpen } from '../../../components/DocPage'
import { Names } from '../../../components/MasterPage'
import { Button, ErrorNote, Field, Input, Select, Switch } from '../../../components/ui'
import { api, readError } from '../../../lib/api'
import { money, plain } from '../../../lib/countries'
import { useI18n } from '../../../lib/i18n'
import type { Category, Master, TaxGroup, Unit } from '../../../lib/types'
import { useAll, useCompany } from '../data'
import { Toggle } from '../documents'
import { Records } from '../Sales'

type Variant = { id: number; values: string[]; sku: string; barcode: string | null; selling_price: string; cost_price?: string; is_active: boolean; stock: number | null }
type Family = Master & {
  options: { name: string; values: string[] }[]; variants: Variant[]; category: Master | null
  category_id: number; brand_id: number | null; tax_group_id: number; unit_id: number; price_includes_tax: boolean; reorder_level: string | null
}

export function Variants() {
  const { t } = useI18n()
  const { company, canHere } = useCompany()
  const open = useOpen()
  const manage = canHere('products.manage')
  return (
    <Records<Family> path="product-families" title="Sizes & Colours" subtitle="Products that come in several sizes, colours or other kinds" params={{ company_id: company.id }} action={manage ? 'Add Product' : undefined} onAction={() => open('/variants/new')} columns={[
      { header: 'Name', cell: (f) => <Names row={f} /> },
      { header: 'Category', cell: (f) => f.category?.name },
      { header: 'Choices', cell: (f) => f.options.map((o) => <p key={o.name}><span className="text-slate-500">{o.name}:</span> {o.values.join(', ')}</p>) },
      { header: 'On sale', cell: (f) => f.variants.filter((v) => v.is_active).length },
      { header: 'Selling price', cell: (f) => { const p = f.variants.filter((v) => v.is_active).map((v) => Number(v.selling_price)); const low = Math.min(...p), high = Math.max(...p); return p.length ? <span dir="ltr">{money(company.currency, String(low))}{high > low && ` – ${money(company.currency, String(high))}`}</span> : '' } },
      { header: 'Stock', cell: (f) => f.variants.some((v) => v.stock !== null) ? plain(String(f.variants.reduce((s, v) => s + (v.stock ?? 0), 0))) : '' },
      ...(manage ? [{ header: '', cell: (f: Family) => <Button variant="ghost" onClick={() => open(`/variants/${f.id}`)}>{t('Open')}</Button> }] : []),
    ]} />
  )
}

export function VariantPage() {
  const id = Number(useParams().id)
  const { canHere } = useCompany()
  const { data, error } = useQuery({ queryKey: ['records', 'product-families', id], gcTime: 0, refetchOnWindowFocus: false, queryFn: async () => (await api.get<Family>(`product-families/${id}`)).data })
  if (error) return <ErrorNote message={readError(error).message} />
  return data && canHere('products.manage') ? <VariantForm key={id} family={data} /> : null
}

// Values and rows are linked by key, so a size can be renamed without losing its price and stock.
type Value = { key: number; text: string; old: boolean; removed: boolean }
type Option = { key: number; name: string; values: Value[] }
type Row = { id?: number; price: string; cost: string; barcode: string; sku: string; on: boolean; stock: number | null }
let nextKey = 1
const value = (text: string, old = false, removed = false): Value => ({ key: nextKey++, text, old, removed })
const comboKey = (keys: number[]) => keys.join('-')

function start(family?: Family): { options: Option[]; rows: Record<string, Row> } {
  if (!family) return { options: [{ key: nextKey++, name: 'Size', values: [] }, { key: nextKey++, name: 'Colour', values: [] }], rows: {} }
  const options = family.options.map((o, i) => {
    const gone = [...new Set(family.variants.map((v) => v.values[i]))].filter((v) => !o.values.includes(v))
    return { key: nextKey++, name: o.name, values: [...o.values.map((v) => value(v, true)), ...gone.map((v) => value(v, true, true))] }
  })
  const rows = Object.fromEntries(family.variants.map((v) => [
    comboKey(v.values.map((x, i) => options[i].values.find((y) => y.text === x)!.key)),
    { id: v.id, price: plain(v.selling_price), cost: v.cost_price === undefined ? '' : plain(v.cost_price), barcode: v.barcode ?? '', sku: v.sku, on: v.is_active, stock: v.stock },
  ]))
  return { options, rows }
}

export function VariantForm({ family }: { family?: Family }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const open = useOpen()
  const { data: categories } = useAll<Category>('categories')
  const { data: brands } = useAll<Master>('brands')
  const { data: taxes } = useAll<TaxGroup>('tax-groups')
  const { data: units } = useAll<Unit>('units')
  const [first] = useState(() => start(family))
  const [options, setOptions] = useState(first.options)
  const [rows, setRows] = useState(first.rows)
  const [details, setDetails] = useState({
    name: family?.name ?? '', name_ar: family?.name_ar ?? '', category_id: family?.category_id ?? 0, brand_id: family?.brand_id ?? 0, tax_group_id: family?.tax_group_id ?? 0,
    unit_id: family?.unit_id ?? 0, price_includes_tax: family?.price_includes_tax ?? true, reorder_level: family?.reorder_level ? plain(family.reorder_level) : '',
  })
  const [all, setAll] = useState({ price: '', cost: '' })
  const [touched, setTouched] = useState(false)

  const choices = <T extends Master>(list: T[] | undefined, current: number) => list?.filter((r) => r.is_active || r.id === current) ?? []
  const category = details.category_id || choices(categories, 0)[0]?.id || 0
  const tax = details.tax_group_id || categories?.find((c) => c.id === category)?.tax_group_id || choices(taxes, 0)[0]?.id || 0
  const unit = details.unit_id || units?.find((u) => u.code === 'PCS')?.id || 0
  const set = (patch: Partial<typeof details>) => { setTouched(true); setDetails((d) => ({ ...d, ...patch })) }

  // An option without values does not count, so a shop with colours only can leave Size empty.
  const used = options.filter((o) => family || o.values.length)
  const combos = used.length ? used.reduce<Value[][]>((made, o) => made.length > 200 ? made : made.flatMap((m) => o.values.filter((v) => !v.removed).map((v) => [...m, v])), [[]]) : []
  const removed = Object.keys(rows).filter((k) => rows[k].id).map((k) => k.split('-').map((x, i) => used[i]?.values.find((v) => v.key === Number(x)))).filter((c): c is Value[] => c.every(Boolean) && c.some((v) => v!.removed))
  const blank = (combo: Value[]): Row => ({ price: all.price, cost: all.cost, barcode: '', sku: '', on: !combo.every((v) => v.old), stock: null })
  const rowOf = (combo: Value[]) => rows[comboKey(combo.map((v) => v.key))] ?? blank(combo)
  const change = (combo: Value[], patch: Partial<Row>) => { setTouched(true); setRows((r) => ({ ...r, [comboKey(combo.map((v) => v.key))]: { ...rowOf(combo), ...patch } })) }
  const fill = (field: 'price' | 'cost', text: string) => {
    setTouched(true)
    setAll((a) => ({ ...a, [field]: text }))
    setRows((r) => Object.fromEntries(Object.entries(r).map(([k, row]) => [k, { ...row, [field]: text }])))
  }
  const changeOption = (key: number, patch: Partial<Option>) => { setTouched(true); setOptions((list) => list.map((o) => (o.key === key ? { ...o, ...patch } : o))) }

  const sold = combos.filter((c) => rowOf(c).on)
  const sent = [...combos.filter((c) => rowOf(c).on || rowOf(c).id), ...removed]
  const save = useMutation({
    mutationFn: async () => {
      const data = {
        ...details, name_ar: details.name_ar || null, category_id: category, brand_id: details.brand_id || null, tax_group_id: tax, unit_id: unit, reorder_level: details.reorder_level || null, company_id: company.id,
        options: used.map((o) => ({ name: o.name.trim(), values: o.values.filter((v) => !v.removed).map((v) => v.text.trim()) })),
        variants: sent.map((c) => { const r = rowOf(c); return { id: r.id, values: c.map((v) => v.text.trim()), selling_price: r.price || '0', cost_price: r.cost || null, barcode: r.barcode || null, sku: r.sku || null, is_active: r.on && !c.some((v) => v.removed) } }),
      }
      await (family ? api.put(`product-families/${family.id}`, data) : api.post('product-families', data))
    },
    onSuccess: async () => { await client.invalidateQueries(); open('/variants') },
  })
  const error = save.error ? readError(save.error) : null
  const fieldError = (i: number) => error && Object.entries(error.fields).find(([k]) => k.startsWith(`variants.${i}.`))?.[1]
  const general = error && !Object.keys(error.fields).some((k) => /^variants\.\d/.test(k) || k in details) ? error.message : undefined
  const line = (combo: Value[], gone: boolean) => {
    const r = rowOf(combo)
    const label = combo.map((v) => v.text).join(' / ')
    const problem = fieldError(sent.indexOf(combo))
    const off = gone || !r.on
    return (
      <tr key={comboKey(combo.map((v) => v.key))} className={`border-t border-slate-200 ${off ? 'text-slate-400' : ''}`}>
        <td className="px-3 py-2 font-medium whitespace-nowrap">{label}{gone && <p className="text-xs font-normal">{t('Not sold any more')}</p>}{problem && <p role="alert" className="max-w-60 text-xs font-normal whitespace-normal text-red-600">{problem}</p>}</td>
        <td className="px-3 py-2"><Input className="w-28!" type="number" min={0} step="any" required={!off} disabled={off} aria-label={`${t('Selling price')} ${label}`} value={r.price} onChange={(e) => change(combo, { price: e.target.value })} /></td>
        <td className="px-3 py-2"><Input className="w-28!" type="number" min={0} step="any" disabled={off} aria-label={`${t('Cost price')} ${label}`} value={r.cost} onChange={(e) => change(combo, { cost: e.target.value })} /></td>
        <td className="px-3 py-2"><Input className="w-40!" dir="ltr" maxLength={50} disabled={off} aria-label={`${t('Barcode')} ${label}`} value={r.barcode} onChange={(e) => change(combo, { barcode: e.target.value.trim() })} /></td>
        <td className="px-3 py-2"><Input className="w-32!" dir="ltr" maxLength={50} disabled={off} placeholder={t('Automatic')} aria-label={`SKU ${label}`} value={r.sku} onChange={(e) => change(combo, { sku: e.target.value.trim() })} /></td>
        {family && <td className="px-3 py-2 text-end" dir="ltr">{r.stock ?? ''}</td>}
        <td className="px-3 py-2">{!gone && <Switch checked={r.on} onChange={(on) => change(combo, { on })} label={`${t('Sell this one')} ${label}`} />}</td>
      </tr>
    )
  }
  const headers = ['Kind', 'Selling price', 'Cost price', 'Barcode', 'SKU', ...(family ? ['Stock'] : []), 'Sell this one']
  return (
    <DocPage title={family?.name ?? 'New product with sizes or colours'} onClose={() => open('/variants')}
      actions={<SaveButtons form="variants" label="Save" print={false} disabled={!details.name.trim() || !category || !tax || !unit || !sold.length || combos.length > 200 || used.some((o) => !o.name.trim()) || save.isPending} />}>
      <DocForm id="variants" dirty={touched && !save.isSuccess} onSave={() => save.mutate()}>
        <ErrorNote message={general} />
        <Panel title="Details"><div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <Field label="Name" required error={error?.fields.name}>{(id) => <Input id={id} required maxLength={100} value={details.name} onChange={(e) => set({ name: e.target.value })} />}</Field>
          <Field label="Name (Arabic)">{(id) => <Input id={id} dir="rtl" maxLength={100} value={details.name_ar} onChange={(e) => set({ name_ar: e.target.value })} />}</Field>
          <Field label="Category" required>{(id) => <Select id={id} value={category} onChange={(e) => set({ category_id: Number(e.target.value) })}>{choices(categories, category).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</Select>}</Field>
          <Field label="Brand">{(id) => <Select id={id} value={details.brand_id} onChange={(e) => set({ brand_id: Number(e.target.value) })}><option value={0}>{t('None')}</option>{choices(brands, details.brand_id).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}</Field>
          <Field label="Tax group" required>{(id) => <Select id={id} value={tax} onChange={(e) => set({ tax_group_id: Number(e.target.value) })}>{choices(taxes, tax).map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}</Select>}</Field>
          <Field label="Basic unit" required error={error?.fields.unit_id}>{(id) => <Select id={id} value={unit} onChange={(e) => set({ unit_id: Number(e.target.value) })}>{choices(units, unit).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}</Select>}</Field>
          <Field label="Reorder level" hint={t('Warn when stock of one size or colour falls to this quantity')}>{(id) => <Input id={id} type="number" min={0} step="any" value={details.reorder_level} onChange={(e) => set({ reorder_level: e.target.value })} />}</Field>
          <Toggle label="Prices include tax" checked={details.price_includes_tax} onChange={(v) => set({ price_includes_tax: v })} />
        </div></Panel>
        <Panel title="Sizes and colours">
          <p className="mb-4 text-sm text-slate-500">{t('Type a value and press Enter, for example S, M, L. Leave a line empty if you do not need it.')}</p>
          <div className="space-y-3">{options.map((o) => <OptionLine key={o.key} option={o} onChange={(patch) => changeOption(o.key, patch)} onRemove={family || options.length === 1 ? undefined : () => { setTouched(true); setRows({}); setOptions(options.filter((x) => x.key !== o.key)) }} />)}</div>
          {!family && options.length < 3 && <Button className="mt-3" onClick={() => setOptions([...options, { key: nextKey++, name: '', values: [] }])}><Plus size={16} /> {t('Add another choice')}</Button>}
        </Panel>
        {combos.length > 200 ? <ErrorNote message={t('That makes more than 200 kinds. Please use fewer values.')} /> : combos.length > 0 && (
          <div className="overflow-x-auto rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500"><tr>{headers.map((h) => <th key={h} scope="col" className="px-3 py-2 text-start font-semibold whitespace-nowrap">{t(h)}</th>)}</tr></thead>
              <tbody>
                <tr className="border-t border-slate-200 bg-brand-soft">
                  <td className="px-3 py-2 font-medium whitespace-nowrap">{t('Same for all')}</td>
                  {(['price', 'cost'] as const).map((f) => <td key={f} className="px-3 py-2"><Input className="w-28!" type="number" min={0} step="any" aria-label={`${t(f === 'price' ? 'Selling price' : 'Cost price')} – ${t('Same for all')}`} value={all[f]} onChange={(e) => fill(f, e.target.value)} /></td>)}
                  <td colSpan={headers.length - 3} className="px-3 py-2 text-xs text-slate-500">{t('Fills the whole column. You can still change single lines below.')}</td>
                </tr>
                {combos.map((c) => line(c, false))}
                {removed.map((c) => line(c, true))}
              </tbody>
            </table>
          </div>
        )}
      </DocForm>
    </DocPage>
  )
}

function OptionLine({ option, onChange, onRemove }: { option: Option; onChange: (patch: Partial<Option>) => void; onRemove?: () => void }) {
  const { t } = useI18n()
  const [text, setText] = useState('')
  const add = (input: string) => {
    let values = option.values
    for (const word of input.split(/[,،]/).map((w) => w.trim()).filter(Boolean)) {
      const known = values.find((v) => v.text.trim().toLowerCase() === word.toLowerCase())
      values = known ? values.map((v) => (v === known ? { ...v, removed: false } : v)) : [...values, value(word.slice(0, 30))]
    }
    if (values !== option.values) onChange({ values })
    setText('')
  }
  const shown = option.values.filter((v) => !v.removed)
  return (
    <div className="flex flex-wrap items-start gap-3">
      <Input className="w-36!" maxLength={30} aria-label={t('Choice')} placeholder={t('Size, colour…')} value={option.name} onChange={(e) => onChange({ name: e.target.value })} />
      <div className="flex min-w-60 flex-1 flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-white p-1.5">
        {shown.map((v) => (
          <span key={v.key} className="flex items-center rounded-md bg-brand-soft">
            <input aria-label={`${option.name} ${v.text}`} required maxLength={30} size={Math.max(2, v.text.length)} value={v.text} onChange={(e) => onChange({ values: option.values.map((x) => (x.key === v.key ? { ...x, text: e.target.value } : x)) })} className="rounded-md bg-transparent px-2 py-1 text-sm focus:bg-white focus:outline-brand" />
            <button type="button" aria-label={`${t('Remove')} ${v.text}`} onClick={() => onChange({ values: v.old ? option.values.map((x) => (x.key === v.key ? { ...x, removed: true } : x)) : option.values.filter((x) => x.key !== v.key) })} className="p-1 text-slate-500 hover:text-red-600"><X size={14} /></button>
          </span>
        ))}
        <input aria-label={`${t('Add value')} ${option.name}`} value={text} placeholder={shown.length ? '' : t('Type and press Enter')} onChange={(e) => (/[,،]/.test(e.target.value) ? add(e.target.value) : setText(e.target.value))} onBlur={() => add(text)}
          onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); add(text) } }} className="min-w-32 flex-1 px-2 py-1 text-sm outline-none" />
      </div>
      {onRemove && <Button variant="ghost" className="px-2!" aria-label={`${t('Remove')} ${option.name}`} onClick={onRemove}><X size={16} /></Button>}
    </div>
  )
}
