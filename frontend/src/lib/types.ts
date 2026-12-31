export type Paginated<T> = { data: T[]; current_page: number; last_page: number; total: number }

/** How a subscription stands today. "grace": it has ended, but the customer may still work until `works_until`. */
export type Standing = { state: 'trial' | 'active' | 'grace' | 'expired' | 'cancelled'; usable: boolean; ends_on: string; works_until: string; days_left: number; remind: boolean }
/** Who sells this software. */
export type Seller = { business_name: string | null; address: string | null; phone: string | null; email: string | null; vat_number: string | null; payment_instructions: string | null }
export type SubscriptionPayment = { id: number; number: string; plan: string; billing_cycle: string; amount: string; currency: string; method: string; reference: string | null; paid_on: string; period_from: string; period_to: string; cancelled: boolean }

export type Me = {
  id: number
  business: string
  name: string
  username: string
  email: string | null
  is_owner: boolean
  permissions: string[]
  tenant_wide_permissions: string[]
  subscription: Partial<Standing> & { plan: string | null; status: string | null; expires_at: string | null; usable: boolean; limits: { companies: number | null; branches: number | null; users: number | null } | null }
}

export type Company = {
  id: number
  name: string
  name_ar: string | null
  currency: string
  is_active: boolean
  can_manage: boolean
  permissions: string[]
  registration_number?: string | null
  vat_number?: string | null
  country_code?: string
  financial_year_start_month?: number
  address?: string | null
  city?: string | null
  phone?: string | null
  email?: string | null
  sales_terms?: string | null
  round_to?: string
  round_mode?: string
  bank_name?: string | null
  bank_account_name?: string | null
  bank_account_number?: string | null
  bank_iban?: string | null
  bank_swift?: string | null
  branches_count?: number
}

export type Branch = {
  id: number
  company_id: number
  company: { id: number; name: string }
  code: string
  name: string
  name_ar: string | null
  address: string | null
  city: string | null
  phone: string | null
  receipt_header: string | null
  receipt_footer: string | null
  receipt_width: number
  document_paper: 'a4' | 'a5' | 'dot' | 'dot-half'
  is_active: boolean
  can_manage: boolean
}

export type Assignment = {
  role_id: number
  role?: string
  company_id: number | null
  company?: string | null
  branch_id: number | null
  branch?: string | null
}

export type Employee = {
  id: number
  name: string
  username: string
  email: string | null
  phone: string | null
  employee_code: string
  is_owner: boolean
  is_active: boolean
  activated: boolean
  can_manage: boolean
  last_login_at: string | null
  assignments: Assignment[]
}

export type Role = {
  id: number
  name: string
  description: string | null
  company_id: number | null
  company: string | null
  permissions: string[]
  employee_count: number
  can_manage: boolean
}

export type Plan = {
  id: number
  name: string
  monthly_price: string
  annual_price: string
  currency: string
  trial_days: number
  max_companies: number | null
  max_branches: number | null
  max_users: number | null
  is_active: boolean
}

export type Tenant = {
  id: string
  shop_id: number
  name: string
  status: string
  contact_name: string
  contact_email: string
  contact_phone: string | null
  created_at: string
  subscription: (Standing & { plan_id: number; plan: string; billing_cycle: string; status: string; expires_at: string }) | null
  provisioning_logs?: { operation: string; status: string; error_message: string | null; created_at: string }[]
  usage?: { companies: number; branches: number; users: number } | null
  limits?: { companies: number | null; branches: number | null; users: number | null }
  owner_activated?: boolean
}

/** Fields shared by all master records. */
export type Master = { id: number; company_id: number; name: string; name_ar: string | null; is_active: boolean }
export type TaxGroup = Master & { rate: number; category: string; exemption_reason: string | null }
export type Unit = Master & { code: string; unit_group_id: number; factor: number | null; allows_decimals: boolean }
export type Category = Master & { parent_id: number | null; tax_group_id: number | null }
export type Party = Master & {
  code: string
  type?: string
  mobile: string | null
  vat_number: string | null
  city: string | null
  credit_limit?: string | null
  is_walk_in?: boolean
}
export type ProductUnit = {
  id: number
  unit_id: number
  is_base: boolean
  factor: number
  selling_price: string
  wholesale_price: string | null
  min_price: string | null
  barcode: string | null
  unit: { id: number; name: string; code: string }
}
export type Product = Master & {
  photo: string | null
  sku: string
  type: string
  cost_price?: string
  price_includes_tax: boolean
  family_id: number | null
  category_id: number
  category: { id: number; name: string }
  brand: { id: number; name: string } | null
  reorder_level: string | null
  max_stock: string | null
  tracks_expiry: boolean
  tax_group: { id: number; name: string; rate: number }
  units: ProductUnit[]
}
export type Account = Master & { code: string; type: string; parent_id: number | null; is_group: boolean; system_key: string | null; balance: string }
