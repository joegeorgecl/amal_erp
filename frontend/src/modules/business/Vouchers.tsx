import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams, useSearchParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { Badge, Button, ErrorNote, Field, Input, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount as figure, decimalsOf, money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { scale, unscale } from '../pos/cart'
import { AccountSelect, CancelButton, CancelledBadge, DateField, day, PartyPicker, useName, type Label, type Named } from './accounting'
import { useCompany, useMe } from './data'
import { BranchField, date, Facts, Sum, today, useBranchChoice } from './documents'
import { PrintSheet } from './PrintSheet'
import { Records } from './Sales'

type Kind = 'customer' | 'vendor' | 'account'
type Type = 'receipt' | 'payment'
type Invoice = { id: number; number: string; vendor_invoice_number?: string; date: string; due_date?: string | null; total: string; due: string; amount: string; is_invoice?: boolean }
type Voucher = {
  id: number; number: string; type: Type; party_type: Kind; voucher_date: string; amount: string; reference: string | null; note: string | null; cancelled_at: string | null; cancel_reason: string | null; branch_id: number
  party: Named & { vat_number?: string | null; mobile?: string | null; city?: string | null }; account: Label; branch: string; user: string; invoices: Invoice[]; left: string; can_cancel: boolean; can_allocate: boolean
}

const kinds = {
  customer: {
    base: '/customer-payments', title: 'Customer Payments', subtitle: 'Money customers paid you, and which invoices it was for', button: 'New Customer Payment', make: 'sales.receive_payment', party: 'Customer', balance: 'Owes you',
    types: { receipt: 'Customer pays you', payment: 'You give money back' }, first: 'receipt',
  },
  vendor: {
    base: '/vendor-payments', title: 'Vendor Payments', subtitle: 'Money you paid to vendors, and for which invoices', button: 'New Vendor Payment', make: 'purchases.pay', party: 'Vendor', balance: 'You owe',
    types: { payment: 'You pay the vendor', receipt: 'Vendor gives money back' }, first: 'payment',
  },
  account: {
    base: '/vouchers', title: 'Other Receipts & Payments', subtitle: 'Money that is not from a customer or to a vendor: owner, loans, salaries, tax, bank deposits', button: 'New Receipt or Payment', make: 'accounting.journal.post', party: 'Account', balance: undefined,
    types: { payment: 'Money goes out', receipt: 'Money comes in' }, first: 'payment',
  },
} as const

const TypeBadge = ({ type }: { type: Type }) => {
  const { t } = useI18n()
  return <Badge tone={type === 'receipt' ? 'green' : 'amber'}>{t(type === 'receipt' ? 'Money in' : 'Money out')}</Badge>
}

type Row = { id: number; number: string; type: Type; voucher_date: string; amount: string; reference: string | null; cancelled_at: string | null; party: string; account: Label; branch: string; user: string }
export function Vouchers({ kind }: { kind: Kind }) {
  const k = kinds[kind]
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const name = useName()
  const open = useOpen()
  return (
    <Records<Row> path="vouchers" title={k.title} subtitle={k.subtitle} params={{ company_id: company.id, party_type: kind }} action={can(k.make) ? k.button : undefined} onAction={() => open(`${k.base}/new`)} columns={[
      { header: 'Number', cell: (v) => <><p className="font-mono">{v.number}</p>{v.reference && <p className="text-xs text-slate-500">{v.reference}</p>}</> },
      { header: 'Date', cell: (v) => date(v.voucher_date) },
      { header: k.party, cell: (v) => <><p>{v.party}</p><p className="text-xs text-slate-500">{v.branch} · {v.user}</p></> },
      { header: 'Cash or bank', cell: (v) => name(v.account) },
      { header: 'Type', cell: (v) => (v.cancelled_at ? <CancelledBadge at={v.cancelled_at} /> : <TypeBadge type={v.type} />) },
      { header: 'Amount', cell: (v) => <span dir="ltr" className={`font-medium whitespace-nowrap ${v.cancelled_at ? 'text-slate-400 line-through' : ''}`}>{money(company.currency, v.amount)}</span> },
      { header: '', cell: (v) => <Button variant="ghost" onClick={() => open(`${k.base}/${v.id}`)}>{t('Open')}</Button> },
    ]} />
  )
}

/** Spreads an amount over the invoices, oldest first. */
function spread(invoices: Invoice[], amount: bigint, places: number): Record<number, string> {
  const out: Record<number, string> = {}
  for (const i of invoices) {
    if (amount <= 0n) break
    const due = scale(i.due, places)
    const part = due < amount ? due : amount
    out[i.id] = unscale(part, places)
    amount -= part
  }
  return out
}

function useAllocation(invoices: Invoice[] | undefined, amount: string) {
  const places = decimalsOf(useCompany().company.currency)
  const [own, setOwn] = useState<Record<number, string> | null>(null)
  const money = scale(amount, places)
  const values = own ?? spread(invoices ?? [], money, places)
  const used = (invoices ?? []).reduce((s, i) => s + scale(values[i.id] ?? '', places), 0n)
  return {
    values, places, used, left: money - used, set: (id: number, v: string) => setOwn({ ...values, [id]: v }), reset: () => setOwn(null), changed: own !== null,
    payload: (invoices ?? []).filter((i) => scale(values[i.id] ?? '', places) > 0n).map((i) => ({ invoice_id: i.id, amount: values[i.id] })),
    valid: used <= money && (invoices ?? []).every((i) => scale(values[i.id] ?? '', places) <= scale(i.due, places)),
  }
}

function InvoiceTable({ invoices, use }: { invoices: Invoice[]; use: ReturnType<typeof useAllocation> }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const cash = (v: string) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, v)}</span>
  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-sm text-slate-600">{t('The oldest invoices are paid first. Change the amounts if the money is for other invoices.')}</p>
        {use.changed && <Button variant="ghost" onClick={use.reset}>{t('Oldest first')}</Button>}
      </div>
      <Table rows={invoices} columns={[
        { header: 'Invoice', cell: (i) => <><p className="font-mono">{i.number}</p>{i.vendor_invoice_number && <p className="font-mono text-xs text-slate-500">{i.vendor_invoice_number}</p>}</> },
        { header: 'Date', cell: (i) => day(i.date) },
        { header: 'Pay before', cell: (i) => date(i.due_date ?? null) },
        { header: 'Total', cell: (i) => cash(i.total) },
        { header: 'Still open', cell: (i) => cash(i.due) },
        { header: 'Use now', cell: (i) => <Input type="number" min={0} max={i.due} step="any" placeholder="0" className="w-32!" aria-label={`${t('Use now')} ${i.number}`} value={use.values[i.id] ?? ''} onChange={(e) => use.set(i.id, e.target.value)} /> },
      ]} />
      <div className="ms-auto w-full max-w-sm space-y-2 text-sm">
        <Sum label="Used for invoices" value={money(company.currency, unscale(use.used, use.places))} />
        {use.left >= 0n && <Sum strong label="Left for later invoices" value={money(company.currency, unscale(use.left, use.places))} />}
        {!use.valid && <p role="alert" className="text-xs text-red-600">{t('Check the amounts: an invoice gets too much, or they add up to more than the money.')}</p>}
      </div>
    </>
  )
}

