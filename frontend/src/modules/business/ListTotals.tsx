import { useQuery } from '@tanstack/react-query'
import { api } from '../../lib/api'
import { money } from '../../lib/countries'
import { useI18n } from '../../lib/i18n'
import { useCompany } from './data'

export type Status = '' | 'open' | 'paid' | 'overdue'
export type Period = '' | 'today' | 'week' | 'month'
type Totals = { count: number; total: string; due: string; overdue: string }

/** Cards above a list of sales or purchases. They add up everything the filters and the search select, not only the page shown. */
export function ListTotals({ path, params, search, countLabel, dueLabel }: { path: string; params: Record<string, unknown>; search: string; countLabel: string; dueLabel?: string }) {
  const { t } = useI18n()
  const { company } = useCompany()
  const { data } = useQuery({ queryKey: ['records', `${path}/totals`, params, search], queryFn: async () => (await api.get<Totals>(`${path}/totals`, { params: { ...params, search } })).data })
  const cash = (v?: string) => (data ? money(company.currency, v) : '–')
  const overdue = !!data && Number(data.overdue) > 0
  return (
    <div className={`mb-5 grid gap-3 sm:grid-cols-2 ${dueLabel ? 'lg:grid-cols-4' : ''}`}>
      <Card label={countLabel} value={data?.count ?? '–'} />
      <Card label="Total" value={cash(data?.total)} />
      {dueLabel && <Card label={dueLabel} value={cash(data?.due)} tone={data && Number(data.due) > 0 ? 'amber' : undefined} />}
      {dueLabel && <Card label="Overdue" value={cash(data?.overdue)} tone={overdue ? 'red' : undefined} hint={overdue ? t('Past the pay-before date') : undefined} />}
    </div>
  )
}

function Card({ label, value, tone, hint }: { label: string; value: string | number; tone?: 'amber' | 'red'; hint?: string }) {
  const { t } = useI18n()
  const color = tone === 'red' ? 'text-red-600' : tone === 'amber' ? 'text-amber-600' : ''
  return (
    <div className="rounded-xl border border-slate-200 bg-white p-4">
      <p className="text-sm text-slate-500">{t(label)}</p>
      <p dir="ltr" className={`mt-1 text-2xl font-bold rtl:text-end ${color}`}>{value}</p>
      {hint && <p className="mt-0.5 text-xs text-red-600">{hint}</p>}
    </div>
  )
}

/** One row of round buttons; exactly one is picked. */
export function Chips<V extends string>({ label, value, options, onChange }: { label: string; value: V; options: [V, string][]; onChange: (v: V) => void }) {
  const { t } = useI18n()
  return (
    <div role="radiogroup" aria-label={t(label)} className="flex flex-wrap gap-1.5">
      {options.map(([v, name]) => (
        <button key={v} type="button" role="radio" aria-checked={value === v} onClick={() => onChange(v)}
          className={`h-8 rounded-full px-3.5 text-sm transition-colors ${value === v ? 'bg-brand font-medium text-white' : 'border border-slate-200 bg-white text-slate-700 hover:border-brand hover:text-brand'}`}>
          {t(name)}
        </button>
      ))}
    </div>
  )
}

export const statusChips: [Status, string][] = [['', 'All'], ['open', 'Unpaid'], ['paid', 'Paid'], ['overdue', 'Overdue']]
export const periodChips: [Period, string][] = [['', 'Any date'], ['today', 'Today'], ['week', 'Last 7 days'], ['month', 'This month']]
