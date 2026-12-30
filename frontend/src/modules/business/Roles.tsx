import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { FormSheet, type FieldDef, type Values } from '../../components/FormSheet'
import { Button, ErrorNote, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import type { Role } from '../../lib/types'
import { useCompanies, useMe, useRoles } from './data'

export function Roles() {
  const { t } = useI18n()
  const { can, canTenantWide } = useMe()
  const client = useQueryClient()
  const { data, isLoading, error } = useRoles()
  const { data: companies } = useCompanies()
  const [editing, setEditing] = useState<Role | 'new' | null>(null)
  const isNew = editing === 'new'
  const shared = canTenantWide('roles.manage')
  const remove = useMutation({ mutationFn: (id: number) => api.delete(`roles/${id}`), onSuccess: () => client.invalidateQueries({ queryKey: ['roles'] }) })
  const save = async (values: Values) => {
    await (isNew ? api.post('roles', values) : api.put(`roles/${(editing as Role).id}`, values))
    await client.invalidateQueries()
  }
  const fields: FieldDef[] = [
    { name: 'name', label: 'Name', required: true },
    { name: 'description', label: 'Description' },
    ...(isNew ? [{ name: 'company_id', label: 'Available to', type: 'select', required: !shared, hint: shared ? 'Leave empty to use this role in all companies' : undefined, options: companies?.map((c) => ({ value: c.id, label: c.name })) } as FieldDef] : []),
  ]
  return (
    <>
      <PageHeader title="Roles & Permissions" subtitle="Decide what each role is allowed to do" action={can('roles.manage') ? 'Add Role' : undefined} onAction={() => setEditing('new')} />
      <ErrorNote message={remove.error ? readError(remove.error).message : undefined} />
      <Table rows={data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Name', cell: (r) => <><p className="font-medium">{r.name}</p>{r.description && <p className="text-xs text-slate-500">{r.description}</p>}</> },
        { header: 'Available to', cell: (r) => r.company ?? t('All companies') },
        { header: 'Permissions', cell: (r) => r.permissions.length },
        { header: 'Employees', cell: (r) => r.employee_count },
        { header: '', cell: (r) => r.can_manage && <div className="flex justify-end gap-1">
          <Button variant="ghost" onClick={() => setEditing(r)}>{t('Edit')}</Button>
          {r.employee_count === 0 && <Button variant="danger" onClick={() => confirm(`Delete the role "${r.name}"?`) && remove.mutate(r.id)}>{t('Delete')}</Button>}
        </div> },
      ]} />
      {editing && <FormSheet title={isNew ? 'Add Role' : 'Edit Role'} fields={fields} onSubmit={save} onClose={() => setEditing(null)} initial={isNew ? { permissions: [] } : { ...(editing as Role) }}>
        {(values, set, errors) => <PermissionPicker value={values.permissions as string[]} onChange={(p) => set('permissions', p)} error={errors.permissions} />}
      </FormSheet>}
    </>
  )
}

// Where the technical name would say too little.
const named: Record<string, string> = {
  'sales.invoice': 'Write sales invoices', 'sales.receive_payment': 'Record customer payments', 'sales.quote': 'Write quotations and orders', 'sales.deliver': 'Send goods (delivery notes)',
  'purchases.request': 'Ask for goods to be bought', 'purchases.approve': 'Approve purchase requests and orders',
  'expenses.view': 'See expenses', 'expenses.manage': 'Enter and cancel expenses', 'accounting.journal.post': 'Write journal entries and other receipts and payments',
  'reports.branch.view': 'See the reports of a branch', 'reports.company.view': 'See the reports of the whole company', 'reports.export': 'Download reports for Excel',
}
const label = (permission: string) => { if (named[permission]) return named[permission]; const s = permission.split('.').slice(1).join(' ').replaceAll('_', ' '); return s[0].toUpperCase() + s.slice(1) }

function PermissionPicker({ value, onChange, error }: { value: string[]; onChange: (p: string[]) => void; error?: string }) {
  const { can } = useMe()
  const { data } = useQuery({ queryKey: ['permissions'], staleTime: Infinity, queryFn: async () => (await api.get<{ data: Record<string, string[]> }>('permissions')).data.data })
  const toggle = (items: string[], on: boolean) => onChange(on ? [...new Set([...value, ...items])] : value.filter((p) => !items.includes(p)))
  return (
    <div className="space-y-3">
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
      {Object.entries(data ?? {}).map(([module, items]) => {
        const mine = items.filter(can) // you can only give permissions you hold
        return (
          <fieldset key={module} className="rounded-lg border border-slate-200 p-4">
            <legend className="px-1"><label className="flex items-center gap-2 text-sm font-semibold capitalize">
              <input type="checkbox" className="size-4 accent-brand" disabled={!mine.length} checked={mine.length > 0 && mine.every((p) => value.includes(p))} onChange={(e) => toggle(mine, e.target.checked)} /> {module}
            </label></legend>
            <div className="grid grid-cols-2 gap-2">
              {items.map((p) => <label key={p} className={`flex items-center gap-2 text-sm ${can(p) ? '' : 'text-slate-400'}`}><input type="checkbox" className="size-4 accent-brand" disabled={!can(p)} checked={value.includes(p)} onChange={(e) => toggle([p], e.target.checked)} /> {label(p)}</label>)}
            </div>
          </fieldset>
        )
      })}
    </div>
  )
}
