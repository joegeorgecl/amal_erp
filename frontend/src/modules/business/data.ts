import { useQuery } from '@tanstack/react-query'
import { createContext, useContext } from 'react'
import { api } from '../../lib/api'
import { kept } from '../../lib/offline'
import type { Branch, Company, Me, Paginated, Role } from '../../lib/types'

export const MeContext = createContext<Me>(null!)
export const useMe = () => {
  const me = useContext(MeContext)
  return { me, can: (p: string) => me.permissions.includes(p), canTenantWide: (p: string) => me.tenant_wide_permissions.includes(p) }
}

/** The company the user is working in. All master data on screen belongs to it. */
export const CompanyContext = createContext<Company>(null!)
export const useCompany = () => {
  const company = useContext(CompanyContext)
  return { company, canHere: (p: string) => company.permissions.includes(p) }
}

const list = <T,>(path: string) => () => api.get<{ data: T[] }>(path, { timeout: 15_000 }).then((r) => r.data.data)
export const useCompanies = () => useQuery({ queryKey: ['companies'], queryFn: () => kept('companies', list<Company>('companies')) })
export const useBranches = () => useQuery({ queryKey: ['branches'], queryFn: list<Branch>('branches') })
export const useRoles = () => useQuery({ queryKey: ['roles'], queryFn: list<Role>('roles') })

/** A complete list of the current company's records, for drop-downs. */
export function useAll<T>(path: string) {
  const { company } = useCompany()
  return useQuery({
    queryKey: ['master', company.id, path, 'all'],
    queryFn: () => api.get<Paginated<T>>(path, { params: { company_id: company.id, all: 1 } }).then((r) => r.data.data),
  })
}
