import { useMutation } from '@tanstack/react-query'
import { Store } from 'lucide-react'
import { useEffect, useState, type ReactNode } from 'react'
import { Button, ErrorNote, Field, Input } from '../../components/ui'
import { api, cleanShopId, home, isPlatform, readError, session, shopHeader } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import { loadBills, useOffline } from '../../lib/offline'

function Card({ title, subtitle, children }: { title: string; subtitle: string; children: ReactNode }) {
  const { toggle, lang, t } = useI18n()
  return (
    <div className="grid min-h-screen lg:grid-cols-2">
      <div className="hidden flex-col justify-between bg-side p-12 text-side-text lg:flex">
        <span className="flex items-center gap-3 text-lg font-semibold text-white"><span className="grid size-10 place-items-center rounded-xl bg-brand text-white"><Store size={20} /></span>{subtitle}</span>
        <div>
          <p className="max-w-md text-4xl leading-tight font-bold text-white">{t('Point of sale and accounts in one place')}</p>
          <div className="mt-8 flex gap-2">{[0, 1, 2].map((i) => <span key={i} className={`h-1.5 rounded-full ${i ? 'w-4 bg-side-hover' : 'w-10 bg-brand'}`} />)}</div>
        </div>
        <span className="text-sm text-side-muted">© {new Date().getFullYear()}</span>
      </div>
      <div className="grid place-items-center bg-white p-6">
        <div className="w-full max-w-sm">
          <h1 className="text-3xl font-bold tracking-tight">{t(title)}</h1>
          <p className="mt-1 mb-8 text-sm text-slate-500">{subtitle}</p>
          {children}
          <button type="button" onClick={toggle} className="mt-8 text-sm font-medium text-brand hover:underline">{lang === 'en' ? 'العربية' : 'English'}</button>
        </div>
      </div>
    </div>
  )
}

export function SignIn({ name }: { name: string }) {
  const { t } = useI18n()
  const { bills } = useOffline()
  useEffect(() => { if (!isPlatform) void loadBills().catch(() => undefined) }, [])
  const [shop, setShop] = useState(session.shop ?? '')
  const [login, setLogin] = useState('')
  const [password, setPassword] = useState('')
  const signIn = useMutation({
    mutationFn: () => (isPlatform ? api.post<{ token: string }>('platform/login', { login, password }) : api.post<{ token: string }>('login', { login, password }, { headers: shopHeader(shop) })),
    onSuccess: ({ data }) => {
      if (!isPlatform) session.rememberShop(shop)
      session.start(data.token)
      window.location.assign(home)
    },
  })
  return (
    <Card title="Sign in" subtitle={name}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); signIn.mutate() }}>
        {bills.length > 0 && <p role="status" className="rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800">{t('Bills saved on this computer that are not sent yet')}: {bills.length}. {t('Sign in to send them.')}</p>}
        <ErrorNote message={signIn.error ? readError(signIn.error).message : undefined} />
        {!isPlatform && <Field label="Shop ID" hint="The number you got from us, for example 1001.">{(id) => <Input id={id} dir="ltr" inputMode="numeric" required autoFocus={!shop} autoComplete="organization" value={shop} onChange={(e) => setShop(cleanShopId(e.target.value))} />}</Field>}
        <Field label={isPlatform ? 'Email' : 'Username or email'}>{(id) => <Input id={id} dir="ltr" required autoFocus={isPlatform || !!shop} autoComplete="username" value={login} onChange={(e) => setLogin(e.target.value)} />}</Field>
        <Field label="Password">{(id) => <Input id={id} dir="ltr" type="password" required autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />}</Field>
        <Button variant="primary" type="submit" className="h-11 w-full" disabled={signIn.isPending}>{t('Sign in')}</Button>
      </form>
    </Card>
  )
}

export function Activate({ name }: { name: string }) {
  const { t } = useI18n()
  // "#SHOP.TOKEN": browsers never send what follows "#" to the server, so the token is not written in access logs.
  const [[shop, token]] = useState(() => window.location.hash.slice(1).split('.') as [string, string | undefined])
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const save = useMutation({ mutationFn: () => api.post<{ login: string }>('activate', { token, password, password_confirmation: confirm }, { headers: shopHeader(shop) }), onSuccess: () => { session.clear(); session.rememberShop(shop) } })
  if (save.isSuccess) {
    return (
      <Card title="Set your password" subtitle={name}>
        <p className="mb-3 text-sm">{t('Your password is saved. Write these down, you need them to sign in:')}</p>
        <dl className="mb-5 grid grid-cols-[auto_1fr] gap-x-6 gap-y-1 rounded-lg border border-brand-line bg-brand-soft/60 p-4 text-sm">
          <dt className="text-slate-500">{t('Shop ID')}</dt><dd className="font-bold" dir="ltr">{shop}</dd>
          <dt className="text-slate-500">{t('Username')}</dt><dd className="font-bold break-all" dir="ltr">{save.data.data.login}</dd>
        </dl>
        <Button variant="primary" className="w-full" onClick={() => window.location.assign('/')}>{t('Sign in')}</Button>
      </Card>
    )
  }
  const error = save.error ? readError(save.error) : null
  return (
    <Card title="Set your password" subtitle={name}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); save.mutate() }}>
        <ErrorNote message={error && !error.fields.password ? error.message : undefined} />
        <Field label="Password" hint="At least 10 characters, with letters and numbers." error={error?.fields.password}>{(id) => <Input id={id} dir="ltr" type="password" required autoComplete="new-password" value={password} onChange={(e) => setPassword(e.target.value)} />}</Field>
        <Field label="Confirm password">{(id) => <Input id={id} dir="ltr" type="password" required autoComplete="new-password" value={confirm} onChange={(e) => setConfirm(e.target.value)} />}</Field>
        <Button variant="primary" type="submit" className="w-full" disabled={save.isPending}>{t('Save password')}</Button>
      </form>
    </Card>
  )
}
