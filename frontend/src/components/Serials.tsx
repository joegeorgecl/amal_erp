import { useQuery } from '@tanstack/react-query'
import { ScanBarcode, X } from 'lucide-react'
import { useRef, useState, type ClipboardEvent } from 'react'
import { api } from '../lib/api'
import { useI18n } from '../lib/i18n'
import { Button, Input } from './ui'

/** The server writes them the same way. */
export const tidySerial = (s: string) => s.replace(/\s+/g, '').toUpperCase()
export const pieces = (quantity: string | number, factor = 1) => Math.round(Number(quantity) * factor * 1000) / 1000

/** When everything comes back, nobody has to choose. Otherwise one number per piece. */
export const chosenReady = (value: string[] | undefined, need: number, choices: string[]) => need >= choices.length || value?.length === need
export const chosenPayload = (value: string[] | undefined, need: number, choices: string[]) => (choices.length && need < choices.length ? value : undefined)

/**
 * Scan or type the serial numbers of one line. Several can be pasted at once, one per row.
 * `branchId` with `productId` offers what is on the shelf. `choices` are the only ones allowed, such as the pieces of one bill.
 */
export function SerialFields({ name, value = [], need, onChange, branchId, productId, choices, suggestions, optional, autoFocus, onDone }: {
  name: string; value?: string[]; need?: number; onChange: (list: string[]) => void; branchId?: number; productId?: number; choices?: string[]; suggestions?: string[]; optional?: boolean; autoFocus?: boolean; onDone?: () => void
}) {
  const { t } = useI18n()
  const [text, setText] = useState('')
  const [error, setError] = useState('')
  const [listed, setListed] = useState(false)
  const input = useRef<HTMLInputElement>(null)
  const { data } = useQuery({ queryKey: ['serials', 'available', branchId, productId], enabled: listed && !!branchId && !!productId, staleTime: 0, queryFn: async () => (await api.get<{ data: { number: string }[] }>('serials/available', { params: { branch_id: branchId, product_id: productId } })).data.data.map((s) => s.number) })
  if (choices && need !== undefined && need >= choices.length) return <SerialList serials={choices} />
  const add = (typed: string) => {
    const list = [...value]
    let wrong = ''
    for (const number of typed.split(/[\n\r\t,;]+/).map(tidySerial).filter(Boolean)) {
      if (list.includes(number)) wrong = `${t('Already on the list')}: ${number}`
      else if (number.length > 60 || (choices && !choices.includes(number))) wrong = `${t('Not found')}: ${number}`
      else list.push(number)
    }
    setError(wrong)
    setText('')
    if (list.length !== value.length) onChange(list)
  }
  const paste = (e: ClipboardEvent<HTMLInputElement>) => {
    const pasted = e.clipboardData.getData('text')
    if (/[\n\t,;]/.test(pasted.trim())) { e.preventDefault(); add(pasted) }
  }
  const offered = (choices ?? suggestions ?? data ?? []).filter((n) => !value.includes(n) && n.includes(tidySerial(text)))
  const wrongCount = need !== undefined && value.length !== need && (!optional || value.length > need)
  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center gap-2">
        <ScanBarcode size={16} className="text-brand" />
        <Input ref={input} autoFocus={autoFocus} className="h-9! w-64!" placeholder={t('Scan or type a serial number')} aria-label={`${t('Serial number')} ${name}`} value={text} onPaste={paste}
          onChange={(e) => { setText(e.target.value); setError('') }} onBlur={() => text.trim() && !offered.length && add(text)}
          onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); if (text.trim()) add(text); else onDone?.() } }} />
        {text.trim() !== '' && <Button className="h-9!" onMouseDown={(e) => e.preventDefault()} onClick={() => { add(text); input.current?.focus() }}>{t('Add')}</Button>}
        {need !== undefined && <span className={`text-xs ${wrongCount ? 'font-semibold text-red-600' : 'text-slate-500'}`}>{value.length} {t('of')} {need}{!optional && <span className="text-red-500"> *</span>}</span>}
        {!!branchId && !!productId && !listed && <button type="button" className="text-xs font-semibold text-brand hover:underline" onClick={() => setListed(true)}>{t('Choose from stock')}</button>}
      </div>
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
      {value.length > 0 && <ul className="flex max-h-40 flex-wrap gap-1.5 overflow-y-auto">
        {value.map((n) => <li key={n} className="flex items-center gap-1 rounded-md bg-brand-soft py-1 ps-2 pe-1 font-mono text-xs"><bdi>{n}</bdi><button type="button" aria-label={`${t('Remove')} ${n}`} className="rounded p-0.5 text-slate-500 hover:text-red-600" onClick={() => onChange(value.filter((x) => x !== n))}><X size={13} /></button></li>)}
      </ul>}
      {(choices || suggestions || listed) && (offered.length > 0
        ? <ul className="flex max-h-32 flex-wrap gap-1.5 overflow-y-auto">{offered.slice(0, 200).map((n) => <li key={n}><button type="button" className="rounded-md border border-dashed border-slate-300 px-2 py-1 font-mono text-xs hover:border-brand hover:bg-brand-soft" onMouseDown={(e) => e.preventDefault()} onClick={() => { onChange([...value, n]); setText(''); setError('') }}><bdi>{n}</bdi></button></li>)}</ul>
        : listed && data && <p className="text-xs text-slate-500">{t('No other numbers in stock. Goods from before can still be entered by hand.')}</p>)}
    </div>
  )
}

/** The numbers under a product, on a page or on paper. */
export function SerialList({ serials }: { serials?: string[] }) {
  const { t } = useI18n()
  return serials?.length ? <p className="text-xs break-words text-slate-500">{t('Serial number')}: {serials.map((n, i) => <span key={n}>{i > 0 && ', '}<bdi className="font-mono">{n}</bdi></span>)}</p> : null
}
