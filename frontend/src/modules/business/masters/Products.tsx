import { Plus, Trash2 } from 'lucide-react'
import type { FieldErrors } from '../../../lib/api'
import { MasterPage, Names } from '../../../components/MasterPage'
import { Photo, PhotoField } from '../../../components/Photo'
import { Button, Input, Select } from '../../../components/ui'
import { money } from '../../../lib/countries'
import { useI18n } from '../../../lib/i18n'
import type { Category, Master, Product, ProductUnit, TaxGroup, Unit } from '../../../lib/types'
import { useAll, useCompany } from '../data'
import { ProductTools } from './ProductImport'

type Pack = Pick<ProductUnit, 'unit_id' | 'is_base' | 'factor' | 'selling_price' | 'wholesale_price' | 'min_price' | 'barcode'>
const option = (r: Master) => ({ value: r.id, label: r.name })

// Sizes and colours of one article share most details, which are changed on the article.
const single = (v: Record<string, unknown>) => !v.family_id

export function Products() {
  const { t } = useI18n()
  const { company, canHere } = useCompany()
  const { data: categories } = useAll<Category>('categories')
  const { data: brands } = useAll<Master>('brands')
  const { data: taxes } = useAll<TaxGroup>('tax-groups')
  const { data: units } = useAll<Unit>('units')
  const active = <T extends Master>(rows?: T[]) => rows?.filter((r) => r.is_active)
  const base = (p: Product) => p.units.find((u) => u.is_base)
  const manage = canHere('products.manage')
  return <MasterPage<Product> path="products" title="Products" subtitle="Manage what you sell, with prices and barcodes" singular="Product" canManage={manage} tools={manage && <ProductTools />}
    columns={[
      { header: 'SKU', cell: (p) => <span className="font-mono">{p.sku}</span> },
      { header: 'Name', cell: (p) => <div className="flex items-center gap-3"><Photo photo={p.photo} className="size-10 shrink-0 rounded-md border border-slate-200" /><div><Names row={p} /></div></div> },
      { header: 'Category', cell: (p) => p.category.name },
      { header: 'Units', cell: (p) => p.units.map((u) => u.unit.name).join(', ') },
      { header: 'Selling price', cell: (p) => money(company.currency, base(p)?.selling_price) },
      { header: 'Tax', cell: (p) => `${p.tax_group.rate}%` },
    ]}
    defaults={{
      type: 'stock', price_includes_tax: true, tracks_expiry: false, tracks_serials: false, category_id: active(categories)?.[0]?.id,
      tax_group_id: active(categories)?.[0]?.tax_group_id ?? active(taxes)?.[0]?.id,
      units: [{ unit_id: units?.find((u) => u.code === 'PCS')?.id ?? 0, is_base: true, factor: 1, selling_price: '', wholesale_price: null, min_price: null, barcode: null }] satisfies Pack[],
    }}
    toForm={(p) => ({ ...p, cost_price: p.cost_price === undefined ? undefined : Number(p.cost_price), units: p.units.map(({ unit_id, is_base, factor, selling_price, wholesale_price, min_price, barcode }) => ({ unit_id, is_base, factor, selling_price, wholesale_price, min_price, barcode })) })}
    fields={[
      { name: 'name', label: 'Name', required: true, show: single },
      { name: 'name_ar', label: 'Name (Arabic)', rtl: true, show: single },
      { name: 'category_id', label: 'Category', type: 'select', required: true, half: true, show: single, options: active(categories)?.map(option) },
      { name: 'brand_id', label: 'Brand', type: 'select', half: true, show: single, options: active(brands)?.map(option) },
      { name: 'sku', label: 'SKU', half: true, hint: 'Leave empty for an automatic number' },
      { name: 'type', label: 'Type', type: 'select', required: true, half: true, show: single, options: [{ value: 'stock', label: 'Stock item' }, { value: 'service', label: 'Service (no stock)' }] },
      { name: 'tax_group_id', label: 'Tax group', type: 'select', required: true, half: true, show: single, options: active(taxes)?.map(option) },
      { name: 'cost_price', label: 'Cost price', type: 'number', half: true, hint: 'For one basic unit, before tax' },
      { name: 'price_includes_tax', label: 'Prices include tax', type: 'switch', show: single, hint: 'Turn off if tax is added on top of the selling price' },
      { name: 'reorder_level', label: 'Reorder level', type: 'number', half: true, hint: 'Warn when stock falls to this quantity', show: (v) => v.type === 'stock' && single(v) },
      { name: 'max_stock', label: 'Maximum stock', type: 'number', half: true, hint: 'Warn when one branch has more than this', show: (v) => v.type === 'stock' },
      { name: 'tracks_expiry', label: 'Has an expiry date', type: 'switch', show: (v) => v.type === 'stock' && !v.tracks_serials, hint: 'For food, medicine and cosmetics. You enter the date when goods arrive, and the first to expire is sold first.' },
      { name: 'tracks_serials', label: 'Has a serial number (IMEI)', type: 'switch', show: (v) => v.type === 'stock' && !v.tracks_expiry, hint: 'For phones, laptops and other devices. You scan the number of each piece in the purchase when it arrives, and again when you sell it.' },
      { name: 'warranty_months', label: 'Warranty in months', type: 'number', show: (v) => v.type === 'stock' && !!v.tracks_serials, hint: 'Counted from the day of sale. Leave empty if there is none.' },
      { name: 'description', label: 'Description' },
    ]}
    extra={(values, set, errors) => <>{!single(values) && <p className="rounded-lg bg-brand-soft p-3 text-sm"><span className="font-semibold">{String(values.name)}</span><br />{t('This is one of several sizes or colours. Change the name, category and tax in Sizes & Colours.')}</p>}<PhotoField value={(values.photo as string) ?? null} onChange={(p) => set('photo', p)} error={errors.photo} /><Packs fixed={!single(values)} value={values.units as Pack[]} units={active(units) ?? []} onChange={(u) => set('units', u)} errors={errors} /></>} />
}

