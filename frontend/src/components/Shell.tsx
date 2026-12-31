import * as Dialog from '@radix-ui/react-dialog'
import { ChevronDown, CornerDownLeft, Languages, LogOut, Menu, Plus, Search, Store, X, type LucideIcon } from 'lucide-react'
import { useEffect, useMemo, useRef, useState, type KeyboardEvent as KeyEvent, type ReactNode } from 'react'
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router'
import { api, home, session } from '../lib/api'
import { useI18n } from '../lib/i18n'
import { forget, useOffline } from '../lib/offline'

/** `hidden` pages are left out of the sidebar but found with Ctrl+K. `covers` tells which other addresses belong to an item. */
export type NavItem = { to: string; label: string; icon: LucideIcon; hidden?: boolean; covers?: (address: string) => boolean }
export type NavGroup = { label: string; icon: LucideIcon; children: NavItem[] }

type Props = { title: string; userName: string; nav: (NavItem | NavGroup)[]; logoutPath: string; banner?: ReactNode; tools?: ReactNode; creates?: NavItem[] }

/** The frame around every back-office page: sidebar with every page under its heading, a top bar with search (Ctrl+K) and "New". */
export function Shell({ title, userName, nav, logoutPath, banner, tools, creates = [] }: Props) {
  const { t, lang, toggle } = useI18n()
  const [open, setOpen] = useState(false)
  const [finding, setFinding] = useState(false)
  const { bills } = useOffline()
  const logout = async () => {
    if (bills.length && !confirm(t('Some bills are not sent yet. They stay saved on this computer until somebody signs in to this shop here. Sign out?'))) return
    await api.post(logoutPath).catch(() => undefined)
    await forget()
    session.clear()
    window.location.assign(home)
  }
  const close = () => setOpen(false)

  useEffect(() => {
    const key = (e: KeyboardEvent) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); setFinding(true) }
    }
    window.addEventListener('keydown', key)
    return () => window.removeEventListener('keydown', key)
  }, [])

  return (
    <div className="flex min-h-screen">
      {open && <button type="button" aria-label={t('Close')} className="fixed inset-0 z-30 bg-slate-900/40 md:hidden" onClick={close} />}
      <aside className={`${open ? 'flex' : 'hidden'} fixed inset-y-0 start-0 z-40 w-60 shrink-0 flex-col bg-side text-side-text md:sticky md:top-0 md:flex md:h-screen`}>
        <div className="flex h-16 items-center gap-2.5 px-5">
          <span className="grid size-8 place-items-center rounded-lg bg-brand text-white"><Store size={17} /></span>
          <span className="truncate font-semibold text-side-strong">{title}</span>
        </div>
        <nav className="side-scroll flex-1 space-y-0.5 overflow-y-auto px-3 pb-6">
          {nav.map((item) => ('children' in item ? <Section key={item.label} group={item} onNavigate={close} /> : <Item key={item.to} item={item} onNavigate={close} />))}
        </nav>
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-20 flex h-16 items-center gap-2 border-b border-slate-200 bg-white/90 px-4 backdrop-blur">
          <button type="button" aria-label={t('Menu')} className="rounded-lg p-2 hover:bg-slate-100 md:hidden" onClick={() => setOpen(!open)}><Menu size={20} /></button>
          <button type="button" onClick={() => setFinding(true)} className="flex h-10 w-full max-w-sm items-center gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-500 hover:border-slate-300">
            <Search size={16} /> <span className="truncate">{t('Search pages')}</span>
            <kbd className="ms-auto hidden rounded border border-slate-200 bg-white px-1.5 text-xs sm:inline">Ctrl K</kbd>
          </button>
          <div className="ms-auto flex items-center gap-1.5">
            {tools}
            {creates.length > 0 && <NewMenu items={creates} />}
            <button type="button" onClick={toggle} title={lang === 'en' ? 'العربية' : 'English'} className="flex h-10 items-center gap-1.5 rounded-lg px-3 text-sm hover:bg-slate-100"><Languages size={16} /> <span className="hidden lg:inline">{lang === 'en' ? 'العربية' : 'English'}</span></button>
            <span className="hidden items-center gap-2 ps-2 text-sm sm:flex">
              <span className="grid size-8 place-items-center rounded-full bg-brand-line text-xs font-bold text-brand-dark">{initials(userName)}</span>
              <span className="hidden max-w-32 truncate xl:inline">{userName}</span>
            </span>
            <button type="button" onClick={logout} title={t('Sign out')} aria-label={t('Sign out')} className="rounded-lg p-2.5 text-slate-600 hover:bg-slate-100"><LogOut size={17} /></button>
          </div>
        </header>
        <main className="m-3 min-w-0 flex-1 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm md:m-4">{banner}<Outlet /></main>
      </div>

      {finding && <Finder nav={nav} creates={creates} onClose={() => setFinding(false)} />}
    </div>
  )
}

const initials = (name: string) => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase()

const link = (active: boolean) => `flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition-colors ${active ? 'bg-brand font-medium text-white' : 'hover:bg-side-hover hover:text-side-strong'}`

function Item({ item: { to, label, icon: Icon, covers }, onNavigate }: { item: NavItem; onNavigate: () => void }) {
  const { t } = useI18n()
  const at = useLocation()
  return (
    <NavLink to={to} end={to === '/' || to === '/reports'} onClick={onNavigate} className={({ isActive }) => link(isActive || !!covers?.(at.pathname + at.search))}>
      <Icon size={17} className="shrink-0" /> <span className="truncate">{t(label)}</span>
    </NavLink>
  )
}

