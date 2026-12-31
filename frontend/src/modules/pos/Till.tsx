import { keepPreviousData, useIsMutating, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { CircleCheck, Languages, LayoutGrid, Minus, Pause, Plus, ReceiptText, ScanBarcode, Trash2, User, UserPlus, X } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { Link } from 'react-router'
import { Photo } from '../../components/Photo'
import { Button, ErrorNote, Field, Input, Select, Sheet } from '../../components/ui'
import { pieces, SerialFields, SerialList } from '../../components/Serials'
import { api, readError, session } from '../../lib/api'
import { amount, decimalsOf, plain } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { kept, saveBill, useOffline } from '../../lib/offline'
import { belowMinimum, calculate, discountAmount, lowest, rounding, scale, unscale } from './cart'
import { offlineSale } from './offlineSale'
import { OfflineStatus } from './OfflineStatus'
import { Payment, unpaid, type PayRow } from './Payment'
import { MenuLink } from './MenuLink'
import { ProductSearch } from './ProductSearch'
import { PrintButton, Receipt } from './Receipt'
import { SizePicker } from './SizePicker'
import type { Catalog, ClosedShift, Method, PosCustomer, PosFamily, PosProduct, PosUnit, SaleDetail, Shift } from './types'

type Line = { unit: number; quantity: string; discount: string; serials?: string[] }
type Cart = { lines: Line[]; customer: PosCustomer | null; discount: string }
export type SalePayload = { uuid: string; shift_id: number; customer_id: number | null; discount: string; expected_total: string; payments: { method: Method; amount: string }[]; lines: { product_unit_id: number; quantity: string; price: string; discount: string; serials?: string[] }[] }
const empty: Cart = { lines: [], customer: null, discount: '' }

export function Till({ shift, home, onClosed }: { shift: Shift; home: string; onClosed: (s: ClosedShift) => void }) {
  const { t, lang, toggle } = useI18n()
  const client = useQueryClient()
  const currency = shift.company.currency
  const places = decimalsOf(currency)
  const store = `till-${session.shop}-${shift.id}` // shift numbers start at 1 in every shop
  const { data: server, error: loadError } = useQuery({ queryKey: ['pos', 'catalog', shift.id], staleTime: 60_000, refetchInterval: 120_000, queryFn: () => kept(`catalog-${shift.id}`, async () => (await api.get<Catalog>('pos/catalog', { timeout: 30_000 })).data) })
  // Everybody, so that customers can also be chosen without internet.
  useQuery({ queryKey: ['pos', 'everybody', shift.id], enabled: shift.can.customers, staleTime: 3_600_000, queryFn: () => everybody() })
  const { offline, bills } = useOffline()
  // What was sold here and not sent yet has left the shelf already.
  const catalog = useMemo(() => {
    if (!server || !bills.length) return server
    const gone = new Map<number, number>()
    const factors = new Map(server.products.flatMap((p) => p.units.map((u) => [u.id, u.factor] as const)))
    for (const b of bills) if (b.payload.shift_id === shift.id) for (const l of b.payload.lines) gone.set(l.product_unit_id, (gone.get(l.product_unit_id) ?? 0) + Number(l.quantity) * (factors.get(l.product_unit_id) ?? 1))
    return { ...server, products: server.products.map((p) => (p.stock === null ? p : { ...p, stock: Math.round((p.stock - p.units.reduce((s, u) => s + (gone.get(u.id) ?? 0), 0)) * 1000) / 1000 })) }
  }, [server, bills, shift.id])

  // Kept in the browser, so a refresh or power cut does not lose the bill being made.
  const [saved] = useState(() => JSON.parse(localStorage.getItem(store) ?? 'null') as { cart: Cart; pending: SalePayload | null } | null)
  const [cart, setCart] = useState<Cart>(saved?.cart ?? empty)
  const [pending, setPending] = useState<SalePayload | null>(saved?.pending ?? null)
  useEffect(() => localStorage.setItem(store, JSON.stringify({ cart, pending })), [store, cart, pending])

  const [search, setSearch] = useState('')
  const [category, setCategory] = useState(0)
  const [notice, setNotice] = useState('')
  const [dialog, setDialog] = useState<'customer' | 'held' | 'hold' | 'close' | null>(null)
  /** The last sale stays beside the empty bill until the next one starts. */
  const [done, setDone] = useState<SaleDetail | null>(null)
  const [payments, setPayments] = useState<PayRow[]>(unpaid)
  const sending = useIsMutating({ mutationKey: ['pos', 'sale'] }) > 0
  // Tapping suits a small shop; with many products the wide bill and the search are faster.
  const [tiles, setTiles] = useState(() => localStorage.getItem('till-products') === '1')
  const [limit, setLimit] = useState(60)
  const last = useRef<HTMLTableRowElement>(null)
  const [sizes, setSizes] = useState<Tile | null>(null)
  const [numbering, setNumbering] = useState<PosUnit | null>(null)
  const input = useRef<HTMLInputElement>(null)
  const name = (r: { name: string; name_ar: string | null }) => (lang === 'ar' && r.name_ar) || r.name

  const units = useMemo(() => new Map(catalog?.products.flatMap((p) => p.units.map((u) => [u.id, { product: p, unit: u }] as const))), [catalog])
  const usual = (u: PosUnit) => (cart.customer?.price_level === 'wholesale' && u.wholesale_price) || u.price
  const price = (u: PosUnit) => lowest(usual(u), u.special_price)
  /** The usual price, only while a special price is lower. */
  const was = (u: PosUnit) => (price(u) === usual(u) ? null : amount(currency, usual(u)))
  const rows = cart.lines.flatMap((line, index) => { const found = units.get(line.unit); return found ? [{ line, index, ...found }] : [] })
  const calcLines = rows.map(({ line, product, unit }) => {
    const gross = calculate([{ price: price(unit), quantity: line.quantity, discount: '0', rate: '0', includesTax: true }], '0', places).total
    return { price: price(unit), quantity: line.quantity, discount: discountAmount(line.discount, gross, places), rate: product.tax_rate, includesTax: product.includes_tax }
  })
  const base = calculate(calcLines, '0', places)
  const billDiscount = discountAmount(cart.discount, base.discountable, places)
  const exact = calculate(calcLines, billDiscount, places)
  const extra = rounding(exact.total, catalog?.company ?? {}, places)
  const totals = { ...exact, total: exact.total + extra }
  const numbered = (r: (typeof rows)[number]) => !r.product.tracks_serials || (r.line.serials?.length ?? 0) === pieces(r.line.quantity, r.unit.factor)
  const cheap = rows.map(({ line, unit }, i) => belowMinimum(totals.lines[i], line.quantity, price(unit), unit.min_price, places))
  const ready = rows.length > 0 && totals.valid && (shift.can.below_minimum || cheap.every((c) => c === null)) && rows.every((r) => scale(r.line.quantity, 3) > 0n && numbered(r))
  const money = (v: bigint) => amount(currency, unscale(v, places))

  const change = (index: number, patch: Partial<Line>) => setCart((c) => ({ ...c, lines: c.lines.map((l, i) => (i === index ? { ...l, ...patch } : l)) }))
  const step = (index: number, by: bigint) => {
    const next = scale(cart.lines[index].quantity, 3) + by
    if (next > 0n) change(index, { quantity: plain(unscale(next, 3)) })
  }
  /** Pieces with serial numbers: the bill has as many as were scanned. */
  const setSerials = (unit: PosUnit, serials: string[]) => setCart((c) => {
    const line = { unit: unit.id, quantity: plain(serials.length / unit.factor), serials }
    return c.lines.some((l) => l.unit === unit.id) ? { ...c, lines: c.lines.map((l) => (l.unit === unit.id ? { ...l, ...line } : l)) } : { ...c, lines: [...c.lines, { ...line, discount: '' }] }
  })
  const add = (unit: PosUnit) => {
    setNotice('')
    if (units.get(unit.id)?.product.tracks_serials) return offline ? setNotice(t('Products with serial numbers can only be sold with internet.')) : setNumbering(unit)
    setCart((c) => {
      const i = c.lines.findIndex((l) => l.unit === unit.id)
      return i < 0
        ? { ...c, lines: [...c.lines, { unit: unit.id, quantity: '1', discount: '' }] }
        : { ...c, lines: c.lines.map((l, j) => (j === i ? { ...l, quantity: plain(unscale(scale(l.quantity, 3) + 1000n, 3)) } : l)) }
    })
  }

  const shown = useMemo(() => {
    if (!tiles || !catalog) return []
    const inside = new Set([category])
    for (let size = 0; size !== inside.size;) { size = inside.size; catalog.categories.forEach((c) => c.parent_id !== null && inside.has(c.parent_id) && inside.add(c.id)) }
    return group(category ? catalog.products.filter((p) => inside.has(p.category_id)) : catalog.products, catalog.families)
  }, [catalog, category, tiles])
  const found = useMemo(() => {
    const query = search.trim().toLowerCase()
    if (!query || !catalog) return []
    const words = query.split(/\s+/)
    const hits = catalog.products.filter((p) => { const text = `${p.name} ${p.name_ar ?? ''} ${p.sku}`.toLowerCase(); return words.every((w) => text.includes(w)) || p.units.some((u) => u.barcode?.toLowerCase() === query) })
    // What starts with the typed text comes first.
    const starts = (p: PosProduct) => [p.name, p.name_ar, p.sku].some((v) => v?.toLowerCase().startsWith(query))
    return group([...hits.filter(starts), ...hits.filter((p) => !starts(p))], catalog.families)
  }, [catalog, search])
  const photos = useMemo(() => shown.slice(0, limit).some((tile) => tile.products.some((p) => p.photo)), [shown, limit])
  const pick = (tile: Tile) => { if (tile.products.length > 1) setSizes(tile); else add(tile.products[0].units[0]) }

  // Not a barcode, but perhaps the serial number of one piece on the shelf.
  const findSerial = async (typed: string) => {
    const missing = () => { setNotice(`${t('Not found')}: ${typed}`); input.current?.select() }
    if (!catalog?.products.some((p) => p.tracks_serials)) return missing()
    try {
      const { data } = await api.get<{ data: { product_id: number; number: string }[] }>('serials/available', { params: { branch_id: shift.branch.id, number: typed.trim() } })
      const hit = data.data[0]
      const unit = catalog.products.find((p) => p.id === hit?.product_id)?.units[0]
      if (!unit) return missing()
      setCart((c) => {
        const line = c.lines.find((l) => l.unit === unit.id)
        if (line?.serials?.includes(hit.number)) return c
        const serials = [...(line?.serials ?? []), hit.number]
        return { ...c, lines: line ? c.lines.map((l) => (l === line ? { ...l, serials, quantity: String(serials.length) } : l)) : [...c.lines, { unit: unit.id, quantity: '1', discount: '', serials }] }
      })
      setNotice(''); setSearch('')
    } catch (error) { setNotice(readError(error).message) }
  }

  /** A scanner types the code and presses Enter. */
  const lookUp = (typed: string, chosen?: Tile) => {
    const code = typed.trim().toLowerCase()
    if (!code) return
    if (!catalog) return setNotice(t('The products are still loading. Try again in a moment.'))
    const exact = [...units.values()].find(({ unit }) => unit.barcode?.toLowerCase() === code)?.unit ?? catalog?.products.find((x) => x.sku.toLowerCase() === code)?.units[0]
    if (exact) { add(exact); setSearch('') } else if (chosen) { pick(chosen); setSearch('') } else void findSerial(typed)
  }

  const finish = (sale: SaleDetail) => {
    // Loading thousands of products again after every sale would be slow. The regular reload corrects the rest.
    if (sale.id) {
      const sold = new Map<number, number>()
      for (const { product, unit, line } of rows) sold.set(product.id, (sold.get(product.id) ?? 0) + Number(line.quantity) * unit.factor)
      client.setQueryData<Catalog>(['pos', 'catalog', shift.id], (c) => c && { ...c, products: c.products.map((p) => (p.stock === null || !sold.has(p.id) ? p : { ...p, stock: Math.round((p.stock - sold.get(p.id)!) * 1000) / 1000 })) })
    }
    setPending(null); setCart(empty); setPayments(unpaid); setDialog(null); setDone(sale); setNotice(''); setSearch('')
  }
  // Prices or stock changed on the server: show the new figures before taking money again.
  const stale = (message: string) => { setDialog(null); setNotice(message); void client.invalidateQueries({ queryKey: ['pos', 'catalog'] }) }
  const numbers = rows.some((r) => r.product.tracks_serials)
  const blocked = offline && numbers
  const saveHere = async (payload: SalePayload) => {
    const bill = await saveBill(shift.branch.code, shift.id, { uuid: payload.uuid, payload, total: payload.expected_total, currency })
    return offlineSale(bill, catalog!, cart.customer ?? catalog!.walk_in, rows, calcLines.map((l) => l.price), totals, extra, places)
  }

  const clear = () => { setCart(empty); setPayments(unpaid); setNotice('') }
  const busy = !!dialog || sending || !!pending || !!sizes || !!numbering
  const started = rows.length > 0
  useEffect(() => { if (started) setDone(null) }, [started])
  useEffect(() => { if (!sending) input.current?.focus() }, [sending, done])
  useEffect(() => { last.current?.scrollIntoView({ block: 'nearest' }) }, [cart.lines.length])

  // Somebody scans while the cursor is still in an amount or a quantity: the code belongs to the bill, not to that box.
  const burst = useRef({ text: '', at: 0, cart, payments })
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (busy || !(e.target instanceof HTMLInputElement) || e.target === input.current) return
      const b = burst.current
      const quick = e.timeStamp - b.at < 60
      if (e.key === 'Enter') {
        if (quick && b.text.length >= 6) { e.preventDefault(); e.stopPropagation(); setCart(b.cart); setPayments(b.payments); input.current?.focus(); lookUp(b.text) }
        burst.current = { ...b, text: '' }
      } else if (e.key.length === 1) burst.current = quick && b.text ? { ...b, text: b.text + e.key, at: e.timeStamp } : { text: e.key, at: e.timeStamp, cart, payments }
    }
    window.addEventListener('keydown', onKey, true)
    return () => window.removeEventListener('keydown', onKey, true)
  })
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      if (['F2', 'F3', 'F4', 'F8'].includes(e.key)) e.preventDefault()
      if (busy) return
      if (e.key === 'F2') input.current?.focus()
      else if (e.key === 'F3') (document.getElementById('pay-amount') ?? document.getElementById('pay-complete'))?.focus()
      else if (e.key === 'F8' && done && shift.can.print) window.print()
      else if (e.key === 'F4' && shift.can.hold && !offline && rows.length) setDialog('hold')
      // Scans also work when no field has the focus.
      else if (e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey && e.key !== ' ' && !(e.target instanceof HTMLInputElement || e.target instanceof HTMLSelectElement)) input.current?.focus()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  })

  if (loadError && !catalog) return <div className="p-8"><ErrorNote message={readError(loadError).message} /></div>
  return (
    <div className="flex min-h-screen flex-col md:h-screen">
      <header className="flex min-h-14 shrink-0 flex-wrap items-center gap-2 px-4 text-sm">
        <MenuLink to={home} />
        <span className="truncate px-2 font-semibold">{name(shift.branch)}</span>
        <OfflineStatus />
        <Link to="/sales" className="ms-auto flex items-center gap-1.5 rounded-md px-3 py-2 hover:bg-white"><ReceiptText size={16} /> {t('Sales')}</Link>
        {shift.can.hold && <button type="button" disabled={offline} onClick={() => setDialog('held')} className="disabled:opacity-40 flex items-center gap-1.5 rounded-md px-3 py-2 hover:bg-white"><Pause size={16} /> {t('Held bills')}</button>}
        <button type="button" onClick={toggle} className="flex items-center gap-1.5 rounded-md px-3 py-2 hover:bg-white"><Languages size={16} /> {lang === 'en' ? 'العربية' : 'English'}</button>
        <Button disabled={offline} onClick={() => setDialog('close')}>{t('Close shift')}</Button>
      </header>
      {/* Nothing may change while the sale is being saved. */}
      <div inert={sending} className="flex min-h-0 flex-1 flex-col gap-3 px-3 pb-3 md:flex-row">
        <section className="flex min-h-[60vh] min-w-0 flex-1 flex-col gap-3 rounded-xl bg-white p-4 md:min-h-0">
          <div className="flex gap-2">
            <ProductSearch ref={input} loading={!catalog} value={search} onChange={setSearch} onEnter={lookUp} onPick={(tile) => { pick(tile); setSearch(''); input.current?.focus() }}
              results={found.map((tile) => ({ tile, name: name(tile.products.length > 1 ? tile.family! : tile.products[0]), price: tile.products.length > 1 ? `${tile.products.length} ${t('kinds')}` : amount(currency, price(tile.products[0].units[0])) }))} />
            <Button aria-pressed={tiles} onClick={() => { localStorage.setItem('till-products', tiles ? '0' : '1'); setTiles(!tiles) }} className={`h-12! ${tiles ? 'border-brand! bg-brand-soft! text-brand!' : ''}`}><LayoutGrid size={18} /> <span className="hidden lg:inline">{t('Products')}</span></Button>
          </div>
          <ErrorNote message={notice} />
          <div className="flex min-h-0 flex-1 flex-col gap-3 lg:flex-row">
            {tiles && (
              <div className="flex min-h-0 flex-1 flex-col gap-2 lg:max-w-[42%]">
                <div className="flex shrink-0 gap-2 overflow-x-auto pb-1">
                  {[{ id: 0, name: 'All', name_ar: 'الكل' }, ...(catalog?.categories ?? [])].map((c) => (
                    <button key={c.id} type="button" aria-pressed={category === c.id} onClick={() => { setCategory(c.id); setLimit(60) }} className={`rounded-full px-3 py-1 text-sm whitespace-nowrap ${category === c.id ? 'bg-brand text-white' : 'bg-brand-soft hover:bg-brand-line'}`}>{name(c)}</button>
                  ))}
                </div>
                <div className="grid min-h-0 flex-1 auto-rows-min grid-cols-2 gap-2 overflow-y-auto xl:grid-cols-3">
                  {shown.slice(0, limit).map((tile) => <ProductCard key={tile.key} tile={tile} photos={photos} name={name(tile.products.length > 1 ? tile.family! : tile.products[0])} price={(p) => amount(currency, price(p.units[0]))} was={(p) => was(p.units[0])} onAdd={() => pick(tile)} />)}
                  {shown.length > limit && <Button className="col-span-full" onClick={() => setLimit(limit + 60)}>{t('Show more')} ({shown.length - limit})</Button>}
                  {catalog && !shown.length && <p className="col-span-full py-12 text-center text-sm text-slate-500">{t(catalog.products.length ? 'No product matches.' : 'No products yet. Add them under Masters.')}</p>}
                </div>
              </div>
            )}
            <div className="@container min-h-0 min-w-0 flex-1 overflow-auto rounded-lg border border-slate-200">
              {rows.length > 0 ? (
                <table className="w-full text-sm">
                  <thead className="sticky top-0 z-10 bg-side text-xs text-white">
                    <tr className="*:px-1.5 *:py-2.5 @2xl:*:px-2 *:font-semibold *:whitespace-nowrap">
                      <th className="text-start">{t('Product')}</th><th>{t('Quantity')}</th><th className="hidden text-end @2xl:table-cell">{t('Price')}</th>
                      {shift.can.discount && <th className="text-end">{t('Discount')}</th>}<th className="hidden text-end @3xl:table-cell">{t('Tax')}</th><th className="text-end">{t('Total')}</th><th />
                    </tr>
                  </thead>
                  <tbody>
                    {rows.map(({ line, index, product, unit }, i) => {
                      const wanted = rows.filter((r) => r.product.id === product.id).reduce((s, r) => s + Number(r.line.quantity) * r.unit.factor, 0)
                      return (
                        <tr key={line.unit} ref={i === rows.length - 1 ? last : undefined} className={`border-b-2 border-white align-middle transition-colors *:px-1.5 *:py-2 @2xl:*:px-2 ${i === rows.length - 1 ? 'bg-brand-line' : 'bg-brand-soft'}`}>
                          <td className={`min-w-24 border-s-4 ${i === rows.length - 1 ? 'border-brand' : 'border-brand/25'}`}>
                            <p className="font-semibold text-slate-900">{name(product)}</p>
                            {was(unit) && <p className="text-xs text-rose-700">{t('Special price')} <s dir="ltr" className="text-slate-600">{was(unit)}</s></p>}
                            <SerialList serials={line.serials} />
                            {product.stock !== null && wanted > product.stock && <p className="text-xs font-medium text-red-600">{t('In stock')}: {product.stock} {name(product.units[0])}</p>}
                            {totals.valid && cheap[i] !== null && <p role="alert" className="text-xs text-red-600">{t('Lowest price')} <span dir="ltr">{amount(currency, cheap[i])}</span></p>}
                          </td>
                          <td>
                            <div className="flex items-center justify-center gap-1">
                              {product.tracks_serials ? <><Button aria-label={t('Serial numbers')} title={t('Serial numbers')} className={`h-9! px-2! ${numbered(rows[i]) ? '' : 'border-red-300! text-red-600!'}`} onClick={() => setNumbering(unit)}><ScanBarcode size={16} /></Button><span className="px-1 whitespace-nowrap text-slate-600">{plain(line.quantity)} {name(unit)}</span></> : <>
                                <button type="button" aria-label={t('Less')} onClick={() => step(index, -1000n)} className="rounded-md border border-slate-200 bg-white p-2 text-brand hover:border-brand"><Minus size={14} /></button>
                                <Input aria-label={t('Quantity')} inputMode="decimal" value={line.quantity} onFocus={(e) => e.target.select()} onChange={(e) => /^\d{0,6}(\.\d{0,3})?$/.test(e.target.value) && (unit.decimals || !e.target.value.includes('.')) && change(index, { quantity: e.target.value })} className="h-9! w-14! px-1! text-center" />
                                <button type="button" aria-label={t('More')} onClick={() => step(index, 1000n)} className="rounded-md border border-slate-200 bg-white p-2 text-brand hover:border-brand"><Plus size={14} /></button>
                                {product.units.length > 1
                                  ? <Select aria-label={t('Units')} value={unit.id} onChange={(e) => change(index, { unit: Number(e.target.value) })} className="h-9! w-20! px-1! @2xl:w-24!">{product.units.filter((u) => u.id === unit.id || !cart.lines.some((l) => l.unit === u.id)).map((u) => <option key={u.id} value={u.id}>{name(u)}</option>)}</Select>
                                  : <span className="max-w-24 truncate px-1 text-slate-600 @2xl:w-24">{name(unit)}</span>}
                              </>}
                            </div>
                          </td>
                          <td dir="ltr" className={`hidden text-end whitespace-nowrap @2xl:table-cell ${was(unit) ? 'text-rose-700' : ''}`}>{amount(currency, price(unit))}</td>
                          {shift.can.discount && <td className="text-end"><Input aria-label={t('Discount')} placeholder="5 / 10%" value={line.discount} onChange={(e) => /^\d{0,9}(\.\d{0,3})?%?$/.test(e.target.value) && change(index, { discount: e.target.value })} className="h-9! w-18! px-2! text-end" /></td>}
                          <td dir="ltr" className="hidden text-end whitespace-nowrap text-slate-600 @3xl:table-cell">{money(totals.lines[i].tax)}</td>
                          <td dir="ltr" className="text-end font-bold whitespace-nowrap text-brand-dark">{money(totals.lines[i].gross - scale(calcLines[i].discount, places))}</td>
                          <td className="w-8"><button type="button" aria-label={t('Delete')} onClick={() => setCart((c) => ({ ...c, lines: c.lines.filter((_, j) => j !== index) }))} className="rounded p-2 text-red-600 hover:bg-white"><Trash2 size={14} /></button></td>
                        </tr>
                      )
                    })}
                  </tbody>
                </table>
              ) : <div className="flex h-full min-h-40 flex-col items-center justify-center gap-2 p-8 text-center text-sm text-slate-500"><ScanBarcode size={32} className="text-brand" />{t(tiles ? 'Scan or tap a product to start.' : 'Scan a product, or type its name above.')}</div>}
            </div>
          </div>
        </section>

        <section className="flex min-h-0 w-full shrink-0 flex-col rounded-xl bg-white md:w-80 lg:w-[23rem]">
          {done && !started ? (
            <>
              <div className="min-h-0 flex-1 space-y-3 overflow-y-auto p-4">
                <h2 className="flex items-center gap-2 text-lg font-bold text-green-700"><CircleCheck size={20} /> {t('Sale completed')}</h2>
                {done.id === 0 && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('No internet. This bill is saved on this computer and sent later.')}</p>}
                {Number(done.change) > 0 && <div className="flex items-baseline justify-between rounded-xl bg-green-50 px-4 py-3 text-green-800"><p className="text-sm font-medium">{t('Change to give back')}</p><p dir="ltr" className="text-2xl font-bold">{currency} {amount(currency, done.change)}</p></div>}
                <div className="rounded-lg border border-slate-200 p-3"><Receipt sale={done} /></div>
              </div>
              <div className="flex gap-2 border-t border-slate-200 px-4 py-3 *:h-12! *:flex-1">{shift.can.print && <PrintButton sale={done} hint="F8" />}<Button variant="primary" onClick={() => setDone(null)}>{t('New sale')}</Button></div>
            </>
          ) : (
            <>
              <div className="flex items-center gap-1 border-b border-slate-200 px-4 py-2.5">
                <button type="button" disabled={!shift.can.customers} onClick={() => setDialog('customer')} className="flex min-w-0 flex-1 items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-start text-sm font-medium hover:bg-slate-50">
                  <User size={16} className="shrink-0 text-brand" /> <span className="truncate">{name(cart.customer ?? catalog?.walk_in ?? { name: '…', name_ar: null })}</span>
                </button>
                {cart.customer && <button type="button" aria-label={t('Walk-in Customer')} onClick={() => setCart((c) => ({ ...c, customer: null }))} className="rounded p-2 text-slate-500 hover:bg-slate-100"><X size={16} /></button>}
                {started && <button type="button" aria-label={t('Clear bill')} title={t('Clear bill')} onClick={() => window.confirm(t('Clear bill') + '?') && clear()} className="rounded p-2 text-red-600 hover:bg-red-50"><Trash2 size={16} /></button>}
              </div>
              <div className="space-y-1 px-4 pt-3 text-sm">
                {shift.can.discount && <label className="flex items-center justify-between"><span>{t('Bill discount')}</span><Input placeholder="5 / 10%" disabled={!started} value={cart.discount} onChange={(e) => /^\d{0,9}(\.\d{0,3})?%?$/.test(e.target.value) && setCart((c) => ({ ...c, discount: e.target.value }))} className="h-8! w-28! text-end" /></label>}
                {!totals.valid && <p role="alert" className="text-xs text-red-600">{t('The discount is larger than the amount.')}</p>}
                <p className="flex justify-between text-slate-500"><span>{t('Before tax')}</span><span dir="ltr">{money(totals.net)}</span></p>
                <p className="flex justify-between text-slate-500"><span>{t('Tax')}</span><span dir="ltr">{money(totals.tax)}</span></p>
                {extra !== 0n && <p className="flex justify-between text-slate-500"><span>{t('Rounding')}</span><span dir="ltr">{money(extra)}</span></p>}
                {blocked && <ErrorNote message={t('Products with serial numbers can only be sold with internet.')} />}
              </div>
              <Payment currency={currency} total={totals.total} ready={ready && !blocked} customer={cart.customer} rows={payments} onRows={setPayments} pending={pending} onPending={setPending} onDone={finish} saveHere={numbers ? null : saveHere} onStale={stale}
                onHold={shift.can.hold ? () => setDialog('hold') : null} canHold={started && !offline}
                build={(paid) => ({
                  uuid: crypto.randomUUID(), shift_id: shift.id, customer_id: cart.customer?.id ?? null, discount: billDiscount, expected_total: unscale(totals.total, places), payments: paid,
                  lines: rows.map(({ line, unit }, i) => ({ product_unit_id: unit.id, quantity: line.quantity, price: calcLines[i].price, discount: calcLines[i].discount, serials: line.serials })),
                })} />
            </>
          )}
        </section>
      </div>

      {dialog === 'customer' && <CustomerPicker onClose={() => setDialog(null)} onPick={(c) => { setCart((x) => ({ ...x, customer: c.id === catalog?.walk_in.id ? null : c })); setDialog(null); setTimeout(() => input.current?.focus()) }} />}
      {dialog === 'hold' && <HoldBill cart={cart} onClose={() => setDialog(null)} onHeld={() => { clear(); setDialog(null) }} />}
      {dialog === 'held' && <HeldBills blocked={rows.length > 0} onClose={() => setDialog(null)} onResume={(c) => { setCart(c); setPayments(unpaid); setDialog(null) }} />}
      {dialog === 'close' && <CloseShift shift={shift} unfinished={rows.length > 0 || !!pending} unsent={bills.some((b) => b.payload.shift_id === shift.id && !b.problem)} onClose={() => setDialog(null)} onClosed={(s) => { localStorage.removeItem(store); onClosed(s) }} />}
      {sizes?.family && <SizePicker family={sizes.family} title={name(sizes.family)} products={sizes.products} price={(p) => amount(currency, price(p.units[0]))} was={(p) => was(p.units[0])} onClose={() => setSizes(null)} onPick={(p) => { add(p.units[0]); setSizes(null) }} />}
      {numbering && units.get(numbering.id) && <SerialPicker title={name(units.get(numbering.id)!.product)} branchId={shift.branch.id} productId={units.get(numbering.id)!.product.id} unit={numbering} start={cart.lines.find((l) => l.unit === numbering.id)?.serials}
        onClose={() => setNumbering(null)} onSave={(serials) => { setSerials(numbering, serials); setNumbering(null) }} />}
    </div>
  )
}

