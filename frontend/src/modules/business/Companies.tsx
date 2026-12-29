import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { FormSheet, type FieldDef, type Values } from '../../components/FormSheet'
import { Badge, Button, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { countries, currencies, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Company } from '../../lib/types'
import { useCompanies, useCompany, useMe } from './data'

const months = Array.from({ length: 12 }, (_, i) => ({ value: i + 1, label: new Date(2026, i, 1).toLocaleString('en', { month: 'long' }) }))
const steps = ['0.000', '0.005', '0.010', '0.050', '0.100', '0.250', '0.500', '1.000']
const modes: Record<string, string> = { nearest: 'To the nearest', down: 'Always down' }
const fieldsIn = (t: (text: string) => string): FieldDef[] => [
  { name: 'name', label: 'Name', required: true },
  { name: 'name_ar', label: 'Name (Arabic)', rtl: true },
  { name: 'registration_number', label: 'Registration number', half: true },
  { name: 'vat_number', label: 'VAT number', half: true, hint: 'Saudi Arabia: 15 digits, starting and ending with 3' },
  { name: 'country_code', label: 'Country', type: 'select', required: true, half: true, options: countries },
  { name: 'currency', label: 'Currency', type: 'select', required: true, half: true, options: currencies },
  { name: 'financial_year_start_month', label: 'Financial year starts', type: 'select', required: true, options: months },
  { name: 'round_to', label: 'Round bill totals to', type: 'select', required: true, half: true, options: steps.map((s) => ({ value: s, label: Number(s) ? plain(s) : t('No rounding') })), hint: 'The smallest coin your customers pay with. VAT does not change.' },
  { name: 'round_mode', label: 'How to round', type: 'select', required: true, half: true, options: Object.entries(modes).map(([value, label]) => ({ value, label: t(label) })), show: (v) => Number(v.round_to) > 0 },
  { name: 'address', label: 'Address' },
  { name: 'city', label: 'City', half: true },
  { name: 'phone', label: 'Phone', half: true },
  { name: 'email', label: 'Email', type: 'email' },
  { name: 'sales_terms', label: 'Terms and conditions', type: 'textarea', hint: 'Filled in on every new invoice, quotation and order. You can still change it there.' },
  { name: 'bank_name', label: 'Bank name', half: true, hint: 'Bank details are printed on invoices, quotations and orders' },
  { name: 'bank_account_name', label: 'Account holder', half: true, hint: 'Leave empty if it is the company name' },
  { name: 'bank_iban', label: 'IBAN', upper: true },
  { name: 'bank_account_number', label: 'Account number', half: true },
  { name: 'bank_swift', label: 'SWIFT or IFSC code', half: true, upper: true },
]

/** What customers on a one-company plan see instead of a list. */
export function CompanyProfile() {
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [editing, setEditing] = useState(false)
  const rows: [string, string | null | undefined][] = [
    ['Name', company.name], ['Name (Arabic)', company.name_ar], ['Registration number', company.registration_number], ['VAT number', company.vat_number],
    ['Country', countries.find((c) => c.value === company.country_code)?.label], ['Currency', company.currency],
    ['Financial year starts', months[(company.financial_year_start_month ?? 1) - 1].label],
    ['Round bill totals to', Number(company.round_to) ? `${plain(company.round_to!)} · ${t(modes[company.round_mode!])}` : t('No rounding')],
    ['Address', [company.address, company.city].filter(Boolean).join(', ')], ['Phone', company.phone], ['Email', company.email], ['Terms and conditions', company.sales_terms],
    ['Bank name', company.bank_name], ['Account holder', company.bank_account_name], ['IBAN', company.bank_iban], ['Account number', company.bank_account_number], ['SWIFT or IFSC code', company.bank_swift],
  ]
  return (
    <>
      <div className="flex items-start justify-between">
        <PageHeader title="Company Profile" subtitle="Your business details, shown on invoices and receipts" />
        {company.can_manage && <Button variant="primary" onClick={() => setEditing(true)}>{t('Edit')}</Button>}
      </div>
      <dl className="grid max-w-3xl rounded-lg border border-slate-200 sm:grid-cols-2">
        {rows.map(([label, value]) => <div key={label} className="border-b border-slate-100 p-4"><dt className="text-xs text-slate-500">{t(label)}</dt><dd className="mt-1 font-medium whitespace-pre-line">{value || '–'}</dd></div>)}
      </dl>
      {editing && <FormSheet title="Edit Company" fields={fieldsIn(t)} initial={{ ...company }} onClose={() => setEditing(false)}
        onSubmit={async (v) => { await api.put(`companies/${company.id}`, { ...v, is_active: true }); await client.invalidateQueries() }} />}
    </>
  )
}

export function Companies() {
  const { t } = useI18n()
  const { me, canTenantWide } = useMe()
  const { data, isLoading, error } = useCompanies()
  const client = useQueryClient()
  const [editing, setEditing] = useState<Company | 'new' | null>(null)
  const limit = me.subscription.limits?.companies
  const full = limit != null && (data?.filter((c) => c.is_active).length ?? 0) >= limit
  const save = async (values: Values) => {
    await (editing === 'new' ? api.post('companies', values) : api.put(`companies/${(editing as Company).id}`, values))
    await client.invalidateQueries()
  }
  return (
    <>
      <PageHeader title="Companies" subtitle="Add a company only for a separate legal business. For another shop, add a branch." action={canTenantWide('companies.manage') && !full ? 'Add Company' : undefined} onAction={() => setEditing('new')} />
      {full && <p className="mb-4 text-sm text-slate-500">Your plan includes {limit} {limit === 1 ? 'company' : 'companies'}. Contact us to add more.</p>}
      <Table rows={data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Name', cell: (c) => <><p className="font-medium">{c.name}</p>{c.name_ar && <p className="text-xs text-slate-500"><bdi>{c.name_ar}</bdi></p>}</> },
        { header: 'VAT number', cell: (c) => c.vat_number ?? '–' },
        { header: 'Currency', cell: (c) => c.currency },
        { header: 'Branches', cell: (c) => c.branches_count ?? '–' },
        { header: 'Status', cell: (c) => <Badge tone={c.is_active ? 'green' : 'slate'}>{t(c.is_active ? 'Active' : 'Inactive')}</Badge> },
        { header: '', cell: (c) => c.can_manage && <Button variant="ghost" onClick={() => setEditing(c)}>{t('Edit')}</Button> },
      ]} />
      {editing && <FormSheet title={editing === 'new' ? 'Add Company' : 'Edit Company'} fields={[...fieldsIn(t), { name: 'is_active', label: 'Active', type: 'switch' }]} onSubmit={save} onClose={() => setEditing(null)}
        initial={editing === 'new' ? { country_code: 'SA', currency: 'SAR', financial_year_start_month: 1, round_to: '0.000', round_mode: 'nearest', is_active: true } : { ...editing }} />}
    </>
  )
}