const getOpen = (kind: Kind, branch: number, party: number, type: Type) => async () => (await api.get<{ data: Invoice[] }>('vouchers/open', { params: { branch_id: branch, party_type: kind, party_id: party, type } })).data.data

export function NewVoucher({ kind }: { kind: Kind }) {
  const k = kinds[kind]
  const { t } = useI18n()
  const client = useQueryClient()
  const open = useOpen()
  const [params] = useSearchParams()
  const [uuid] = useState(() => crypto.randomUUID())
  const choice = useBranchChoice()
  const branch = choice.branch?.id ?? 0
  const [type, setType] = useState<Type>(k.first)
  const [party, setParty] = useState(Number(params.get('party')))
  const [account, setAccount] = useState(0)
  const [amount, setAmount] = useState('')
  const [on, setOn] = useState(today())
  const [reference, setReference] = useState('')
  const [note, setNote] = useState('')
  const { data: options, error: failed } = useQuery({ queryKey: ['voucher-options', kind, branch], enabled: !!branch, queryFn: async () => (await api.get<{ accounts: Named[]; parties: (Named & { balance?: string })[] }>('vouchers/options', { params: { branch_id: branch, party_type: kind } })).data })
  const from = account || options?.accounts.find((a) => a.code === '1120')?.id || options?.accounts[0]?.id || 0
  const { data: invoices } = useQuery({ queryKey: ['voucher-open', kind, branch, party, type], enabled: kind !== 'account' && !!branch && !!party, queryFn: getOpen(kind, branch, party, type) })
  const use = useAllocation(invoices, amount)
  const save = useMutation({
    mutationFn: async (print: boolean) => ({ print, id: (await api.post<Voucher>('vouchers', { uuid, branch_id: branch, party_type: kind, type, party_id: party, account_id: from, amount, voucher_date: on, reference: reference || null, note: note || null, allocations: use.payload })).data.id }),
    onSuccess: async (v) => { await client.invalidateQueries(); open(`${k.base}/${v.id}`, v.print) },
  })
  const error = save.error ?? failed
  return (
    <DocPage title={k.button} onClose={() => open(k.base)} actions={<SaveButtons form="voucher" label="Save" disabled={!party || !from || !(Number(amount) > 0) || !use.valid || save.isPending} />}>
      <DocForm id="voucher" dirty={!save.isSuccess && !!(amount || note)} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={error ? readError(error).message : undefined} />
        <Panel><div className="grid gap-4 sm:grid-cols-2">
          <PartyPicker label={k.party} parties={options?.parties.filter((p) => p.id !== from)} value={party} balanceLabel={k.balance} onChange={(id) => { setParty(id); use.reset() }} />
          <Field label="What happens" required>{(id) => <Select id={id} value={type} onChange={(e) => { setType(e.target.value as Type); use.reset() }}>{Object.entries(k.types).map(([v, label]) => <option key={v} value={v}>{t(label)}</option>)}</Select>}</Field>
          <Field label="Amount" required>{(id) => <Input id={id} type="number" min={0} step="any" required value={amount} onChange={(e) => { setAmount(e.target.value) }} />}</Field>
          <AccountSelect label={type === 'receipt' ? 'Received in' : 'Paid from'} accounts={options?.accounts} value={from} onChange={setAccount} hint={t("Not from a cashier's drawer")} />
          <DateField value={on} max={today()} onChange={setOn} />
          <Field label="Reference">{(id) => <Input id={id} maxLength={100} placeholder={t('Cheque or transfer number')} value={reference} onChange={(e) => setReference(e.target.value)} />}</Field>
          <BranchField choice={choice} />
          <Field label="Note">{(id) => <Input id={id} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
        </div></Panel>
        {kind !== 'account' && !!party && invoices && (invoices.length
          ? <InvoiceTable invoices={invoices} use={use} />
          : <p className="rounded-lg border border-dashed border-slate-300 px-6 py-6 text-center text-sm text-slate-500">{t('No open invoices in this branch. The money stays on the account and can be used for a later invoice.')}</p>)}
      </DocForm>
    </DocPage>
  )
}

export function VoucherPage() {
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const name = useName()
  const open = useOpen()
  const id = Number(useParams().id)
  const [using, setUsing] = useState(false)
  const { data: v, error } = useQuery({ queryKey: ['voucher', id], queryFn: async () => (await api.get<Voucher>(`vouchers/${id}`)).data })
  const cash = (x: string) => <span dir="ltr">{money(company.currency, x)}</span>
  const k = kinds[v?.party_type ?? 'account']
  if (v && using) return <UseMoney voucher={v} onClose={() => setUsing(false)} />
  const link = (i: Invoice) => (v?.party_type === 'vendor' ? `/purchases/${i.id}` : `${i.is_invoice ? '/sales-invoices' : '/sales'}/${i.id}`)
  return (
    <DocPage title={v?.number ?? '…'} status={v && (v.cancelled_at ? <CancelledBadge at={v.cancelled_at} /> : <TypeBadge type={v.type} />)} onClose={() => open(k.base)} onNew={v && can(k.make) ? () => open(`${k.base}/new`) : undefined} actions={v && <>
      <PrintAction auto><VoucherPrint v={v} /></PrintAction>
      {v.can_cancel && <CancelButton path={`vouchers/${v.id}/cancel`} what="Cancel payment" />}
      {v.can_allocate && <Button variant="primary" onClick={() => setUsing(true)}>{t('Use for invoices')}</Button>}
    </>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {v && <>
        <Panel><Facts items={[[k.party, name(v.party)], ['What happens', t(k.types[v.type])], ['Amount', cash(v.amount)], [v.type === 'receipt' ? 'Received in' : 'Paid from', name(v.account)], ['Date', date(v.voucher_date)], ['Reference', v.reference], ['Branch', v.branch], ['Created by', v.user], ['Note', v.note], ['Why cancelled', v.cancel_reason]]} /></Panel>
        {v.party_type !== 'account' && !v.cancelled_at && <>
          {v.invoices.length > 0 && <Table rows={v.invoices} columns={[
            { header: 'Invoice', cell: (i) => <button type="button" className="font-mono text-brand underline" onClick={() => open(link(i))}>{i.number}</button> },
            { header: 'Date', cell: (i) => day(i.date) },
            { header: 'Total', cell: (i) => cash(i.total) },
            { header: 'Amount', cell: (i) => cash(i.amount) },
          ]} />}
          {Number(v.left) > 0 && <div className="ms-auto w-full max-w-sm"><Sum strong label="Left for later invoices" value={money(company.currency, v.left)} /></div>}
        </>}
      </>}
    </DocPage>
  )
}

/** Money that was received or paid earlier is now used for invoices. */
function UseMoney({ voucher, onClose }: { voucher: Voucher; onClose: () => void }) {
  const name = useName()
  const client = useQueryClient()
  const { data: invoices, error } = useQuery({ queryKey: ['voucher-open', voucher.party_type, voucher.branch_id, voucher.party.id, voucher.type], queryFn: getOpen(voucher.party_type, voucher.branch_id, voucher.party.id, voucher.type) })
  const use = useAllocation(invoices, voucher.left)
  const save = useMutation({ mutationFn: () => api.post(`vouchers/${voucher.id}/allocations`, { allocations: use.payload }), onSuccess: async () => { await client.invalidateQueries(); onClose() } })
  const failed = save.error ?? error
  return (
    <DocPage title="Use for invoices" description={`${voucher.number} · ${name(voucher.party)}`} onClose={onClose} actions={<SaveButtons form="use-money" label="Save" print={false} disabled={!use.payload.length || !use.valid || save.isPending} />}>
      <DocForm id="use-money" dirty={use.changed && !save.isSuccess} onSave={() => save.mutate()}>
        <ErrorNote message={failed ? readError(failed).message : undefined} />
        {invoices && <InvoiceTable invoices={invoices} use={use} />}
      </DocForm>
    </DocPage>
  )
}

function VoucherPrint({ v }: { v: Voucher }) {
  const { company } = useCompany()
  const cash = (x: string) => figure(company.currency, x)
  const receipt = v.type === 'receipt'
  return (
    <PrintSheet<Invoice> title={receipt ? 'Receipt Voucher' : 'Payment Voucher'} branch={v.branch} number={v.number} party={{ label: receipt ? 'Received from' : 'Paid to', name: v.party.name, lines: [v.party.name_ar, v.party.vat_number, v.party.mobile, v.party.city] }}
      facts={[['Date', date(v.voucher_date)], [receipt ? 'Received in' : 'Paid from', v.account.name], ['Reference', v.reference], ['Branch', v.branch], ['Created by', v.user], ...(v.cancelled_at ? [['Status', 'Cancelled'] as [string, string]] : [])]}
      rows={v.invoices} columns={[{ header: 'Invoice', cell: (i) => i.number }, { header: 'Date', cell: (i) => day(i.date) }, { header: 'Amount', cell: (i) => cash(i.amount), number: true }]}
      totals={[...(Number(v.left) > 0 && v.invoices.length ? [['Left for later invoices', cash(v.left)] as [string, string]] : []), ['Total', `${company.currency} ${cash(v.amount)}`]]} note={v.note} sign={['Paid by', 'Received by']} />
  )
}
