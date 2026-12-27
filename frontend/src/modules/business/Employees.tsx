import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { FormSheet, type FieldDef, type Values } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, LinkSheet, PageHeader, Pager, SearchBox, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import type { Assignment, Employee, Paginated } from '../../lib/types'
import { useBranches, useCompanies, useMe, useRoles } from './data'

const fields = (isNew: boolean): FieldDef[] => [
  { name: 'name', label: 'Full name', required: true },
  { name: 'username', label: 'Username', required: true, half: true, hint: 'Used to sign in' },
  { name: 'employee_code', label: 'Employee code', required: true, half: true },
  { name: 'email', label: 'Email', type: 'email', half: true },
  { name: 'phone', label: 'Phone', half: true },
  ...(isNew ? [] : [{ name: 'is_active', label: 'Active', type: 'switch', hint: 'Deactivating signs the employee out everywhere' } as FieldDef]),
]

export function Employees() {
  const { t } = useI18n()
  const { can } = useMe()
  const { data: companies } = useCompanies()
  const client = useQueryClient()
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<Employee | 'new' | null>(null)
  const [link, setLink] = useState<string | null>(null)
  const { data, isLoading, error } = useQuery({
    queryKey: ['employees', search, page],
    queryFn: async () => (await api.get<Paginated<Employee>>('employees', { params: { search, page } })).data,
  })
  const newLink = useMutation({ mutationFn: async (id: number) => (await api.post<{ activation_url: string }>(`employees/${id}/activation-link`)).data, onSuccess: (r) => setLink(r.activation_url) })
  const save = async (values: Values) => {
    if (editing === 'new') {
      const { data } = await api.post<{ activation_url: string }>('employees', values)
      setLink(data.activation_url)
    } else {
      await api.put(`employees/${(editing as Employee).id}`, values)
    }
    await client.invalidateQueries()
  }
  // Start narrow: whole-business access should be a deliberate choice.
  const onlyCompany = companies?.length === 1 ? companies[0].id : null
  const place = (a: Assignment) => a.branch ?? a.company ?? t('Whole business')
  return (
    <>
      <PageHeader title="Employees" subtitle="Manage staff accounts and where they work" action={can('employees.manage') ? 'Add Employee' : undefined} onAction={() => setEditing('new')} />
      <ErrorNote message={newLink.error ? readError(newLink.error).message : undefined} />
      <div className="mb-4 flex justify-end"><SearchBox value={search} onChange={(v) => { setSearch(v); setPage(1) }} /></div>
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Employee code', cell: (e) => <span className="font-mono">{e.employee_code}</span> },
        { header: 'Name', cell: (e) => <><p className="font-medium">{e.name}</p><p className="text-xs text-slate-500">{e.username}</p></> },
        { header: 'Access', cell: (e) => e.is_owner ? <Badge tone="violet">{t('Owner')}</Badge> : <ul className="space-y-1">{e.assignments.map((a, i) => <li key={i}>{a.role} <span className="text-slate-500">· {place(a)}</span></li>)}</ul> },
        { header: 'Status', cell: (e) => !e.is_active ? <Badge>{t('Inactive')}</Badge> : e.activated ? <Badge tone="green">{t('Active')}</Badge> : <Badge tone="amber">{t('Not activated')}</Badge> },
        { header: '', cell: (e) => e.can_manage && <div className="flex justify-end">
          {e.is_active && <Button variant="ghost" disabled={newLink.isPending} onClick={() => newLink.mutate(e.id)}>{t('Set-password link')}</Button>}
          <Button variant="ghost" onClick={() => setEditing(e)}>{t('Edit')}</Button>
        </div> },
      ]} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {editing && <FormSheet title={editing === 'new' ? 'Add Employee' : 'Edit Employee'} fields={fields(editing === 'new')} onSubmit={save} onClose={() => setEditing(null)}
        initial={editing === 'new' ? { assignments: [{ role_id: 0, company_id: onlyCompany, branch_id: null }] } : { ...editing }}>
        {(values, set, errors) => (editing === 'new' || !editing.is_owner) && <AccessEditor value={values.assignments as Assignment[]} onChange={(a) => set('assignments', a)} error={Object.entries(errors).find(([k]) => k.startsWith('assignments'))?.[1]} />}
      </FormSheet>}
      <LinkSheet url={link} onClose={() => setLink(null)} who="the employee" />
    </>
  )
}

function AccessEditor({ value, onChange, error }: { value: Assignment[]; onChange: (a: Assignment[]) => void; error?: string }) {
  const { t } = useI18n()
  const { me } = useMe()
  const { data: roles } = useRoles()
  const { data: companies } = useCompanies()
  const { data: branches } = useBranches()
  const tenantWide = me.is_owner || me.tenant_wide_permissions.includes('employees.assign_roles')
  const update = (i: number, patch: Partial<Assignment>) => onChange(value.map((a, j) => (j === i ? { ...a, ...patch } : a)))
  const num = (v: string) => (v ? Number(v) : null)
  return (
    <fieldset className="space-y-3 rounded-lg border border-slate-200 p-4">
      <legend className="px-1 text-sm font-semibold">{t('Access')}</legend>
      <p className="text-xs text-slate-500">A role applies only at the place you choose. Add more lines for staff who work in several branches.</p>
      {value.map((a, i) => (
        <div key={i} className="grid grid-cols-[1fr_1fr_1fr_auto] items-center gap-2">
          <Select required aria-label={t('Role')} value={a.role_id || ''} onChange={(e) => update(i, { role_id: Number(e.target.value) })}>
            <option value="">{t('Role')}…</option>
            {roles?.filter((r) => !r.company_id || r.company_id === a.company_id || !a.company_id).map((r) => <option key={r.id} value={r.id}>{r.name}</option>)}
          </Select>
          <Select required={!tenantWide} aria-label={t('Company')} value={a.company_id ?? ''} onChange={(e) => update(i, { company_id: num(e.target.value), branch_id: null })}>
            <option value="">{t(tenantWide ? 'All companies' : 'Company')}</option>
            {companies?.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </Select>
          <Select aria-label={t('Branch')} disabled={!a.company_id} value={a.branch_id ?? ''} onChange={(e) => update(i, { branch_id: num(e.target.value) })}>
            <option value="">{t('All branches')}</option>
            {branches?.filter((b) => b.company_id === a.company_id).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
          </Select>
          <button type="button" aria-label={t('Delete')} disabled={value.length === 1} onClick={() => onChange(value.filter((_, j) => j !== i))} className="rounded p-2 text-red-600 hover:bg-red-50 disabled:opacity-30"><Trash2 size={16} /></button>
        </div>
      ))}
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
      <Button onClick={() => onChange([...value, { role_id: 0, company_id: null, branch_id: null }])}><Plus size={16} /> {t('Add access')}</Button>
    </fieldset>
  )
}
