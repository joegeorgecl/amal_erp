import { useQuery, useQueryClient } from '@tanstack/react-query'
import { LockKeyhole, TriangleAlert } from 'lucide-react'
import { useState } from 'react'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import { useCompany } from './data'
import { date } from './documents'

type Periods = { closed_until: string | null; months: { month: string; entries: number; closed: boolean }[]; can_close: boolean; can_reopen: boolean }
type Check = Partial<Record<'shifts' | 'transfers' | 'deliveries' | 'receipts', number>>
const left: Record<keyof Check, string> = { shifts: 'Shifts still open', transfers: 'Transfers not received yet', deliveries: 'Deliveries without an invoice', receipts: 'Goods received without an invoice' }

export function MonthClosing() {
  const { t, lang } = useI18n()
  const { company } = useCompany()
  const client = useQueryClient()
  const [chosen, setChosen] = useState<{ month: string; what: 'close' | 'reopen' } | null>(null)
  const { data, isLoading, error } = useQuery({ queryKey: ['periods', company.id], queryFn: async () => (await api.get<Periods>('periods', { params: { company_id: company.id } })).data })
  const closing = chosen?.what === 'close'
  const check = useQuery({ queryKey: ['periods', company.id, 'check', chosen?.month], enabled: closing, gcTime: 0, queryFn: async () => (await api.get<Check>('periods/check', { params: { company_id: company.id, month: chosen!.month } })).data })
  const title = (month: string) => new Date(`${month}-01T00:00:00`).toLocaleString(lang === 'ar' ? 'ar-u-nu-latn-ca-gregory' : 'en', { month: 'long', year: 'numeric' })
  const send = async (values: Record<string, unknown>) => {
    await api.post(`periods/${chosen!.what}`, { ...values, company_id: company.id, month: chosen!.month })
    await client.invalidateQueries()
  }
  const open = Object.entries(check.data ?? {}) as [keyof Check, number][]
  return (
    <>
      <PageHeader title="Month Closing" subtitle="Lock a month when its figures are final. Nobody can add or change anything in it after that." />
      {data && <p className="mb-4 flex items-center gap-2 rounded-lg bg-brand-soft px-4 py-3 text-sm font-medium"><LockKeyhole size={16} className="text-brand" />{data.closed_until ? <>{t('The books are closed up to')} <bdi>{date(data.closed_until)}</bdi></> : t('No month is closed yet.')}</p>}
      <Table rows={data?.months.map((m) => ({ ...m, id: m.month }))} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Month', cell: (m) => <span className="font-medium">{title(m.month)}</span> },
        { header: 'Entries', cell: (m) => m.entries },
        { header: 'Status', cell: (m) => <Badge tone={m.closed ? 'green' : 'slate'}>{t(m.closed ? 'Closed' : 'Not closed')}</Badge> },
        { header: '', cell: (m) => <div className="flex justify-end">{m.closed
          ? data?.can_reopen && <Button variant="ghost" onClick={() => setChosen({ month: m.month, what: 'reopen' })}>{t('Open again')}</Button>
          : data?.can_close && <Button onClick={() => setChosen({ month: m.month, what: 'close' })}>{t('Close month')}</Button>}</div> },
      ]} />
      <div className="mt-4 space-y-1 text-sm text-slate-500">
        <p>{t('Months appear here when they are over and have something in the books.')}</p>
        {data && !data.can_reopen && <p>{t('Only someone who manages the company can open a month again.')}</p>}
      </div>
      {chosen && <FormSheet key={chosen.month + chosen.what} title={closing ? 'Close month' : 'Open again'} submitLabel={closing ? 'Close month' : 'Open again'} initial={{}} onSubmit={send} onClose={() => setChosen(null)}
        description={closing ? `${t('Close the books up to the end of')} ${title(chosen.month)}. ${t('Months before it are closed too.')}` : `${title(chosen.month)}. ${t('The months after it are opened too. Close them again when you are done.')}`}
        fields={closing ? [] : [{ name: 'reason', label: 'Reason', required: true }]}>
        {closing ? () => <>
          <ErrorNote message={check.error ? readError(check.error).message : undefined} />
          {check.data && (open.length
            ? <div className="rounded-lg bg-amber-50 p-4 text-sm text-amber-900"><p className="mb-2 flex items-center gap-2 font-semibold"><TriangleAlert size={16} />{t('Better finish these first')}</p><ul className="space-y-1">{open.map(([k, n]) => <li key={k}>{t(left[k])}: <b>{n}</b></li>)}</ul></div>
            : <p className="text-sm text-green-800">{t('Nothing is left unfinished in this month.')}</p>)}
          <p className="text-sm text-slate-600">{t('Sales, purchases, expenses and payments with a date in a closed month are refused. Cancelling an old document still works: the correction is dated today.')}</p>
        </> : undefined}
      </FormSheet>}
    </>
  )
}
