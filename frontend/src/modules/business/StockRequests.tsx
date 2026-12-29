import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Inbox } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, Field, Input, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Paginated } from '../../lib/types'
import { scale } from '../pos/cart'
import { useCompany, useMe } from './data'
import { addLine, BranchField, date, Facts, LineTable, ProductPicker, today, useBranchChoice, type DocLine } from './documents'
import { TransferBadge, useDestinations } from './Inventory'
import { Both, PrintSheet } from './PrintSheet'
import { Records, when } from './Sales'

const states = { open: ['Waiting', 'amber'], partly: ['Partly sent', 'violet'], done: ['Completed', 'green'], rejected: ['Rejected', 'red'], cancelled: ['Cancelled', 'red'], closed: ['Closed', 'slate'] } as const
type State = keyof typeof states
type Row = { id: number; number: string; created_at: string; status: State; needed_by: string | null; lines_count: number; branch: string; from: string; user: string }
type Line = { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; sent: string }
type StockRequest = Row & { note: string | null; answer: string | null; lines: Line[]; transfers: { id: number; number: string; created_at: string; status: string }[]; can: { send: boolean; reject: boolean; cancel: boolean; close: boolean } }

function StateBadge({ status }: { status: State }) {
  const { t } = useI18n()
  return <Badge tone={states[status][1]}>{t(states[status][0])}</Badge>
}

