import { useQueryClient } from '@tanstack/react-query'
import { CircleCheck, Download, FileSpreadsheet, TriangleAlert, Upload } from 'lucide-react'
import { useRef, useState } from 'react'
import { Button, ErrorNote, Field, Select, Sheet } from '../../../components/ui'
import { api, readError } from '../../../lib/api'
import { useI18n } from '../../../lib/i18n'
import { readFile, saveFile } from '../../../lib/spreadsheet'
import type { Category, Master, Paginated, Product, TaxGroup, Unit } from '../../../lib/types'
import { useAll, useBranches, useCompany, useMe } from '../data'

/** The columns of the file. The export writes the same ones, so an exported file can be changed and imported again. */
const columns: { key: string; title: string; ar: string; other?: string[]; help: string; width: number }[] = [
  { key: 'name', title: 'Name', ar: 'الاسم', other: ['product', 'product name', 'item', 'item name', 'اسم المنتج'], help: 'Needed. The name on the receipt.', width: 30 },
  { key: 'name_ar', title: 'Name (Arabic)', ar: 'الاسم بالعربية', other: ['arabic name', 'name arabic', 'الاسم بالعربي'], help: '', width: 24 },
  { key: 'sku', title: 'SKU', ar: 'رمز المنتج', other: ['code', 'item code', 'product code'], help: 'Your own code for the product. Empty: we give it a number.', width: 14 },
  { key: 'type', title: 'Type', ar: 'النوع', help: 'Stock or Service. Empty: Stock.', width: 10 },
  { key: 'category', title: 'Category', ar: 'الفئة', other: ['التصنيف'], help: 'A new category is added for you. Write "Drinks > Water" for a category inside another.', width: 20 },
  { key: 'brand', title: 'Brand', ar: 'العلامة التجارية', help: 'A new brand is added for you.', width: 16 },
  { key: 'tax_group', title: 'Tax group', ar: 'مجموعة الضريبة', other: ['tax', 'vat', 'tax rate', 'vat rate', 'الضريبة'], help: 'The name or the rate, such as 15%. Empty: the tax of the category, or your usual tax.', width: 16 },
  { key: 'price_includes_tax', title: 'Prices include tax', ar: 'الأسعار تشمل الضريبة', other: ['tax included', 'price includes tax'], help: 'Yes or No. Empty: Yes.', width: 18 },
  { key: 'unit', title: 'Unit', ar: 'الوحدة', other: ['uom'], help: 'Empty: Piece. For a carton of the same product add another row with the same SKU or name.', width: 12 },
  { key: 'factor', title: 'Contains', ar: 'يحتوي', other: ['pack size', 'pieces per unit'], help: '1 for the basic unit. For a carton, how many pieces are in it.', width: 10 },
  { key: 'selling_price', title: 'Selling price', ar: 'سعر البيع', other: ['price', 'sale price', 'retail price', 'السعر'], help: 'Needed. For one of this unit.', width: 14 },
  { key: 'wholesale_price', title: 'Wholesale price', ar: 'سعر الجملة', help: '', width: 16 },
  { key: 'barcode', title: 'Barcode', ar: 'الباركود', other: ['ean', 'upc', 'gtin'], help: 'Each unit can have its own.', width: 18 },
  { key: 'cost_price', title: 'Cost price', ar: 'سعر التكلفة', other: ['cost', 'purchase price', 'التكلفة'], help: 'What you pay for one basic unit, before tax.', width: 12 },
  { key: 'reorder_level', title: 'Reorder level', ar: 'حد إعادة الطلب', help: 'Warn when stock falls to this quantity.', width: 14 },
  { key: 'opening_stock', title: 'Opening stock', ar: 'المخزون الافتتاحي', other: ['stock', 'quantity', 'qty', 'opening quantity', 'الكمية'], help: 'How many basic units are on the shelf now. Only for products without stock history.', width: 14 },
  { key: 'is_active', title: 'Active', ar: 'نشط', help: 'Yes or No. Empty: Yes.', width: 8 },
]
const MOST_ROWS = 5000
const plainText = (s: string) => s.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim()
const known = new Map(columns.flatMap((c) => [c.title, c.ar, c.key, ...(c.other ?? [])].map((n) => [plainText(n), c.key] as const)))

type Row = Record<string, string | number>
type File_ = { name: string; rows: Row[]; unused: string[] }
type Check = { products: { rows: number[]; new: boolean }[]; problems: { row: number; name: string; message: string }[]; bad_products: number; new_categories: string[]; new_brands: string[] }

