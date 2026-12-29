import * as Dialog from '@radix-ui/react-dialog'
import { Check, Copy, Plus, Search, X } from 'lucide-react'
import { useId, useRef, useState, type ButtonHTMLAttributes, type ComponentProps, type ReactNode, type SelectHTMLAttributes } from 'react'
import { useI18n } from '../lib/i18n'
import { copyField } from '../lib/http'

const control =
  'h-10 w-full rounded-lg border border-slate-300/80 bg-white px-3 text-sm outline-none placeholder:text-slate-400 focus:border-brand focus:ring-2 focus:ring-brand/30 disabled:bg-slate-50 disabled:text-slate-400'

export function Button({ variant = 'outline', className = '', ...props }: ButtonHTMLAttributes<HTMLButtonElement> & { variant?: 'primary' | 'outline' | 'danger' | 'ghost' }) {
  const styles = {
    primary: 'bg-brand text-white shadow-sm hover:bg-brand-dark',
    outline: 'border border-slate-200 bg-white text-slate-800 hover:bg-slate-50',
    danger: 'border border-red-200 bg-white text-red-600 hover:bg-red-50',
    ghost: 'text-brand hover:bg-brand-soft',
  }
  return (
    <button
      type="button"
      {...props}
      className={`inline-flex h-10 items-center justify-center gap-2 rounded-lg px-4 text-sm font-semibold transition-colors whitespace-nowrap focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:outline-none disabled:opacity-50 ${styles[variant]} ${className}`}
    />
  )
}

export const Input = (props: ComponentProps<'input'>) => <input {...props} className={`${control} ${props.className ?? ''}`} />
export const Select = (props: SelectHTMLAttributes<HTMLSelectElement>) => <select {...props} className={`${control} ${props.className ?? ''}`} />

export const Textarea = (props: ComponentProps<'textarea'>) => <textarea rows={3} {...props} className={`${control} h-auto! py-2 ${props.className ?? ''}`} />

export function Field({ label, required, hint, error, children }: { label: string; required?: boolean; hint?: string; error?: string; children: (id: string) => ReactNode }) {
  const id = useId()
  const { t } = useI18n()
  return (
    <div className="space-y-1.5">
      <label htmlFor={id} className="block text-sm font-semibold">
        {t(label)} {required && <span className="text-red-500">*</span>}
      </label>
      {children(id)}
      {hint && !error && <p className="text-xs text-slate-500">{t(hint)}</p>}
      {error && <p role="alert" className="text-xs text-red-600">{error}</p>}
    </div>
  )
}

export function Switch({ checked, onChange, label }: { checked: boolean; onChange: (v: boolean) => void; label: string }) {
  return (
    <button type="button" role="switch" aria-checked={checked} aria-label={label} onClick={() => onChange(!checked)}
      className={`inline-flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 transition-colors focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:outline-none ${checked ? 'justify-end bg-brand' : 'justify-start bg-slate-200'}`}>
      <span className="size-5 rounded-full bg-white shadow" />
    </button>
  )
}

/** A short form or a detail view. It opens as a box in the middle of the screen; `side` makes it slide in from the edge (the till's payment). */
export function Sheet({ open, onClose, title, description, footer, wide, side, children }: { open: boolean; wide?: boolean; side?: boolean; onClose: () => void; title: string; description?: string; footer?: ReactNode; children: ReactNode }) {
  const { t } = useI18n()
  const place = side
    ? `inset-y-0 end-0 w-full ${wide ? 'max-w-5xl' : 'max-w-xl'}`
    : `inset-x-0 top-[5vh] mx-auto max-h-[90vh] w-[calc(100%-2rem)] rounded-2xl ${wide ? 'max-w-4xl' : 'max-w-xl'}`
  return (
    <Dialog.Root open={open} onOpenChange={(o) => !o && onClose()}>
      <Dialog.Portal>
        <Dialog.Overlay className="fixed inset-0 z-40 bg-slate-900/40 backdrop-blur-[2px]" />
        <Dialog.Content aria-describedby={undefined} className={`fixed z-50 flex flex-col overflow-hidden bg-white shadow-2xl outline-none ${place}`}>
          <header className="flex items-start justify-between border-b border-slate-200 px-6 py-4">
            <div>
              <Dialog.Title className="text-xl font-bold">{t(title)}</Dialog.Title>
              {description && <p className="mt-1 text-sm text-slate-500">{description}</p>}
            </div>
            <Dialog.Close aria-label={t('Close')} className="rounded p-1 text-slate-500 hover:bg-slate-100"><X size={18} /></Dialog.Close>
          </header>
          <div className="flex-1 space-y-5 overflow-y-auto px-6 py-5">{children}</div>
          {footer && <footer className="flex justify-end gap-3 border-t border-slate-200 px-6 py-4">{footer}</footer>}
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  )
}

