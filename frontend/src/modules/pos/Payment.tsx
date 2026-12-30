import { AxiosError } from 'axios'
import { useMutation } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useState, type FormEvent } from 'react'
import { Button, ErrorNote, Input, Select, Sheet } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, decimalsOf, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { isOffline, unreachable, useOffline } from '../../lib/offline'
import { scale, unscale } from './cart'
import type { SalePayload } from './Till'
import { methodNames, type Method, type PosCustomer, type SaleDetail } from './types'

type Row = { method: Method; amount: string }
type Props = {
  currency: string
  total: bigint
  customer: PosCustomer | null
  build: (payments: Row[]) => SalePayload
  pending: SalePayload | null
  onPending: (p: SalePayload | null) => void
  onDone: (s: SaleDetail) => void
  /** Saves the sale on this computer when the server cannot be reached. Null when this sale needs the server. */
  saveHere: ((p: SalePayload) => Promise<SaleDetail>) | null
  onStale: (message: string) => void
  onClose: () => void
}

/** Opens at the side, over the bill. */
export function Payment({ currency, total, customer, build, pending, onPending, onDone, saveHere, onStale, onClose }: Props) {
  const { t } = useI18n()
  const places = decimalsOf(currency)
  const { offline } = useOffline()
  const [rows, setRows] = useState<Row[]>([{ method: 'cash', amount: plain(unscale(total, places)) }])
  const methods = (Object.keys(methodNames) as Method[]).filter((m) => m !== 'credit' || (customer?.credit_limit != null && !offline))
  const sum = (only?: Method) => rows.filter((r) => !only || r.method === only).reduce((s, r) => s + scale(r.amount, places), 0n)
  const left = total - sum()
  const nonCash = sum() - sum('cash')
  const money = (v: bigint) => amount(currency, unscale(v, places))
  const set = (i: number, patch: Partial<Row>) => setRows((r) => r.map((x, j) => (j === i ? { ...x, ...patch } : x)))

  const send = useMutation({
    mutationFn: async (payload: SalePayload) => {
      const here = payload.payments.some((p) => p.method === 'credit') ? null : saveHere
      if (here && isOffline()) return here(payload)
      try {
        return (await api.post<SaleDetail>('sales', payload, { timeout: 15_000 })).data
      } catch (e) {
        // The server may have recorded it all the same. It is saved with the same uuid, so it can never count twice.
        if (here && unreachable(e)) return here(payload)
        throw e
      }
    },
    onSuccess: onDone,
    onError: (e, payload) => {
      if (!(e instanceof AxiosError)) return // it could not be saved here either
      const status = e instanceof AxiosError ? e.response?.status : undefined
      // No clear answer: the sale may have been recorded. Keep the very same sale, so trying again can never charge twice.
      if (!status || status >= 500 || status === 429) return onPending(payload)
      onPending(null)
      const code = (e as AxiosError<{ code?: string }>).response?.data?.code ?? ''
      if (['price_changed', 'out_of_stock', 'product_unavailable'].includes(code)) onStale(readError(e).message)
    },
  })
  const submit = (e: FormEvent) => { e.preventDefault(); if (left <= 0n && nonCash <= total) send.mutate(build(rows.filter((r) => scale(r.amount, places) > 0n))) }

  if (pending) {
    return (
      <Sheet key="pending" open onClose={() => undefined} title="Waiting for the server" footer={<Button variant="primary" autoFocus disabled={send.isPending} onClick={() => send.mutate(pending)}>{send.isPending ? '…' : t('Try again')}</Button>}>
        <p className="text-sm">{t('The connection was lost while saving this sale. Press "Try again". The customer will not be charged twice.')}</p>
      </Sheet>
    )
  }
  const notes = currency === 'SAR' || currency === 'AED' || currency === 'QAR' ? [10, 50, 100, 200, 500] : currency === 'INR' ? [100, 200, 500, 2000] : [1, 5, 10, 20]
  return (
    <Sheet open side onClose={() => !send.isPending && onClose()} title="Payment" footer={<>
      <Button onClick={onClose} disabled={send.isPending} className="h-14!">{t('Cancel')} (Esc)</Button>
      <Button variant="primary" type="submit" form="payment" disabled={left > 0n || nonCash > total || send.isPending} className="h-14! flex-1 text-lg!">{send.isPending ? '…' : t('Complete sale')}</Button>
    </>}>
      <form id="payment" onSubmit={submit} className="space-y-5">
        <div className="rounded-lg bg-brand-soft p-4 text-center"><p className="text-sm text-slate-600">{t('Total')}</p><p dir="ltr" className="text-4xl font-bold">{currency} {money(total)}</p></div>
        {offline && saveHere && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('No internet. This bill is saved on this computer and sent later.')}</p>}
        <ErrorNote message={send.error ? readError(send.error).message : undefined} />
        {rows.length === 1 && (
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {methods.map((m) => <button key={m} type="button" aria-pressed={rows[0].method === m} onClick={() => setRows([{ method: m, amount: plain(unscale(total, places)) }])} className={`h-12 rounded-lg border text-sm font-semibold ${rows[0].method === m ? 'border-brand bg-brand text-white' : 'border-slate-200 hover:bg-slate-50'}`}>{t(methodNames[m])}</button>)}
          </div>
        )}
        {rows.map((r, i) => (
          <div key={i} className="flex gap-2">
            {rows.length > 1 && <Select aria-label={t('Payment method')} value={r.method} onChange={(e) => set(i, { method: e.target.value as Method })} className="h-12! flex-1">{methods.filter((m) => m === r.method || !rows.some((x) => x.method === m)).map((m) => <option key={m} value={m}>{t(methodNames[m])}</option>)}</Select>}
            <Input autoFocus={i === 0} onFocus={(e) => e.target.select()} aria-label={t('Amount')} inputMode="decimal" dir="ltr" value={r.amount} onChange={(e) => new RegExp(`^\\d{0,9}(\\.\\d{0,${places}})?$`).test(e.target.value) && set(i, { amount: e.target.value })} className="h-12! flex-1 text-lg! font-semibold" />
            {rows.length > 1 && <button type="button" aria-label={t('Delete')} onClick={() => setRows((x) => x.filter((_, j) => j !== i))} className="rounded p-3 text-red-600 hover:bg-red-50"><Trash2 size={16} /></button>}
          </div>
        ))}
        {rows.length === 1 && rows[0].method === 'cash' && <div className="flex flex-wrap gap-2">{notes.filter((n) => BigInt(n) * 10n ** BigInt(places) > total).map((n) => <Button key={n} onClick={() => set(0, { amount: String(n) })}>{n}</Button>)}</div>}
        {rows.length < methods.length && <Button variant="ghost" onClick={() => setRows((r) => [...r, { method: methods.find((m) => !r.some((x) => x.method === m))!, amount: left > 0n ? plain(unscale(left, places)) : '' }])}><Plus size={16} /> {t('Split payment')}</Button>}
        {nonCash > total && <ErrorNote message={t('Only cash can be more than the total.')} />}
        <p className={`flex justify-between text-lg font-bold ${left > 0n ? 'text-red-600' : 'text-green-700'}`}><span>{t(left > 0n ? 'Still to pay' : 'Change')}</span><span dir="ltr">{money(left > 0n ? left : -left)}</span></p>
      </form>
    </Sheet>
  )
}
