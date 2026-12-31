import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, Field, Input, PageHeader, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount as figure, decimalsOf, money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { scale, unscale } from '../pos/cart'
import { DateField, useName, type Named } from './accounting'
import { useBranches, useCompany } from './data'
import { date, Facts, today } from './documents'
import { PrintSheet } from './PrintSheet'
import { Records } from './Sales'

/** What an entry came from, and the page of that document. */
const sources: Record<string, [label: string, path?: string]> = {
  manual: ['Journal entry'], reversal: ['Reversal'], sale: ['Sale', '/sales'], sale_payment: ['Customer payment'], sale_return: ['Sales return', '/sales-returns'], purchase: ['Purchase invoice', '/purchases'], purchase_payment: ['Vendor payment'], purchase_return: ['Purchase return', '/purchase-returns'], opening_balance: ['Opening balance'],
  goods_receipt: ['Goods Received', '/goods-receipts'], goods_receipt_cancelled: ['Goods Received', '/goods-receipts'], delivery: ['Delivery note', '/deliveries'], delivery_cancelled: ['Delivery note', '/deliveries'],
  transfer_sent: ['Transfer', '/transfers'], transfer_finished: ['Transfer', '/transfers'], stock_adjustment_document: ['Stock adjustment', '/adjustments'], shift: ['Shift'], late_bill: ['Late offline bill', '/sales'], voucher: ['Receipt or payment', '/vouchers'], expense: ['Expense', '/expenses'],
}
export const sourceOf = (type: string) => sources[type] ?? [type.replaceAll('_', ' ')]

type Row = { id: number; number: string; entry_date: string; description: string; source_type: string; total: string }
export function Journal() {
  const { t } = useI18n()
  const { company, canHere } = useCompany()
  const open = useOpen()
  const [manual, setManual] = useState(false)
  return (
    <Records<Row> key={String(manual)} path="journal" title="Journal Entries" subtitle="Every entry in the books. Sales, purchases and payments are written here by themselves." params={{ company_id: company.id, manual: manual ? 1 : 0 }}
      action={canHere('accounting.journal.post') ? 'New Journal Entry' : undefined} onAction={() => open('/journal/new')}
      tools={<label className="flex items-center gap-2 text-sm"><input type="checkbox" className="size-4 accent-brand" checked={manual} onChange={(e) => setManual(e.target.checked)} /> {t('Only entries written by hand')}</label>}
      columns={[
        { header: 'Number', cell: (e) => <span className="font-mono">{e.number}</span> },
        { header: 'Date', cell: (e) => date(e.entry_date) },
        { header: 'Description', cell: (e) => e.description },
        { header: 'From', cell: (e) => <Badge tone={e.source_type === 'manual' ? 'blue' : 'slate'}>{t(sourceOf(e.source_type)[0])}</Badge> },
        { header: 'Amount', cell: (e) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, e.total)}</span> },
        { header: '', cell: (e) => <Button variant="ghost" onClick={() => open(`/journal/${e.id}`)}>{t('Open')}</Button> },
      ]} />
  )
}

type Options = { accounts: (Named & { type: string; party: 'customer' | 'vendor' | null })[]; customers: Named[]; vendors: Named[] }
type Line = { key: number; account: number; party: number; description: string; debit: string; credit: string }
let nextKey = 1
const blank = (): Line => ({ key: nextKey++, account: 0, party: 0, description: '', debit: '', credit: '' })