export function Badge({ tone = 'slate', children }: { tone?: 'green' | 'red' | 'amber' | 'violet' | 'slate'; children: ReactNode }) {
  const tones = { green: 'bg-green-100 text-green-800', red: 'bg-red-100 text-red-800', amber: 'bg-amber-100 text-amber-800', violet: 'bg-violet-100 text-violet-800', slate: 'bg-slate-100 text-slate-700' }
  return <span className={`inline-block rounded-full px-2.5 py-0.5 text-xs font-medium ${tones[tone]}`}>{children}</span>
}

export function ErrorNote({ message }: { message?: string }) {
  return message ? <p role="alert" className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{message}</p> : null
}

export function PageHeader({ title, subtitle, action, onAction, tools }: { title: string; subtitle?: string; action?: string; onAction?: () => void; tools?: ReactNode }) {
  const { t } = useI18n()
  return (
    <div className="mb-6 flex flex-wrap items-center justify-between gap-4">
      <div>
        <h1 className="text-2xl font-bold tracking-tight">{t(title)}</h1>
        {subtitle && <p className="mt-1 text-sm text-slate-500">{t(subtitle)}</p>}
      </div>
      {(tools || action) && <div className="flex flex-wrap justify-end gap-2">{tools}{action && <Button variant="primary" onClick={onAction}><Plus size={16} /> {t(action)}</Button>}</div>}
    </div>
  )
}

export function SearchBox({ value, onChange }: { value: string; onChange: (v: string) => void }) {
  const { t } = useI18n()
  return (
    <div className="relative w-64">
      <Search size={16} className="absolute start-3 top-3 text-slate-400" />
      <Input type="search" aria-label={t('Search')} placeholder={t('Search')} value={value} onChange={(e) => onChange(e.target.value)} className="ps-9" />
    </div>
  )
}

export type Column<T> = { header: string; cell: (row: T) => ReactNode }
export function Table<T extends { id: number | string }>({ columns, rows, loading, error }: { columns: Column<T>[]; rows?: T[]; loading?: boolean; error?: string }) {
  const { t } = useI18n()
  if (error) return <ErrorNote message={error} />
  return (
    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
      <table className="w-full text-sm">
        <thead className="bg-slate-50 text-xs text-slate-500 uppercase tracking-wide">
          <tr>{columns.map((c) => <th key={c.header} scope="col" className="px-4 py-3 text-start font-semibold whitespace-nowrap">{t(c.header)}</th>)}</tr>
        </thead>
        <tbody>
          {rows?.map((row) => (
            <tr key={row.id} className="border-t border-slate-100 hover:bg-brand-soft/50">
              {columns.map((c) => <td key={c.header} className="px-4 py-3 align-middle">{c.cell(row)}</td>)}
            </tr>
          ))}
          {!rows?.length && <tr><td colSpan={columns.length} className="px-4 py-10 text-center text-slate-500">{t(loading ? 'Loading…' : 'Nothing here yet.')}</td></tr>}
        </tbody>
      </table>
    </div>
  )
}

export function Pager({ page, last, onPage }: { page: number; last: number; onPage: (p: number) => void }) {
  const { t } = useI18n()
  if (last <= 1) return null
  return (
    <div className="mt-4 flex items-center justify-end gap-3 text-sm">
      <Button disabled={page <= 1} onClick={() => onPage(page - 1)}>{t('Previous')}</Button>
      <span>{page} / {last}</span>
      <Button disabled={page >= last} onClick={() => onPage(page + 1)}>{t('Next')}</Button>
    </div>
  )
}

/** Shows a single-use link once, for passing on by a private channel. The server sends only the path: the address is the one in use now. */
export function LinkSheet({ url: path, onClose, who }: { url: string | null; onClose: () => void; who: string }) {
  const url = path && new URL(path, window.location.origin).href
  const [copied, setCopied] = useState(false)
  const field = useRef<HTMLInputElement>(null)
  const close = () => { setCopied(false); onClose() }
  return (
    <Sheet open={!!url} onClose={close} title="Set-password link" description={`Send this privately to ${who}.`} footer={<Button variant="primary" onClick={close}>Done</Button>}>
      <p className="text-sm text-slate-600">It works once, expires in 72 hours, and replaces any earlier link. It will not be shown again, but you can create a new one.</p>
      <div className="flex gap-2">
        <Input ref={field} readOnly value={url ?? ''} aria-label="Link" dir="ltr" onFocus={(e) => e.target.select()} />
        <Button onClick={async () => setCopied(await copyField(field.current!))}>{copied ? <Check size={16} /> : <Copy size={16} />}{copied ? 'Copied' : 'Copy'}</Button>
      </div>
    </Sheet>
  )
}
