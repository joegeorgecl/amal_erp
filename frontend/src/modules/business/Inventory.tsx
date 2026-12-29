import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams, useSearchParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { Badge, Button, ErrorNote, Field, Input, Select, Table } from '../../components/ui'
import { chosenPayload, chosenReady, pieces, SerialFields, SerialList } from '../../components/Serials'
import { api, readError } from '../../lib/api'
import { amount, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { scale } from '../pos/cart'
import { useCompany, useMe } from './data'
import { addLine, BranchField, Facts, LineTable, piecesOf, ProductPicker, serialsReady, useBranchChoice, type DocLine, type PickProduct } from './documents'
import { BatchFields, batchesReady, batchPayload, BatchSelect } from './Expiry'
import { Both, PrintSheet } from './PrintSheet'
import { Records, when } from './Sales'

type TransferRow = { id: number; number: string; created_at: string; status: string; value: string; from: string; to: string }
type Transfer = TransferRow & { stock_request_id: number | null; request_number: string | null; finished_at: string | null; note: string | null; user: string; can_receive: boolean; can_cancel: boolean; lines: { id: number; name: string; unit_name: string; quantity: string; received_quantity: string | null; factor: number; serials: string[]; serials_sent: string[] }[] }

export function TransferBadge({ status }: { status: string }) {
  const { t } = useI18n()
  return <Badge tone={status === 'sent' ? 'amber' : status === 'received' ? 'green' : 'red'}>{t(status === 'sent' ? 'On the way' : status === 'received' ? 'Received' : 'Cancelled')}</Badge>
}

export function Transfers() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  return (
      <Records<TransferRow> path="stock-transfers" title="Transfers" subtitle="Goods moving from one branch to another" params={{ company_id: company.id }} action={can('inventory.transfer') ? 'New Transfer' : undefined} onAction={() => open('/transfers/new')} columns={[
        { header: 'Number', cell: (r) => <span className="font-mono">{r.number}</span> },
        { header: 'Date', cell: (r) => when(r.created_at) },
        { header: 'From', cell: (r) => r.from },
        { header: 'To', cell: (r) => r.to },
        { header: 'Value at cost', cell: (r) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, r.value)}</span> },
        { header: 'Status', cell: (r) => <TransferBadge status={r.status} /> },
        { header: '', cell: (r) => <Button variant="ghost" onClick={() => open(`/transfers/${r.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

const tooMany = (l: DocLine) => Number(l.quantity) * (l.product.units.find((u) => u.id === l.unit)?.factor ?? 1) > (l.product.stock ?? 0)

/** All branches of the company, by name, also those the user does not work in. */
export function useDestinations(branch: number) {
  const { company } = useCompany()
  const { data: all } = useQuery({ queryKey: ['branches', 'destinations', company.id], queryFn: async () => (await api.get<{ data: { id: number; name: string }[] }>('stock-transfers/destinations', { params: { company_id: company.id } })).data.data })
  return { all, others: all?.filter((b) => b.id !== branch) ?? [] }
}

/** What another branch asked for and did not get yet. `unit` is null when it cannot be sent any more. */
type Asked = { id: number; number: string; note: string | null; from_id: number; from: string; to_id: number; to: string; lines: { product: PickProduct; unit: number | null; name: string; quantity: string }[] }

export function NewTransfer() {
  const id = Number(useSearchParams()[0].get('request'))
  const { t } = useI18n()
  const { data, error } = useQuery({ queryKey: ['stock-request', id, 'form'], enabled: id > 0, gcTime: 0, staleTime: Infinity, queryFn: async () => (await api.get<Asked>(`stock-requests/${id}/form`)).data })
  if (error) return <ErrorNote message={readError(error).message} />
  if (id && !data) return <p className="p-6 text-sm text-slate-500">{t('Loading…')}</p>
  return <TransferForm key={id} asked={id ? data : undefined} />
}

function TransferForm({ asked }: { asked?: Asked }) {
  const open = useOpen()
  const { t } = useI18n()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const from = asked?.from_id ?? choice.branch?.id ?? 0
  const { all: data, others } = useDestinations(from)
  const [chosen, setTo] = useState(0)
  const to = asked?.to_id ?? (others.some((b) => b.id === chosen) ? chosen : 0)
  const [start] = useState<DocLine[]>(() => asked?.lines.flatMap((l, i) => (l.unit === null ? [] : [{ key: -i - 1, product: { ...l.product, units: l.product.units.filter((u) => u.id === l.unit) }, unit: l.unit, quantity: plain(l.quantity), price: '', discount: '' }])) ?? [])
  const [lines, setLines] = useState(start)
  const gone = asked?.lines.filter((l) => l.unit === null).map((l) => l.name) ?? []
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<Transfer>('stock-transfers', { uuid, branch_id: from, to_branch_id: to, stock_request_id: asked?.id, note: note || null, lines: lines.map((l) => ({ product_unit_id: l.unit, quantity: l.quantity, serials: l.serials })) })).data.id }),
    onSuccess: async (r) => { await client.invalidateQueries(); open(`/transfers/${r.id}`, r.print) },
  })
  const ready = to > 0 && lines.length > 0 && lines.every((l) => scale(l.quantity, 3) > 0n && serialsReady(l))
  return (
    <DocPage title="New Transfer" description={asked?.number} onClose={() => open(asked ? `/stock-requests/${asked.id}` : '/transfers')} actions={<SaveButtons form="transfer" label="Send goods" disabled={!ready || save.isPending} />}>
      <DocForm id="transfer" dirty={lines !== start && !save.isSuccess} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        {gone.length > 0 && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('No longer available')}: {gone.join(', ')}</p>}
        {data && data.length < 2 && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('You need at least two branches to transfer goods.')}</p>}
        {asked ? <Panel>
          <Facts items={[['From', asked.from], ['To', asked.to], ['Stock request', asked.number], ['Note', asked.note]]} />
          <p className="mt-3 text-sm text-slate-500">{t('You can send less. The rest stays on the request.')}</p>
        </Panel> : <Panel><div className="grid gap-4 sm:grid-cols-2">
          <BranchField choice={choice} label="From" disabled={lines.length > 0} />
          <Field label="To" required>{(id) => <Select id={id} required value={to || ''} onChange={(e) => setTo(Number(e.target.value))}><option value="">{t('Select…')}</option>{others.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}</Field>
        </div></Panel>}
        {!asked && <ProductPicker branchId={from} onPick={(p, u) => setLines((l) => addLine(l, p, u))} />}
        <LineTable lines={lines} setLines={setLines} detail={(l, change) => l.product.tracks_serials && <SerialFields name={l.product.name} branchId={from} productId={l.product.id} value={l.serials} need={piecesOf(l)} onChange={(serials) => change({ serials })} />} cells={[...(asked ? [{ header: 'Asked for', cell: (l: DocLine) => plain(asked.lines[-l.key - 1].quantity) }] : []), { header: 'In stock', cell: (l) => <span className={tooMany(l) ? 'font-semibold text-red-600' : ''}>{l.product.stock}</span> }]} />
        <Field label="Note">{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </DocForm>
    </DocPage>
  )
}

export function TransferPage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { can } = useMe()
  const { t } = useI18n()
  const client = useQueryClient()
  const [arrived, setArrived] = useState<Record<number, string>>({})
  const [came, setCame] = useState<Record<number, string[]>>({})
  const count = (l: Transfer['lines'][number]) => pieces(arrived[l.id] ?? l.quantity, l.factor)
  const { data: r, error } = useQuery({ queryKey: ['stock-transfer', id], queryFn: async () => (await api.get<Transfer>(`stock-transfers/${id}`)).data })
  const act = useMutation({
    mutationFn: (action: 'receive' | 'cancel') => api.post(`stock-transfers/${id}/${action}`, action === 'receive' ? { lines: r!.lines.map((l) => ({ id: l.id, quantity: arrived[l.id] ?? l.quantity, serials: Number(arrived[l.id] ?? l.quantity) < Number(l.quantity) ? chosenPayload(came[l.id], count(l), l.serials_sent) : undefined })) } : {}),
    onSettled: () => client.invalidateQueries(),
  })
  const missing = r?.can_receive && r.lines.some((l) => Number(arrived[l.id] ?? l.quantity) < Number(l.quantity))
  return (
    <DocPage title={r?.number ?? '…'} status={r && <TransferBadge status={r.status} />} onClose={() => open('/transfers')} onNew={can('inventory.transfer') ? () => open('/transfers/new') : undefined} actions={r && <>
      <PrintAction auto><PrintSheet title="Stock Transfer" branch={r.from} number={r.number} facts={[['Date', when(r.created_at)], ['From', r.from], ['To', r.to], ['Created by', r.user]]} note={r.note} sign={['Sent by', 'Received by']}
        rows={r.lines} columns={[{ header: 'Product', cell: (l) => <Both line={l} /> }, { header: 'Sent', cell: (l) => `${plain(l.quantity)} ${l.unit_name}`, number: true }, { header: 'Arrived', cell: (l) => (l.received_quantity === null ? '' : plain(l.received_quantity)), number: true }]} /></PrintAction>
      {r.can_cancel && <Button variant="danger" disabled={act.isPending} onClick={() => confirm(t('Cancel this transfer? The goods go back to the branch that sent them.')) && act.mutate('cancel')}>{t('Cancel transfer')}</Button>}
      {r.can_receive && <Button variant="primary" disabled={act.isPending || r.lines.some((l) => arrived[l.id] === '' || (Number(arrived[l.id] ?? l.quantity) < Number(l.quantity) && !chosenReady(came[l.id], count(l), l.serials_sent)))} onClick={() => act.mutate('receive')}>{t('Confirm arrival')}</Button>}
    </>}>
      <ErrorNote message={error || act.error ? readError(error ?? act.error).message : undefined} />
      {r && <>
        <Panel><Facts items={[['From', r.from], ['To', r.to], ['Date', when(r.created_at)], ['Received', r.status === 'received' && r.finished_at ? when(r.finished_at) : null], ['Stock request', r.stock_request_id && <button type="button" className="font-mono text-teal-700 hover:underline" onClick={() => open(`/stock-requests/${r.stock_request_id}`)}>{r.request_number}</button>], ['Created by', r.user], ['Note', r.note]]} /></Panel>
        <Table rows={r.lines} columns={[
          { header: 'Product', cell: (l) => <>{l.name}<SerialList serials={l.serials} />
            {r.can_receive && !!l.serials_sent.length && arrived[l.id] !== '' && Number(arrived[l.id] ?? l.quantity) < Number(l.quantity) && count(l) > 0 && <div className="mt-2 space-y-1"><p className="text-xs font-semibold">{t('Which ones arrived?')}</p><SerialFields name={l.name} choices={l.serials_sent} value={came[l.id]} need={count(l)} onChange={(s) => setCame((c) => ({ ...c, [l.id]: s }))} /></div>}</> },
          { header: 'Sent', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Arrived', cell: (l) => r.can_receive
            ? <Input type="number" min={0} max={Number(l.quantity)} step="any" className="w-28!" aria-label={`${t('Arrived')} ${l.name}`} value={arrived[l.id] ?? plain(l.quantity)} onChange={(e) => setArrived((a) => ({ ...a, [l.id]: e.target.value }))} />
            : l.received_quantity === null ? '–' : <span className={Number(l.received_quantity) < Number(l.quantity) ? 'font-semibold text-red-600' : ''}>{plain(l.received_quantity)}</span> },
        ]} />
        {missing && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('The missing goods will be recorded as a loss.')}</p>}
      </>}
    </DocPage>
  )
}

const kinds = { opening: 'Opening stock (first time)', count: 'Stock count', damage: 'Damaged or lost' }
type Kind = keyof typeof kinds
type AdjustmentRow = { id: number; number: string; created_at: string; type: Kind; value: string; note: string | null; lines_count: number; branch: string; user: string }
type Adjustment = AdjustmentRow & { lines: { id: number; name: string; unit_name: string; before: number; after: number; value: string; serials: string[] }[] }
export function Adjustments() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  return (
      <Records<AdjustmentRow> path="stock-adjustments" title="Adjustments" subtitle="Opening stock, stock counts and damaged goods" params={{ company_id: company.id }} action={can('inventory.adjust') ? 'New Adjustment' : undefined} onAction={() => open('/adjustments/new')} columns={[
        { header: 'Number', cell: (a) => <span className="font-mono">{a.number}</span> },
        { header: 'Date', cell: (a) => when(a.created_at) },
        { header: 'Reason', cell: (a) => <><p>{t(kinds[a.type])}</p>{a.note && <p className="text-xs text-slate-500">{a.note}</p>}</> },
        { header: 'Branch', cell: (a) => <><p>{a.branch}</p><p className="text-xs text-slate-500">{a.user}</p></> },
        { header: 'Products', cell: (a) => a.lines_count },
        { header: 'Change in value', cell: (a) => <span dir="ltr" className={`whitespace-nowrap ${Number(a.value) < 0 ? 'text-red-600' : ''}`}>{money(company.currency, a.value)}</span> },
        { header: '', cell: (a) => <Button variant="ghost" onClick={() => open(`/adjustments/${a.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

export function NewAdjustment() {
  const open = useOpen()
  const { t } = useI18n()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const branchId = choice.branch?.id ?? 0
  const [type, setType] = useState<Kind>('count')
  const [lines, setLines] = useState<DocLine[]>([])
  const [note, setNote] = useState('')
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<Adjustment>('stock-adjustments', { uuid, branch_id: branchId, type, note: note || null, lines: lines.map((l) => ({ product_id: l.product.id, quantity: l.quantity, batches: added(l) ? batchPayload(l.batches) : undefined, batch_id: (type === 'damage' && l.batch) || undefined, serials: l.product.tracks_serials ? l.serials : undefined, unit_cost: type === 'damage' || l.price === '' ? null : l.price })) })).data.id }),
    onSuccess: async (a) => { await client.invalidateQueries(); open(`/adjustments/${a.id}`, a.print) },
  })
  const after = (l: DocLine) => Math.round((type === 'damage' ? (l.product.stock ?? 0) - Number(l.quantity) : Number(l.quantity)) * 1000) / 1000
  const moved = (l: DocLine) => (l.product.tracks_serials && l.quantity !== '' ? Math.abs(after(l) - (l.product.stock ?? 0)) : 0)
  // Goods that are added can have an expiry date; without one they are listed under "Without a date".
  const added = (l: DocLine) => (l.product.tracks_expiry && type !== 'damage' ? Math.max(0, Math.round((after(l) - (l.product.stock ?? 0)) * 1000) / 1000) : 0)
  const hints = { opening: 'Enter the quantity you have now and what one basic unit cost you.', count: 'Enter the quantity you counted on the shelf. The system corrects the difference.', damage: 'Enter how many are damaged or lost. They are taken out of stock.' }
  return (
    <DocPage title="New Adjustment" onClose={() => open('/adjustments')} actions={<SaveButtons form="adjustment" label="Save" disabled={!lines.length || lines.some((l) => l.quantity === '' || (added(l) > 0 && !batchesReady(l.batches, String(added(l)), false)) || (l.product.tracks_serials && (l.serials?.length ?? 0) > moved(l))) || save.isPending} />}>
      <DocForm id="adjustment" dirty={lines.length > 0 && !save.isSuccess} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        <Panel><div className="grid gap-4 sm:grid-cols-2">
          <Field label="Reason" required hint={t(hints[type])}>{(id) => <Select id={id} value={type} onChange={(e) => setType(e.target.value as Kind)}>{Object.entries(kinds).map(([k, v]) => <option key={k} value={k}>{t(v)}</option>)}</Select>}</Field>
          <BranchField choice={choice} disabled={lines.length > 0} />
        </div></Panel>
        {/* Counted in basic units, so every product appears once. */}
        <ProductPicker branchId={branchId} onPick={(p) => setLines((l) => { const base = p.units.find((u) => u.is_base) ?? p.units[0]; return addLine(l, { ...p, units: [base] }, base) })} />
        <LineTable lines={lines} setLines={setLines} detail={(l, change) => moved(l) > 0 || l.serials?.length ? <div className="space-y-1">
            <p className="text-xs text-slate-600">{t(after(l) > (l.product.stock ?? 0) ? 'Serial numbers of the goods you are adding. You can leave them out and enter each number when you sell it.' : 'Serial numbers of the goods that are gone.')}</p>
            <SerialFields optional name={l.product.name} branchId={after(l) > (l.product.stock ?? 0) ? undefined : branchId} productId={l.product.id} value={l.serials} need={moved(l)} onChange={(serials) => change({ serials })} /></div>
          : added(l) > 0 ? <BatchFields past required={false} name={l.product.name} value={l.batches} total={String(added(l))} onChange={(batches) => change({ batches })} />
          : type === 'damage' && !!l.product.batches?.length && <BatchSelect name={l.product.name} batches={l.product.batches} value={l.batch ?? 0} onChange={(batch) => change({ batch })} />} cells={[
          { header: 'In the system', cell: (l) => l.product.stock },
          { header: 'New quantity', cell: (l) => <span className={after(l) < 0 ? 'font-semibold text-red-600' : 'font-semibold'}>{after(l)}</span> },
          ...(type === 'damage' ? [] : [{ header: 'Cost price', cell: (l: DocLine, change: (p: Partial<DocLine>) => void) => <Input type="number" min={0} step="any" className="w-28!" placeholder={l.product.stock ? t('Average') : plain(l.product.cost_price ?? '0')} aria-label={`${t('Cost price')} ${l.product.name}`} value={l.price} onChange={(e) => change({ price: e.target.value })} /> }]),
        ]} />
        <Field label="Note">{(id) => <Input id={id} maxLength={255} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </DocForm>
    </DocPage>
  )
}

export function AdjustmentPage() {
  const id = Number(useParams().id)
  const open = useOpen()
  const { can } = useMe()
  const { t } = useI18n()
  const { company } = useCompany()
  const { data: a, error } = useQuery({ queryKey: ['stock-adjustment', id], queryFn: async () => (await api.get<Adjustment>(`stock-adjustments/${id}`)).data })
  return (
    <DocPage title={a?.number ?? '…'} onClose={() => open('/adjustments')} onNew={can('inventory.adjust') ? () => open('/adjustments/new') : undefined} actions={a && <PrintAction auto>
      <PrintSheet title="Stock Adjustment" branch={a.branch} number={a.number} facts={[['Date', when(a.created_at)], ['Reason', kinds[a.type]], ['Branch', a.branch], ['Created by', a.user]]} note={a.note} sign={['Counted by', 'Approved by']}
        rows={a.lines} columns={[{ header: 'Product', cell: (l) => <Both line={l} /> }, { header: 'Before', cell: (l) => `${l.before} ${l.unit_name}`, number: true }, { header: 'After', cell: (l) => l.after, number: true }, { header: 'Change in value', cell: (l) => amount(company.currency, l.value), number: true }]}
        totals={[['Total', amount(company.currency, a.value)]]} />
    </PrintAction>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {a && <>
        <Panel><Facts items={[['Reason', t(kinds[a.type])], ['Branch', a.branch], ['Date', when(a.created_at)], ['Created by', a.user], ['Note', a.note]]} /></Panel>
        <Table rows={a.lines} columns={[
          { header: 'Product', cell: (l) => <>{l.name}<SerialList serials={l.serials} /></> }, { header: 'Before', cell: (l) => `${l.before} ${l.unit_name}` }, { header: 'After', cell: (l) => l.after },
          { header: 'Change in value', cell: (l) => <span dir="ltr" className={Number(l.value) < 0 ? 'text-red-600' : ''}>{money(company.currency, l.value)}</span> },
        ]} />
      </>}
    </DocPage>
  )
}