/** Which phone is it? As many are sold as numbers are entered. */
function SerialPicker({ title, branchId, productId, unit, start = [], onSave, onClose }: { title: string; branchId: number; productId: number; unit: PosUnit; start?: string[]; onSave: (serials: string[]) => void; onClose: () => void }) {
  const { t } = useI18n()
  const [serials, setSerials] = useState(start)
  const ready = serials.length > 0 && serials.length % unit.factor === 0
  return (
    <Sheet open onClose={onClose} title={title} footer={<><Button onClick={onClose}>{t('Cancel')}</Button><Button variant="primary" disabled={!ready} onClick={() => onSave(serials)}>{t('Add to bill')} ({plain(Math.floor(serials.length / unit.factor))})</Button></>}>
      <p className="text-sm text-slate-600">{t('Scan the serial number of each piece you sell. Press Enter again when you are done.')}</p>
      {unit.factor > 1 && <p className="text-sm font-medium">1 {unit.name} = {unit.factor}</p>}
      <SerialFields autoFocus name={title} branchId={branchId} productId={productId} value={serials} onChange={setSerials} onDone={() => ready && onSave(serials)} />
    </Sheet>
  )
}

/** All sizes and colours of an article together. */
function group(products: PosProduct[], all: PosFamily[]): Tile[] {
  const families = new Map(all.map((f) => [f.id, f]))
  const tiles = new Map<string, Tile>()
  for (const p of products) {
    const family = p.family_id === null ? undefined : families.get(p.family_id)
    const key = family ? `f${family.id}` : `p${p.id}`
    const tile = tiles.get(key)
    if (tile) tile.products.push(p)
    else tiles.set(key, { key, family, products: [p] })
  }
  return [...tiles.values()]
}
export type Tile = { key: string; family?: PosFamily; products: PosProduct[] }
/** Once one of the products in the list has a photo, all of them keep room for one, so the rows stay straight. */
function ProductCard({ tile, photos, name, price: priceOf, was: wasOf, onAdd }: { tile: Tile; photos: boolean; name: string; price: (p: PosProduct) => string; was: (p: PosProduct) => string | null; onAdd: () => void }) {
  const { t } = useI18n()
  const many = tile.products.length > 1
  const cheapest = tile.products.reduce((a, b) => (Number(lowest(b.units[0].price, b.units[0].special_price)) < Number(lowest(a.units[0].price, a.units[0].special_price)) ? b : a))
  const price = priceOf(cheapest)
  const was = wasOf(cheapest)
  const from = tile.products.some((p) => priceOf(p) !== price)
  const counts = tile.products.flatMap((p) => (p.stock === null ? [] : [p.stock]))
  const stock = counts.length ? Math.round(counts.reduce((a, b) => a + b, 0) * 1000) / 1000 : null
  const out = counts.length > 0 && counts.every((n) => n <= 0)
  return (
    <button type="button" onClick={onAdd} className={`flex flex-col justify-between gap-2 rounded-lg border border-slate-200 p-3 text-start hover:border-brand hover:bg-brand-soft focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:outline-none ${photos ? '' : 'h-24'}`}>
      {photos && <Photo photo={tile.products.find((p) => p.photo)?.photo} className="h-20 w-full rounded-md" />}
      <span className="flex w-full items-start justify-between gap-1"><span className="line-clamp-2 text-sm font-medium">{name}</span>{many && <span className="shrink-0 rounded bg-brand-soft px-1.5 text-xs text-brand">{tile.products.length} {t('kinds')}</span>}</span>
      <span className="flex w-full items-baseline justify-between gap-1"><span className="font-bold text-brand">{from && <span className="text-xs font-normal">{t('from')} </span>}<bdi dir="ltr" className={was ? 'text-rose-700' : ''}>{price}{was && <s className="ms-1 text-xs font-normal text-slate-400">{was}</s>}</bdi></span>{stock !== null && <span className={`text-xs ${out ? 'font-medium text-red-600' : 'text-slate-500'}`}>{out ? t('Out of stock') : stock}</span>}</span>
    </button>
  )
}

