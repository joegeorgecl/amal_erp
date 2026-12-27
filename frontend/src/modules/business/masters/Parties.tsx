import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { FormSheet, type FieldDef } from '../../../components/FormSheet'
import { MasterPage, Names } from '../../../components/MasterPage'
import { Badge, Button } from '../../../components/ui'
import { api } from '../../../lib/api'
import { countries, money, plain } from '../../../lib/countries'
import { useI18n } from '../../../lib/i18n'
import type { Party } from '../../../lib/types'
import { useCompany, useMe } from '../data'
import { today } from '../documents'

const contact: FieldDef[] = [
  { name: 'name', label: 'Name', required: true },
  { name: 'name_ar', label: 'Name (Arabic)', rtl: true },
  { name: 'code', label: 'Code', half: true, hint: 'Leave empty for an automatic code' },
  { name: 'mobile', label: 'Mobile', half: true },
  { name: 'email', label: 'Email', type: 'email' },
]
const business: FieldDef[] = [
  { name: 'vat_number', label: 'VAT number', half: true },
  { name: 'registration_number', label: 'Registration number', half: true },
]
const address: FieldDef[] = [
  { name: 'building_number', label: 'Building number', half: true },
  { name: 'street', label: 'Street', half: true },
  { name: 'district', label: 'District', half: true },
  { name: 'city', label: 'City', half: true },
  { name: 'postal_code', label: 'Postal code', half: true },
  { name: 'country_code', label: 'Country', type: 'select', half: true, options: countries },
]

type Opening = { amount: string; advance: boolean; date: string | null }

/** What somebody owed before the shop started with this system. Button and form for one row of the list. */
function OpeningBalance({ path, party }: { path: 'customers' | 'vendors'; party: Party }) {
  const { t } = useI18n()
  const client = useQueryClient()
  const [open, setOpen] = useState(false)
  const url = `${path}/${party.id}/opening-balance`
  const { data } = useQuery({ queryKey: ['opening-balance', url], enabled: open, gcTime: 0, queryFn: async () => (await api.get<Opening>(url)).data })
  const sides = path === 'customers' ? ['The customer owes you', 'You owe the customer (paid in advance)'] : ['You owe the vendor', 'The vendor owes you (you paid in advance)']
  return (
    <>
      <Button variant="ghost" onClick={() => setOpen(true)}>{t('Opening balance')}</Button>
      {open && data && <FormSheet title="Opening balance" description={party.name} onClose={() => setOpen(false)}
        initial={{ amount: Number(data.amount) ? plain(data.amount) : '', side: Number(data.advance), date: data.date ?? today() }}
        fields={[
          { name: 'side', label: 'Who owes', type: 'select', required: true, options: sides.map((label, value) => ({ value, label: t(label) })) },
          { name: 'amount', label: 'Amount', type: 'number', required: true, half: true, hint: t('Enter 0 to remove it') },
          { name: 'date', label: 'Date', type: 'date', required: true, half: true },
        ]}
        onSubmit={async (v) => { await api.put(url, { amount: v.amount, advance: v.side === 1, date: v.date }); await client.invalidateQueries() }} />}
    </>
  )
}

export const customerDefaults = (country?: string) => ({ type: 'B2C', price_level: 'retail', country_code: country })
export const customerFields: FieldDef[] = [
  { name: 'type', label: 'Type', type: 'select', required: true, half: true, options: [{ value: 'B2C', label: 'Individual (B2C)' }, { value: 'B2B', label: 'Business (B2B)' }] },
  { name: 'price_level', label: 'Price level', type: 'select', required: true, half: true, options: [{ value: 'retail', label: 'Retail' }, { value: 'wholesale', label: 'Wholesale' }] },
  ...contact,
  ...business.map((f) => ({ ...f, show: (v: Record<string, unknown>) => v.type === 'B2B' })),
  { name: 'credit_limit', label: 'Credit limit', type: 'number', hint: 'Needed for selling on credit. Leave empty if this customer always pays at once.', half: true },
  { name: 'credit_days', label: 'Days to pay', type: 'number', hint: 'Sets "Pay before" on new invoices, such as 30', half: true },
  ...address,
]

export function Customers() {
  const { can } = useMe()
  const { company, canHere } = useCompany()
  return <MasterPage<Party> path="customers" title="Customers" subtitle="Manage people and businesses you sell to" singular="Customer" canManage={can('customers.manage')}
    columns={[
      { header: 'Code', cell: (r) => <span className="font-mono">{r.code}</span> },
      { header: 'Name', cell: (r) => <Names row={r} /> },
      { header: 'Type', cell: (r) => <Badge tone={r.type === 'B2B' ? 'violet' : 'slate'}>{r.type}</Badge> },
      { header: 'Mobile', cell: (r) => <span dir="ltr">{r.mobile ?? '–'}</span> },
      { header: 'VAT number', cell: (r) => r.vat_number ?? '–' },
      { header: 'Credit limit', cell: (r) => money(company.currency, r.credit_limit) },
    ]}
    rowAction={canHere('accounting.journal.post') ? (r) => !r.is_walk_in && <OpeningBalance path="customers" party={r} /> : undefined}
    defaults={customerDefaults(company.country_code)} fields={customerFields} />
}

export function Vendors() {
  const { company, canHere } = useCompany()
  return <MasterPage<Party> path="vendors" title="Vendors" subtitle="Manage your suppliers" singular="Vendor" canManage={canHere('suppliers.manage')}
    columns={[
      { header: 'Code', cell: (r) => <span className="font-mono">{r.code}</span> },
      { header: 'Name', cell: (r) => <Names row={r} /> },
      { header: 'Mobile', cell: (r) => <span dir="ltr">{r.mobile ?? '–'}</span> },
      { header: 'VAT number', cell: (r) => r.vat_number ?? '–' },
      { header: 'City', cell: (r) => r.city ?? '–' },
    ]}
    rowAction={canHere('accounting.journal.post') ? (r) => <OpeningBalance path="vendors" party={r} /> : undefined}
    defaults={{ country_code: company.country_code }}
    fields={[...contact, ...business, { name: 'credit_days', label: 'Days to pay', type: 'number', hint: 'Sets "Pay before" on new purchase invoices, such as 30' }, ...address]} />
}
