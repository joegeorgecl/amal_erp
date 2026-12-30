import { useMutation } from '@tanstack/react-query'
import { useState, type FormEvent, type ReactNode } from 'react'
import { readError, type FieldErrors } from '../lib/api'
import { useI18n } from '../lib/i18n'
import { Button, ErrorNote, Field, Input, Select, Sheet, Switch, Textarea } from './ui'

export type Values = Record<string, unknown>
export type FieldDef = {
  name: string
  label: string
  type?: 'text' | 'email' | 'number' | 'select' | 'switch' | 'date' | 'textarea'
  required?: boolean
  hint?: string
  rtl?: boolean
  upper?: boolean
  half?: boolean
  placeholder?: string
  options?: { value: string | number; label: string }[]
  show?: (values: Values) => boolean
}

type Props = {
  title: string
  description?: string
  fields: FieldDef[] | ((values: Values) => FieldDef[])
  initial: Values
  submitLabel?: string
  onSubmit: (values: Values) => Promise<unknown>
  /** Fills in other fields after one was changed. */
  derive?: (name: string, values: Values) => Values
  onClose: () => void
  children?: (values: Values, set: (name: string, value: unknown) => void, errors: FieldErrors) => ReactNode
}

/** A side panel form. Mount it only while open, so it always starts from fresh values. */
export function FormSheet({ title, description, fields, initial, submitLabel = 'Save', onSubmit, derive, onClose, children }: Props) {
  const { t } = useI18n()
  const [values, setValues] = useState<Values>(initial)
  const set = (name: string, value: unknown) => setValues((v) => { const next = { ...v, [name]: value }; return derive ? derive(name, next) : next })
  const save = useMutation({ mutationFn: () => onSubmit(values), onSuccess: onClose })
  const error = save.error ? readError(save.error) : null
  const submit = (e: FormEvent) => { e.preventDefault(); save.mutate() }

  return (
    <Sheet open onClose={onClose} title={title} description={description}
      footer={<>
        <Button onClick={onClose}>{t('Cancel')}</Button>
        <Button variant="primary" type="submit" form="sheet-form" disabled={save.isPending}>{save.isPending ? '…' : t(submitLabel)}</Button>
      </>}>
      <form id="sheet-form" onSubmit={submit} className="space-y-5">
        <ErrorNote message={error?.message} />
        <div className="grid grid-cols-2 gap-x-4 gap-y-5">
          {(typeof fields === 'function' ? fields(values) : fields).filter((f) => f.show?.(values) ?? true).map((f) => (
            <div key={f.name} className={f.half ? 'col-span-2 sm:col-span-1' : 'col-span-2'}>
              {f.type === 'switch' ? (
                <div className="flex items-center justify-between gap-4 rounded-lg border border-slate-200 p-4">
                  <div><p className="text-sm font-semibold">{t(f.label)}</p>{f.hint && <p className="text-xs text-slate-500">{t(f.hint)}</p>}</div>
                  <Switch checked={!!values[f.name]} onChange={(v) => set(f.name, v)} label={t(f.label)} />
                </div>
              ) : (
                <Field label={f.label} required={f.required} hint={f.hint} error={error?.fields[f.name]}>
                  {(id) => f.type === 'select' ? (
                    <Select id={id} required={f.required} value={(values[f.name] as string) ?? ''}
                      onChange={(e) => set(f.name, f.options?.find((o) => String(o.value) === e.target.value)?.value ?? null)}>
                      <option value="">{t('Select…')}</option>
                      {f.options?.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                    </Select>
                  ) : f.type === 'textarea' ? (
                    <Textarea id={id} required={f.required} maxLength={2000} placeholder={f.placeholder} value={(values[f.name] as string) ?? ''} onChange={(e) => set(f.name, e.target.value || null)} />
                  ) : (
                    <Input id={id} type={f.type ?? 'text'} step={f.type === 'number' ? 'any' : undefined} min={f.type === 'number' ? 0 : undefined}
                      required={f.required} placeholder={f.placeholder} dir={f.rtl ? 'rtl' : undefined} value={(values[f.name] as string) ?? ''}
                      onChange={(e) => set(f.name, f.upper ? e.target.value.toUpperCase() : e.target.value === '' ? null : e.target.value)} />
                  )}
                </Field>
              )}
            </div>
          ))}
        </div>
        {children?.(values, set, error?.fields ?? {})}
      </form>
    </Sheet>
  )
}
