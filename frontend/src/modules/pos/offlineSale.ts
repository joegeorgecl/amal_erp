import type { OfflineBill } from '../../lib/offline'
import { scale, unscale, type Totals } from './cart'
import type { Catalog, Method, PosCustomer, PosProduct, PosUnit, SaleDetail } from './types'

type Row = { product: PosProduct; unit: PosUnit; line: { quantity: string } }

/** The receipt of a bill that the server does not know yet. Its figures are the ones the server will calculate. */
export function offlineSale(bill: OfflineBill, catalog: Catalog, customer: PosCustomer, rows: Row[], prices: string[], totals: Totals, rounding: bigint, places: number): SaleDetail {
  const money = (v: bigint) => unscale(v, places)
  const paid = bill.payload.payments as { method: Method; amount: string }[]
  const sum = (cash: boolean) => paid.filter((p) => (p.method === 'cash') === cash).reduce((s, p) => s + scale(p.amount, places), 0n)
  const cash = totals.total - sum(false)
  return {
    id: 0, number: bill.number, offline_number: null, sold_at: new Date(bill.sold_at).toISOString(), discount: money(totals.discount), net: money(totals.net), tax: money(totals.tax), rounding: money(rounding), total: money(totals.total),
    tendered: money(sum(true)), change: money(sum(true) - cash), due: '0', due_date: null, reference: null, note: null, terms: null, is_invoice: false, document_number: null, delivery_number: null,
    company: catalog.company, branch: catalog.branch, cashier: catalog.cashier, salesperson: catalog.cashier,
    customer: { building_number: null, street: null, district: null, city: null, postal_code: null, ...customer, vat_number: customer.vat_number ?? null, type: customer.type ?? 'B2C', is_walk_in: customer.is_walk_in ?? false, mobile: customer.mobile ?? null },
    lines: rows.map(({ product, unit, line }, i) => {
      const l = totals.lines[i]
      return {
        id: i, name: product.name, name_ar: product.name_ar, unit_name: unit.name, quantity: line.quantity, unit_price: prices[i], discount: money(l.discount), price_includes_tax: product.includes_tax, tax_rate: Number(product.tax_rate),
        exemption_reason: product.exemption_reason, net: money(l.net), tax: money(l.tax), total: money(l.total), returned: '0', credited: '0', factor: unit.factor, serials: [], serials_out: [],
      }
    }),
    payments: [...(cash > 0n ? [{ method: 'cash' as const, amount: money(cash) }] : []), ...paid.filter((p) => p.method !== 'cash')],
    received: [], returns: [], can_return: false, can_credit: false, can_print: true, can_receive: false,
  }
}
