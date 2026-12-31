/** Only on invoices, not on receipts of the till. */
export type BankDetails = { bank_name?: string | null; bank_account_name?: string | null; bank_account_number?: string | null; bank_iban?: string | null; bank_swift?: string | null }
export type PosUnit = { id: number; name: string; name_ar: string | null; factor: number; decimals: boolean; price: string; wholesale_price: string | null; min_price: string | null; special_price: string | null; barcode: string | null }
export type PosProduct = { id: number; sku: string; name: string; name_ar: string | null; category_id: number; family_id: number | null; variant: string[] | null; photo?: string | null; includes_tax: boolean; tracks_serials: boolean; tax_rate: string; exemption_reason: string | null; stock: number | null; units: PosUnit[] }
export type PosCustomer = { id: number; name: string; name_ar: string | null; price_level: string; credit_limit: string | null; code?: string; mobile?: string | null } & Partial<Pick<SaleDetail['customer'], 'vat_number' | 'type' | 'is_walk_in' | 'building_number' | 'street' | 'district' | 'city' | 'postal_code'>>
export type PosFamily = { id: number; name: string; name_ar: string | null; options: { name: string; values: string[] }[] }
export type Catalog = { company: SaleDetail['company']; branch: SaleDetail['branch']; cashier: string; families: PosFamily[]; categories: { id: number; parent_id: number | null; name: string; name_ar: string | null }[]; walk_in: PosCustomer; products: PosProduct[] }
export type Shift = {
  id: number
  opened_at: string
  opening_cash: string
  branch: { id: number; code: string; name: string; name_ar: string | null }
  company: { id: number; name: string; currency: string }
  can: { discount: boolean; hold: boolean; print: boolean; customers: boolean; below_minimum: boolean }
}
export type ClosedShift = { expected_cash: string; counted_cash: string }
export type Method = 'cash' | 'card' | 'bank' | 'credit'
export const methodNames: Record<Method, string> = { cash: 'Cash', card: 'Card', bank: 'Bank transfer', credit: 'Credit' }

export type SaleDetail = {
  id: number
  number: string
  /** Printed on the receipt of a sale that was made without internet and got another number here. */
  offline_number: string | null
  sold_at: string
  discount: string
  net: string
  tax: string
  rounding: string
  total: string
  tendered: string
  change: string
  due: string
  due_date: string | null
  reference: string | null
  note: string | null
  terms: string | null
  is_invoice: boolean
  document_number: string | null
  delivery_number: string | null
  company: { name: string; name_ar: string | null; vat_number: string | null; registration_number: string | null; currency: string; country_code: string; round_to: string; round_mode: string } & BankDetails
  branch: { name: string; name_ar: string | null; address: string | null; city: string | null; phone: string | null; receipt_header: string | null; receipt_footer: string | null; receipt_width: number }
  cashier: string
  salesperson: string
  customer: { name: string; name_ar: string | null; vat_number: string | null; type: string; is_walk_in: boolean; mobile: string | null; building_number: string | null; street: string | null; district: string | null; city: string | null; postal_code: string | null }
  lines: { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; unit_price: string; discount: string; price_includes_tax: boolean; tax_rate: number; exemption_reason: string | null; net: string; tax: string; total: string; returned: string; credited: string; factor: number; serials: string[]; serials_out: string[] }[]
  payments: { method: Method; amount: string }[]
  received: { id: number; method: Method; amount: string; paid_on: string | null; reference: string | null }[]
  returns: { id: number; kind: 'return' | 'note'; number: string; returned_at: string; total: string; reason: string }[]
  can_return: boolean
  can_credit: boolean
  can_print: boolean
  can_receive: boolean
}

/** Goods taken back, with the sale they belong to. */
export type ReturnDetail = {
  id: number
  kind: 'return' | 'note'
  number: string
  returned_at: string
  reason: string
  net: string
  tax: string
  rounding: string
  total: string
  user: string
  sale: SaleDetail
  lines: { id: number; name: string; name_ar: string | null; unit_name: string; quantity: string; unit_price: string; tax_rate: number; exemption_reason: string | null; net: string; tax: string; total: string; serials: string[] }[]
  refunds: { method: Method; amount: string }[]
}