export function NewJournalEntry() {
  const { t } = useI18n()
  const name = useName()
  const { company } = useCompany()
  const client = useQueryClient()
  const open = useOpen()
  const places = decimalsOf(company.currency)
  const { data: branches } = useBranches()
  const [uuid] = useState(() => crypto.randomUUID())
  const [on, setOn] = useState(today())
  const [branch, setBranch] = useState(0)
  const [description, setDescription] = useState('')
  const [lines, setLines] = useState(() => [blank(), blank()])
  const { data: options, error: failed } = useQuery({ queryKey: ['journal-options', company.id], queryFn: async () => (await api.get<Options>('journal/options', { params: { company_id: company.id } })).data })
  const change = (key: number, patch: Partial<Line>) => setLines(lines.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const partyOf = (l: Line) => options?.accounts.find((a) => a.id === l.account)?.party ?? null
  const sum = (side: 'debit' | 'credit') => lines.reduce((s, l) => s + scale(l[side], places), 0n)
  const [debit, credit] = [sum('debit'), sum('credit')]
  const difference = debit - credit
  const ready = !!description.trim() && debit > 0n && !difference && lines.every((l) => l.account && (Number(l.debit) > 0) !== (Number(l.credit) > 0) && (!partyOf(l) || l.party))
  const show = (v: bigint) => money(company.currency, unscale(v < 0n ? -v : v, places))
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<{ id: number }>('journal', {
      uuid, company_id: company.id, branch_id: branch || null, entry_date: on, description,
      lines: lines.map((l) => ({ account_id: l.account, party_id: partyOf(l) ? l.party : null, description: l.description || null, debit: l.debit || null, credit: l.credit || null })),
    })).data.id }),
    onSuccess: async (e) => { await client.invalidateQueries(); open(`/journal/${e.id}`, e.print) },
  })
  const error = save.error ?? failed
  return (
    <DocPage title="New Journal Entry" description={t('For your accountant: opening balances, depreciation, corrections.')} onClose={() => open('/journal')} actions={<SaveButtons form="journal" label="Save" disabled={!ready || save.isPending} />}>
      <DocForm id="journal" dirty={!save.isSuccess && (!!description || lines.some((l) => l.account || l.debit || l.credit))} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={error ? readError(error).message : undefined} />
        <Panel><div className="grid gap-4 sm:grid-cols-3">
          <Field label="Description" required>{(id) => <Input id={id} required maxLength={200} value={description} onChange={(e) => setDescription(e.target.value)} />}</Field>
          <DateField value={on} max={today()} onChange={setOn} />
          <Field label="Branch">{(id) => <Select id={id} value={branch} onChange={(e) => setBranch(Number(e.target.value))}><option value={0}>{t('Whole company')}</option>{branches?.filter((b) => b.company_id === company.id).map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}</Select>}</Field>
        </div></Panel>
        <div className="overflow-x-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500"><tr>{['Account', 'Description', 'Debit', 'Credit', ''].map((h) => <th key={h} scope="col" className="px-3 py-2 text-start font-semibold whitespace-nowrap">{t(h)}</th>)}</tr></thead>
            <tbody>{lines.map((l, i) => {
              const kind = partyOf(l)
              return (
                <tr key={l.key} className="border-t border-slate-200 align-top">
                  <td className="min-w-64 space-y-2 px-3 py-2">
                    <Select required aria-label={`${t('Account')} ${i + 1}`} value={l.account || ''} onChange={(e) => change(l.key, { account: Number(e.target.value), party: 0 })}><option value="">{t('Select…')}</option>{options?.accounts.map((a) => <option key={a.id} value={a.id}>{a.code} · {name(a)}</option>)}</Select>
                    {kind && <Select required aria-label={`${t(kind === 'customer' ? 'Customer' : 'Vendor')} ${i + 1}`} value={l.party || ''} onChange={(e) => change(l.key, { party: Number(e.target.value) })}><option value="">{t(kind === 'customer' ? 'Choose the customer' : 'Choose the vendor')}</option>{options?.[kind === 'customer' ? 'customers' : 'vendors'].map((p) => <option key={p.id} value={p.id}>{name(p)}</option>)}</Select>}
                  </td>
                  <td className="min-w-48 px-3 py-2"><Input maxLength={200} aria-label={`${t('Description')} ${i + 1}`} value={l.description} onChange={(e) => change(l.key, { description: e.target.value })} /></td>
                  {(['debit', 'credit'] as const).map((side) => <td key={side} className="px-3 py-2"><Input type="number" min={0} step="any" className="w-32!" aria-label={`${t(side === 'debit' ? 'Debit' : 'Credit')} ${i + 1}`} value={l[side]} onChange={(e) => change(l.key, { [side]: e.target.value, ...(e.target.value && { [side === 'debit' ? 'credit' : 'debit']: '' }) })} /></td>)}
                  <td className="px-2 py-2">{lines.length > 2 && <Button variant="ghost" className="px-2! text-red-600!" aria-label={`${t('Remove')} ${i + 1}`} onClick={() => setLines(lines.filter((x) => x.key !== l.key))}><Trash2 size={16} /></Button>}</td>
                </tr>
              )
            })}</tbody>
            <tfoot className="border-t border-slate-300 bg-slate-50 font-semibold"><tr><td className="px-3 py-3">{t('Total')}</td><td className="px-3 text-red-600">{difference !== 0n && <>{t('Difference')}: <span dir="ltr">{show(difference)}</span></>}</td><td className="px-3"><span dir="ltr">{show(debit)}</span></td><td className="px-3"><span dir="ltr">{show(credit)}</span></td><td /></tr></tfoot>
          </table>
        </div>
        <Button onClick={() => setLines([...lines, { ...blank(), ...(difference > 0n ? { credit: unscale(difference, places) } : difference < 0n ? { debit: unscale(-difference, places) } : {}) }])}><Plus size={16} /> {t('Add line')}</Button>
      </DocForm>
    </DocPage>
  )
}