const everybody = () => kept('customers', async () => (await api.get<{ data: PosCustomer[] }>('pos/customers', { params: { all: 1 }, timeout: 30_000 })).data.data)
const digits = (v?: string | null) => (v ?? '').replace(/\D/g, '').replace(/^0+/, '')
/** The same mobile number with or without spaces and country code, as the server compares them. */
const sameMobile = (a: string, b: string) => Math.min(a.length, b.length) >= 7 && (a.endsWith(b) || b.endsWith(a))
const matching = (all: PosCustomer[], search: string) => {
  const text = search.trim().toLowerCase()
  return all.filter((c) => [c.name, c.name_ar, c.mobile, c.code].some((v) => v?.toLowerCase().includes(text)) || sameMobile(digits(c.mobile), digits(text))).slice(0, 20)
}

function CustomerPicker({ onPick, onClose }: { onPick: (c: PosCustomer) => void; onClose: () => void }) {
  const { t } = useI18n()
  const [search, setSearch] = useState('')
  const [adding, setAdding] = useState(false)
  const { offline } = useOffline()
  const { data, error, isPlaceholderData } = useQuery({ queryKey: ['pos', 'customers', search, offline], placeholderData: keepPreviousData, queryFn: async () => (offline ? matching(await everybody(), search) : (await api.get<{ data: PosCustomer[] }>('pos/customers', { params: { search } })).data.data) })
  if (adding) return <NewCustomer typed={search.trim()} onBack={() => setAdding(false)} onClose={onClose} onSaved={onPick} />
  // Enter takes the only match. Nobody found means somebody new.
  const enter = () => { if (!search.trim() || !data || isPlaceholderData) return; if (data.length === 1) onPick(data[0]); else if (!data.length && !offline) setAdding(true) }
  return (
    <Sheet open onClose={onClose} title="Choose customer">
      <div className="flex gap-2">
        <Input autoFocus aria-label={t('Name, mobile or code')} placeholder={t('Name, mobile or code')} value={search} onChange={(e) => setSearch(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); enter() } }} />
        <Button disabled={offline} onClick={() => setAdding(true)}><UserPlus size={16} /> {t('New customer')}</Button>
      </div>
      {offline && <p className="text-sm text-amber-800">{t('New customers can only be added with internet.')}</p>}
      <ErrorNote message={error ? readError(error).message : undefined} />
      <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
        {data?.map((c) => <li key={c.id}><button type="button" onClick={() => onPick(c)} className="flex w-full items-center justify-between px-4 py-3 text-start text-sm hover:bg-brand-soft"><span><span className="font-medium">{c.name}</span>{c.name_ar && <span className="ms-2 text-slate-500"><bdi>{c.name_ar}</bdi></span>}</span><span dir="ltr" className="text-slate-500">{c.mobile}</span></button></li>)}
        {data && !data.length && <li className="space-y-3 p-6 text-center text-sm text-slate-500"><p>{t('Nobody found.')}</p>{!offline && <Button variant="primary" onClick={() => setAdding(true)}><UserPlus size={16} /> {t('Add as new customer')}</Button>}</li>}
      </ul>
    </Sheet>
  )
}

