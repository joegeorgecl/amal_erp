import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { Button, ErrorNote, Field, Input, Select } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { amount } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { kept } from '../../lib/offline'
import { MenuLink } from './MenuLink'
import { Till } from './Till'
import type { ClosedShift, Shift } from './types'

type BranchOption = { id: number; name: string; company: string; currency: string }

/** The billing screen. A cashier first counts the drawer, then sells until the shift is closed. */
export function PosApp({ home }: { home: string }) {
  const client = useQueryClient()
  const [closed, setClosed] = useState<(ClosedShift & { currency: string }) | null>(null)
  const { data, error } = useQuery({ queryKey: ['pos', 'shift'], staleTime: Infinity, queryFn: () => kept('shift', async () => (await api.get<{ shift: Shift | null; branches: BranchOption[] }>('pos/shift', { timeout: 15_000 })).data) })
  const reload = () => client.invalidateQueries({ queryKey: ['pos', 'shift'] })
  if (error) return <div className="p-8"><ErrorNote message={readError(error).message} /></div>
  if (!data) return null
  if (data.shift) return <Till home={home} key={data.shift.id} shift={data.shift} onClosed={(s) => { setClosed({ ...s, currency: data.shift!.company.currency }); void reload() }} />
  return <OpenShift home={home} branches={data.branches} closed={closed} onOpened={() => { setClosed(null); void reload() }} />
}

function OpenShift({ home, branches, closed, onOpened }: { home: string; branches: BranchOption[]; closed: (ClosedShift & { currency: string }) | null; onOpened: () => void }) {
  const { t } = useI18n()
  const [branch, setBranch] = useState(branches[0]?.id ?? 0)
  const [cash, setCash] = useState('')
  const open = useMutation({ mutationFn: () => api.post('pos/shift', { branch_id: branch, opening_cash: cash }), onSuccess: onOpened })
  const submit = (e: FormEvent) => { e.preventDefault(); open.mutate() }
  const difference = closed ? Number(closed.counted_cash) - Number(closed.expected_cash) : 0
  return (
    <div className="flex min-h-screen flex-col p-4">
      <div className="flex"><MenuLink to={home} /></div>
      <div className="grid flex-1 place-items-center">
      <div className="w-full max-w-md space-y-4">
        {closed && (
          <section className="rounded-xl border border-slate-200 bg-white p-6 text-sm">
            <h2 className="mb-3 text-lg font-bold">{t('Shift closed')}</h2>
            {[['Cash expected', closed.expected_cash], ['Cash counted', closed.counted_cash]].map(([label, v]) => <p key={label} className="flex justify-between py-1"><span>{t(label)}</span><span dir="ltr">{amount(closed.currency, v)}</span></p>)}
            <p className={`flex justify-between border-t border-slate-200 pt-2 font-bold ${difference < 0 ? 'text-red-600' : difference > 0 ? 'text-amber-700' : 'text-green-700'}`}>
              <span>{t(difference < 0 ? 'Short' : difference > 0 ? 'Over' : 'The drawer is correct')}</span>{difference !== 0 && <span dir="ltr">{amount(closed.currency, Math.abs(difference))}</span>}
            </p>
          </section>
        )}
        <form onSubmit={submit} className="space-y-5 rounded-xl border border-slate-200 bg-white p-6">
          <div><h1 className="text-2xl font-bold">{t('Open shift')}</h1><p className="mt-1 text-sm text-slate-500">{t('Count the cash in the drawer before you start selling.')}</p></div>
          <ErrorNote message={open.error ? readError(open.error).message : undefined} />
          {branches.length === 0 ? <ErrorNote message="You have no active branch to sell in. Ask your administrator." /> : (
            <>
              <Field label="Branch" required>{(id) => <Select id={id} value={branch} onChange={(e) => setBranch(Number(e.target.value))}>{branches.map((b) => <option key={b.id} value={b.id}>{b.name} · {b.company}</option>)}</Select>}</Field>
              <Field label="Cash in drawer" required>{(id) => <Input id={id} type="number" min={0} step="any" required autoFocus value={cash} onChange={(e) => setCash(e.target.value)} />}</Field>
              <Button variant="primary" type="submit" className="w-full" disabled={open.isPending}>{t('Open shift')}</Button>
            </>
          )}
        </form>
      </div>
      </div>
    </div>
  )
}