/** A heading with its pages always listed, so nothing needs opening. */
function Section({ group, onNavigate }: { group: NavGroup; onNavigate: () => void }) {
  const { t } = useI18n()
  return (
    <div className="pt-4">
      <p className="px-3 pb-1.5 text-[11px] font-semibold tracking-wider text-side-muted uppercase">{t(group.label)}</p>
      {group.children.filter((c) => !c.hidden).map((c) => <Item key={c.to} item={c} onNavigate={onNavigate} />)}
    </div>
  )
}

/** "+ New": start any document from any page. */
function NewMenu({ items }: { items: NavItem[] }) {
  const { t } = useI18n()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const box = useRef<HTMLDivElement>(null)
  useEffect(() => {
    if (!open) return
    const away = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false) }
    const esc = (e: KeyboardEvent) => { if (e.key === 'Escape') setOpen(false) }
    document.addEventListener('mousedown', away)
    document.addEventListener('keydown', esc)
    return () => { document.removeEventListener('mousedown', away); document.removeEventListener('keydown', esc) }
  }, [open])
  return (
    <div ref={box} className="relative">
      <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className="flex h-10 items-center gap-1.5 rounded-lg bg-brand px-3.5 text-sm font-semibold text-white shadow-sm hover:bg-brand-dark">
        <Plus size={16} /> <span className="hidden sm:inline">{t('New')}</span> <ChevronDown size={14} />
      </button>
      {open && (
        <div className="absolute end-0 top-12 z-30 max-h-[70vh] w-60 overflow-y-auto rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl">
          {items.map(({ to, label, icon: Icon }) => (
            <button key={to} type="button" onClick={() => { setOpen(false); navigate(`${to}/new`) }} className="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-start text-sm hover:bg-brand-soft">
              <Icon size={16} className="text-brand" /> {t(label)}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}

/** Ctrl+K: type part of a page name and press Enter. */
function Finder({ nav, creates, onClose }: { nav: (NavItem | NavGroup)[]; creates: NavItem[]; onClose: () => void }) {
  const { t } = useI18n()
  const navigate = useNavigate()
  const [query, setQuery] = useState('')
  const [at, setAt] = useState(0)
  const all = useMemo(() => [
    ...nav.flatMap((i) => ('children' in i ? i.children.map((c) => ({ ...c, group: t(i.label), name: t(c.label) })) : [{ ...i, group: '', name: t(i.label) }])),
    ...creates.map((c) => ({ ...c, to: `${c.to}/new`, group: t('New'), name: `${t('New')}: ${t(c.label)}` })),
  ], [nav, creates, t])
  const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean)
  const starts = (i: { name: string }) => (words[0] && i.name.toLowerCase().startsWith(words[0]) ? 0 : 1)
  const found = all.filter((i) => words.every((w) => `${i.name} ${i.label} ${i.group}`.toLowerCase().includes(w))).sort((a, b) => starts(a) - starts(b)).slice(0, 12)
  const go = (to: string) => { onClose(); navigate(to) }
  const key = (e: KeyEvent) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); setAt((a) => Math.min(a + 1, found.length - 1)) }
    if (e.key === 'ArrowUp') { e.preventDefault(); setAt((a) => Math.max(a - 1, 0)) }
    if (e.key === 'Enter' && found[at]) { e.preventDefault(); go(found[at].to) }
  }
  return (
    <Dialog.Root open onOpenChange={(o) => !o && onClose()}>
      <Dialog.Portal>
        <Dialog.Overlay className="fixed inset-0 z-40 bg-slate-900/40 backdrop-blur-[2px]" />
        <Dialog.Content aria-describedby={undefined} className="fixed inset-x-0 top-[12vh] z-50 mx-auto w-[calc(100%-2rem)] max-w-xl overflow-hidden rounded-2xl bg-white shadow-2xl outline-none">
          <Dialog.Title className="sr-only">{t('Search pages')}</Dialog.Title>
          <div className="flex items-center gap-3 border-b border-slate-200 px-4">
            <Search size={18} className="text-slate-400" />
            <input autoFocus value={query} onChange={(e) => { setQuery(e.target.value); setAt(0) }} onKeyDown={key} placeholder={t('Search pages')} aria-label={t('Search pages')} className="h-14 flex-1 bg-transparent text-base outline-none" />
            <Dialog.Close aria-label={t('Close')} className="rounded p-1 text-slate-400 hover:bg-slate-100"><X size={18} /></Dialog.Close>
          </div>
          <ul className="max-h-[50vh] overflow-y-auto p-2">
            {found.map((i, n) => {
              const Icon = i.icon
              return (
                <li key={i.to}>
                  <button type="button" onMouseEnter={() => setAt(n)} onClick={() => go(i.to)} className={`flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-start text-sm ${n === at ? 'bg-brand-soft text-brand-dark' : ''}`}>
                    <Icon size={17} className="shrink-0 text-brand" /> <span className="flex-1">{i.name}</span>
                    {i.group && <span className="text-xs text-slate-400">{i.group}</span>}
                    {n === at && <CornerDownLeft size={14} className="text-slate-400" />}
                  </button>
                </li>
              )
            })}
            {!found.length && <li className="px-3 py-8 text-center text-sm text-slate-500">{t('No matches')}</li>}
          </ul>
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  )
}
