import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'
import { DocPage, useOpen } from '../../components/DocPage'
import { Button, ErrorNote, Pager, SearchBox, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import type { Paginated } from '../../lib/types'
import { useCompany, useMe } from './data'
import { date } from './documents'
import { when } from './Sales'

type Row = { id: number; number: string; total: string; branch: string; customer?: string; vendor?: string; vendor_invoice_number?: string; document_date?: string; order_date?: string; invoice_date?: string; sold_at?: string; status?: string; is_invoice?: boolean }

// These documents always belong to an earlier one, so "New" first asks which.
const kinds = {
  delivery: {
    base: '/deliveries', title: 'New Delivery Note', help: 'Choose the sales order to send goods for.', path: 'sales-documents', params: { type: 'order', open: 1 }, button: 'Send goods',
    to: (r: Row) => `/sales-orders/${r.id}?do=send`, usable: (r: Row) => r.status === 'open' || r.status === 'partly', empty: 'No sales order is waiting for goods.', other: ['New Sales Order', '/sales-orders/new', 'sales.quote'],
  },
  saleReturn: {
    base: '/sales-returns', title: 'New Sales Return', help: 'Choose the invoice or bill the goods were sold on.', path: 'sales', params: { returnable: 1 }, button: 'Return goods',
    to: (r: Row) => `${r.is_invoice ? '/sales-invoices' : '/sales'}/${r.id}?do=return`, usable: () => true, empty: 'No sale found.', other: null,
  },
  creditNote: {
    base: '/credit-notes', title: 'New Credit Note', help: 'Choose the invoice or bill that should cost less.', path: 'sales', params: { returnable: 1 }, button: 'Lower the price',
    to: (r: Row) => `${r.is_invoice ? '/sales-invoices' : '/sales'}/${r.id}?do=credit`, usable: () => true, empty: 'No sale found.', other: null,
  },
  debitNote: {
    base: '/debit-notes', title: 'New Debit Note', help: 'Choose the purchase invoice the vendor made cheaper.', path: 'purchases', params: { returnable: 1 }, button: 'Lower the price',
    to: (r: Row) => `/purchases/${r.id}?do=debit`, usable: () => true, empty: 'No purchase invoice found.', other: null,
  },
  receipt: {
    base: '/goods-receipts', title: 'New Goods Received', help: 'Choose the approved purchase order the goods came for.', path: 'purchase-orders', params: { receivable: 1 }, button: 'Receive goods',
    to: (r: Row) => `/purchase-orders/${r.id}?do=receive`, usable: () => true, empty: 'No approved purchase order is waiting for goods. If you bought without an order, make a purchase invoice. It adds the goods to stock.', other: ['New Purchase', '/purchases/new', 'purchases.manage'],
  },
  purchaseReturn: {
    base: '/purchase-returns', title: 'New Purchase Return', help: 'Choose the purchase invoice the goods were bought on.', path: 'purchases', params: { returnable: 1 }, button: 'Return goods',
    to: (r: Row) => `/purchases/${r.id}?do=return`, usable: () => true, empty: 'No purchase invoice found.', other: null,
  },
} as const

export function StartFrom({ kind }: { kind: keyof typeof kinds }) {
  const k = kinds[kind]
  const { t } = useI18n()
  const { can } = useMe()
  const { company } = useCompany()
  const open = useOpen()
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const { data, isLoading, error } = useQuery({ queryKey: ['start-from', kind, company.id, search, page], queryFn: async () => (await api.get<Paginated<Row>>(k.path, { params: { company_id: company.id, ...k.params, search, page } })).data })
  const rows = data?.data.filter(k.usable)
  return (
    <DocPage title={k.title} description={t(k.help)} onClose={() => open(k.base)} actions={k.other && can(k.other[2]) && <Button onClick={() => open(k.other![1])}>{t(k.other[0])}</Button>}>
      <ErrorNote message={error ? readError(error).message : undefined} />
      <div className="flex justify-end"><SearchBox value={search} onChange={(v) => { setSearch(v); setPage(1) }} /></div>
      {rows && !rows.length && (data?.last_page ?? 1) === 1
        ? <p className="rounded-lg border border-dashed border-slate-300 px-6 py-12 text-center text-sm text-slate-500">{t(k.empty)}</p>
        : <Table rows={rows} loading={isLoading} columns={[
          { header: 'Number', cell: (r) => <><p className="font-mono">{r.number}</p>{r.vendor_invoice_number && <p className="font-mono text-xs text-slate-500">{r.vendor_invoice_number}</p>}</> },
          { header: 'Date', cell: (r) => (r.sold_at ? when(r.sold_at) : date((r.document_date ?? r.order_date ?? r.invoice_date)!)) },
          { header: kind === 'receipt' || kind === 'purchaseReturn' || kind === 'debitNote' ? 'Vendor' : 'Customer', cell: (r) => <><p>{r.customer ?? r.vendor}</p><p className="text-xs text-slate-500">{r.branch}</p></> },
          { header: 'Total', cell: (r) => <span dir="ltr" className="whitespace-nowrap">{money(company.currency, r.total)}</span> },
          { header: '', cell: (r) => <Button variant="primary" onClick={() => open(k.to(r))}>{t(k.button)}</Button> },
        ]} />}
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
    </DocPage>
  )
}
