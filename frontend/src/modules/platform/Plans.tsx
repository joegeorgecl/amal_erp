import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { FormSheet, type FieldDef, type Values } from '../../components/FormSheet'
import { Badge, Button, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import type { Plan } from '../../lib/types'

export const usePlans = () => useQuery({ queryKey: ['plans'], queryFn: async () => (await api.get<{ data: Plan[] }>('platform/plans')).data.data })

const fields: FieldDef[] = [
  { name: 'name', label: 'Plan name', required: true },
  { name: 'monthly_price', label: 'Monthly price', type: 'number', required: true, half: true },
  { name: 'annual_price', label: 'Annual price', type: 'number', required: true, half: true },
  { name: 'currency', label: 'Currency', required: true, upper: true, half: true },
  { name: 'trial_days', label: 'Trial days', type: 'number', required: true, half: true },
  { name: 'max_companies', label: 'Company limit', type: 'number', half: true, hint: 'Leave empty for unlimited' },
  { name: 'max_branches', label: 'Branch limit', type: 'number', half: true, hint: 'Leave empty for unlimited' },
  { name: 'max_users', label: 'User limit', type: 'number', half: true, hint: 'Leave empty for unlimited' },
  { name: 'is_active', label: 'Active', type: 'switch', hint: 'Inactive plans cannot be given to new customers' },
]

export function Plans() {
  const { data, isLoading, error } = usePlans()
  const client = useQueryClient()
  const [editing, setEditing] = useState<Plan | 'new' | null>(null)
  const save = async (values: Values) => {
    await (editing === 'new' ? api.post('platform/plans', values) : api.put(`platform/plans/${(editing as Plan).id}`, values))
    await client.invalidateQueries({ queryKey: ['plans'] })
  }
  return (
    <>
      <PageHeader title="Plans" subtitle="Prices and limits for your customers" action="Add Plan" onAction={() => setEditing('new')} />
      <Table rows={data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Name', cell: (p) => <span className="font-medium">{p.name}</span> },
        { header: 'Monthly', cell: (p) => `${p.currency} ${p.monthly_price}` },
        { header: 'Annual', cell: (p) => `${p.currency} ${p.annual_price}` },
        { header: 'Companies', cell: (p) => p.max_companies ?? '∞' },
        { header: 'Branches', cell: (p) => p.max_branches ?? '∞' },
        { header: 'Users', cell: (p) => p.max_users ?? '∞' },
        { header: 'Status', cell: (p) => <Badge tone={p.is_active ? 'green' : 'slate'}>{p.is_active ? 'Active' : 'Inactive'}</Badge> },
        { header: '', cell: (p) => <Button variant="ghost" onClick={() => setEditing(p)}>Edit</Button> },
      ]} />
      {editing && <FormSheet title={editing === 'new' ? 'Add Plan' : 'Edit Plan'} fields={fields} onSubmit={save} onClose={() => setEditing(null)}
        initial={editing === 'new' ? { currency: 'SAR', trial_days: 14, monthly_price: 0, annual_price: 0, is_active: true } : { ...editing }} />}
    </>
  )
}
