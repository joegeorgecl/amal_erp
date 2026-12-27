import { useQueryClient } from '@tanstack/react-query'
import { Search } from 'lucide-react'
import { useState } from 'react'
import { FormSheet } from '../../components/FormSheet'
import { Badge, Button, Field, Input, Select } from '../../components/ui'
import { api } from '../../lib/api'
import { money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { useCompany } from './data'
import { date } from './documents'

export type Named = { id: number; code?: string; name: string; name_ar: string | null }
export type Label = { name: string; name_ar: string | null }

/** The name in the language on screen. */
export function useName() {
  const { lang } = useI18n()
  return (x: Label) => (lang === 'ar' && x.name_ar) || x.name
}

/** A payment that was cancelled leaves two opposite rows on the invoice. Neither needs to be shown. */
export const livePayments = <T extends { voucher_id?: number | null; amount: string }>(rows: T[]) =>
  rows.filter((p) => !p.voucher_id || rows.filter((x) => x.voucher_id === p.voucher_id).reduce((s, x) => s + Number(x.amount), 0) !== 0)

export function AccountSelect({ label, accounts, value, onChange, hint }: { label: string; accounts?: Named[]; value: number; onChange: (id: number) => void; hint?: string }) {
  const name = useName()
  return (
    <Field label={label} required hint={hint}>{(id) => (
      <Select id={id} required value={value || ''} onChange={(e) => onChange(Number(e.target.value))}>
        {accounts?.map((a) => <option key={a.id} value={a.id}>{name(a)}</option>)}
      </Select>
    )}</Field>
  )
}

/** Type a few letters to find somebody in a list that may be long. */
export function PartyPicker<T extends Named & { balance?: string }>({ label, parties, value, onChange, balanceLabel }: { label: string; parties?: T[]; value: number; onChange: (id: number) => void; balanceLabel?: string }) {
  const { t } = useI18n()
  const name = useName()
  const { company } = useCompany()
  const [text, setText] = useState<string | null>(null)
  const chosen = parties?.find((p) => p.id === value)
  const q = (text ?? '').trim().toLowerCase()
  const found = parties?.filter((p) => `${p.code ?? ''} ${p.name} ${p.name_ar ?? ''}`.toLowerCase().includes(q)).slice(0, 50)
  const pick = (p: T) => { onChange(p.id); setText(null) }
  return (
    <Field label={label} required hint={chosen?.balance !== undefined && balanceLabel ? `${t(balanceLabel)}: ${money(company.currency, chosen.balance)}` : undefined}>{(id) => (
      <div className="relative">
        <Search size={16} className="absolute start-3 top-3 text-slate-400" />
        <Input id={id} className="ps-9" autoComplete="off" placeholder={t('Search')} value={text ?? (chosen ? name(chosen) : '')} onFocus={() => setText('')} onBlur={() => setText(null)} onChange={(e) => setText(e.target.value)}
          onKeyDown={(e) => { if (e.key === 'Enter' && q && found?.length) { e.preventDefault(); pick(found[0]); e.currentTarget.blur() } }} />
        {text !== null && (
          <ul className="absolute inset-x-0 top-11 z-10 max-h-72 overflow-y-auto rounded-md border border-slate-200 bg-white shadow-lg">
            {found?.map((p) => (
              // Chosen on mouse down, because leaving the box closes the list before a click arrives.
              <li key={p.id}><button type="button" tabIndex={-1} onMouseDown={(e) => { e.preventDefault(); pick(p); (document.activeElement as HTMLElement | null)?.blur() }} className="flex w-full justify-between gap-4 px-3 py-2 text-start text-sm hover:bg-brand-soft">
                <bdi>{name(p)}</bdi><span dir="ltr" className="text-xs whitespace-nowrap text-slate-500">{p.balance !== undefined ? (Number(p.balance) ? money(company.currency, p.balance) : '') : p.code}</span>
              </button></li>
            ))}
            {found && !found.length && <li className="px-3 py-2 text-sm text-slate-500">{t('Not found')}</li>}
          </ul>
        )}
      </div>
    )}</Field>
  )
}

/** "Cancel" for a posted record: it stays visible, and the books get the opposite entry. */
export function CancelButton({ path, what }: { path: string; what: string }) {
  const { t } = useI18n()
  const client = useQueryClient()
  const [open, setOpen] = useState(false)
  return (
    <>
      <Button variant="danger" onClick={() => setOpen(true)}>{t(what)}</Button>
      {open && <FormSheet title={what} description={t('The record stays visible as cancelled, and the accounts are put back.')} submitLabel={what} initial={{}} onClose={() => setOpen(false)}
        fields={[{ name: 'reason', label: 'Reason', required: true }]}
        onSubmit={async (v) => { await api.post(path, v); await client.invalidateQueries() }} />}
    </>
  )
}

export function CancelledBadge({ at }: { at: string | null }) {
  const { t } = useI18n()
  return at ? <Badge tone="red">{t('Cancelled')}</Badge> : null
}

export const DateField = ({ label = 'Date', value, onChange, max, min }: { label?: string; value: string; onChange: (v: string) => void; max?: string; min?: string }) => (
  <Field label={label} required>{(id) => <Input id={id} type="date" required min={min} max={max} value={value} onChange={(e) => onChange(e.target.value)} />}</Field>
)

/** Documents carry either a day or a moment. */
export const day = (v: string) => (v.length > 10 ? new Date(v).toLocaleDateString('en-GB') : date(v))
