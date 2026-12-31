import { AxiosError } from 'axios'
import { useMutation } from '@tanstack/react-query'
import { Plus, Trash2 } from 'lucide-react'
import { useEffect, type FormEvent } from 'react'
import { Button, ErrorNote, Input, Select, Sheet } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount, decimalsOf } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { isOffline, unreachable, useOffline } from '../../lib/offline'
import { scale, unscale } from './cart'
import type { SalePayload } from './Till'
import { methodNames, type Method, type PosCustomer, type SaleDetail } from './types'

/** An empty amount means: whatever is left to pay. */
export type PayRow = { method: Method; amount: string }
export const unpaid: PayRow[] = [{ method: 'cash', amount: '' }]
type Props = {
  currency: string
  total: bigint
  ready: boolean
  customer: PosCustomer | null
  rows: PayRow[]
  onRows: (r: PayRow[]) => void
  build: (payments: PayRow[]) => SalePayload
  pending: SalePayload | null
  onPending: (p: SalePayload | null) => void
  onDone: (s: SaleDetail) => void
  /** Saves the sale on this computer when the server cannot be reached. Null when this sale needs the server. */
  saveHere: ((p: SalePayload) => Promise<SaleDetail>) | null
  onStale: (message: string) => void
  onHold: (() => void) | null
  canHold: boolean
}

/** Not about the payment: the bill itself has to change first, so the message is shown there. */
const stale = (e: unknown) => e instanceof AxiosError && ['price_changed', 'out_of_stock', 'product_unavailable'].includes((e as AxiosError<{ code?: string }>).response?.data?.code ?? '')