function Packs({ value, units, onChange, errors, fixed }: { fixed: boolean; value: Pack[]; units: Unit[]; onChange: (p: Pack[]) => void; errors: FieldErrors }) {
  const { t } = useI18n()
  const update = (i: number, patch: Partial<Pack>) => onChange(value.map((p, j) => (j === i ? { ...p, ...patch } : p)))
  const baseName = units.find((u) => u.id === value.find((p) => p.is_base)?.unit_id)?.name ?? ''
  const messages = [...new Set(Object.entries(errors).filter(([k]) => k.startsWith('units')).map(([, v]) => v))]
  return (
    <fieldset className="space-y-3 rounded-lg border border-slate-200 p-4">
      <legend className="px-1 text-sm font-semibold">{t('Units, prices and barcodes')}</legend>
      <p className="text-xs text-slate-500">{t('The first line is the basic unit in which stock is counted. Add lines for packs, such as a carton of 24.')}</p>
      {value.map((p, i) => (
        <div key={i} className="space-y-2 rounded-md bg-slate-50 p-3">
          <div className="grid grid-cols-[1fr_1fr_auto] items-end gap-2">
            <label className="text-xs text-slate-600">{t(p.is_base ? 'Basic unit' : 'Pack')}
              <Select required disabled={fixed && p.is_base} className="mt-1" value={p.unit_id || ''} onChange={(e) => { const unit = units.find((u) => u.id === Number(e.target.value)); update(i, { unit_id: unit?.id ?? 0, ...(p.is_base || !unit?.factor || unit.factor <= 1 ? {} : { factor: unit.factor }) }) }}>
                <option value="">{t('Select…')}</option>
                {units.filter((u) => u.id === p.unit_id || !value.some((x) => x.unit_id === u.id)).map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
              </Select></label>
            <label className="text-xs text-slate-600">{t('Contains')} {!p.is_base && baseName && `(${baseName})`}
              <Input required className="mt-1" type="number" min="0.000001" step="any" disabled={p.is_base} value={p.factor} onChange={(e) => update(i, { factor: e.target.value as unknown as number })} /></label>
            <button type="button" aria-label={t('Delete')} disabled={p.is_base} onClick={() => onChange(value.filter((_, j) => j !== i))} className="mb-1 rounded p-2 text-red-600 hover:bg-red-50 disabled:invisible"><Trash2 size={16} /></button>
          </div>
          <div className="grid grid-cols-2 gap-2">
            <label className="text-xs text-slate-600">{t('Selling price')} *<Input required className="mt-1" type="number" min="0" step="any" value={p.selling_price} onChange={(e) => update(i, { selling_price: e.target.value })} /></label>
            <label className="text-xs text-slate-600">{t('Wholesale price')}<Input className="mt-1" type="number" min="0" step="any" value={p.wholesale_price ?? ''} onChange={(e) => update(i, { wholesale_price: e.target.value || null })} /></label>
            <label className="text-xs text-slate-600">{t('Lowest price')}<Input className="mt-1" type="number" min="0" step="any" value={p.min_price ?? ''} onChange={(e) => update(i, { min_price: e.target.value || null })} /></label>
            {/* Scanners press Enter after the code, which must not save the form. */}
            <label className="text-xs text-slate-600">{t('Barcode')}<Input className="mt-1" dir="ltr" value={p.barcode ?? ''} onChange={(e) => update(i, { barcode: e.target.value.trim() || null })} onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()} /></label>
          </div>
        </div>
      ))}
      <p className="text-xs text-slate-500">{t('Staff cannot sell below the lowest price, even with a discount. Only the owner can.')}</p>
      {messages.map((m) => <p key={m} role="alert" className="text-xs text-red-600">{m}</p>)}
      <Button onClick={() => onChange([...value, { unit_id: 0, is_base: false, factor: '' as unknown as number, selling_price: '', wholesale_price: null, min_price: null, barcode: null }])}><Plus size={16} /> {t('Add pack')}</Button>
    </fieldset>
  )
}
