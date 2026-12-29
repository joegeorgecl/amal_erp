import { Sheet } from '../../components/ui'
import { useI18n } from '../../lib/i18n'
import type { PosFamily, PosProduct } from './types'

/** Choose the size and colour of an article. The first choice makes the groups, the others are on the buttons. */
export function SizePicker({ family, title, products, price, was, onPick, onClose }: { family: PosFamily; title: string; products: PosProduct[]; price: (p: PosProduct) => string; was: (p: PosProduct) => string | null; onPick: (p: PosProduct) => void; onClose: () => void }) {
  const { t } = useI18n()
  const place = (p: PosProduct) => family.options.map((o, i) => o.values.indexOf(p.variant?.[i] ?? ''))
  const sorted = [...products].sort((a, b) => { const x = place(a), y = place(b); const i = x.findIndex((n, j) => n !== y[j]); return i < 0 ? 0 : x[i] - y[i] })
  const grouped = family.options.length > 1
  const groups = grouped ? [...new Set(sorted.map((p) => p.variant?.[0] ?? ''))] : ['']
  return (
    <Sheet open wide onClose={onClose} title={title}>
      {groups.map((g) => (
        <section key={g}>
          {grouped && <h3 className="mb-2 text-sm font-semibold"><span className="font-normal text-slate-500">{family.options[0].name}:</span> {g}</h3>}
          <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
            {sorted.filter((p) => !grouped || p.variant?.[0] === g).map((p) => {
              const out = p.stock !== null && p.stock <= 0
              return (
                <button key={p.id} type="button" onClick={() => onPick(p)} className="flex min-h-16 flex-col justify-between rounded-lg border border-slate-200 p-3 text-start hover:border-brand hover:bg-brand-soft focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:outline-none">
                  <span className="font-semibold">{(p.variant ?? []).slice(grouped ? 1 : 0).join(' / ')}</span>
                  <span className="flex items-baseline justify-between gap-1 text-sm"><bdi dir="ltr" className={was(p) ? 'text-rose-700' : 'text-brand'}>{price(p)}{was(p) && <s className="ms-1 text-xs text-slate-400">{was(p)}</s>}</bdi>{p.stock !== null && <span className={`text-xs ${out ? 'font-medium text-red-600' : 'text-slate-500'}`}>{out ? t('Out of stock') : p.stock}</span>}</span>
                </button>
              )
            })}
          </div>
        </section>
      ))}
    </Sheet>
  )
}
