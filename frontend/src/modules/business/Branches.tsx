import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { FormSheet, type FieldDef, type Values } from '../../components/FormSheet'
import { Badge, Button, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import type { Branch } from '../../lib/types'
import { useBranches, useCompanies, useMe } from './data'

export function Branches() {
  const { t } = useI18n()
  const { can } = useMe()
  const { me } = useMe()
  const { data, isLoading, error } = useBranches()
  const limit = me.subscription.limits?.branches
  const full = limit != null && (data?.filter((b) => b.is_active).length ?? 0) >= limit
  const { data: companies } = useCompanies()
  const client = useQueryClient()
  const [editing, setEditing] = useState<Branch | 'new' | null>(null)
  const isNew = editing === 'new'
  const fields: FieldDef[] = [
    ...(isNew ? [{ name: 'company_id', label: 'Company', type: 'select', required: true, options: companies?.filter((c) => c.is_active).map((c) => ({ value: c.id, label: c.name })) } as FieldDef] : []),
    { name: 'name', label: 'Name', required: true },
    { name: 'name_ar', label: 'Name (Arabic)', rtl: true },
    { name: 'code', label: 'Code', required: true, upper: true, half: true, placeholder: 'RUH', hint: 'Used in document numbers' },
    { name: 'phone', label: 'Phone', half: true },
    { name: 'address', label: 'Address' },
    { name: 'city', label: 'City' },
    { name: 'receipt_header', label: 'Receipt header' },
    { name: 'receipt_footer', label: 'Receipt footer' },
    { name: 'receipt_width', label: 'Receipt paper', type: 'select', required: true, half: true, hint: 'For bills from the POS', options: [{ value: 58, label: '58 mm' }, { value: 80, label: '80 mm' }, { value: 110, label: '110 mm' }] },
    { name: 'document_paper', label: 'Document paper', type: 'select', required: true, half: true, hint: 'For invoices, quotations and other documents', options: [
      { value: 'a4', label: 'A4' }, { value: 'a5', label: 'A5' }, { value: 'dot', label: t('Dot matrix, full page (9.5 × 11 in)') }, { value: 'dot-half', label: t('Dot matrix, half page (9.5 × 5.5 in)') },
    ] },
    { name: 'is_active', label: 'Active', type: 'switch' },
  ]
  const save = async (values: Values) => {
    await (isNew ? api.post('branches', values) : api.put(`branches/${(editing as Branch).id}`, values))
    await client.invalidateQueries()
  }
  return (
    <>
      <PageHeader title="Branches" subtitle="Manage store locations and receipt details" action={can('branches.manage') && !full ? 'Add Branch' : undefined} onAction={() => setEditing('new')} />
      {full && can('branches.manage') && <p className="mb-4 text-sm text-slate-500">Your plan includes {limit} active branches. Contact us to add more.</p>}
      <Table rows={data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Code', cell: (b) => <span className="font-mono">{b.code}</span> },
        { header: 'Name', cell: (b) => <><p className="font-medium">{b.name}</p>{b.name_ar && <p className="text-xs text-slate-500"><bdi>{b.name_ar}</bdi></p>}</> },
        { header: 'Company', cell: (b) => b.company.name },
        { header: 'City', cell: (b) => b.city ?? '–' },
        { header: 'Status', cell: (b) => <Badge tone={b.is_active ? 'green' : 'slate'}>{t(b.is_active ? 'Active' : 'Inactive')}</Badge> },
        { header: '', cell: (b) => b.can_manage && <Button variant="ghost" onClick={() => setEditing(b)}>{t('Edit')}</Button> },
      ]} />
      {editing && <FormSheet title={isNew ? 'Add Branch' : 'Edit Branch'} fields={fields} onSubmit={save} onClose={() => setEditing(null)}
        initial={isNew ? { is_active: true, receipt_width: 80, document_paper: 'a4', company_id: companies?.length === 1 ? companies[0].id : undefined } : { ...(editing as Branch) }} />}
    </>
  )
}
