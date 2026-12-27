import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { PageHeader, Pager, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import type { Paginated } from '../../lib/types'

type Entry = { id: number; action: string; entity_type: string; entity_id: number; before: object | null; after: object | null; created_at: string; user: { name: string } | null }

export function AuditLog() {
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useQuery({ queryKey: ['audit', page], queryFn: async () => (await api.get<Paginated<Entry>>('audit-logs', { params: { page } })).data })
  const json = (v: object | null) => (v ? JSON.stringify(v) : '–')
  return (
    <>
      <PageHeader title="Audit Log" subtitle="Who changed what, and when" />
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Date', cell: (x) => <span className="whitespace-nowrap">{new Date(x.created_at).toLocaleString()}</span> },
        { header: 'User', cell: (x) => x.user?.name ?? '–' },
        { header: 'Action', cell: (x) => x.action.replaceAll('_', ' ') },
        { header: 'Record', cell: (x) => `${x.entity_type} #${x.entity_id}` },
        { header: 'Before', cell: (x) => <code className="text-xs break-all text-slate-500">{json(x.before)}</code> },
        { header: 'After', cell: (x) => <code className="text-xs break-all text-slate-500">{json(x.after)}</code> },
      ]} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </>
  )
}
