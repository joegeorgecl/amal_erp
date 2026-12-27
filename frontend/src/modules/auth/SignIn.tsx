import { useMutation } from '@tanstack/react-query'
import { Store } from 'lucide-react'
import { useState, type ReactNode } from 'react'
import { Button, ErrorNote, Field, Input } from '../../components/ui'
import { api, readError, session } from '../../lib/api'
import { useI18n } from '../../lib/i18n'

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

export function SignIn({ name, path, emailOnly }: { name: string; path: string; emailOnly?: boolean }) {
  const { t } = useI18n()
  const [login, setLogin] = useState('')
  const [password, setPassword] = useState('')
  const signIn = useMutation({
    mutationFn: () => api.post<{ token: string }>(path, { login, password }),
    onSuccess: ({ data }) => { session.set(data.token); window.location.assign('/') },
  })
  return (
    <Card title="Sign in" subtitle={name}>
      <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); signIn.mutate() }}>
        <ErrorNote message={signIn.error ? readError(signIn.error).message : undefined} />
        <Field label={emailOnly ? 'Email' : 'Username or email'}>{(id) => <Input id={id} dir="ltr" required autoFocus autoComplete="username" value={login} onChange={(e) => setLogin(e.target.value)} />}</Field>
        <Field label="Password">{(id) => <Input id={id} dir="ltr" type="password" required autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />}</Field>
        <Button variant="primary" type="submit" className="h-11 w-full" disabled={signIn.isPending}>{t('Sign in')}</Button>
      </form>
    </Card>
  )
}

export function Activate({ name }: { name: string }) {
  const { t } = useI18n()
  // The token sits after "#", so browsers never send it to the server or write it in access logs.
  const [token] = useState(() => window.location.hash.slice(1))
  const [password, setPassword] = useState('')
  const [confirm, setConfirm] = useState('')
  const save = useMutation({ mutationFn: () => api.post<{ login: string }>('activate', { token, password, password_confirmation: confirm }), onSuccess: () => session.clear() })
  if (save.isSuccess) {
    return (
      <Card title="Set your password" subtitle={name}>
        <p className="mb-4 text-sm">Your password is saved. Sign in as <strong>{save.data.data.login}</strong>.</p>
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
