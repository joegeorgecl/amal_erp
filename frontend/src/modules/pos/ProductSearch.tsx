import { Search } from 'lucide-react'
import { useState, type FormEvent, type KeyboardEvent, type Ref } from 'react'
import { Input } from '../../components/ui'
import { useI18n } from '../../lib/i18n'
import type { Tile } from './Till'

type Result = { tile: Tile; name: string; price: string }
const most = 30

/** Scan or type. The matches open below the box, so a shop with thousands of products never has to scroll through them. */
export function ProductSearch({ ref, value, loading, onChange, results, onEnter, onPick }: { ref: Ref<HTMLInputElement>; value: string; loading: boolean; onChange: (v: string) => void; results: Result[]; onEnter: (typed: string, chosen?: Tile) => void; onPick: (t: Tile) => void }) {
  const { t } = useI18n()
  const [open, setOpen] = useState(false)
  const [row, setRow] = useState<number | null>(null)
  const list = results.slice(0, most)
  // A long number is a scanned code. When no product has it, the nearest match would be the wrong product.
  const active = row === null ? (/^\d{6,}$/.test(value.trim()) ? -1 : 0) : Math.min(row, list.length - 1)
  const submit = (e: FormEvent) => { e.preventDefault(); onEnter(value, list[active]?.tile); setRow(null) }
  const onKey = (e: KeyboardEvent) => {
    if (e.key === 'Escape') { onChange(''); setRow(null) }
    if (!list.length || (e.key !== 'ArrowDown' && e.key !== 'ArrowUp')) return
    e.preventDefault()
    setRow(Math.max(0, Math.min(list.length - 1, active + (e.key === 'ArrowDown' ? 1 : -1))))
  }
  return (
    <form onSubmit={submit} className="relative min-w-0 flex-1">
      <Search size={18} className="absolute start-3 top-3.5 text-slate-400" />
      <Input ref={ref} autoFocus autoComplete="off" role="combobox" aria-expanded={open && !!value.trim()} aria-controls="found" aria-activedescendant={active >= 0 && list.length ? `found-${active}` : undefined} value={value} onKeyDown={onKey} onFocus={() => setOpen(true)} onBlur={() => setOpen(false)}
        onChange={(e) => { onChange(e.target.value); setRow(null) }} aria-label={t('Search')} placeholder={t('Scan a barcode or search (F2)')} className="h-12! ps-10 text-base!" />
      {open && value.trim() && (
        <ul id="found" role="listbox" className="absolute inset-x-0 top-full z-30 mt-1 max-h-[60vh] overflow-y-auto rounded-lg border border-slate-200 bg-white py-1 shadow-xl">
          {list.map(({ tile, name, price }, i) => {
            const only = tile.products.length === 1 ? tile.products[0] : undefined
            return (
              <li key={tile.key} id={`found-${i}`} role="option" aria-selected={i === active} ref={i === active ? (el) => { el?.scrollIntoView({ block: 'nearest' }) } : undefined} onMouseDown={(e) => e.preventDefault()} onClick={() => { onPick(tile); setRow(null) }}
                className={`flex cursor-pointer items-center gap-3 px-4 py-2 text-sm ${i === active ? 'bg-brand-soft' : 'hover:bg-slate-50'}`}>
                <span className="min-w-0 flex-1"><span className="block truncate font-medium">{name}</span>{only && <bdi dir="ltr" className="text-xs text-slate-500">{only.sku}</bdi>}</span>
                {only && only.stock !== null && <span className={`text-xs whitespace-nowrap ${only.stock <= 0 ? 'font-medium text-red-600' : 'text-slate-500'}`}>{only.stock <= 0 ? t('Out of stock') : `${t('In stock')}: ${only.stock}`}</span>}
                <span dir="ltr" className="font-semibold whitespace-nowrap text-brand">{price}</span>
              </li>
            )
          })}
          {!list.length && <li className="px-4 py-3 text-sm text-slate-500">{t(loading ? 'The products are still loading. Try again in a moment.' : 'No product matches.')}</li>}
          {results.length > most && <li className="border-t border-slate-100 px-4 py-2 text-xs text-slate-500">{results.length - most} {t('more. Type more letters to find it.')}</li>}
        </ul>
      )}
    </form>
  )
}
