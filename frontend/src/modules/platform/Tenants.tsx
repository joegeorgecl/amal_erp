import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { FormSheet, type Values } from '../../components/FormSheet'
import { Badge, Button, ErrorNote, LinkSheet, PageHeader, Pager, SearchBox, Sheet, Table } from '../../components/ui'
import { api, readError } from '../../lib/api'
import { launchCountries } from '../../lib/countries'
import type { Paginated, Tenant } from '../../lib/types'
import { date } from '../business/documents'
import { CustomerPayments, daysText, RecordPayment, Remind, StateBadge } from './Payments'
import { usePlans } from './Plans'

export function StatusBadge({ status }: { status: string }) {
  const tone = { active: 'green', suspended: 'amber', failed: 'red', deactivated: 'slate', provisioning: 'violet' } as const
  return <Badge tone={tone[status as keyof typeof tone] ?? 'slate'}>{status}</Badge>
}

const cycles = [{ value: 'monthly', label: 'Monthly' }, { value: 'annual', label: 'Annual' }]
type Provisioned = { tenant: Tenant; activation_url: string | null }

export function Tenants() {
  const client = useQueryClient()
  const { data: plans } = usePlans()
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [creating, setCreating] = useState(false)
  const [selected, setSelected] = useState<string | null>(null)
  const [link, setLink] = useState<string | null>(null)
  const { data, isLoading, error } = useQuery({
    queryKey: ['tenants', search, page],
    queryFn: async () => (await api.get<Paginated<Tenant>>('platform/tenants', { params: { search, page } })).data,
  })
  const refresh = () => Promise.all([client.invalidateQueries({ queryKey: ['tenants'] }), client.invalidateQueries({ queryKey: ['tenant'] }), client.invalidateQueries({ queryKey: ['dashboard'] })])
  const create = async (values: Values) => {
    const { data } = await api.post<Provisioned>('platform/tenants', values)
    await refresh()
    if (data.activation_url) setLink(data.activation_url)
    else setSelected(data.tenant.id) // opens the details, where the failure and the retry button are
  }
  return (
    <>
      <PageHeader title="Customers" subtitle="Each customer is one shop with its own Shop ID and its own separate database." action="Add Customer" onAction={() => setCreating(true)} />
      <div className="mb-4 flex items-center justify-between"><p className="text-sm text-slate-500">{data?.total ?? 0} found</p><SearchBox value={search} onChange={(v) => { setSearch(v); setPage(1) }} /></div>
      <Table rows={data?.data} loading={isLoading} error={error ? readError(error).message : undefined} columns={[
        { header: 'Name', cell: (x) => <><p className="font-medium">{x.name}</p><p className="text-xs text-slate-500">{x.contact_email}</p></> },
        { header: 'Shop ID', cell: (x) => <span className="font-semibold tabular-nums">{x.shop_id}</span> },
        { header: 'Plan', cell: (x) => x.subscription?.plan ?? '–' },
        { header: 'Payment', cell: (x) => x.subscription ? <><StateBadge of={x.subscription} /><p className="mt-1 text-xs text-slate-500">{x.subscription.days_left < 0 ? 'Ended' : 'Ends'} {date(x.subscription.ends_on)}</p></> : '–' },
        { header: 'Status', cell: (x) => <StatusBadge status={x.status} /> },
        { header: '', cell: (x) => <Button variant="ghost" onClick={() => setSelected(x.id)}>Manage</Button> },
      ]} />
      <Pager page={page} last={data?.last_page ?? 1} onPage={setPage} />
      {creating && <FormSheet title="Add Customer" description="Creates the customer's database, first company and owner account." submitLabel="Create Customer" onSubmit={create} onClose={() => setCreating(false)}
        initial={{ billing_cycle: 'monthly', plan_id: plans?.find((p) => p.is_active)?.id }}
        fields={[
          { name: 'name', label: 'Business name', required: true, placeholder: 'ABC Retail Group' },
          { name: 'company_name', label: 'First company', required: true, placeholder: 'ABC Electronics LLC', hint: 'The legal entity. More can be added later.' },
          { name: 'country', label: 'Country', type: 'select', required: true, options: launchCountries, hint: 'Sets the currency and VAT of the first company.' },
          { name: 'contact_name', label: 'Owner name', required: true },
          { name: 'contact_email', label: 'Owner email', type: 'email', required: true, half: true, hint: 'Used to sign in' },
          { name: 'contact_phone', label: 'Owner phone', half: true },
          { name: 'plan_id', label: 'Plan', type: 'select', required: true, half: true, options: plans?.filter((p) => p.is_active).map((p) => ({ value: p.id, label: p.name })) },
          { name: 'billing_cycle', label: 'Billing', type: 'select', required: true, half: true, options: cycles },
        ]} />}
      {selected && <TenantSheet id={selected} onClose={() => setSelected(null)} onChanged={refresh} onLink={setLink} />}
      <LinkSheet url={link} onClose={() => setLink(null)} who="the business owner" />
    </>
  )
}

