import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ShoppingBasket } from 'lucide-react'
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
import { Both, PrintSheet } from './PrintSheet'
import { OrderBadge } from './PurchaseOrders'
import { Records, when } from './Sales'

const states = { open: ['Waiting for approval', 'amber'], approved: ['Approved', 'violet'], partly: ['Partly ordered', 'violet'], done: ['Fully ordered', 'green'], rejected: ['Rejected', 'red'], cancelled: ['Cancelled', 'red'], closed: ['Closed', 'slate'] } as const
type State = keyof typeof states
type Row = { id: number; number: string; created_at: string; status: State; needed_by: string | null; lines_count: number; branch: string; user: string }
type Line = { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; ordered: string; vendor: string | null }
type Action = 'approve' | 'reject' | 'cancel' | 'close'
type PurchaseRequest = Row & { note: string | null; answer: string | null; decided_by: string | null; decided_at: string | null; lines: Line[]; orders: { id: number; number: string; order_date: string; status: string; vendor: string }[]; can: Record<Action | 'order', boolean> }

function StateBadge({ status }: { status: State }) {
  const { t } = useI18n()
  return <Badge tone={states[status][1]}>{t(states[status][0])}</Badge>
}

export function PurchaseRequests() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  const [status, setStatus] = useState('')
  return (
    <Records<Row> key={status} path="purchase-requests" title="Purchase Requests" subtitle="Staff ask for goods to be bought. After approval you make the order from it." params={{ company_id: company.id, status: status || undefined }} action={can('purchases.request') ? 'New Purchase Request' : undefined} onAction={() => open('/purchase-requests/new')}
      tools={<Select aria-label={t('Status')} className="w-48!" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('All')}</option>{Object.entries(states).map(([k, [label]]) => <option key={k} value={k}>{t(label)}</option>)}</Select>} columns={[
        { header: 'Number', cell: (r) => <span className="font-mono">{r.number}</span> },
        { header: 'Date', cell: (r) => when(r.created_at) },
        { header: 'Asked by', cell: (r) => <><p>{r.user}</p><p className="text-xs text-slate-500">{r.branch}</p></> },
        { header: 'Needed by', cell: (r) => date(r.needed_by) },
        { header: 'Products', cell: (r) => r.lines_count },
        { header: 'Status', cell: (r) => <StateBadge status={r.status} /> },
        { header: '', cell: (r) => <Button variant="ghost" onClick={() => open(`/purchase-requests/${r.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

export function NewPurchaseRequest() {
  const open = useOpen()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const branch = choice.branch?.id ?? 0
  const [lines, setLines] = useState<DocLine[]>([])
  const [needed, setNeeded] = useState('')
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<{ id: number }>('purchase-requests', { uuid, branch_id: branch, needed_by: needed || null, note: note || null, lines: lines.map((l) => ({ product_unit_id: l.unit, quantity: l.quantity })) })).data.id }),
    onSuccess: async (r) => { await client.invalidateQueries(); open(`/purchase-requests/${r.id}`, r.print) },
  })
  const ready = branch > 0 && lines.length > 0 && lines.every((l) => scale(l.quantity, 3) > 0n)
  return (
    <DocPage title="New Purchase Request" onClose={() => open('/purchase-requests')} actions={<SaveButtons form="purchase-request" label="Send request" disabled={!ready || save.isPending} />}>
      <DocForm id="purchase-request" dirty={lines.length > 0 && !save.isSuccess} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        <Panel><div className="grid gap-4 sm:grid-cols-2">
          <BranchField choice={choice} label="Goods needed at" disabled={lines.length > 0} />
          <Field label="Needed by">{(id) => <Input id={id} type="date" min={today()} value={needed} onChange={(e) => setNeeded(e.target.value)} />}</Field>
        </div></Panel>
        <ProductPicker branchId={branch} onPick={(p, u) => setLines((l) => { const same = l.find((x) => x.product.id === p.id); return addLine(l, p, same ? p.units.find((x) => x.id === same.unit) ?? u : u) })} />
        <LineTable lines={lines} setLines={setLines} cells={[{ header: 'Your stock now', cell: (l) => l.product.stock }]} />
        <Field label="Note">{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </DocForm>
    </DocPage>
  )
}

const questions = { cancel: 'Cancel this request?', close: 'Close this request? The rest will not be ordered.' }
export function PurchaseRequestPage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { t } = useI18n()
  const { can } = useMe()
  const client = useQueryClient()
  const [rejecting, setRejecting] = useState(false)
  const { data: r, error } = useQuery({ queryKey: ['purchase-request', id], queryFn: async () => (await api.get<PurchaseRequest>(`purchase-requests/${id}`)).data })
  const decide = async (action: Action, reason?: unknown) => { await api.post(`purchase-requests/${id}/decide`, { action, reason }); await client.invalidateQueries() }
  const act = useMutation({ mutationFn: (action: Action) => decide(action), onError: () => client.invalidateQueries() })
  const ask = (action: 'cancel' | 'close') => confirm(t(questions[action])) && act.mutate(action)
  return (
    <DocPage title={r?.number ?? '…'} status={r && <StateBadge status={r.status} />} onClose={() => open('/purchase-requests')} onNew={can('purchases.request') ? () => open('/purchase-requests/new') : undefined} actions={r && <>
      <PrintAction auto><PrintSheet title="Purchase Request" branch={r.branch} number={r.number} facts={[['Date', when(r.created_at)], ['Goods needed at', r.branch], ['Needed by', r.needed_by && date(r.needed_by)], ['Asked by', r.user], ['Approved by', r.status !== 'rejected' && r.decided_by]]} note={r.note} sign={['Asked by', 'Approved by']}
        rows={r.lines} columns={[{ header: 'Product', cell: (l) => <Both line={l} /> }, { header: 'Asked for', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true }]} /></PrintAction>
      {r.can.cancel && <Button variant="danger" disabled={act.isPending} onClick={() => ask('cancel')}>{t('Cancel request')}</Button>}
      {r.can.close && <Button disabled={act.isPending} onClick={() => ask('close')}>{t('Close request')}</Button>}
      {r.can.reject && <Button variant="danger" onClick={() => setRejecting(true)}>{t('Reject')}</Button>}
      {r.can.approve && <Button variant="primary" disabled={act.isPending} onClick={() => act.mutate('approve')}>{t('Approve')}</Button>}
      {r.can.order && <Button variant="primary" onClick={() => open(`/purchase-orders/new?request=${r.id}`)}>{t('Make purchase order')}</Button>}
    </>}>
      <ErrorNote message={error || act.error ? readError(error ?? act.error).message : undefined} />
      {r && <>
        <Panel><Facts items={[['Asked by', r.user], ['Goods needed at', r.branch], ['Date', when(r.created_at)], ['Needed by', r.needed_by && date(r.needed_by)], [r.status === 'rejected' ? 'Rejected by' : 'Approved by', r.decided_by], ['Note', r.note], ['Reason for rejecting', r.answer]]} /></Panel>
        <Table rows={r.lines} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Asked for', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Ordered', cell: (l) => plain(l.ordered) },
          ...(r.lines.some((l) => l.vendor) ? [{ header: 'Last vendor', cell: (l: Line) => l.vendor ?? '–' }] : []),
        ]} />
        {r.orders.length > 0 && <section><h2 className="mb-2 font-semibold">{t('Purchase Orders')}</h2><Table rows={r.orders} columns={[
          { header: 'Number', cell: (x) => <span className="font-mono">{x.number}</span> },
          { header: 'Date', cell: (x) => date(x.order_date) },
          { header: 'Vendor', cell: (x) => x.vendor },
          { header: 'Status', cell: (x) => <OrderBadge status={x.status} /> },
          { header: '', cell: (x) => can('purchases.view') && <Button variant="ghost" onClick={() => open(`/purchase-orders/${x.id}`)}>{t('Open')}</Button> },
        ]} /></section>}
      </>}
      {rejecting && <FormSheet title="Reject this request?" description={t('Whoever asked sees your reason.')} submitLabel="Reject" initial={{ reason: '' }} fields={[{ name: 'reason', label: 'Reason', required: true }]} onSubmit={(v) => decide('reject', v.reason)} onClose={() => setRejecting(false)} />}
    </DocPage>
  )
}

/** On the dashboard, only when a request waits for this user to approve or order. */
export function PurchaseRequestsWaiting() {
  const { t } = useI18n()
  const open = useOpen()
  const { company } = useCompany()
  const params = { company_id: company.id, waiting: 1 }
  const { data } = useQuery({ queryKey: ['records', 'purchase-requests', params], queryFn: async () => (await api.get<Paginated<Row>>('purchase-requests', { params })).data })
  if (!data?.total) return null
  return (
    <div role="status" className="mb-5 flex flex-wrap items-center gap-3 rounded-xl border border-violet-200 bg-violet-50 px-4 py-3 text-sm text-violet-900">
      <ShoppingBasket size={18} />
      <span className="font-semibold">{t('Purchase requests waiting for you')}: {data.total}</span>
      <Button className="ms-auto h-9!" onClick={() => open(data.total === 1 ? `/purchase-requests/${data.data[0].id}` : '/purchase-requests')}>{t('Show')}</Button>
    </div>
  )
}