/** What was typed in the search becomes the mobile or the name. Everything else about a customer is entered under Masters. */
function NewCustomer({ typed, onSaved, onBack, onClose }: { typed: string; onSaved: (c: PosCustomer) => void; onBack: () => void; onClose: () => void }) {
  const { t } = useI18n()
  const client = useQueryClient()
  const number = /^\+?[\d\s()-]+$/.test(typed)
  const [mobile, setMobile] = useState(number ? typed : '')
  const [name, setName] = useState(number ? '' : typed)
  const save = useMutation({
    mutationFn: async () => (await api.post<PosCustomer>('pos/customers', { mobile: mobile.trim(), name: name.trim() })).data,
    onSuccess: (c) => { void client.invalidateQueries({ queryKey: ['pos', 'everybody'] }); void client.invalidateQueries({ queryKey: ['pos', 'customers'] }); onSaved(c) },
  })
  const error = save.error ? readError(save.error) : undefined
  return (
    <Sheet open onClose={onClose} title="New customer" footer={<><Button onClick={onBack}>{t('Back')}</Button><Button variant="primary" type="submit" form="new-customer" disabled={save.isPending}>{t('Save and use')}</Button></>}>
      <form id="new-customer" onSubmit={(e) => { e.preventDefault(); if (!save.isPending) save.mutate() }} className="space-y-4">
        <ErrorNote message={error && !Object.keys(error.fields).length ? error.message : undefined} />
        <Field label="Mobile" required error={error?.fields.mobile}>{(id) => <Input id={id} type="tel" dir="ltr" required autoFocus={!number} maxLength={30} value={mobile} onChange={(e) => setMobile(e.target.value)} />}</Field>
        <Field label="Name" required error={error?.fields.name}>{(id) => <Input id={id} required autoFocus={number} maxLength={150} value={name} onChange={(e) => setName(e.target.value)} />}</Field>
      </form>
    </Sheet>
  )
}

