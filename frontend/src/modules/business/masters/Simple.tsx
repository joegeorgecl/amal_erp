import type { FieldDef } from '../../../components/FormSheet'
import { MasterPage, Names } from '../../../components/MasterPage'
import { Badge } from '../../../components/ui'
import type { Category, Master, TaxGroup, Unit } from '../../../lib/types'
import { useAll, useCompany } from '../data'

const names: FieldDef[] = [
  { name: 'name', label: 'Name', required: true },
  { name: 'name_ar', label: 'Name (Arabic)', rtl: true },
]
const option = (r: Master) => ({ value: r.id, label: r.name })

export function Categories() {
  const { canHere } = useCompany()
  const { data: all } = useAll<Category>('categories')
  const { data: taxes } = useAll<TaxGroup>('tax-groups')
  return <MasterPage<Category> path="categories" title="Categories" subtitle="Group your products" singular="Category" canManage={canHere('products.manage')}
    columns={[
      { header: 'Name', cell: (r) => <Names row={r} /> },
      { header: 'Parent category', cell: (r) => all?.find((c) => c.id === r.parent_id)?.name ?? '–' },
      { header: 'Default tax group', cell: (r) => taxes?.find((x) => x.id === r.tax_group_id)?.name ?? '–' },
    ]}
    fields={[...names,
      { name: 'parent_id', label: 'Parent category', type: 'select', hint: 'Leave empty for a main category', options: all?.map(option) },
      { name: 'tax_group_id', label: 'Default tax group', type: 'select', hint: 'Filled in for new products in this category', options: taxes?.filter((x) => x.is_active).map(option) },
    ]} />
}

export function Brands() {
  const { canHere } = useCompany()
  return <MasterPage<Master> path="brands" title="Brands" subtitle="Manage product brands" singular="Brand" canManage={canHere('products.manage')} columns={[{ header: 'Name', cell: (r) => <Names row={r} /> }]} fields={names} />
}

export function UnitGroups() {
  const { canHere } = useCompany()
  return <MasterPage<Master> path="unit-groups" title="Unit Groups" subtitle="Kinds of measurement, such as weight or volume" singular="Unit Group" canManage={canHere('products.manage')} columns={[{ header: 'Name', cell: (r) => <Names row={r} /> }]} fields={names} />
}

export function Units() {
  const { canHere } = useCompany()
  const { data: groups } = useAll<Master>('unit-groups')
  return <MasterPage<Unit> path="units" title="Units" subtitle="How products are counted, weighed and measured" singular="Unit" canManage={canHere('products.manage')}
    columns={[
      { header: 'Code', cell: (r) => <span className="font-mono">{r.code}</span> },
      { header: 'Name', cell: (r) => <Names row={r} /> },
      { header: 'Unit group', cell: (r) => groups?.find((g) => g.id === r.unit_group_id)?.name ?? '–' },
      { header: 'Conversion', cell: (r) => r.factor ?? 'Set per product' },
    ]}
    defaults={{ allows_decimals: false }}
    fields={[...names,
      { name: 'code', label: 'Code', required: true, upper: true, half: true, placeholder: 'KG' },
      { name: 'unit_group_id', label: 'Unit group', type: 'select', required: true, half: true, options: groups?.map(option) },
      { name: 'factor', label: 'Conversion', type: 'number', hint: 'How many basic units it contains: a dozen is 12, a gram is 0.001 kg. Leave empty if it differs per product, like a carton.' },
      { name: 'allows_decimals', label: 'Allow part quantities', type: 'switch', hint: 'For goods sold by weight or length, such as 1.25 kg' },
    ]} />
}

const taxCategories = [['S', 'Standard rate'], ['Z', 'Zero rated'], ['E', 'Exempt'], ['O', 'Outside the scope of tax']].map(([value, label]) => ({ value, label }))

export function TaxGroups() {
  const { canHere } = useCompany()
  return <MasterPage<TaxGroup> path="tax-groups" title="Tax Groups" subtitle="VAT rates used on products" singular="Tax Group" canManage={canHere('settings.manage')}
    columns={[
      { header: 'Name', cell: (r) => <Names row={r} /> },
      { header: 'Rate', cell: (r) => `${r.rate}%` },
      { header: 'Tax category', cell: (r) => <Badge>{taxCategories.find((c) => c.value === r.category)?.label}</Badge> },
    ]}
    defaults={{ category: 'S' }}
    fields={[...names,
      { name: 'category', label: 'Tax category', type: 'select', required: true, half: true, options: taxCategories },
      { name: 'rate', label: 'Rate', type: 'number', required: true, half: true, hint: 'Percent. Use 0 unless it is the standard rate.' },
      { name: 'exemption_reason', label: 'Reason for no tax', hint: 'Printed on tax invoices', show: (v) => v.category !== 'S' },
    ]} />
}
