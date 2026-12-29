import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams } from 'react-router'
import { DocPage, Panel, useOpen } from '../../components/DocPage'
import { Badge, Button, ErrorNote, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import { useBranches, useCompany } from './data'
import { date, Facts, today } from './documents'
import { movementNames, Records, when } from './Sales'

const statuses = { in_stock: ['green', 'In stock'], sold: ['violet', 'Sold'], transit: ['amber', 'On the way'], vendor: ['slate', 'Back to vendor'], lost: ['red', 'Damaged or lost'], unknown: ['slate', 'Not known'] } as const
type Status = keyof typeof statuses
type Serial = { id: number; number: string; status: Status; name: string; name_ar: string | null; sku: string; branch: string; moved_at: string; document: string | null; party: string | null }
type Step = { id: number; type: string; created_at: string; branch: string; user: string | null; document: string | null; party: string | null }

function StatusBadge({ status }: { status: Status }) {
  const { t } = useI18n()
  const [tone, label] = statuses[status]
  return <Badge tone={tone}>{t(label)}</Badge>
}

/** Every piece the shop ever had by its number, to answer: is it ours, who bought it, is it still under warranty? */
export function SerialNumbers() {
  const { t } = useI18n()
  const { company } = useCompany()
  const { data } = useBranches()
  const open = useOpen()
  const branches = data?.filter((b) => b.company_id === company.id) ?? []
  const [branch, setBranch] = useState(0)
  const [status, setStatus] = useState('')
  return (
    <Records<Serial> key={`${branch}${status}`} path="serials" title="Serial Numbers" subtitle="Scan or type a number to see where the piece came from and who bought it" params={{ company_id: company.id, branch_id: branch || undefined, status: status || undefined }}
      tools={<div className="flex flex-wrap gap-3">
        <Select aria-label={t('Status')} className="w-44!" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('All')}</option>{(Object.keys(statuses) as Status[]).filter((s) => s !== 'unknown').map((s) => <option key={s} value={s}>{t(statuses[s][1])}</option>)}</Select>
        {branches.length > 1 && <Select aria-label={t('Branch')} className="w-56!" value={branch} onChange={(e) => setBranch(Number(e.target.value))}><option value={0}>{t('All branches')}</option>{branches.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}
      </div>}
      columns={[
        { header: 'Serial number', cell: (s) => <bdi className="font-mono font-medium">{s.number}</bdi> },
        { header: 'Product', cell: (s) => <><p>{s.name}</p><p className="font-mono text-xs text-slate-500">{s.sku}</p></> },
        { header: 'Status', cell: (s) => <StatusBadge status={s.status} /> },
        { header: 'Branch', cell: (s) => s.branch },
        { header: 'Last document', cell: (s) => <><p className="font-mono">{s.document ?? '–'}</p><p className="text-xs text-slate-500">{s.party}</p></> },
        { header: 'Date', cell: (s) => when(s.moved_at) },
        { header: '', cell: (s) => <Button variant="ghost" onClick={() => open(`/serials/${s.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

export function SerialPage() {
  const id = Number(useParams().id)
  const { t } = useI18n()
  const open = useOpen()
  const { data: s, error } = useQuery({ queryKey: ['serial', id], queryFn: async () => (await api.get<Serial & { warranty_until: string | null; warranty_months: number | null; history: Step[] }>(`serials/${id}`)).data })
  const over = !!s?.warranty_until && s.warranty_until < today()
  return (
    <DocPage title={s?.number ?? '…'} description={s?.name} status={s && <StatusBadge status={s.status} />} onClose={() => open('/serials')}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {s && <>
        <Panel><Facts items={[['Product', s.name], ['SKU', s.sku], ['Branch', s.branch], [s.status === 'sold' ? 'Sold to' : 'Last with', s.party], ['Last document', s.document],
          ['Warranty until', s.warranty_until && <span className="inline-flex items-center gap-2">{date(s.warranty_until)}<Badge tone={over ? 'red' : 'green'}>{t(over ? 'Ended' : 'Valid')}</Badge></span>]]} /></Panel>
        <Table rows={s.history} columns={[
          { header: 'Date', cell: (h) => when(h.created_at) },
          { header: 'Movement', cell: (h) => t(movementNames[h.type] ?? h.type) },
          { header: 'Document', cell: (h) => <span className="font-mono">{h.document ?? '–'}</span> },
          { header: 'Customer or vendor', cell: (h) => h.party ?? '–' },
          { header: 'Branch', cell: (h) => <><p>{h.branch}</p><p className="text-xs text-slate-500">{h.user}</p></> },
        ]} />
      </>}
    </DocPage>
  )
}