function HoldBill({ cart, onHeld, onClose }: { cart: Cart; onHeld: () => void; onClose: () => void }) {
  const { t } = useI18n()
  const [label, setLabel] = useState('')
  const hold = useMutation({ mutationFn: () => api.post('pos/held-bills', { label: label || null, cart: { customer: cart.customer, discount: cart.discount, lines: cart.lines.map((l) => ({ product_unit_id: l.unit, quantity: l.quantity || '1', discount: l.discount, serials: l.serials })) } }), onSuccess: onHeld })
  return (
    <Sheet open onClose={onClose} title="Hold bill" footer={<><Button onClick={onClose}>{t('Cancel')}</Button><Button variant="primary" type="submit" form="hold" disabled={hold.isPending}>{t('Hold')}</Button></>}>
      <form id="hold" onSubmit={(e) => { e.preventDefault(); hold.mutate() }} className="space-y-4">
        <ErrorNote message={hold.error ? readError(hold.error).message : undefined} />
        <Field label="Note to find it again">{(id) => <Input id={id} autoFocus maxLength={100} value={label} onChange={(e) => setLabel(e.target.value)} />}</Field>
      </form>
    </Sheet>
  )
}

type Held = { id: number; label: string | null; user: string; created_at: string; items: number }
type HeldCart = { customer?: PosCustomer | null; discount?: string | null; lines: { product_unit_id: number; quantity: string; discount?: string | null; serials?: string[] | null }[] }
function HeldBills({ blocked, onResume, onClose }: { blocked: boolean; onResume: (c: Cart) => void; onClose: () => void }) {
  const { t } = useI18n()
  const { data, error, refetch } = useQuery({ queryKey: ['pos', 'held'], staleTime: 0, queryFn: async () => (await api.get<{ data: Held[] }>('pos/held-bills')).data.data })
  const resume = useMutation({
    mutationFn: async (id: number) => (await api.post<HeldCart>(`pos/held-bills/${id}/resume`)).data,
    onSuccess: (c) => onResume({ customer: c.customer ?? null, discount: c.discount ?? '', lines: c.lines.map((l) => ({ unit: l.product_unit_id, quantity: l.quantity, discount: l.discount ?? '', serials: l.serials ?? undefined })) }),
    onError: () => void refetch(),
  })
  const failed = resume.error ?? error
  return (
    <Sheet open onClose={onClose} title="Held bills">
      <ErrorNote message={failed ? readError(failed).message : undefined} />
      {blocked && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('Finish or hold the current bill first.')}</p>}
      <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
        {data?.map((h) => <li key={h.id} className="flex items-center justify-between gap-3 px-4 py-3 text-sm"><div><p className="font-medium">{h.label || `#${h.id}`}</p><p className="text-xs text-slate-500">{h.items} {t('items')} · {h.user} · {new Date(h.created_at).toLocaleTimeString([], { timeStyle: 'short' })}</p></div><Button disabled={blocked || resume.isPending} onClick={() => resume.mutate(h.id)}>{t('Resume')}</Button></li>)}
        {data && !data.length && <li className="p-6 text-center text-sm text-slate-500">{t('Nothing here yet.')}</li>}
      </ul>
    </Sheet>
  )
}

