import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { useParams } from 'react-router'
import { DocForm, DocPage, Panel, PrintAction, SaveButtons, useOpen } from '../../components/DocPage'
import { Button, ErrorNote, Field, Input, Select, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, money, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { SerialList } from '../../components/Serials'
import { useCompany } from './data'
import { date, Facts, Sum } from './documents'
import { Both, PrintSheet } from './PrintSheet'
import { when } from './Sales'

type Line = { id: number; name: string; unit_name: string; quantity: string; total: string; credited: string }

/** Lowers the price of a finished invoice: a credit note for a customer, or a debit note to a vendor. No goods move. */
export function PriceNoteForm({ title, description, help, save: label, currency, lines, methods, onSave, onClose }: {
  title: string; description: string; help: string; save: string; currency: string; lines: Line[]; methods?: [string, string][]
  onSave: (data: { uuid: string; reason: string; method: string; lines: { id: number; amount: string }[] }, print: boolean) => Promise<void>; onClose: () => void
}) {
  const { t } = useI18n()
  const client = useQueryClient()
  const [uuid] = useState(() => crypto.randomUUID())
  const [amounts, setAmounts] = useState<Record<number, string>>({})
  const [reason, setReason] = useState('')
  const [method, setMethod] = useState(methods?.[0][0] ?? '')
  const chosen = lines.filter((l) => Number(amounts[l.id]) > 0)
  const left = (l: Line) => Math.round((Number(l.total) - Number(l.credited)) * 1000) / 1000
  const save = useMutation({
    mutationFn: async (print: boolean) => { await onSave({ uuid, reason, method, lines: chosen.map((l) => ({ id: l.id, amount: amounts[l.id] })) }, print) },
    onSuccess: () => client.invalidateQueries(),
  })
  return (
    <DocPage title={title} description={description} onClose={onClose} actions={<SaveButtons form="price-note" label={label} disabled={!chosen.length || save.isPending} />}>
      <DocForm id="price-note" dirty={chosen.length > 0 && !save.isSuccess} onSave={(print) => save.mutate(print)}>
        <ErrorNote message={save.error ? readError(save.error).message : undefined} />
        <p className="text-sm text-slate-600">{t(help)}</p>
        <Table rows={lines} columns={[
          { header: 'Product', cell: (l) => l.name },
          { header: 'Quantity', cell: (l) => `${plain(l.quantity)} ${l.unit_name}` },
          { header: 'Total', cell: (l) => <span dir="ltr">{money(currency, left(l))}</span> },
          { header: 'Lower by (with VAT)', cell: (l) => <Input type="number" min={0} max={left(l)} step="any" disabled={left(l) <= 0} placeholder="0" className="w-32!" aria-label={`${t('Lower by (with VAT)')} ${l.name}`} value={amounts[l.id] ?? ''} onChange={(e) => setAmounts((a) => ({ ...a, [l.id]: e.target.value }))} /> },
        ]} />
        <div className="grid items-start gap-6 lg:grid-cols-2">
          <Panel><div className="space-y-4">
            <Field label="Reason" required>{(id) => <Input id={id} required maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} />}</Field>
            {methods && <Field label="Refund by" required hint={t('An unpaid credit bill is reduced first. Only money already paid is handed back.')}>{(id) => <Select id={id} value={method} onChange={(e) => setMethod(e.target.value)}>{methods.map(([k, v]) => <option key={k} value={k}>{t(v)}</option>)}</Select>}</Field>}
          </div></Panel>
          <Panel><Sum strong label="Total" value={money(currency, chosen.reduce((s, l) => s + Number(amounts[l.id]), 0))} /></Panel>
        </div>
      </DocForm>
    </DocPage>
  )
}

type VendorNote = {
  id: number; kind: 'return' | 'note'; number: string; created_at: string; reason: string; net: string; tax: string; rounding: string; total: string; purchase_id: number; branch: string; user: string
  purchase_number: string; vendor_invoice_number: string; invoice_date: string; vendor: { name: string; vat_number: string | null }
  lines: { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; tax_rate: string; net: string; tax: string; total: string; serials: string[] }[]
}

/** Goods sent back to a vendor, or a debit note. */
export function VendorNotePage() {
  const { t } = useI18n()
  const { company } = useCompany()
  const id = Number(useParams().id)
  const open = useOpen()
  const { data: r, error } = useQuery({ queryKey: ['purchase-return', id], queryFn: async () => (await api.get<VendorNote>(`purchase-returns/${id}`)).data })
  const note = r?.kind === 'note'
  const cash = (v: string) => amount(company.currency, v)
  const extra = r && Number(r.rounding) ? [['Rounding', cash(r.rounding)] as [string, string]] : []
  return (
    <DocPage title={r?.number ?? '…'} onClose={() => open(note ? '/debit-notes' : '/purchase-returns')} actions={r && <>
      <Button onClick={() => open(`/purchases/${r.purchase_id}`)}>{t('Open invoice')}</Button>
      <PrintAction auto>
        <PrintSheet title={note ? 'Debit Note' : 'Purchase Return'} branch={r.branch} number={r.number} party={{ label: 'Vendor', name: r.vendor.name, lines: [r.vendor.vat_number && `VAT ${r.vendor.vat_number}`] }}
          facts={[['Date', when(r.created_at)], ["Vendor's invoice number", r.vendor_invoice_number], ['Invoice date', date(r.invoice_date)], ['Reason', r.reason], ['Branch', r.branch], ['Created by', r.user]]}
          rows={r.lines} columns={[
            { header: 'Product', cell: (l) => <Both line={l} /> },
            ...(note ? [] : [{ header: 'Quantity', cell: (l: VendorNote['lines'][number]) => `${plain(l.quantity)} ${l.unit_name}`, number: true }]),
            { header: 'Before tax', cell: (l) => cash(l.net), number: true }, { header: 'Tax', cell: (l) => cash(l.tax), number: true }, { header: 'Total', cell: (l) => cash(l.total), number: true },
          ]}
          totals={[['Before tax', cash(r.net)], ['Tax', cash(r.tax)], ...extra, ['Total', `${company.currency} ${cash(r.total)}`]]} sign={['Received by', 'Signature']} />
      </PrintAction>
    </>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      {r && <>
        <Panel><Facts items={[['Vendor', r.vendor.name], ['For invoice', r.purchase_number], ["Vendor's invoice number", r.vendor_invoice_number], ['Date', when(r.created_at)], ['Branch', r.branch], ['Created by', r.user], ['Reason', r.reason]]} /></Panel>
        <Table rows={r.lines} columns={[
          { header: 'Product', cell: (l) => <>{l.name}<SerialList serials={l.serials} /></> },
          ...(note ? [] : [{ header: 'Quantity', cell: (l: VendorNote['lines'][number]) => `${plain(l.quantity)} ${l.unit_name}` }]),
          { header: 'Tax', cell: (l) => <span dir="ltr">{cash(l.tax)}</span> },
          { header: 'Total', cell: (l) => <span dir="ltr" className="font-medium">{cash(l.total)}</span> },
        ]} />
        <div className="ms-auto w-full max-w-md space-y-2 text-sm">
          <Sum label="Before tax" value={cash(r.net)} />
          <Sum label="Tax" value={cash(r.tax)} />
          {extra.map(([k, v]) => <Sum key={k} label={k} value={v} />)}
          <Sum strong label="Total" value={money(company.currency, r.total)} />
        </div>
      </>}
    </DocPage>
  )
}
