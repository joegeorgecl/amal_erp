import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Search, Trash2 } from 'lucide-react'
import { Fragment, useState, type ReactNode } from 'react'
import { Button, Field, Input, Select, Switch } from '../../components/ui'
import { pieces } from '../../components/Serials'
import { api } from '../../lib/api'
import { amount, decimalsOf, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { calculate, scale, unscale } from '../pos/cart'
import { useAll, useBranches, useCompany } from './data'
import type { Batch, BatchInput } from './Expiry'

export type PickUnit = { id: number; name: string; factor: number; barcode?: string | null; is_base?: boolean; selling_price?: string; wholesale_price?: string | null; min_price?: string | null; special_price?: string | null }
export type PickProduct = { id: number; name: string; name_ar: string | null; sku?: string; cost_price?: string; tax_rate: number; includes_tax?: boolean; stock?: number | null; tracks_expiry?: boolean; tracks_serials?: boolean; batches?: Batch[]; units: PickUnit[] }
export type DocLine = { key: number; product: PickProduct; unit: number; quantity: string; price: string; discount: string; batches?: BatchInput[]; batch?: number; serials?: string[] }
/** How many single pieces a line is, for products with serial numbers. */
export const piecesOf = (l: DocLine) => pieces(l.quantity, l.product.units.find((u) => u.id === l.unit)?.factor)
export const serialsReady = (l: DocLine) => !l.product.tracks_serials || (l.serials?.length ?? 0) === piecesOf(l)

export const today = () => new Date().toLocaleDateString('en-CA')
export const date = (v: string | null) => (v ? <span dir="ltr">{v.slice(0, 10).split('-').reverse().join('/')}</span> : '–')

/** The active branches of the current company, with the one chosen. */
export function useBranchChoice(start = 0) {
  const { company } = useCompany()
  const { data } = useBranches()
  const branches = data?.filter((b) => b.company_id === company.id && b.is_active) ?? []
  const [chosen, choose] = useState(start)
  return { branches, choose, branch: branches.find((b) => b.id === chosen) ?? branches[0] }
}

export function BranchField({ choice, label = 'Branch', disabled }: { choice: ReturnType<typeof useBranchChoice>; label?: string; disabled?: boolean }) {
  return (
    <Field label={label} required>{(id) => (
      <Select id={id} disabled={disabled} value={choice.branch?.id ?? ''} onChange={(e) => choice.choose(Number(e.target.value))}>
        {choice.branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
      </Select>
    )}</Field>
  )
}

/** Search by name or scan a barcode. A scanner types the code and presses Enter. */
export function ProductPicker({ branchId, onPick, source = 'stock/products' }: { branchId: number; source?: string; onPick: (p: PickProduct, unit: PickUnit) => void }) {
  const { t, lang } = useI18n()
  const client = useQueryClient()
  const [text, setText] = useState('')
  const [notFound, setNotFound] = useState('')
  const find = (search: string) => ({ queryKey: ['stock-products', source, branchId, search], staleTime: 10_000, queryFn: async () => (await api.get<{ data: PickProduct[] }>(source, { params: { branch_id: branchId, search } })).data.data })
  const search = text.trim()
  const { data } = useQuery({ ...find(search), enabled: search !== '' })
  const pick = (p: PickProduct, unit = p.units.find((u) => u.is_base) ?? p.units[0]) => { onPick(p, unit); setText(''); setNotFound('') }
  const enter = async () => {
    if (!search) return
    const rows = await client.fetchQuery(find(search))
    for (const p of rows) {
      const unit = p.units.find((u) => u.barcode === search)
      if (unit) return pick(p, unit)
    }
    if (rows.length === 1) pick(rows[0])
    else if (!rows.length) setNotFound(search)
  }
  return (
    <div className="relative">
      <Search size={16} className="absolute start-3 top-3 text-slate-400" />
      <Input className="ps-9" placeholder={t('Scan a barcode or search to add a product')} aria-label={t('Scan a barcode or search to add a product')} value={text}
        onChange={(e) => { setText(e.target.value); setNotFound('') }} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void enter() } }} />
      {notFound && <p role="alert" className="mt-1 text-xs text-red-600">{t('Not found')}: {notFound}</p>}
      {search !== '' && !!data?.length && (
        <ul className="absolute inset-x-0 top-11 z-10 max-h-72 overflow-y-auto rounded-md border border-slate-200 bg-white shadow-lg">
          {data.map((p) => (
            <li key={p.id}><button type="button" onClick={() => pick(p)} className="flex w-full justify-between gap-4 px-3 py-2 text-start text-sm hover:bg-brand-soft">
              <span><bdi>{(lang === 'ar' && p.name_ar) || p.name}</bdi> <span className="font-mono text-xs text-slate-400">{p.sku}</span></span>
              <span className="text-xs whitespace-nowrap text-slate-500">{p.stock !== null && <>{t('In stock')}: {p.stock}</>}</span>
            </button></li>
          ))}
        </ul>
      )}
    </div>
  )
}

