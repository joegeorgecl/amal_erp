import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useState } from 'react'
import { useParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { Button, ErrorNote, Field, Input, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount as figure, decimalsOf, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { calculate, unscale } from '../pos/cart'
import { AccountSelect, CancelButton, CancelledBadge, DateField, useName, type Label, type Named } from './accounting'
import { useCompany, useMe } from './data'
import { BranchField, date, Facts, Sum, today, Toggle, useBranchChoice } from './documents'
import { PrintSheet } from './PrintSheet'
import { Records } from './Sales'

type Row = { id: number; number: string; expense_date: string; payee: string | null; total: string; cancelled_at: string | null; branch: string; user: string; account: Label; kinds: Label[] }
export function Expenses() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const name = useName()
  const open = useOpen()
  return (
    <Records<Row> path="expenses" title="Expenses" subtitle="Rent, electricity, repairs and everything else the shop pays for" params={{ company_id: company.id }} action={can('expenses.manage') ? 'New Expense' : undefined} onAction={() => open('/expenses/new')} columns={[
      { header: 'Number', cell: (e) => <span className="font-mono">{e.number}</span> },
      { header: 'Date', cell: (e) => date(e.expense_date) },
      { header: 'Kind of expense', cell: (e) => <><p>{e.kinds.map(name).join(', ')}</p><p className="text-xs text-slate-500">{e.payee}</p></> },
      { header: 'Branch', cell: (e) => <><p>{e.branch}</p><p className="text-xs text-slate-500">{e.user}</p></> },
      { header: 'Paid from', cell: (e) => name(e.account) },
      { header: 'Total', cell: (e) => <div className="flex items-center gap-2"><span dir="ltr" className={`font-medium whitespace-nowrap ${e.cancelled_at ? 'text-slate-400 line-through' : ''}`}>{money(company.currency, e.total)}</span><CancelledBadge at={e.cancelled_at} /></div> },
      { header: '', cell: (e) => <Button variant="ghost" onClick={() => open(`/expenses/${e.id}`)}>{t('Open')}</Button> },
    ]} />
  )
}

type Options = { accounts: Named[]; kinds: (Named & { type: string })[]; tax_groups: (Named & { rate: string | number })[]; recoverable: boolean }
type Line = { key: number; account: number; description: string; amount: string; tax: number }
let nextKey = 1
const blank = (): Line => ({ key: nextKey++, account: 0, description: '', amount: '', tax: 0 })

export function NewExpense() {
  const { t } = useI18n()
  const name = useName()
  const { company } = useCompany()
  const client = useQueryClient()
  const open = useOpen()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const branch = choice.branch?.id ?? 0
  const places = decimalsOf(company.currency)
  const [account, setAccount] = useState(0)
  const [on, setOn] = useState(today())
  const [payee, setPayee] = useState('')
  const [vat, setVat] = useState('')
  const [reference, setReference] = useState('')
  const [note, setNote] = useState('')
  const [included, setIncluded] = useState(true)
  const [lines, setLines] = useState(() => [blank()])
  const { data: options, error: failed } = useQuery({ queryKey: ['expense-options', branch], enabled: !!branch, queryFn: async () => (await api.get<Options>('expenses/options', { params: { branch_id: branch } })).data })
  const from = account || options?.accounts[0]?.id || 0
  const change = (key: number, patch: Partial<Line>) => setLines(lines.map((l) => (l.key === key ? { ...l, ...patch } : l)))
  const rate = (l: Line) => String(options?.tax_groups.find((g) => g.id === l.tax)?.rate ?? 0)
  const totals = calculate(lines.map((l) => ({ price: l.amount, quantity: '1', discount: '0', rate: rate(l), includesTax: included })), '0', places)
  const show = (v: bigint) => money(company.currency, unscale(v, places))
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<{ id: number }>('expenses', {
      uuid, branch_id: branch, account_id: from, expense_date: on, payee: payee || null, payee_vat_number: vat || null, reference: reference || null, note: note || null, amounts_include_tax: included, expected_total: unscale(totals.total, places),
      lines: lines.map((l) => ({ account_id: l.account, description: l.description || null, amount: l.amount, tax_group_id: l.tax || null })),
    })).data.id }),
    onSuccess: async (e) => { await client.invalidateQueries(); open(`/expenses/${e.id}`, e.print) },
  })
  const error = save.error ?? failed
  const taxed = totals.tax > 0n
  return (
    <DocPage title="New Expense" onClose={() => open('/expenses')} actions={<SaveButtons form="expense" label="Save" disabled={!from || lines.some((l) => !l.account || !(Number(l.amount) > 0)) || save.isPending} />}>
      <DocForm id="expense" dirty={!save.isSuccess && (lines.length > 1 || !!lines[0].amount || !!payee)} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={error ? readError(error).message : undefined} />
        <Panel title="Details"><div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          <Field label="Paid to">{(id) => <Input id={id} maxLength={150} placeholder={t('Landlord, electricity company…')} value={payee} onChange={(e) => setPayee(e.target.value)} />}</Field>
          <DateField value={on} max={today()} onChange={setOn} />
          <AccountSelect label="Paid from" accounts={options?.accounts} value={from} onChange={setAccount} hint={t("Not from a cashier's drawer")} />
          <Field label="Bill number">{(id) => <Input id={id} maxLength={100} value={reference} onChange={(e) => setReference(e.target.value)} />}</Field>
          {taxed && <Field label="VAT number of the seller">{(id) => <Input id={id} maxLength={30} value={vat} onChange={(e) => setVat(e.target.value)} />}</Field>}
          <BranchField choice={choice} />
        </div></Panel>
        <div className="overflow-x-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500"><tr>{['Kind of expense', 'Description', 'Tax', 'Amount', ''].map((h) => <th key={h} scope="col" className="px-3 py-2 text-start font-semibold whitespace-nowrap">{t(h)}</th>)}</tr></thead>
            <tbody>{lines.map((l, i) => (
              <tr key={l.key} className="border-t border-slate-200">
                <td className="min-w-52 px-3 py-2"><Select required aria-label={`${t('Kind of expense')} ${i + 1}`} value={l.account || ''} onChange={(e) => change(l.key, { account: Number(e.target.value) })}>
                  <option value="">{t('Select…')}</option>
                  <optgroup label={t('Expenses')}>{options?.kinds.filter((a) => a.type === 'expense').map((a) => <option key={a.id} value={a.id}>{name(a)}</option>)}</optgroup>
                  <optgroup label={t('Things you keep and use')}>{options?.kinds.filter((a) => a.type === 'asset').map((a) => <option key={a.id} value={a.id}>{name(a)}</option>)}</optgroup>
                </Select></td>
                <td className="min-w-52 px-3 py-2"><Input maxLength={200} aria-label={`${t('Description')} ${i + 1}`} value={l.description} onChange={(e) => change(l.key, { description: e.target.value })} /></td>
                <td className="px-3 py-2"><Select className="w-40!" aria-label={`${t('Tax')} ${i + 1}`} value={l.tax} onChange={(e) => change(l.key, { tax: Number(e.target.value) })}><option value={0}>{t('No tax on the bill')}</option>{options?.tax_groups.map((g) => <option key={g.id} value={g.id}>{name(g)}</option>)}</Select></td>
                <td className="px-3 py-2"><Input type="number" min={0} step="any" required className="w-32!" aria-label={`${t('Amount')} ${i + 1}`} value={l.amount} onChange={(e) => change(l.key, { amount: e.target.value })} /></td>
                <td className="px-2">{lines.length > 1 && <Button variant="ghost" className="px-2! text-red-600!" aria-label={`${t('Remove')} ${i + 1}`} onClick={() => setLines(lines.filter((x) => x.key !== l.key))}><Trash2 size={16} /></Button>}</td>
              </tr>
            ))}</tbody>
          </table>
        </div>
        <Button onClick={() => setLines([...lines, blank()])}><Plus size={16} /> {t('Add line')}</Button>
        <div className="grid gap-6 sm:grid-cols-2">
          <div className="space-y-4">
            {taxed && <Toggle label="Amounts include VAT" checked={included} onChange={setIncluded} />}
            {taxed && options && !options.recoverable && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('Your company has no VAT number, so the VAT becomes part of the expense.')}</p>}
            <Field label="Note">{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
          </div>
          <div className="space-y-2 text-sm">
            <Sum label="Before tax" value={show(totals.net)} />
            <Sum label="Tax" value={show(totals.tax)} />
            <Sum strong label="Total" value={show(totals.total)} />
          </div>
        </div>
      </DocForm>
    </DocPage>
  )
}