/** Finds the headings and gives every row its number in Excel. */
function understand(name: string, sheet: string[][]): File_ {
  const at = sheet.findIndex((r) => r.some((c) => c.trim()))
  const keys = (sheet[at] ?? []).map((c) => known.get(plainText(c)))
  if (!keys.includes('name') && !keys.includes('sku')) throw new Error('The first row must have the column names, such as Name and Selling price. Download the sample file to see them.')
  const twice = keys.findIndex((k, i) => k && keys.indexOf(k) !== i)
  if (twice >= 0) throw new Error(`Two columns mean the same: "${sheet[at][keys.indexOf(keys[twice])]}" and "${sheet[at][twice]}". Remove one of them.`)
  const rows = sheet.flatMap((cells, i): Row[] => {
    if (i <= at || !cells.some((c, j) => keys[j] && c.trim())) return []
    const row: Row = { row: i + 1 }
    keys.forEach((k, j) => { if (k && cells[j]?.trim()) row[k] = cells[j].trim() })
    return [row]
  })
  if (!rows.length) throw new Error('This file has no products.')
  if (rows.length > MOST_ROWS) throw new Error(`This file has ${rows.length} rows. At most ${MOST_ROWS} fit in one file, so split it into smaller ones.`)
  return { name, rows, unused: (sheet[at] ?? []).filter((c, j) => c.trim() && !keys[j]) }
}

export function ProductTools() {
  const { t } = useI18n()
  const { company } = useCompany()
  const [open, setOpen] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const { data: categories } = useAll<Category>('categories')

  const exportAll = async () => {
    setBusy(true); setError('')
    try {
      const products: Product[] = []
      for (let page = 1, last = 1; page <= last; page++) {
        const { data } = await api.get<Paginated<Product>>('products', { params: { company_id: company.id, all: 1, page } })
        products.push(...data.data); last = data.last_page
      }
      const path = (id: number | null): string => { const c = categories?.find((x) => x.id === id); return c ? [c.parent_id ? path(c.parent_id) : '', c.name].filter(Boolean).join(' > ') : '' }
      const number = (v: string | number | null | undefined) => (v === null || v === undefined || v === '' ? null : Number(v))
      const yes = (v: boolean) => (v ? 'Yes' : 'No')
      await saveFile(`Products ${new Date().toLocaleDateString('en-CA')}`, [{ name: 'Products', widths: columns.map((c) => c.width), rows: [columns.map((c) => c.title), ...products.flatMap((p) => p.units.map((u) => {
        const all: Record<string, string | number | null> = {
          name: p.name, name_ar: p.name_ar, sku: p.sku, type: p.type === 'service' ? 'Service' : 'Stock', category: path(p.category_id) || p.category.name, brand: p.brand?.name ?? null, tax_group: p.tax_group.name, price_includes_tax: yes(p.price_includes_tax),
          unit: u.unit.name, factor: Number(u.factor), selling_price: number(u.selling_price), wholesale_price: number(u.wholesale_price), barcode: u.barcode, cost_price: number(p.cost_price), reorder_level: number(p.reorder_level), opening_stock: null, is_active: yes(p.is_active),
        }
        return columns.map((c) => all[c.key])
      }))] }])
    } catch (e) { setError(readError(e).message) }
    setBusy(false)
  }
  return (
    <>
      <Button disabled={busy || !categories} onClick={exportAll}><Download size={16} /> {t(busy ? 'Please wait…' : 'Export')}</Button>
      <Button onClick={() => setOpen(true)}><Upload size={16} /> {t('Import')}</Button>
      {error && <div className="w-full"><ErrorNote message={error} /></div>}
      {open && <Import onClose={() => setOpen(false)} />}
    </>
  )
}

