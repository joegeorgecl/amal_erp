import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Search, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { Barcode, code128 } from '../../../components/Barcode'
import { Panel, PrintAction } from '../../../components/DocPage'
import { Button, ErrorNote, Field, Input, PageHeader, Select, Switch, Table } from '../../../components/ui'
import { api, readError } from '../../../lib/api'
import { amount, decimalsOf } from '../../../lib/countries'
import { useI18n } from '../../../lib/i18n'
import type { Paginated, Product } from '../../../lib/types'
import { calculate, unscale } from '../../pos/cart'
import { useCompany } from '../data'

// Sizes in millimetres. A roll has one label per page; a sheet has `columns` × `rows` labels on A4.
const sizes = {
  '50x25': { label: 'Roll 50 × 25 mm', w: 50, h: 25 },
  '40x30': { label: 'Roll 40 × 30 mm', w: 40, h: 30 },
  '38x25': { label: 'Roll 38 × 25 mm', w: 38, h: 25 },
  a24: { label: 'A4 sheet, 24 labels (70 × 37 mm)', w: 70, h: 37, columns: 3, rows: 8, top: 0.5, left: 0, gap: 0 },
  a40: { label: 'A4 sheet, 40 labels (52.5 × 29.7 mm)', w: 52.5, h: 29.7, columns: 4, rows: 10, top: 0, left: 0, gap: 0 },
  a65: { label: 'A4 sheet, 65 labels (38.1 × 21.2 mm)', w: 38.1, h: 21.2, columns: 5, rows: 13, top: 10.7, left: 4.75, gap: 2.5 },
} as Record<string, { label: string; w: number; h: number; columns?: number; rows?: number; top?: number; left?: number; gap?: number }>

type Item = { id: number; name: string; name_ar: string | null; unit: string; barcode: string | null; price: string; count: string }
type Options = { size: string; price: boolean; shop: boolean; skip: string }

