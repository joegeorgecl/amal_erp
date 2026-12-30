import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { WifiOff } from 'lucide-react'
import { useState } from 'react'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, Select, Sheet, Table } from '../../components/ui'
import { useOpen } from '../../components/DocPage'
import { api, readError } from '../../lib/api'
import { amount, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Paginated } from '../../lib/types'
import { methodNames, type Method } from '../pos/types'
import { useCompany } from './data'
import { Facts } from './documents'
import { Records, when } from './Sales'

const states = { waiting: ['Not recorded yet', 'amber'], done: ['Recorded', 'green'], discarded: ['Discarded', 'slate'] } as const
type Row = { id: number; number: string; sold_at: string; created_at: string; total: string; status: keyof typeof states; problem: string | null; remark: string | null; sale_id: number | null; branch: string; user: string }
type Bill = Row & {
  reason: string | null; decided_by: string | null; decided_at: string | null; sale_number: string | null; customer: string | null; discount: string
  lines: { id: number; name: string; unit_name: string; quantity: string; price: string; discount: string }[]; payments: { method: Method; amount: string }[]; can: { retry: boolean; discard: boolean }
}

/** What the tills sold without internet. Only bills that could not be recorded need somebody. */
export function OfflineBills() {
  const { t } = useI18n()
  const { company } = useCompany()
  const [status, setStatus] = useState('')
  const [shown, setShown] = useState(0)
  return (
    <>
      <Records<Row> key={status} path="offline-bills" title="Offline Bills" subtitle="Bills the tills made without internet. They become sales by themselves. If one cannot, decide here." params={{ company_id: company.id, status: status || undefined }}
        tools={<Select aria-label={t('Status')} className="w-48!" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">{t('All')}</option>{Object.entries(states).map(([k, [label]]) => <option key={k} value={k}>{t(label)}</option>)}</Select>} columns={[
          { header: 'Number', cell: (b) => <span className="font-mono">{b.number}</span> },
          { header: 'Sold at', cell: (b) => when(b.sold_at) },
          { header: 'Cashier', cell: (b) => <><p>{b.user}</p><p className="text-xs text-slate-500">{b.branch}</p></> },
          { header: 'Total', cell: (b) => <span dir="ltr" className="font-medium whitespace-nowrap">{money(company.currency, b.total)}</span> },
          { header: 'Status', cell: (b) => <><Badge tone={states[b.status][1]}>{t(states[b.status][0])}</Badge>{(b.problem || b.remark) && <p className="mt-1 max-w-xs text-xs text-slate-600">{b.status === 'waiting' ? b.problem : b.remark}</p>}</> },
          { header: '', cell: (b) => <Button variant="ghost" onClick={() => setShown(b.id)}>{t('Open')}</Button> },
        ]} />
      {shown > 0 && <BillSheet key={shown} id={shown} onClose={() => setShown(0)} />}
    </>
  )
}

function BillSheet({ id, onClose }: { id: number; onClose: () => void }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const open = useOpen()
  const client = useQueryClient()
  const [discarding, setDiscarding] = useState(false)
  const { data: b, error } = useQuery({ queryKey: ['offline-bill', id], queryFn: async () => (await api.get<Bill>(`offline-bills/${id}`)).data })
  const retry = useMutation({ mutationFn: () => api.post(`offline-bills/${id}/retry`), onSettled: () => client.invalidateQueries() })
  const cash = (v: string) => amount(company.currency, v)
  if (discarding) return <FormSheet title="Discard this bill?" description={t('It will not be a sale. Stock and money stay as they are.')} submitLabel="Discard" initial={{ reason: '' }} fields={[{ name: 'reason', label: 'Reason', required: true }]}
    onSubmit={async (v) => { await api.post(`offline-bills/${id}/discard`, v); await client.invalidateQueries() }} onClose={() => setDiscarding(false)} />
  return (
    <Sheet open wide onClose={onClose} title={b?.number ?? '…'} footer={b && <>
      {b.can.discard && <Button variant="danger" onClick={() => setDiscarding(true)}>{t('Discard')}</Button>}
      {b.can.retry && <Button variant="primary" disabled={retry.isPending} onClick={() => retry.mutate()}>{retry.isPending ? '…' : t('Record now')}</Button>}
      {b.sale_id !== null && <Button variant="primary" onClick={() => open(`/sales/${b.sale_id}`)}>{t('Open sale')}</Button>}
    </>}>
      <ErrorNote message={error || retry.error ? readError(error ?? retry.error).message : undefined} />
      {b && <>
        {b.status === 'waiting' && <><ErrorNote message={b.problem ?? undefined} /><p className="text-sm text-slate-600">{t('The customer has paid and has the goods. Correct the reason above, for example the stock, and then press "Record now".')}</p></>}
        {b.remark && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{b.remark}</p>}
        <Facts items={[['Status', <Badge tone={states[b.status][1]}>{t(states[b.status][0])}</Badge>], ['Sold at', when(b.sold_at)], ['Received here', when(b.created_at)], ['Branch', b.branch], ['Cashier', b.user], ['Customer', b.customer], ['Sale', b.sale_number], ['Discarded by', b.decided_by], ['Reason', b.reason]]} />
        <Table rows={b.lines} columns={[
          { header: 'Product', cell: (l) => l.name }, { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` }, { header: 'Price', cell: (l) => cash(l.price) }, { header: 'Discount', cell: (l) => (Number(l.discount) ? cash(l.discount) : '–') },
        ]} />
        <Facts items={[['Bill discount', Number(b.discount) ? cash(b.discount) : null], ['Total', money(company.currency, b.total)], ...b.payments.map((p): [string, string] => [methodNames[p.method], cash(p.amount)])]} />
      </>}
    </Sheet>
  )
}

/** On the dashboard, only when a bill could not be recorded. */
export function OfflineBillsWaiting() {
  const { t } = useI18n()
  const open = useOpen()
  const { company } = useCompany()
  const params = { company_id: company.id, status: 'waiting' }
  const { data } = useQuery({ queryKey: ['records', 'offline-bills', params], queryFn: async () => (await api.get<Paginated<Row>>('offline-bills', { params })).data })
  if (!data?.total) return null
  return (
    <div role="status" className="mb-5 flex flex-wrap items-center gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">
      <WifiOff size={18} />
      <span className="font-semibold">{t('Offline bills that could not be recorded')}: {data.total}</span>
      <Button className="ms-auto h-9!" onClick={() => open('/offline-bills')}>{t('Show')}</Button>
    </div>
  )
}