function TenantSheet({ id, onClose, onChanged, onLink }: { id: string; onClose: () => void; onChanged: () => Promise<unknown>; onLink: (url: string) => void }) {
  const { data: plans } = usePlans()
  const [editing, setEditing] = useState(false)
  const [paying, setPaying] = useState(false)
  const { data: x, error } = useQuery({ queryKey: ['tenant', id], queryFn: async () => (await api.get<Tenant>(`platform/tenants/${id}`)).data })
  const act = useMutation({
    mutationFn: async ({ path, body }: { path: string; body?: object }) => (await api.post<Partial<Provisioned>>(`platform/tenants/${id}/${path}`, body)).data,
    onSuccess: async (res) => { await onChanged(); if (res.activation_url) { onClose(); onLink(res.activation_url) } },
    onError: () => onChanged(),
  })
  if (paying && x?.subscription) return <RecordPayment tenant={x} onClose={() => setPaying(false)} />
  if (editing && x?.subscription) {
    return <FormSheet title="Edit Subscription" onClose={() => setEditing(false)} initial={{ ...x.subscription, expires_at: x.subscription.ends_on }}
      description="Only for corrections, a longer free trial or special limits. When the customer pays, use Record payment."
      onSubmit={async (v) => { await api.put(`platform/tenants/${id}/subscription`, v); await onChanged() }}
      fields={[
        { name: 'plan_id', label: 'Plan', type: 'select', required: true, options: plans?.map((p) => ({ value: p.id, label: p.name })) },
        { name: 'billing_cycle', label: 'Billing', type: 'select', required: true, options: cycles },
        { name: 'status', label: 'Status', type: 'select', required: true, options: [{ value: 'trial', label: 'Free trial' }, { value: 'active', label: 'Active' }, { value: 'cancelled', label: 'Cancelled' }] },
        { name: 'expires_at', label: 'End date', type: 'date', required: true },
        { name: 'custom_max_companies', label: 'Custom company limit', type: 'number', hint: 'Only for this customer. Leave empty to use the plan\'s limit.' },
        { name: 'custom_max_branches', label: 'Custom branch limit', type: 'number', half: true },
        { name: 'custom_max_users', label: 'Custom user limit', type: 'number', half: true },
      ]} />
  }
  const unfinished = x && ['provisioning', 'failed'].includes(x.status)
  const usage = (label: string, used?: number, max?: number | null) => <div className="rounded-md border border-slate-200 p-3"><p className="text-xs text-slate-500">{label}</p><p className="font-semibold">{used ?? '–'} / {max ?? '∞'}</p></div>
  const message = act.error ?? error
  return (
    <Sheet open wide onClose={onClose} title={x?.name ?? '…'} description={x && `Shop ID ${x.shop_id}`}>
      <ErrorNote message={message ? readError(message).message : undefined} />
      {x && <>
        <div className="flex flex-wrap items-center gap-2">
          <StatusBadge status={x.status} />
          {unfinished && <Button variant="primary" disabled={act.isPending} onClick={() => act.mutate({ path: 'retry' })}>Retry setup</Button>}
          {x.status === 'active' && <Button variant="danger" disabled={act.isPending} onClick={() => confirm(`Suspend ${x.name}? Their staff will be locked out until you reactivate them.`) && act.mutate({ path: 'status', body: { status: 'suspended' } })}>Suspend</Button>}
          {['suspended', 'deactivated'].includes(x.status) && <Button disabled={act.isPending} onClick={() => act.mutate({ path: 'status', body: { status: 'active' } })}>Reactivate</Button>}
          {x.status === 'active' && !x.owner_activated && <Button disabled={act.isPending} onClick={() => act.mutate({ path: 'activation-link' })}>New owner link</Button>}
        </div>
        <section><h3 className="mb-2 font-semibold">Usage</h3><div className="grid grid-cols-3 gap-3">
          {usage('Companies', x.usage?.companies, x.limits?.companies)}{usage('Branches', x.usage?.branches, x.limits?.branches)}{usage('Users', x.usage?.users, x.limits?.users)}
        </div></section>
        <section><div className="mb-2 flex items-center justify-between"><h3 className="font-semibold">Subscription</h3><span className="flex gap-1"><Remind tenant={x} /><Button variant="ghost" onClick={() => setEditing(true)}>Edit</Button><Button variant="primary" onClick={() => setPaying(true)}>Record payment</Button></span></div>
          {x.subscription && <p className="flex flex-wrap items-center gap-2 text-sm"><StateBadge of={x.subscription} /> {x.subscription.plan} · {x.subscription.billing_cycle} · {x.subscription.days_left < 0 ? 'ended' : 'ends'} {date(x.subscription.ends_on)} ({daysText(x.subscription.days_left)})</p>}</section>
        <section><h3 className="mb-2 font-semibold">Payments</h3><CustomerPayments tenantId={id} /></section>
        <section><h3 className="mb-2 font-semibold">Setup log</h3><ul className="space-y-1 text-sm">
          {x.provisioning_logs?.map((l, i) => <li key={i}><Badge tone={l.status === 'completed' ? 'green' : 'red'}>{l.status}</Badge> {l.operation.replaceAll('_', ' ')}{l.error_message && <p className="mt-1 text-xs break-words text-red-600">{l.error_message}</p>}</li>)}</ul></section>
      </>}
    </Sheet>
  )
}
