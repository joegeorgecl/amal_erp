import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type ReactNode } from 'react'
import { api, readError, type FieldErrors } from '../lib/api'
import { useI18n } from '../lib/i18n'
import type { Master, Paginated } from '../lib/types'
import { useCompany } from '../modules/business/data'
import { FormSheet, type FieldDef, type Values } from './FormSheet'
import { Badge, Button, PageHeader, Pager, SearchBox, Table, type Column } from './ui'

type Props<T> = {
  path: string
  title: string
  subtitle: string
  singular: string
  canManage: boolean
  columns: Column<T>[]
  fields: FieldDef[]
  defaults?: Values
  toForm?: (row: T) => Values
  rowAction?: (row: T) => ReactNode
  tools?: ReactNode
  extra?: (values: Values, set: (name: string, value: unknown) => void, errors: FieldErrors) => ReactNode
}

/** List, search, add and edit for one kind of company record. */
export function MasterPage<T extends Master>({ path, title, subtitle, singular, canManage, columns, fields, defaults, toForm, extra, rowAction, tools }: Props<T>) {
  const { t } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [editing, setEditing] = useState<T | 'new' | null>(null)
  const { data, isLoading, error } = useQuery({
    queryKey: ['master', company.id, path, search, page],
    placeholderData: keepPreviousData,
    queryFn: async () => (await api.get<Paginated<T>>(path, { params: { company_id: company.id, search, page } })).data,
  })
  const save = async (values: Values) => {
    await (editing === 'new' ? api.post(path, { ...values, company_id: company.id }) : api.put(`${path}/${(editing as T).id}`, values))
    await client.invalidateQueries({ queryKey: ['master', company.id] })
  }
  const add = `Add ${singular}`
  return (
    <>
      <PageHeader title={title} subtitle={subtitle} action={canManage ? add : undefined} onAction={() => setEditing('new')} tools={tools} />
      <div className="mb-4 flex items-center justify-between gap-4">
        <p className="text-sm text-slate-500">{data ? `${data.total} ${t('found')}` : ''}</p>
        <SearchBox value={search} onChange={(v) => { setSearch(v); setPage(1) }} />
      </div>
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        ...columns,
        { header: 'Status', cell: (r) => <Badge tone={r.is_active ? 'green' : 'slate'}>{t(r.is_active ? 'Active' : 'Inactive')}</Badge> },
        ...(canManage || rowAction ? [{ header: '', cell: (r: T) => <div className="flex justify-end gap-1">{rowAction?.(r)}{canManage && <Button variant="ghost" onClick={() => setEditing(r)}>{t('Edit')}</Button>}</div> }] : []),
      ]} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {editing && (
        <FormSheet title={editing === 'new' ? add : `Edit ${singular}`} onSubmit={save} onClose={() => setEditing(null)}
          fields={[...fields, { name: 'is_active', label: 'Active', type: 'switch' }]}
          initial={editing === 'new' ? { is_active: true, ...defaults } : toForm ? toForm(editing) : { ...editing }}>
          {extra}
        </FormSheet>
      )}
    </>
  )
}

/** English name with the Arabic name below it. */
export function Names({ row }: { row: { name: string; name_ar?: string | null } }) {
  return <><p className="font-medium">{row.name}</p>{row.name_ar && <p className="text-xs text-slate-500"><bdi>{row.name_ar}</bdi></p>}</>
}