type Expense = {
  id: number; number: string; expense_date: string; payee: string | null; payee_vat_number: string | null; reference: string | null; note: string | null; net: string; tax: string; total: string; cancelled_at: string | null; cancel_reason: string | null
  branch: string; user: string; account: Label; can_cancel: boolean; lines: { id: number; description: string | null; tax_rate: string; net: string; tax: string; total: string; account: Label }[]
}
export function ExpensePage() {
  const id = Number(useParams().id)
  const { can } = useMe()
  const { company } = useCompany()
  const name = useName()
  const open = useOpen()
  const { data: e, error } = useQuery({ queryKey: ['expense', id], queryFn: async () => (await api.get<Expense>(`expenses/${id}`)).data })
  const cash = (v: string) => <span dir="ltr">{money(company.currency, v)}</span>
  return (
    <DocPage title={e?.number ?? '…'} status={e && <CancelledBadge at={e.cancelled_at} />} onClose={() => open('/expenses')} onNew={can('expenses.manage') ? () => open('/expenses/new') : undefined} actions={e && <>
      <PrintAction auto><ExpensePrint e={e} /></PrintAction>
      {e.can_cancel && <CancelButton path={`expenses/${e.id}/cancel`} what="Cancel expense" />}
    </>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {e && <>
        <Panel><Facts items={[['Paid to', e.payee], ['Date', date(e.expense_date)], ['Paid from', name(e.account)], ['Bill number', e.reference], ['VAT number', e.payee_vat_number], ['Branch', e.branch], ['Created by', e.user], ['Note', e.note], ['Why cancelled', e.cancel_reason]]} /></Panel>
        <Table rows={e.lines} columns={[
          { header: 'Kind of expense', cell: (l) => <><p>{name(l.account)}</p><p className="text-xs text-slate-500">{l.description}</p></> },
          { header: 'Before tax', cell: (l) => cash(l.net) },
          { header: 'Tax', cell: (l) => <>{cash(l.tax)} {Number(l.tax_rate) > 0 && <span className="text-xs text-slate-500">{plain(l.tax_rate)}%</span>}</> },
          { header: 'Total', cell: (l) => cash(l.total) },
        ]} />
        <div className="ms-auto w-full max-w-sm space-y-2 text-sm">
          <Sum label="Before tax" value={money(company.currency, e.net)} />
          <Sum label="Tax" value={money(company.currency, e.tax)} />
          <Sum strong label="Total" value={money(company.currency, e.total)} />
        </div>
      </>}
    </DocPage>
  )
}

function ExpensePrint({ e }: { e: Expense }) {
  const { company } = useCompany()
  const cash = (v: string) => figure(company.currency, v)
  return (
    <PrintSheet title="Expense" branch={e.branch} number={e.number} party={e.payee ? { label: 'Paid to', name: e.payee, lines: [e.payee_vat_number] } : undefined}
      facts={[['Date', date(e.expense_date)], ['Paid from', e.account.name], ['Bill number', e.reference], ['Branch', e.branch], ['Created by', e.user], ...(e.cancelled_at ? [['Status', 'Cancelled'] as [string, string]] : [])]}
      rows={e.lines} columns={[
        { header: 'Kind of expense', cell: (l) => <>{l.account.name}{l.description && <span className="block text-slate-600">{l.description}</span>}</> },
        { header: 'Before tax', cell: (l) => cash(l.net), number: true }, { header: 'Tax', cell: (l) => cash(l.tax), number: true }, { header: 'Total', cell: (l) => cash(l.total), number: true },
      ]}
      totals={[['Before tax', cash(e.net)], ['Tax', cash(e.tax)], ['Total', `${company.currency} ${cash(e.total)}`]]} note={e.note} sign={['Paid by', 'Received by']} />
  )
}