export function Labels() {
  const { t } = useI18n()
  const { company, canHere } = useCompany()
  const client = useQueryClient()
  const places = decimalsOf(company.currency)
  const [items, setItems] = useState<Item[]>([])
  const [options, setOptions] = useState<Options>(() => ({ size: '50x25', price: true, shop: true, skip: '', ...JSON.parse(localStorage.getItem('labels') ?? '{}') }))
  const set = (patch: Partial<Options>) => setOptions((o) => { const next = { ...o, ...patch }; localStorage.setItem('labels', JSON.stringify({ ...next, skip: '' })); return next })
  const [text, setText] = useState('')
  const search = text.trim()
  const { data, error } = useQuery({ queryKey: ['master', company.id, 'products', 'labels', search], enabled: search !== '', queryFn: async () => (await api.get<Paginated<Product>>('products', { params: { company_id: company.id, search } })).data.data })
  const add = (p: Product) => {
    // The shelf price always includes VAT, also when it is added at the till.
    const priced = (price: string) => unscale(calculate([{ price, quantity: '1', discount: '0', rate: String(p.tax_group.rate), includesTax: p.price_includes_tax }], '0', places).total, places)
    const fresh = p.units.filter((u) => !items.some((i) => i.id === u.id)).map((u) => ({ id: u.id, name: p.name, name_ar: p.name_ar, unit: u.unit.name, barcode: u.barcode, price: priced(String(u.selling_price)), count: u.is_base ? '1' : '0' }))
    setItems([...items, ...fresh])
    setText('')
  }
  const make = useMutation({
    mutationFn: async (ids: number[]) => (await api.post<{ data: Record<number, string> }>('products/barcodes', { company_id: company.id, unit_ids: ids })).data.data,
    onSuccess: (made) => { setItems((all) => all.map((i) => ({ ...i, barcode: i.barcode ?? made[i.id] ?? null }))); void client.invalidateQueries({ queryKey: ['master', company.id] }) },
  })
  const usable = (i: Item) => !!i.barcode && code128(i.barcode) !== null
  const labels = items.flatMap((i) => (usable(i) ? Array.from({ length: Math.min(1000, Math.floor(Number(i.count)) || 0) }, () => i) : []))
  const missing = items.filter((i) => !i.barcode)
  const sheet = !!sizes[options.size].columns
  return (
    <>
      <PageHeader title="Barcode Labels" subtitle="Print labels for your shelves and products" />
      <div className="grid items-start gap-6 lg:grid-cols-[1fr_20rem]">
        <div className="space-y-4">
          <ErrorNote message={error || make.error ? readError(error ?? make.error).message : undefined} />
          <div className="relative">
            <Search size={16} className="absolute start-3 top-3 text-slate-400" />
            <Input className="ps-9" placeholder={t('Scan a barcode or search to add a product')} aria-label={t('Scan a barcode or search to add a product')} value={text} onChange={(e) => setText(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter' && data?.length === 1) add(data[0]) }} />
            {search !== '' && !!data && (
              <ul className="absolute inset-x-0 top-11 z-10 max-h-72 overflow-y-auto rounded-md border border-slate-200 bg-white shadow-lg">
                {data.map((p) => <li key={p.id}><button type="button" onClick={() => add(p)} className="flex w-full justify-between gap-4 px-3 py-2 text-start text-sm hover:bg-brand-soft"><bdi>{p.name}</bdi><span className="font-mono text-xs text-slate-400">{p.sku}</span></button></li>)}
                {!data.length && <li className="px-3 py-2 text-sm text-slate-500">{t('Not found')}</li>}
              </ul>
            )}
          </div>
          {items.length ? <Table rows={items} columns={[
            { header: 'Product', cell: (i) => <><p>{i.name}</p><p className="text-xs text-slate-500">{i.unit}</p></> },
            { header: 'Barcode', cell: (i) => i.barcode ? <><p className="font-mono text-xs">{i.barcode}</p>{!usable(i) && <p className="text-xs text-red-600">{t('Cannot be printed as a barcode')}</p>}</> : <span className="text-xs text-amber-700">{t('No barcode yet')}</span> },
            { header: 'Price with VAT', cell: (i) => <span dir="ltr">{amount(company.currency, i.price)}</span> },
            { header: 'Number of labels', cell: (i) => <Input type="number" min={0} max={1000} step={1} className="w-24!" aria-label={`${t('Number of labels')} ${i.name} ${i.unit}`} value={i.count} onChange={(e) => setItems(items.map((x) => (x.id === i.id ? { ...x, count: e.target.value } : x)))} /> },
            { header: '', cell: (i) => <Button variant="ghost" className="px-2! text-red-600!" aria-label={`${t('Remove')} ${i.name} ${i.unit}`} onClick={() => setItems(items.filter((x) => x.id !== i.id))}><Trash2 size={16} /></Button> },
          ]} /> : <p className="rounded-lg border border-dashed border-slate-300 py-12 text-center text-sm text-slate-500">{t('No products added yet')}</p>}
          {missing.length > 0 && canHere('products.manage') && <Button disabled={make.isPending} onClick={() => make.mutate(missing.map((i) => i.id))}>{t('Create the missing barcodes')} ({missing.length})</Button>}
        </div>
        <Panel title="Label">
          <div className="space-y-4">
            <Field label="Label size">{(id) => <Select id={id} value={options.size} onChange={(e) => set({ size: e.target.value })}>{Object.entries(sizes).map(([k, s]) => <option key={k} value={k}>{t(s.label)}</option>)}</Select>}</Field>
            {sheet && <Field label="Labels already used on the first sheet">{(id) => <Input id={id} type="number" min={0} max={64} placeholder="0" value={options.skip} onChange={(e) => set({ skip: e.target.value })} />}</Field>}
            <div className="flex items-center justify-between text-sm"><span>{t('Show the price')}</span><Switch checked={options.price} onChange={(v) => set({ price: v })} label={t('Show the price')} /></div>
            <div className="flex items-center justify-between text-sm"><span>{t('Show the shop name')}</span><Switch checked={options.shop} onChange={(v) => set({ shop: v })} label={t('Show the shop name')} /></div>
            {labels[0] && <div className="overflow-hidden rounded border border-slate-300 bg-white" style={{ width: `${sizes[options.size].w}mm`, height: `${sizes[options.size].h}mm` }}><Label item={labels[0]} options={options} /></div>}
            <div className="flex items-center justify-between"><span className="text-sm text-slate-600">{labels.length} {t('labels')}</span>{labels.length > 0 && <PrintAction><LabelPages labels={labels} options={options} /></PrintAction>}</div>
            <p className="text-xs text-slate-500">{t('In the print window choose the same paper size, no margins, and 100% scale.')}</p>
          </div>
        </Panel>
      </div>
    </>
  )
}

function Label({ item, options }: { item: Item; options: Options }) {
  const { company } = useCompany()
  const small = sizes[options.size].h < 24
  return (
    <div dir="ltr" className={`flex h-full w-full flex-col items-center justify-between overflow-hidden bg-white px-[1.5mm] py-[1mm] text-center leading-tight text-black ${small ? 'text-[6.5pt]' : 'text-[7.5pt]'}`}>
      {options.shop && <p className="w-full truncate font-semibold">{company.name}</p>}
      <p className="w-full truncate">{item.name} <bdi>{item.name_ar}</bdi></p>
      <Barcode text={item.barcode!} className="min-h-0 w-full flex-1 py-[0.5mm]" />
      <p className="flex w-full items-baseline justify-between gap-1"><span className="font-mono">{item.barcode}</span>{options.price && <b className={small ? 'text-[8pt]' : 'text-[10pt]'}>{company.currency} {amount(company.currency, item.price)}</b>}</p>
    </div>
  )
}

function LabelPages({ labels, options }: { labels: Item[]; options: Options }) {
  const s = sizes[options.size]
  const per = (s.columns ?? 1) * (s.rows ?? 1)
  const skip = s.columns ? Math.min(per - 1, Math.max(0, Math.floor(Number(options.skip)) || 0)) : 0
  const cells: (Item | null)[] = [...Array<null>(skip).fill(null), ...labels]
  const pages = Array.from({ length: Math.ceil(cells.length / per) }, (_, i) => cells.slice(i * per, (i + 1) * per))
  return (
    <>
      <style>{`@page label { size: ${s.columns ? 'A4' : `${s.w}mm ${s.h}mm`}; margin: 0 }`}</style>
      {pages.map((page, p) => (
        <div key={p} style={{ page: 'label', breakAfter: p < pages.length - 1 ? 'page' : 'auto', boxSizing: 'border-box', overflow: 'hidden', height: s.columns ? '296.9mm' : `${s.h - 0.1}mm`, padding: s.columns ? `${s.top}mm 0 0 ${s.left}mm` : 0 }}>
          <div dir="ltr" style={{ display: 'grid', gridTemplateColumns: `repeat(${s.columns ?? 1}, ${s.w}mm)`, gridAutoRows: `${s.columns ? s.h - (s.top ? 0 : 0.02) : s.h - 0.1}mm`, columnGap: `${s.gap ?? 0}mm` }}>
            {page.map((item, i) => <div key={i} className="overflow-hidden">{item && <Label item={item} options={options} />}</div>)}
          </div>
        </div>
      ))}
    </>
  )
}
