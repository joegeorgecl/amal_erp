import { ArrowLeft, Plus, Printer } from 'lucide-react'
import { useEffect, useRef, useState, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { useLocation, useNavigate } from 'react-router'
import { useI18n } from '../lib/i18n'
import { useBranches } from '../modules/business/data'
import { Button } from './ui'

// True while a form on screen holds something that is not saved yet.
let unsaved = false

/** A document with many lines gets the whole page, with its buttons on top. Short forms use Sheet instead. */
export function DocPage({ title, description, status, onClose, onNew, actions, children }: { title: string; description?: string; status?: ReactNode; onClose: () => void; onNew?: () => void; actions?: ReactNode; children: ReactNode }) {
  const { t } = useI18n()
  const back = () => { if (!unsaved || confirm(t('Leave without saving?'))) onClose() }
  return (
    <div>
      <header className="sticky top-0 z-20 -mx-6 -mt-6 mb-6 flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-white/95 px-6 py-4 backdrop-blur md:rounded-t-2xl">
        <div className="flex items-center gap-3">
          <Button variant="ghost" className="px-2!" aria-label={t('Back')} onClick={back}><ArrowLeft size={20} className="rtl:rotate-180" /></Button>
          <div>
            <div className="flex items-center gap-3"><h1 className="text-2xl font-bold tracking-tight">{t(title)}</h1>{status}</div>
            {description && <p className="text-sm text-slate-500">{description}</p>}
          </div>
        </div>
        <div className="flex flex-wrap items-center gap-2">{onNew && <Button onClick={onNew}><Plus size={16} /> {t('New')}</Button>}{actions}</div>
      </header>
      <div className="space-y-6">{children}</div>
    </div>
  )
}

export function Panel({ title, children, className = '' }: { title?: string; children: ReactNode; className?: string }) {
  const { t } = useI18n()
  return <section className={`rounded-xl border border-slate-200 bg-slate-50/60 p-5 ${className}`}>{title && <h2 className="mb-4 font-semibold">{t(title)}</h2>}{children}</section>
}

/** Enter does not save, because it is easily pressed while filling in lines (and by barcode scanners). F4 saves. */
export function DocForm({ id, dirty, onSave, children }: { id: string; dirty: boolean; onSave: (print: boolean) => void; children: ReactNode }) {
  const { t } = useI18n()
  useEffect(() => {
    unsaved = dirty
    const key = (e: KeyboardEvent) => {
      if (e.key !== 'F4' || e.altKey || e.ctrlKey) return
      e.preventDefault()
      document.querySelector<HTMLButtonElement>(`button[type=submit][form="${id}"]`)?.click()
    }
    const leave = (e: BeforeUnloadEvent) => { if (dirty) e.preventDefault() }
    const link = (e: MouseEvent) => {
      if (dirty && (e.target as Element).closest('a[href]') && !confirm(t('Leave without saving?'))) { e.preventDefault(); e.stopPropagation() }
    }
    window.addEventListener('keydown', key)
    window.addEventListener('beforeunload', leave)
    document.addEventListener('click', link, true)
    return () => {
      unsaved = false
      window.removeEventListener('keydown', key)
      window.removeEventListener('beforeunload', leave)
      document.removeEventListener('click', link, true)
    }
  }, [id, dirty, t])
  return (
    <form id={id} className="space-y-6" onSubmit={(e) => { e.preventDefault(); if (e.target === e.currentTarget) onSave(((e.nativeEvent as SubmitEvent).submitter as HTMLButtonElement | null)?.value === 'print') }}
      onKeyDown={(e) => { if (e.key === 'Enter' && e.target instanceof HTMLInputElement) e.preventDefault() }}>
      {children}
    </form>
  )
}

/** "Save" and "Save & print" for a DocForm. */
export function SaveButtons({ form, label, disabled, print = true }: { form: string; label: string; disabled: boolean; print?: boolean }) {
  const { t } = useI18n()
  return (
    <>
      <Button variant="primary" type="submit" form={form} disabled={disabled}>{t(label)} <kbd className="text-xs font-normal opacity-75">F4</kbd></Button>
      {print && <Button type="submit" form={form} value="print" disabled={disabled}><Printer size={16} /> {t('Save & print')}</Button>}
    </>
  )
}

/** Opens a page of the app. After saving, pass `print`: the page then takes the place of the form, and may print itself. */
export function useOpen() {
  const navigate = useNavigate()
  return (path: string, print?: boolean) => navigate(path, { replace: print !== undefined, state: print ? { print: true } : null })
}

/** Prints the children only. `auto`: also print when the page was opened by "Save & print". */
export function PrintAction({ label = 'Print', auto, children }: { label?: string; auto?: boolean; children: ReactNode }) {
  const { t } = useI18n()
  const navigate = useNavigate()
  const { state } = useLocation()
  const [wanted, setPrinting] = useState(false)
  const printing = useBranches().isFetched && wanted // the branch says which paper to use
  const asked = !!auto && !!(state as { print?: boolean } | null)?.print
  useEffect(() => {
    if (!asked) return
    const timer = setTimeout(() => { navigate('.', { replace: true, state: null }); setPrinting(true) }, 200)
    return () => clearTimeout(timer)
  }, [asked, navigate])
  return (
    <>
      <Button onClick={() => setPrinting(true)}><Printer size={16} /> {t(label)}</Button>
      {printing && <Paper onDone={() => setPrinting(false)}>{children}</Paper>}
    </>
  )
}

/** Prints its children as soon as it is on screen. */
function Paper({ onDone, children }: { onDone: () => void; children: ReactNode }) {
  const done = useRef(onDone)
  useEffect(() => { done.current = onDone })
  useEffect(() => {
    const finish = () => done.current()
    window.addEventListener('afterprint', finish)
    const timer = setTimeout(() => window.print(), 50)
    return () => { clearTimeout(timer); window.removeEventListener('afterprint', finish) }
  }, [])
  return createPortal(<div className="print-area">{children}</div>, document.body)
}

/** A small print button for papers that do not belong to a branch. */
export function PlainPrint({ disabled, children }: { disabled?: boolean; children: ReactNode }) {
  const { t } = useI18n()
  const [printing, setPrinting] = useState(false)
  return (
    <>
      <Button variant="ghost" disabled={disabled} onClick={() => setPrinting(true)}><Printer size={16} /> {t('Print')}</Button>
      {printing && <Paper onDone={() => setPrinting(false)}>{children}</Paper>}
    </>
  )
}