export function StockRequests() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  const [status, setStatus] = useState('')
  return (
    <Records<Row> key={status} path="stock-requests" title="Stock Requests" subtitle="A branch asks another branch for goods" params={{ company_id: company.id, status: status || undefined }} action={can('inventory.transfer') ? 'New Stock Request' : undefined} onAction={() => open('/stock-requests/new')}
      tools={<Select aria-label={t('Status')} className="w-44!" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('All')}</option>{Object.entries(states).map(([k, [label]]) => <option key={k} value={k}>{t(label)}</option>)}</Select>} columns={[
        { header: 'Number', cell: (r) => <span className="font-mono">{r.number}</span> },
        { header: 'Date', cell: (r) => when(r.created_at) },
        { header: 'Requested by', cell: (r) => <><p>{r.branch}</p><p className="text-xs text-slate-500">{r.user}</p></> },
        { header: 'Asked from', cell: (r) => r.from },
        { header: 'Needed by', cell: (r) => date(r.needed_by) },
        { header: 'Products', cell: (r) => r.lines_count },
        { header: 'Status', cell: (r) => <StateBadge status={r.status} /> },
        { header: '', cell: (r) => <Button variant="ghost" onClick={() => open(`/stock-requests/${r.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

export function NewStockRequest() {
  const open = useOpen()
  const { t } = useI18n()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const branch = choice.branch?.id ?? 0
  const { all, others } = useDestinations(branch)
  const [chosen, setFrom] = useState(0)
  const from = others.some((b) => b.id === chosen) ? chosen : 0
  const [lines, setLines] = useState<DocLine[]>([])
  const [needed, setNeeded] = useState('')
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<{ id: number }>('stock-requests', { uuid, branch_id: branch, from_branch_id: from, needed_by: needed || null, note: note || null, lines: lines.map((l) => ({ product_unit_id: l.unit, quantity: l.quantity })) })).data.id }),
    onSuccess: async (r) => { await client.invalidateQueries(); open(`/stock-requests/${r.id}`, r.print) },
  })
  const ready = from > 0 && lines.length > 0 && lines.every((l) => scale(l.quantity, 3) > 0n)
  return (
    <DocPage title="New Stock Request" onClose={() => open('/stock-requests')} actions={<SaveButtons form="stock-request" label="Send request" disabled={!ready || save.isPending} />}>
      <DocForm id="stock-request" dirty={lines.length > 0 && !save.isSuccess} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        {all && all.length < 2 && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('You need at least two branches to transfer goods.')}</p>}
        <Panel><div className="grid gap-4 sm:grid-cols-3">
          <BranchField choice={choice} label="Goods needed at" disabled={lines.length > 0} />
          <Field label="Ask this branch" required>{(id) => <Select id={id} required value={from || ''} onChange={(e) => setFrom(Number(e.target.value))}><option value="">{t('Select…')}</option>{others.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}</Field>
          <Field label="Needed by">{(id) => <Input id={id} type="date" min={today()} value={needed} onChange={(e) => setNeeded(e.target.value)} />}</Field>
        </div></Panel>
        <ProductPicker branchId={branch} onPick={(p, u) => setLines((l) => addLine(l, p, u))} />
        <LineTable lines={lines} setLines={setLines} cells={[{ header: 'Your stock now', cell: (l) => l.product.stock }]} />
        <Field label="Note">{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </DocForm>
    </DocPage>
  )
}

export function StockRequestPage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { t } = useI18n()
  const { can } = useMe()
  const client = useQueryClient()
  const [rejecting, setRejecting] = useState(false)
  const { data: r, error } = useQuery({ queryKey: ['stock-request', id], queryFn: async () => (await api.get<StockRequest>(`stock-requests/${id}`)).data })
  const finish = async (action: 'reject' | 'cancel' | 'close', reason?: unknown) => { await api.post(`stock-requests/${id}/finish`, { action, reason }); await client.invalidateQueries() }
  const act = useMutation({ mutationFn: (action: 'cancel' | 'close') => finish(action), onError: () => client.invalidateQueries() })
  return (
    <DocPage title={r?.number ?? '…'} status={r && <StateBadge status={r.status} />} onClose={() => open('/stock-requests')} onNew={can('inventory.transfer') ? () => open('/stock-requests/new') : undefined} actions={r && <>
      <PrintAction auto><PrintSheet title="Stock Request" branch={r.branch} number={r.number} facts={[['Date', when(r.created_at)], ['Requested by', r.branch], ['Asked from', r.from], ['Needed by', r.needed_by && date(r.needed_by)], ['Created by', r.user]]} note={r.note} sign={['Requested by', 'Approved by']}
        rows={r.lines} columns={[{ header: 'Product', cell: (l) => <Both line={l} /> }, { header: 'Asked for', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true }, { header: 'Sent', cell: (l) => plain(l.sent), number: true }]} /></PrintAction>
      {r.can.cancel && <Button variant="danger" disabled={act.isPending} onClick={() => confirm(t('Cancel this request?')) && act.mutate('cancel')}>{t('Cancel request')}</Button>}
      {r.can.close && <Button disabled={act.isPending} onClick={() => confirm(t('Close this request? The rest will not be sent.')) && act.mutate('close')}>{t('Close without the rest')}</Button>}
      {r.can.reject && <Button variant="danger" onClick={() => setRejecting(true)}>{t('Reject')}</Button>}
      {r.can.send && <Button variant="primary" onClick={() => open(`/transfers/new?request=${r.id}`)}>{t('Approve and send goods')}</Button>}
    </>}>
      <ErrorNote message={error || act.error ? readError(error ?? act.error).message : undefined} />
      {r && <>
        <Panel><Facts items={[['Requested by', r.branch], ['Asked from', r.from], ['Date', when(r.created_at)], ['Needed by', r.needed_by && date(r.needed_by)], ['Created by', r.user], ['Note', r.note], ['Reason for rejecting', r.answer]]} /></Panel>
        <Table rows={r.lines} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Asked for', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Sent', cell: (l) => plain(l.sent) },
          { header: 'Still to send', cell: (l) => { const left = Number(l.quantity) - Number(l.sent); return left > 0 ? <span className="font-semibold">{plain(left.toFixed(3))}</span> : '–' } },
        ]} />
        {r.transfers.length > 0 && <section><h2 className="mb-2 font-semibold">{t('Transfers')}</h2><Table rows={r.transfers} columns={[
          { header: 'Number', cell: (x) => <span className="font-mono">{x.number}</span> },
          { header: 'Date', cell: (x) => when(x.created_at) },
          { header: 'Status', cell: (x) => <TransferBadge status={x.status} /> },
          { header: '', cell: (x) => <Button variant="ghost" onClick={() => open(`/transfers/${x.id}`)}>{t('Open')}</Button> },
        ]} /></section>}
      </>}
      {rejecting && <FormSheet title="Reject this request?" description={t('The other branch sees your reason.')} submitLabel="Reject" initial={{ reason: '' }} fields={[{ name: 'reason', label: 'Reason', required: true }]} onSubmit={(v) => finish('reject', v.reason)} onClose={() => setRejecting(false)} />}
    </DocPage>
  )
}

/** On the dashboard, only when another branch is waiting for goods from here. */
export function RequestsWaiting() {
  const { t } = useI18n()
  const open = useOpen()
  const { company } = useCompany()
  const params = { company_id: company.id, waiting: 1 }
  const { data } = useQuery({ queryKey: ['records', 'stock-requests', params], queryFn: async () => (await api.get<Paginated<Row>>('stock-requests', { params })).data })
  if (!data?.total) return null
  return (
    <div role="status" className="mb-5 flex flex-wrap items-center gap-3 rounded-xl border border-violet-200 bg-violet-50 px-4 py-3 text-sm text-violet-900">
      <Inbox size={18} />
      <span className="font-semibold">{t('Stock requests waiting for you')}: {data.total}</span>
      <Button className="ms-auto h-9!" onClick={() => open(data.total === 1 ? `/stock-requests/${data.data[0].id}` : '/stock-requests')}>{t('Show')}</Button>
    </div>
  )
}