/** Always beside the bill, so a sale is finished without leaving the page. */
export function Payment({ currency, total, ready, customer, rows: chosen, onRows, build, pending, onPending, onDone, saveHere, onStale, onHold, canHold }: Props) {
  const { t } = useI18n()
  const places = decimalsOf(currency)
  const { offline } = useOffline()
  const methods = (Object.keys(methodNames) as Method[]).filter((m) => m !== 'credit' || (customer?.credit_limit != null && !offline))
  // Credit goes away with the customer it belonged to.
  const allowed = chosen.filter((r) => methods.includes(r.method))
  const rows = allowed.length ? allowed : unpaid
  const open = rows.findIndex((r) => r.amount === '')
  const typed = rows.reduce((s, r) => s + scale(r.amount, places), 0n)
  const paid = rows.map((r, i) => (i !== open ? scale(r.amount, places) : total > typed ? total - typed : 0n))
  const sum = paid.reduce((a, b) => a + b, 0n)
  const left = total - sum
  const nonCash = paid.reduce((s, v, i) => (rows[i].method === 'cash' ? s : s + v), 0n)
  const money = (v: bigint) => amount(currency, unscale(v, places))
  const set = (i: number, patch: Partial<PayRow>) => onRows(rows.map((x, j) => (j === i ? { ...x, ...patch } : x)))
  const focus = (id: string) => setTimeout(() => document.getElementById(id)?.focus())

  const send = useMutation({
    mutationKey: ['pos', 'sale'],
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
      if (stale(e)) onStale(readError(e).message)
    },
  })
  // An old message must not stay beside a bill that was changed.
  const { reset } = send
  useEffect(() => reset(), [total, reset])
  const can = ready && left <= 0n && nonCash <= total && !send.isPending && !pending
  const submit = (e: FormEvent) => { e.preventDefault(); if (can) send.mutate(build(rows.map((r, i) => ({ method: r.method, amount: unscale(paid[i], places) })).filter((_, i) => paid[i] > 0n))) }
  const notes = currency === 'SAR' || currency === 'AED' || currency === 'QAR' ? [10, 50, 100, 200, 500] : currency === 'INR' ? [100, 200, 500, 2000] : [1, 5, 10, 20, 50]
  const split = rows.length > 1

  return (
    <form onSubmit={submit} className="flex min-h-0 flex-1 flex-col">
      <div className="min-h-0 flex-1 space-y-3 overflow-y-auto px-4 py-3">
        <div className="flex items-baseline justify-between rounded-xl bg-brand px-4 py-2.5 text-white"><span className="font-semibold">{t('Total')}</span><span dir="ltr" className="text-3xl font-bold"><span className="text-sm font-medium">{currency}</span> {money(total)}</span></div>
        {!split && (
          <div role="group" aria-label={t('Payment method')} className="flex gap-1.5">
            {methods.map((m) => <button key={m} type="button" aria-pressed={rows[0].method === m} onClick={() => { onRows([{ method: m, amount: '' }]); focus(m === 'cash' ? 'pay-amount' : 'pay-complete') }} className={`h-10 min-w-0 flex-auto rounded-lg border px-2 text-sm font-semibold ${rows[0].method === m ? 'border-brand bg-brand-soft text-brand ring-1 ring-brand' : 'border-slate-200 hover:bg-slate-50'}`}>{t(methodNames[m])}</button>)}
          </div>
        )}
        {rows.map((r, i) => (split || r.method === 'cash') && (
          <div key={i} className="flex items-center gap-2">
            {split
              ? <Select aria-label={t('Payment method')} value={r.method} onChange={(e) => set(i, { method: e.target.value as Method })} className="min-w-0 flex-1">{methods.filter((m) => m === r.method || !rows.some((x) => x.method === m)).map((m) => <option key={m} value={m}>{t(methodNames[m])}</option>)}</Select>
              : <label htmlFor="pay-amount" className="flex-1 text-sm font-medium">{t('Cash received')} <kbd className="ms-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs text-slate-500">F3</kbd></label>}
            <Input id={i === 0 ? 'pay-amount' : undefined} autoComplete="off" onFocus={(e) => e.target.select()} aria-label={t(split ? 'Amount' : 'Cash received')} inputMode="decimal" dir="ltr" placeholder={money(paid[i])} value={r.amount} onChange={(e) => new RegExp(`^\\d{0,9}(\\.\\d{0,${places}})?$`).test(e.target.value) && set(i, { amount: e.target.value })} className="w-36! text-end text-base! font-semibold" />
            {split && <button type="button" aria-label={t('Delete')} onClick={() => onRows(rows.length === 2 ? [{ method: rows[1 - i].method, amount: '' }] : rows.filter((_, j) => j !== i))} className="rounded p-2 text-red-600 hover:bg-red-50"><Trash2 size={16} /></button>}
          </div>
        ))}
        {!split && rows[0].method === 'cash' && total > 0n && <div className="flex gap-1.5">{notes.filter((n) => BigInt(n) * 10n ** BigInt(places) > total).slice(0, 5).map((n) => <Button key={n} onClick={() => { set(0, { amount: String(n) }); focus('pay-complete') }} className="h-9! min-w-0 flex-1 px-1!">{n}</Button>)}</div>}
        {rows.length < methods.length && <button type="button" onClick={() => onRows([...rows, { method: methods.find((m) => !rows.some((x) => x.method === m))!, amount: '' }])} className="flex items-center gap-1 text-sm font-semibold text-brand hover:underline"><Plus size={14} /> {t('Split payment')}</button>}
        {nonCash > total && <ErrorNote message={t('Only cash can be more than the total.')} />}
        {offline && saveHere && ready && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('No internet. This bill is saved on this computer and sent later.')}</p>}
        <ErrorNote message={send.error && !pending && !stale(send.error) ? readError(send.error).message : undefined} />
      </div>
      <div className="space-y-2 border-t border-slate-200 px-4 py-3">
        <p className={`flex justify-between text-lg font-bold ${left > 0n ? 'text-red-600' : left < 0n ? 'text-green-700' : 'text-slate-500'}`}><span>{t(left > 0n ? 'Still to pay' : 'Change')}</span><span dir="ltr">{money(left > 0n ? left : -left)}</span></p>
        <div className="flex gap-2">
          {onHold && <Button disabled={!canHold} onClick={onHold} className="h-12!">{t('Hold')} (F4)</Button>}
          <Button id="pay-complete" variant="primary" type="submit" disabled={!can} className="h-12! flex-1 text-base!">{send.isPending ? '…' : t('Complete sale')}</Button>
        </div>
      </div>
      {pending && (
        <Sheet open onClose={() => undefined} title="Waiting for the server" footer={<Button variant="primary" autoFocus disabled={send.isPending} onClick={() => send.mutate(pending)}>{send.isPending ? '…' : t('Try again')}</Button>}>
          <p className="text-sm">{t('The connection was lost while saving this sale. Press "Try again". The customer will not be charged twice.')}</p>
        </Sheet>
      )}
    </form>
  )
}
