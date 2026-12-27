import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { FormSheet } from '../../components/FormSheet'
import { Button, ErrorNote, PageHeader, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import { BranchField, useBranchChoice } from './documents'

type Series = { kind: string; name: string; prefix: string; digits: number; next: number; example: string }

export function DocumentNumbers() {
  const { t } = useI18n()
  const client = useQueryClient()
  const choice = useBranchChoice()
  const branch = choice.branch
  const [editing, setEditing] = useState<Series | null>(null)
  const { data, isLoading, error } = useQuery({ queryKey: ['document-series', branch?.id], enabled: !!branch, queryFn: async () => (await api.get<{ data: Series[] }>('document-series', { params: { branch_id: branch!.id } })).data.data })
  return (
    <>
      <PageHeader title="Document Numbers" subtitle="How invoices and other documents of each branch are numbered" />
      <div className="mb-4 max-w-xs"><BranchField choice={choice} /></div>
      {!branch && <ErrorNote message={t('Add a branch first')} />}
      <Table rows={data?.map((s) => ({ ...s, id: s.kind }))} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Document', cell: (s) => t(s.name) },
        { header: 'Next number', cell: (s) => <span dir="ltr" className="font-mono">{s.example}</span> },
        { header: '', cell: (s) => <Button variant="ghost" onClick={() => setEditing(s)}>{t('Edit')}</Button> },
      ]} />
      {editing && <FormSheet title={editing.name} description={branch?.name} initial={{ prefix: editing.prefix, digits: editing.digits, next: editing.next }} onClose={() => setEditing(null)}
        fields={[
          { name: 'prefix', label: 'Begins with', required: true, upper: true, hint: t('Capital letters, digits, / and -. Write {YY} or {YYYY} for the year; the numbers then start again at 1 every January.') },
          { name: 'next', label: 'Next number', type: 'number', required: true, half: true, hint: t('Can only go up') },
          { name: 'digits', label: 'Number of digits', type: 'number', required: true, half: true, hint: t('6 gives 000001') },
        ]}
        onSubmit={async (v) => { await api.put('document-series', { ...v, branch_id: branch!.id, kind: editing.kind }); await client.invalidateQueries({ queryKey: ['document-series'] }) }} />}
    </>
  )
}
