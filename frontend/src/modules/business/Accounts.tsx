import { useQueryClient } from '@tanstack/react-query'
import { useMemo, useState } from 'react'
import { FormSheet, type Values } from '../../components/FormSheet'
import { Badge, Button, PageHeader, SearchBox, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Account } from '../../lib/types'
import { useAll, useCompany } from './data'

const types = ['asset', 'liability', 'equity', 'income', 'expense'].map((v) => ({ value: v, label: v[0].toUpperCase() + v.slice(1) }))

export function Accounts() {
  const { t, lang } = useI18n()
  const { company, canHere } = useCompany()
  const client = useQueryClient()
  const { data, isLoading, error } = useAll<Account>('accounts')
  const [search, setSearch] = useState('')
  const [editing, setEditing] = useState<Account | 'new' | null>(null)

  // Groups come before their members, and show the total of everything inside them.
  const rows = useMemo(() => {
    const out: (Account & { depth: number; total: number })[] = []
    const walk = (parent: number | null, depth: number): number => (data ?? []).filter((a) => a.parent_id === parent).reduce((sum, a) => {
      const row = { ...a, depth, total: 0 }
      out.push(row)
      row.total = Number(a.balance) + walk(a.id, depth + 1)
      return sum + row.total
    }, 0)
    walk(null, 0)
    const q = search.trim().toLowerCase()
    return q ? out.filter((a) => `${a.code} ${a.name} ${a.name_ar ?? ''}`.toLowerCase().includes(q)) : out
  }, [data, search])

  const save = async (values: Values) => {
    await (editing === 'new' ? api.post('accounts', { ...values, company_id: company.id }) : api.put(`accounts/${(editing as Account).id}`, values))
    await client.invalidateQueries({ queryKey: ['master', company.id] })
  }
  const manage = canHere('accounting.manage')
  return (
    <>
      <PageHeader title="Chart of Accounts" subtitle="Every amount of money is recorded in one of these accounts" action={manage ? 'Add Account' : undefined} onAction={() => setEditing('new')} />
      <div className="mb-4 flex justify-end"><SearchBox value={search} onChange={setSearch} /></div>
      <Table rows={rows} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Code', cell: (a) => <span className="font-mono">{a.code}</span> },
        { header: 'Name', cell: (a) => <span style={{ paddingInlineStart: search ? 0 : a.depth * 20 }} className={a.is_group ? 'font-semibold' : ''}>{lang === 'ar' ? (a.name_ar ?? a.name) : a.name}</span> },
        { header: 'Type', cell: (a) => t(types.find((x) => x.value === a.type)!.label) },
        { header: 'Balance', cell: (a) => <span dir="ltr" className={a.is_group ? 'font-semibold' : ''}>{money(company.currency, a.total)}</span> },
        { header: 'Status', cell: (a) => a.is_active ? (a.system_key ? <Badge tone="violet">{t('System')}</Badge> : <Badge tone="green">{t('Active')}</Badge>) : <Badge>{t('Inactive')}</Badge> },
        { header: '', cell: (a) => manage && <Button variant="ghost" onClick={() => setEditing(a)}>{t('Edit')}</Button> },
      ]} />
      {editing && <FormSheet title={editing === 'new' ? 'Add Account' : 'Edit Account'} onSubmit={save} onClose={() => setEditing(null)}
        initial={editing === 'new' ? { type: 'expense', is_group: false, is_active: true } : { ...editing }}
        fields={(v) => [
          { name: 'type', label: 'Type', type: 'select', required: true, half: true, options: types },
          { name: 'code', label: 'Code', required: true, half: true, hint: 'For example 6150' },
          { name: 'name', label: 'Name', required: true },
          { name: 'name_ar', label: 'Name (Arabic)', rtl: true },
          { name: 'parent_id', label: 'Inside group', type: 'select', options: data?.filter((a) => a.is_group && a.type === v.type && (editing === 'new' || a.id !== editing.id)).map((a) => ({ value: a.id, label: `${a.code} · ${a.name}` })) },
          { name: 'is_group', label: 'This is a group', type: 'switch', hint: 'A group holds other accounts. Nothing is recorded in it directly.' },
          { name: 'is_active', label: 'Active', type: 'switch' },
        ]} />}
    </>
  )
}