let nextKey = 1
/** Adds the product, or one more of it when the same unit is already on the list. */
export function addLine(lines: DocLine[], product: PickProduct, unit: PickUnit, price = ''): DocLine[] {
  return lines.some((l) => l.unit === unit.id)
    ? lines.map((l) => (l.unit === unit.id ? { ...l, quantity: plain(unscale(scale(l.quantity, 3) + 1000n, 3)) } : l))
    : [...lines, { key: nextKey++, product, unit: unit.id, quantity: '1', price, discount: '' }]
}

export type Cell = { header: string; cell: (line: DocLine, change: (patch: Partial<DocLine>) => void) => ReactNode; width?: string }
/** The lines of a document being filled in. `detail` is shown below a line that needs more. `locked` lines came from another document, so only the extra cells can change; `free` ones can still be removed. */
export function LineTable({ lines, setLines, cells, locked, free, onUnit, detail }: { detail?: (line: DocLine, change: (patch: Partial<DocLine>) => void) => ReactNode; lines: DocLine[]; setLines: (l: DocLine[]) => void; cells: Cell[]; locked?: boolean; free?: (line: DocLine) => boolean; onUnit?: (line: DocLine, unit: PickUnit) => Partial<DocLine> }) {
  const { t, lang } = useI18n()
  const change = (key: number) => (patch: Partial<DocLine>) => setLines(lines.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  if (!lines.length) return <p className="rounded-lg border border-dashed border-slate-300 py-8 text-center text-sm text-slate-500">{t('No products added yet')}</p>
  return (
    <div className="overflow-x-auto rounded-lg border border-slate-200">
      <table className="w-full text-sm">
        <thead className="bg-slate-50 text-slate-500"><tr>{['#', 'Product', 'Quantity', 'Unit', ...cells.map((c) => c.header), ...(locked && !lines.some((l) => free?.(l)) ? [] : [''])].map((h) => <th key={h} scope="col" className="px-2 py-2 text-start font-semibold whitespace-nowrap">{t(h)}</th>)}</tr></thead>
        <tbody>
          {lines.map((l, i) => { const more = detail?.(l, change(l.key)); return <Fragment key={l.key}>
            <tr className="border-t border-slate-200">
              <td className="px-2 py-2 text-slate-400">{i + 1}</td>
              <td className="min-w-40 px-2 py-2"><bdi>{(lang === 'ar' && l.product.name_ar) || l.product.name}</bdi></td>
              <td className="px-2 py-2">{locked ? plain(l.quantity) : <Input type="number" min={0} step="any" required className="w-24!" aria-label={`${t('Quantity')} ${l.product.name}`} value={l.quantity} onChange={(e) => change(l.key)({ quantity: e.target.value })} />}</td>
              <td className="px-2 py-2">{locked || l.product.units.length === 1 ? l.product.units.find((u) => u.id === l.unit)?.name : (
                <Select className="w-28!" aria-label={`${t('Unit')} ${l.product.name}`} value={l.unit} onChange={(e) => { const unit = l.product.units.find((u) => u.id === Number(e.target.value))!; change(l.key)({ unit: unit.id, ...onUnit?.(l, unit) }) }}>
                  {l.product.units.map((u) => <option key={u.id} value={u.id} disabled={u.id !== l.unit && lines.some((x) => x.unit === u.id)}>{u.name}</option>)}
                </Select>
              )}</td>
              {cells.map((c) => <td key={c.header} className={`px-2 py-2 ${c.width ?? ''}`}>{c.cell(l, change(l.key))}</td>)}
              {(!locked || free?.(l)) && <td className="px-2"><Button variant="ghost" className="px-2! text-red-600!" aria-label={`${t('Remove')} ${l.product.name}`} onClick={() => setLines(lines.filter((x) => x.key !== l.key))}><Trash2 size={16} /></Button></td>}
            </tr>
            {more && <tr><td /><td colSpan={99} className="px-2 pb-3">{more}</td></tr>}
          </Fragment> })}
        </tbody>
      </table>
    </div>
  )
}

/** `date` plus so many days, or empty when nothing was agreed. */
export function dueAfter(date: string, days: number | null | undefined) {
  if (days == null || !date) return ''
  const [y, m, d] = date.split('-').map(Number)
  return new Date(y, m - 1, d + days).toLocaleDateString('en-CA')
}

/** Freight, customs and the like. `tax` is a tax group, or 0 for none. */
export type Charge = { key: number; name: string; amount: string; tax: number; rate: string }
export type Pricing = { lines: DocLine[]; discount: string; withTax: boolean; includeTax: boolean; rounding: string; charges?: Charge[] }
export const emptyPricing: Pricing = { lines: [], discount: '', withTax: false, includeTax: false, rounding: '' }

/** Prices, discounts and tax of an order or vendor invoice. The server calculates again and must agree. */
export function usePricing(initial: Pricing) {
  const { company } = useCompany()
  const places = decimalsOf(company.currency)
  const [value, setValue] = useState(initial)
  const set = (patch: Partial<Pricing>) => setValue((v) => ({ ...v, ...patch }))
  const goods = calculate(value.lines.map((l) => ({ price: l.price, quantity: l.quantity, discount: l.discount || '0', rate: value.withTax ? String(l.product.tax_rate) : '0', includesTax: value.includeTax })), value.discount || '0', places)
  const charges = value.charges ?? []
  const extra = calculate(charges.map((c) => ({ price: c.amount, quantity: '1', discount: '0', rate: value.withTax ? c.rate : '0', includesTax: value.includeTax })), '0', places)
  const totals = { ...goods, net: goods.net + extra.net, tax: goods.tax + extra.tax, total: goods.total + extra.total }
  const rounding = value.rounding.startsWith('-') ? -scale(value.rounding.slice(1), places) : scale(value.rounding, places)
  const total = totals.total + rounding
  const suggest = (p: PickProduct, unit: PickUnit) => plain((Number(p.cost_price ?? 0) * unit.factor * (value.withTax && value.includeTax ? 1 + p.tax_rate / 100 : 1)).toFixed(places))
  return {
    value, set, totals, places, currency: company.currency, total: total < 0n ? 0n : total, suggest,
    ready: value.lines.length > 0 && totals.valid && total >= 0n && value.lines.every((l) => scale(l.quantity, 3) > 0n && l.price !== '') && charges.every((c) => c.name.trim() !== '' && scale(c.amount, places) > 0n),
    charges: charges.map((c) => ({ name: c.name, amount: c.amount, tax_group_id: c.tax || null })),
    payload: { with_tax: value.withTax, prices_include_tax: value.includeTax, discount: value.discount || '0', expected_total: unscale(totals.total, places) },
  }
}

type TaxGroup = { id: number; name: string; rate: string | number; is_active: boolean }
function Charges({ pricing: { value, set } }: { pricing: ReturnType<typeof usePricing> }) {
  const { t } = useI18n()
  const { data } = useAll<TaxGroup>('tax-groups')
  const groups = data?.filter((g) => g.is_active) ?? []
  const usual = [...groups].sort((a, b) => Number(b.rate) - Number(a.rate))[0]
  const list = value.charges ?? []
  const change = (key: number, patch: Partial<Charge>) => set({ charges: list.map((c) => (c.key === key ? { ...c, ...patch } : c)) })
  return (
    <section className="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div><h2 className="font-semibold">{t('Other charges')}</h2><p className="text-xs text-slate-500">{t('Freight, customs or loading on this invoice. They are added to the cost of the goods.')}</p></div>
        <Button disabled={!data} onClick={() => set({ charges: [...list, { key: nextKey++, name: '', amount: '', tax: usual?.id ?? 0, rate: String(usual?.rate ?? 0) }] })}><Plus size={16} /> {t('Add charge')}</Button>
      </div>
      {list.map((c) => (
        <div key={c.key} className="flex flex-wrap items-center gap-2">
          <Input className="min-w-40 flex-1" required maxLength={100} placeholder={t('Such as freight')} aria-label={t('Charge')} value={c.name} onChange={(e) => change(c.key, { name: e.target.value })} />
          <Input type="number" min={0} step="any" required className="w-32!" placeholder={t('Amount')} aria-label={t('Amount')} value={c.amount} onChange={(e) => change(c.key, { amount: e.target.value })} />
          {value.withTax && <Select className="w-40!" aria-label={t('Tax')} value={c.tax} onChange={(e) => { const g = groups.find((x) => x.id === Number(e.target.value)); change(c.key, { tax: g?.id ?? 0, rate: String(g?.rate ?? 0) }) }}>
            <option value={0}>{t('No tax')}</option>{groups.map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
          </Select>}
          <Button variant="ghost" className="px-2! text-red-600!" aria-label={`${t('Remove')} ${c.name}`} onClick={() => set({ charges: list.filter((x) => x.key !== c.key) })}><Trash2 size={16} /></Button>
        </div>
      ))}
    </section>
  )
}

/** `invoice`: a vendor's invoice, which can also have rounding and extra charges. */
export function PricingEditor({ pricing, branchId, locked, invoice, detail }: { detail?: Parameters<typeof LineTable>[0]['detail']; pricing: ReturnType<typeof usePricing>; branchId: number; locked?: boolean; invoice?: boolean }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const { value, set, totals, places, currency, total, suggest } = pricing
  const show = (v: bigint) => amount(currency, unscale(v, places))
  const index = new Map(value.lines.map((l, i) => [l.key, i]))
  return (
    <>
      <div className="grid gap-3 sm:grid-cols-2">
        <Toggle label="Vendor charges VAT" checked={value.withTax} onChange={(v) => set({ withTax: v })} />
        {value.withTax && <Toggle label="Prices include VAT" checked={value.includeTax} onChange={(v) => set({ includeTax: v })} />}
      </div>
      {value.withTax && !company.vat_number && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('Your company has no VAT number, so the VAT becomes part of the cost of the goods.')}</p>}
      {!locked && <ProductPicker branchId={branchId} onPick={(p, u) => set({ lines: addLine(value.lines, p, u, suggest(p, u)) })} />}
      <LineTable lines={value.lines} setLines={(lines) => set({ lines })} locked={locked} detail={detail} onUnit={(l, u) => ({ price: suggest(l.product, u) })} cells={[
        { header: 'Price', cell: (l, change) => <Input type="number" min={0} step="any" required className="w-28!" aria-label={`${t('Price')} ${l.product.name}`} value={l.price} onChange={(e) => change({ price: e.target.value })} /> },
        { header: 'Discount', cell: (l, change) => <Input type="number" min={0} step="any" placeholder="0" className="w-24!" aria-label={`${t('Discount')} ${l.product.name}`} value={l.discount} onChange={(e) => change({ discount: e.target.value })} /> },
        { header: 'Total', cell: (l) => <span dir="ltr" className="font-medium whitespace-nowrap">{show(totals.lines[index.get(l.key)!]?.total ?? 0n)}</span> },
      ]} />
      {invoice && <Charges pricing={pricing} />}
      <div className="ms-auto w-full max-w-sm space-y-2 text-sm">
        <div className="flex items-center justify-between"><label htmlFor="doc-discount">{t('Discount on the whole bill')}</label><Input id="doc-discount" type="number" min={0} step="any" placeholder="0" className="w-28!" value={value.discount} onChange={(e) => set({ discount: e.target.value })} /></div>
        <Sum label="Before tax" value={show(totals.net)} />
        <Sum label="Tax" value={show(totals.tax)} />
        {invoice && <div className="flex items-center justify-between"><label htmlFor="doc-rounding">{t('Rounding')}</label><Input id="doc-rounding" type="number" min={-1} max={1} step="any" placeholder="0" className="w-28!" value={value.rounding} onChange={(e) => set({ rounding: e.target.value })} /></div>}
        <Sum strong label="Total" value={`${currency} ${show(total)}`} />
        {!totals.valid && <p role="alert" className="text-xs text-red-600">{t('The discount is larger than the amount.')}</p>}
      </div>
    </>
  )
}

export function Toggle({ label, checked, onChange }: { label: string; checked: boolean; onChange: (v: boolean) => void }) {
  const { t } = useI18n()
  return <div className="flex items-center justify-between rounded-lg border border-slate-200 px-4 py-3"><p className="text-sm font-semibold">{t(label)}</p><Switch checked={checked} onChange={onChange} label={t(label)} /></div>
}

export function Sum({ label, value, strong }: { label: string; value: string; strong?: boolean }) {
  const { t } = useI18n()
  return <div className={`flex justify-between ${strong ? 'border-t border-slate-200 pt-2 text-lg font-bold' : 'text-slate-600'}`}><span>{t(label)}</span><span dir="ltr">{value}</span></div>
}

/** Label and value pairs at the top of a finished document. */
export function Facts({ items }: { items: [string, ReactNode][] }) {
  const { t } = useI18n()
  return <dl className="grid grid-cols-2 gap-x-4 gap-y-3 text-sm sm:grid-cols-3 lg:grid-cols-4">{items.filter(([, v]) => v !== null && v !== undefined && v !== '').map(([k, v]) => <div key={k}><dt className="text-slate-500">{t(k)}</dt><dd className="font-medium">{v}</dd></div>)}</dl>
}

type Vendor = { id: number; name: string; name_ar: string | null; vat_number: string | null; credit_days: number | null }
export function VendorField({ value, onChange }: { value: number; onChange: (v: Vendor | null) => void }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const { data } = useQuery({ queryKey: ['master', company.id, 'purchase-vendors'], queryFn: async () => (await api.get<{ data: Vendor[] }>('purchase-vendors', { params: { company_id: company.id } })).data.data })
  return (
    <Field label="Vendor" required hint={data && !data.length ? t('Add a vendor under Masters first') : undefined}>{(id) => (
      <Select id={id} required value={value || ''} onChange={(e) => onChange(data?.find((v) => v.id === Number(e.target.value)) ?? null)}>
        <option value="">{t('Select…')}</option>
        {data?.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
      </Select>
    )}</Field>
  )
}