type Entry = {
  id: number; number: string; entry_date: string; description: string; source_type: string; source_id: string; branch: string | null; user: string | null; total: string; can_reverse: boolean; reversed_by: { id: number; number: string } | null; reversal_of: { id: number; number: string } | null
  lines: { id: number; debit: string; credit: string; description: string | null; party: string | null; account: Named }[]
}
export function JournalPage() {
  const { t } = useI18n()
  const id = Number(useParams().id)
  const { company, canHere } = useCompany()
  const name = useName()
  const client = useQueryClient()
  const open = useOpen()
  const [reversing, setReversing] = useState(false)
  const { data: e, error } = useQuery({ queryKey: ['journal-entry', id], queryFn: async () => (await api.get<Entry>(`journal/${id}`)).data })
  const cash = (v: string) => (Number(v) ? <span dir="ltr" className="whitespace-nowrap">{figure(company.currency, v)}</span> : '')
  const go = (x: { id: number; number: string } | null) => x && <button type="button" className="font-mono text-brand underline" onClick={() => open(`/journal/${x.id}`)}>{x.number}</button>
  const path = e && sourceOf(e.source_type)[1]
  return (
    <DocPage title={e?.number ?? '…'} status={e?.reversed_by && <Badge tone="red">{t('Reversed')}</Badge>} onClose={() => open('/journal')} onNew={canHere('accounting.journal.post') ? () => open('/journal/new') : undefined} actions={e && <>
      {path && <Button onClick={() => open(`${path}/${e.source_id}`)}>{t('Open document')}</Button>}
      <PrintAction auto><EntryPrint e={e} /></PrintAction>
      {e.can_reverse && <Button variant="danger" onClick={() => setReversing(true)}>{t('Reverse')}</Button>}
    </>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {e && <>
        <Panel><Facts items={[['Description', e.description], ['Date', date(e.entry_date)], ['From', t(sourceOf(e.source_type)[0])], ['Branch', e.branch], ['Created by', e.user], ['Reversed by', go(e.reversed_by)], ['Reverses', go(e.reversal_of)]]} /></Panel>
        <Table rows={[...e.lines, { id: 'total', debit: e.total, credit: e.total, description: null, party: null, account: null }]} columns={[
          { header: 'Account', cell: (l) => (l.account ? <><span className="font-mono text-slate-500">{l.account.code}</span> {name(l.account)}{l.party && <p className="text-xs text-slate-500">{l.party}</p>}</> : <b>{t('Total')}</b>) },
          { header: 'Description', cell: (l) => l.description },
          { header: 'Debit', cell: (l) => (l.account ? cash(l.debit) : <b>{cash(l.debit)}</b>) },
          { header: 'Credit', cell: (l) => (l.account ? cash(l.credit) : <b>{cash(l.credit)}</b>) },
        ]} />
      </>}
      {e && reversing && <FormSheet title="Reverse" description={t('An opposite entry is added. Both stay visible.')} submitLabel="Reverse" initial={{ date: today() }} onClose={() => setReversing(false)}
        fields={[{ name: 'date', label: 'Date', type: 'date', required: true }, { name: 'reason', label: 'Reason', required: true }]}
        onSubmit={async (v) => { await api.post(`journal/${e.id}/reverse`, v); await client.invalidateQueries() }} />}
    </DocPage>
  )
}

function EntryPrint({ e }: { e: Entry }) {
  const { company } = useCompany()
  const cash = (v: string) => (Number(v) ? figure(company.currency, v) : '')
  return (
    <PrintSheet title="Journal Entry" branch={e.branch} number={e.number} facts={[['Date', date(e.entry_date)], ['Description', e.description], ['Branch', e.branch], ['Created by', e.user]]} rows={e.lines} columns={[
      { header: 'Account', cell: (l) => <>{l.account.code} {l.account.name}{l.party && <span className="block text-slate-600">{l.party}</span>}</> }, { header: 'Description', cell: (l) => l.description },
      { header: 'Debit', cell: (l) => cash(l.debit), number: true }, { header: 'Credit', cell: (l) => cash(l.credit), number: true },
    ]} totals={[['Total', `${company.currency} ${cash(e.total)}`]]} sign={['Prepared by', 'Approved by']} />
  )
}

export function CashBank() {
  const { t } = useI18n()
  const { company, canHere } = useCompany()
  const { data: branches } = useBranches()
  const name = useName()
  const client = useQueryClient()
  const open = useOpen()
  const [sheet, setSheet] = useState<'move' | 'add' | null>(null)
  const [uuid, setUuid] = useState('')
  const { data, isLoading, error } = useQuery({ queryKey: ['cash-accounts', company.id], queryFn: async () => (await api.get<{ data: (Named & { balance: string })[]; group_id: number | null }>('cash-accounts', { params: { company_id: company.id } })).data })
  const rows = data?.data
  const options = rows?.map((a) => ({ value: a.id, label: name(a) }))
  const total = rows?.reduce((s, a) => s + Number(a.balance), 0)
  return (
    <>
      <PageHeader title="Cash and Bank" subtitle="How much money you have, and where" action={canHere('accounting.manage') && data?.group_id ? 'Add Bank Account' : undefined} onAction={() => setSheet('add')} />
      <div className="mb-4 flex flex-wrap items-center justify-between gap-4">
        <p className="text-lg font-bold">{t('Total')}: <span dir="ltr">{money(company.currency, total)}</span></p>
        {canHere('accounting.journal.post') && <Button onClick={() => { setUuid(crypto.randomUUID()); setSheet('move') }}>{t('Move money')}</Button>}
      </div>
      <Table rows={rows} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Code', cell: (a) => <span className="font-mono">{a.code}</span> },
        { header: 'Name', cell: (a) => name(a) },
        { header: 'Balance', cell: (a) => <span dir="ltr" className={`font-medium ${Number(a.balance) < 0 ? 'text-red-600' : ''}`}>{money(company.currency, a.balance)}</span> },
        { header: '', cell: (a) => canHere('reports.company.view') && <Button variant="ghost" onClick={() => open(`/reports/ledger?kind=account&id=${a.id}`)}>{t('Statement')}</Button> },
      ]} />
      {sheet === 'move' && <FormSheet title="Move money" description={t('For example cash taken to the bank, or card money that arrived in your bank.')} onClose={() => setSheet(null)} initial={{ date: today(), branch: branches?.find((b) => b.company_id === company.id)?.id }}
        fields={(v) => [
          { name: 'from', label: 'From', type: 'select', required: true, half: true, options },
          { name: 'to', label: 'To', type: 'select', required: true, half: true, options: options?.filter((o) => o.value !== v.from) },
          { name: 'amount', label: 'Amount', type: 'number', required: true, half: true },
          { name: 'date', label: 'Date', type: 'date', required: true, half: true },
          { name: 'branch', label: 'Branch', type: 'select', required: true, options: branches?.filter((b) => b.company_id === company.id).map((b) => ({ value: b.id, label: b.name })) },
          { name: 'reference', label: 'Reference' },
        ]}
        onSubmit={async (v) => { await api.post('vouchers', { uuid, branch_id: v.branch, party_type: 'account', type: 'payment', party_id: v.to, account_id: v.from, amount: v.amount, voucher_date: v.date, reference: v.reference }); await client.invalidateQueries() }} />}
      {sheet === 'add' && <FormSheet title="Add Bank Account" onClose={() => setSheet(null)} initial={{}} fields={[
        { name: 'name', label: 'Name', required: true, placeholder: 'Al Rajhi Bank' }, { name: 'name_ar', label: 'Name (Arabic)', rtl: true }, { name: 'code', label: 'Code', required: true, hint: t('For example 1121') },
      ]} onSubmit={async (v) => { await api.post('accounts', { ...v, company_id: company.id, type: 'asset', parent_id: data!.group_id }); await client.invalidateQueries() }} />}
    </>
  )
}