function CloseShift({ shift, unfinished, unsent, onClose, onClosed }: { shift: Shift; unfinished: boolean; unsent: boolean; onClose: () => void; onClosed: (s: ClosedShift) => void }) {
  const { t } = useI18n()
  const [cash, setCash] = useState('')
  const [note, setNote] = useState('')
  const close = useMutation({ mutationFn: async () => (await api.post<ClosedShift>(`shifts/${shift.id}/close`, { counted_cash: cash, note: note || null })).data, onSuccess: onClosed })
  return (
    <Sheet open onClose={onClose} title="Close shift" footer={<><Button onClick={onClose}>{t('Cancel')}</Button><Button variant="primary" type="submit" form="close" disabled={unfinished || unsent || close.isPending}>{t('Close shift')}</Button></>}>
      <form id="close" onSubmit={(e) => { e.preventDefault(); close.mutate() }} className="space-y-4">
        <ErrorNote message={close.error ? readError(close.error).message : undefined} />
        {unfinished && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('Finish or hold the current bill first.')}</p>}
        {unsent && <p className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('Some bills are still being sent. Wait a moment.')}</p>}
        <p className="text-sm text-slate-600">{t('Count all the cash in the drawer, including the cash you started with.')}</p>
        <Field label="Cash counted" required>{(id) => <Input id={id} type="number" min={0} step="any" required autoFocus value={cash} onChange={(e) => setCash(e.target.value)} />}</Field>
        <Field label="Note">{(id) => <Input id={id} maxLength={255} value={note} onChange={(e) => setNote(e.target.value)} />}</Field>
      </form>
    </Sheet>
  )
}