function Import({ onClose }: { onClose: () => void }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const { can } = useMe()
  const client = useQueryClient()
  const picker = useRef<HTMLInputElement>(null)
  const { data: units } = useAll<Unit>('units')
  const { data: taxes } = useAll<TaxGroup>('tax-groups')
  const { data: categories } = useAll<Category>('categories')
  const { data: everyBranch } = useBranches()
  const branches = everyBranch?.filter((b) => b.company_id === company.id && b.is_active) ?? []
  const [file, setFile] = useState<File_ | null>(null)
  const [branch, setBranch] = useState(0)
  const [check, setCheck] = useState<Check | null>(null)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [done, setDone] = useState<{ created: number; updated: number; opening: number; of: number; finished: boolean } | null>(null)

  const hasStock = !!file?.rows.some((r) => r.opening_stock && Number(r.opening_stock) !== 0) && can('inventory.adjust')
  const chosen = branch || (branches.length === 1 ? branches[0].id : 0)
  const saving = !!done && !done.finished && busy

  const look = async (f: File_, branchId: number) => {
    setBusy(true); setError(''); setCheck(null)
    try { setCheck((await api.post<Check>('products/import', { company_id: company.id, branch_id: branchId || undefined, check: true, rows: f.rows })).data) } catch (e) { setError(readError(e).message) }
    setBusy(false)
  }
  const choose = async (chosenFile?: File) => {
    if (!chosenFile) return
    setError(''); setCheck(null); setDone(null); setFile(null)
    try {
      const f = understand(chosenFile.name, await readFile(chosenFile))
      setFile(f)
      const stock = f.rows.some((r) => r.opening_stock && Number(r.opening_stock) !== 0) && can('inventory.adjust')
      // With several branches the person says first which one has the stock.
      if (!stock || chosen) await look(f, stock ? chosen : 0)
    } catch (e) { setError((e as Error).message) }
  }

  const save = async () => {
    if (!file || !check) return
    const byRow = new Map(file.rows.map((r) => [r.row as number, r]))
    // Small parts, so there is progress to see and a slow connection does not run out of time. All rows of a product stay together.
    const parts: Row[][] = [[]]
    for (const p of check.products) {
      if (parts[parts.length - 1].length >= 100) parts.push([])
      parts[parts.length - 1].push(...p.rows.map((r) => byRow.get(r)!))
    }
    const sum = { created: 0, updated: 0, opening: 0, of: check.products.length, finished: false }
    setBusy(true); setError(''); setDone(sum)
    try {
      for (const rows of parts) {
        const { data } = await api.post<{ created: number; updated: number; opening: number }>('products/import', { company_id: company.id, branch_id: (hasStock && chosen) || undefined, check: false, rows })
        sum.created += data.created; sum.updated += data.updated; sum.opening += data.opening
        setDone({ ...sum })
      }
      setDone({ ...sum, finished: true })
    } catch (e) { setError(readError(e).message) }
    setBusy(false)
    await Promise.all([client.invalidateQueries({ queryKey: ['master', company.id] }), client.invalidateQueries({ queryKey: ['records'] })])
  }

  const sample = async () => {
    const example = (values: Record<string, string | number>) => columns.map((c) => values[c.key] ?? null)
    const tax = taxes?.find((x) => x.is_active)?.name ?? ''
    await saveFile('Products sample', [
      { name: 'Products', widths: columns.map((c) => c.width), rows: [columns.map((c) => c.title),
        example({ name: 'Water 1L', name_ar: 'ماء 1 لتر', sku: 'WATER1', category: 'Drinks', brand: 'Aqua', tax_group: tax, price_includes_tax: 'Yes', unit: 'Piece', factor: 1, selling_price: 2, barcode: '6281000000011', cost_price: 1.2, reorder_level: 24, opening_stock: 48 }),
        example({ name: 'Water 1L', sku: 'WATER1', unit: 'Carton', factor: 12, selling_price: 22, barcode: '6281000000028' }),
        example({ name: 'Gift wrapping', type: 'Service', category: 'Services', tax_group: tax, selling_price: 5 })] },
      { name: 'Help', widths: [22, 90], rows: [['Column', 'What to write'], ...columns.map((c) => [c.title, c.help]), [null, null], ['Your units', (units ?? []).filter((u) => u.is_active).map((u: Unit) => u.name).join(', ')], ['Your tax groups', (taxes ?? []).filter((x) => x.is_active).map((x: Master) => x.name).join(', ')], ['Your categories', (categories ?? []).filter((c) => c.is_active).slice(0, 200).map((c) => c.name).join(', ')],
        [null, null], ['Before you import', 'Delete the example rows on the first sheet.']] },
    ])
  }

  const created = check?.products.filter((p) => p.new).length ?? 0
  const updated = (check?.products.length ?? 0) - created
  const footer = done?.finished ? <Button variant="primary" onClick={onClose}>{t('Done')}</Button> : <>
    <Button disabled={saving} onClick={onClose}>{t('Cancel')}</Button>
    {check && !done && <Button variant="primary" disabled={busy || !check.products.length} onClick={save}>{t(check.bad_products ? 'Import only the good ones' : 'Import')} ({check.products.length})</Button>}
  </>
  return (
    <Sheet open wide title="Import products" onClose={() => !saving && onClose()} footer={footer}>
      <input ref={picker} type="file" accept=".xlsx,.csv" className="hidden" onChange={(e) => { choose(e.target.files?.[0]); e.target.value = '' }} />
      {done ? (
        <div className="space-y-3 py-6 text-center">
          {done.finished && <CircleCheck size={44} className="mx-auto text-brand" />}
          <p className="text-lg font-bold">{t(done.finished ? 'The import is finished' : saving ? 'Importing… Keep this page open.' : 'The import stopped')}</p>
          <div className="mx-auto h-2 max-w-sm overflow-hidden rounded-full bg-slate-100"><div className="h-full bg-brand transition-all" style={{ width: `${((done.created + done.updated) / Math.max(done.of, 1)) * 100}%` }} /></div>
          <p className="text-sm text-slate-600">{t('New products')}: {done.created} · {t('Changed products')}: {done.updated} · {t('With opening stock')}: {done.opening}</p>
          {!done.finished && !busy && <p className="text-sm text-slate-600">{t('What is counted here is saved. For the rest, choose the same file again.')}</p>}
        </div>
      ) : <>
        <div className="flex flex-wrap items-center gap-4 rounded-lg border border-dashed border-slate-300 p-5">
          <FileSpreadsheet size={32} className="text-brand" />
          <div className="min-w-48 flex-1">
            <p className="font-semibold">{file ? <bdi>{file.name}</bdi> : t('Choose your Excel file')}</p>
            <p className="text-sm text-slate-500">{file ? `${file.rows.length} ${t('rows')}` : t('Start with the sample file. It shows the columns and has a help page.')}</p>
          </div>
          <Button onClick={() => sample().catch(() => setError('The sample file could not be made.'))}><Download size={16} /> {t('Sample file')}</Button>
          <Button variant={file ? 'outline' : 'primary'} disabled={busy} onClick={() => picker.current?.click()}><Upload size={16} /> {t(file ? 'Choose again' : 'Choose file')}</Button>
        </div>
        {hasStock && branches.length > 1 && (
          <Field label="Which branch has the opening stock?" required>{(id) => (
            <Select id={id} value={branch} disabled={busy} onChange={(e) => { const b = Number(e.target.value); setBranch(b); if (b && file) look(file, b) }}>
              <option value={0}>{t('Select…')}</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </Select>
          )}</Field>
        )}
      </>}
      <ErrorNote message={error ? t(error) : undefined} />
      {busy && !done && <p className="py-4 text-center text-sm text-slate-500">{t('Checking the file…')}</p>}
      {check && !done && <>
        <div className="grid grid-cols-3 gap-3 text-center">
          {[['New products', created, 'text-green-700'], ['Changed products', updated, 'text-slate-800'], ['With a problem', check.bad_products, check.bad_products ? 'text-red-600' : 'text-slate-800']].map(([label, n, tone]) => (
            <div key={label} className="rounded-lg bg-slate-50 p-3"><p className={`text-2xl font-bold ${tone}`}>{n}</p><p className="text-xs text-slate-500">{t(String(label))}</p></div>
          ))}
        </div>
        {updated > 0 && <p className="text-sm text-slate-600">{t('Products you already have are changed. Empty cells leave them as they are.')}</p>}
        {check.new_categories.length > 0 && <p className="text-sm text-slate-600"><b>{t('New categories')}:</b> <bdi>{check.new_categories.join(', ')}</bdi></p>}
        {check.new_brands.length > 0 && <p className="text-sm text-slate-600"><b>{t('New brands')}:</b> <bdi>{check.new_brands.join(', ')}</bdi></p>}
        {file!.unused.length > 0 && <p className="text-sm text-amber-700"><b>{t('Columns we do not use')}:</b> <bdi>{file!.unused.join(', ')}</bdi></p>}
        {check.problems.length > 0 && (
          <div className="rounded-lg border border-red-200">
            <p className="flex items-center gap-2 border-b border-red-200 bg-red-50 px-4 py-2.5 text-sm font-semibold text-red-700"><TriangleAlert size={16} /> {t('Correct these in Excel, save, and choose the file again')}</p>
            <ul className="max-h-72 divide-y divide-slate-100 overflow-y-auto text-sm">
              {check.problems.slice(0, 200).map((p, i) => <li key={i} className="flex gap-4 px-4 py-2"><span className="w-16 shrink-0 text-slate-500">{t('Row')} {p.row}</span><span><b><bdi>{p.name}</bdi></b>{p.name && ' · '}<bdi>{p.message}</bdi></span></li>)}
              {check.problems.length > 200 && <li className="px-4 py-2 text-slate-500">+ {check.problems.length - 200}</li>}
            </ul>
          </div>
        )}
      </>}
    </Sheet>
  )
}
