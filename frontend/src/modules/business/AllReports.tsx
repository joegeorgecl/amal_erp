import { ArrowDownWideNarrow, ArrowLeft, BadgePercent, Boxes, ChartLine, FileChartColumn, Files, Gauge, LayoutGrid, NotebookText, Percent, Receipt, Search, ShoppingCart, TrendingUp, Wallet, type LucideIcon } from 'lucide-react'
import { useState } from 'react'
import { Link, useLocation } from 'react-router'
import type { NavItem } from '../../components/Shell'
import { Input, PageHeader } from '../../components/ui'
import { useI18n } from '../../lib/i18n'

/** One card: address, name, and what it answers. The same page can have several cards, each opening another view of it. */
type Card = [to: string, name: string, about: string]
type Group = { key: string; label: string; icon: LucideIcon; about: string; cards: Card[] }
const groups: Group[] = [
  { key: 'financial', label: 'Financial Statements', icon: FileChartColumn, about: 'Profit, what the business owns and owes, and how the day went', cards: [
    ['/reports/profit-loss', 'Profit and Loss', 'What you earned and what it cost'],
    ['/reports/balance-sheet', 'Balance Sheet', 'What the business owns and owes on one day'],
    ['/reports/trial-balance', 'Trial Balance', 'All accounts with their debit and credit'],
    ['/reports/day-summary', 'Day Summary', 'Sales, purchases, expenses and money of one day'],
  ] },
  { key: 'ledgers', label: 'Ledgers & Registers', icon: NotebookText, about: 'Every movement, account by account and day by day', cards: [
    ['/reports/ledger?kind=account', 'General Ledger', 'Every movement of one account'],
    ['/reports/ledger?kind=customer', 'Customer Statement', 'Every invoice and payment of one customer'],
    ['/reports/ledger?kind=vendor', 'Vendor Statement', 'Every invoice and payment of one vendor'],
    ['/reports/day-book', 'Day Book', 'Every entry in the books, day by day'],
    ['/reports/cash-book', 'Cash and Bank Book', 'Every movement of one cash or bank account'],
    ['/reports/receipts-payments?by=account', 'Receipts and Payments', 'Money in and out of every cash and bank account'],
    ['/reports/receipts-payments?by=reason', 'Money by Purpose', 'What the money that came in and went out was for'],
  ] },
  { key: 'balances', label: 'Receivables & Payables', icon: Wallet, about: 'Who owes you, whom you owe, and how late it is', cards: [
    ['/reports/receivable', 'Who Owes You', 'Unpaid invoices of customers, and how late they are'],
    ['/reports/payable', 'Whom You Owe', 'Unpaid invoices of vendors, and how late they are'],
    ['/reports/balance-confirmation?kind=customer', 'Customer Balance Letter', 'A letter that asks a customer to confirm the balance'],
    ['/reports/balance-confirmation?kind=vendor', 'Vendor Balance Letter', 'A letter that asks a vendor to confirm the balance'],
  ] },
  { key: 'sales', label: 'Sales Reports', icon: TrendingUp, about: 'What you sold, to whom, and the profit on it', cards: [
    ['/reports/sales?by=day', 'Daily Sales', 'Sales, returns and profit of every day'],
    ['/reports/sales?by=product', 'Sales by Product', 'What each product brought in'],
    ['/reports/sales?by=category', 'Sales by Category', 'What each category brought in'],
    ['/reports/sales?by=customer', 'Sales by Customer', 'Who buys the most from you'],
    ['/reports/sales?by=user', 'Sales by Cashier or Seller', 'How much each person sold'],
    ['/reports/sales?by=branch', 'Sales by Branch', 'Your branches next to each other'],
    ['/reports/bill-profit', 'Profit per Bill', 'What you earned on every bill'],
    ['/reports/offers?type=quotation', 'Quotations to Sales', 'Which quotations became a sale'],
    ['/reports/offers?type=proforma', 'Proforma Invoices to Sales', 'Which proforma invoices became a sale'],
    ['/reports/offers?type=order', 'Sales Orders to Sales', 'Which sales orders became a sale'],
    ['/reports/not-invoiced?kind=customer', 'Deliveries Without Invoice', 'Goods you delivered and did not invoice yet'],
  ] },
  { key: 'purchases', label: 'Purchase Reports', icon: ShoppingCart, about: 'What you bought, and what is still to come', cards: [
    ['/reports/purchases?by=vendor', 'Purchases by Vendor', 'How much you bought from each vendor'],
    ['/reports/purchases?by=day', 'Daily Purchases', 'What you bought every day, less what you sent back'],
    ['/reports/purchases?by=product', 'Purchases by Product', 'How much of each product you bought'],
    ['/reports/purchases?by=category', 'Purchases by Category', 'How much you bought in each category'],
    ['/reports/purchases?by=branch', 'Purchases by Branch', 'How much each branch bought'],
    ['/reports/awaited', 'Orders Not Received', 'Goods you ordered from vendors that have not arrived yet'],
    ['/reports/not-invoiced?kind=vendor', 'Goods Received Without Invoice', 'Goods that arrived and still have no vendor invoice'],
  ] },
  { key: 'stock', label: 'Inventory Reports', icon: Boxes, about: 'What is on the shelf, what moved, and what was lost', cards: [
    ['/stock', 'Stock Now', 'What is on the shelf now, and what it is worth'],
    ['/reports/stock-movement', 'Stock Movement', 'What came in, what went out and what is left'],
    ['/reports/reorder', 'Items to Reorder', 'Products that reached their reorder level'],
    ['/reports/transfers', 'Stock Transfers', 'What was sent from one branch to another, and what arrived'],
    ['/reports/transfers?status=sent', 'Transfers on the Way', 'Goods that were sent and not received yet'],
    ['/reports/damage?type=damage', 'Damaged or Lost Goods', 'What was damaged or lost, and what it cost'],
    ['/reports/damage?type=count', 'Stock Count Differences', 'What was found too much or too little at a count'],
    ['/reports/damage?type=opening', 'Opening Stock', 'The stock that was entered at the start'],
    ['/expiry', 'Expiry Dates', 'Goods that expire soon or have expired'],
    ['/serials', 'Serial Numbers', 'Where every numbered piece is'],
  ] },
  { key: 'tax', label: 'Tax Reports', icon: Percent, about: 'The figures for your VAT return, and every document behind them', cards: [
    ['/reports/vat', 'VAT Report', 'The figures for your VAT return'],
    ['/reports/vat-details?side=output', 'VAT on Sales', 'Every sale and return with its tax'],
    ['/reports/vat-details?side=output&type=B2B', 'VAT on Sales to Businesses', 'Sales and returns of business customers'],
    ['/reports/vat-details?side=output&type=B2C', 'VAT on Private Sales', 'Sales and returns of private customers'],
    ['/reports/vat-details?side=input', 'VAT on Purchases and Expenses', 'The tax you paid to vendors'],
  ] },
  { key: 'expenses', label: 'Expense Reports', icon: Receipt, about: 'What you spent, and on what', cards: [
    ['/reports/expenses?by=category', 'Expenses by Category', 'Rent, salaries, electricity and so on'],
    ['/reports/expenses?by=day', 'Daily Expenses', 'What you spent every day'],
    ['/reports/expenses?by=payee', 'Expenses by Payee', 'Whom you paid'],
    ['/reports/expenses?by=branch', 'Expenses by Branch', 'What each branch spent'],
    ['/reports/expenses?by=each', 'Every Expense', 'All expenses one by one'],
  ] },
  { key: 'analysis', label: 'Analytical Reports', icon: ChartLine, about: 'What goes well, and what ties up your money', cards: [
    ['/reports/fast-slow?show=fast', 'Fast Selling Items', 'What sells quickly, and how long the stock lasts'],
    ['/reports/fast-slow?show=slow', 'Slow Selling Items', 'What stays on the shelf and ties up money'],
    ['/reports/purchases-sales', 'Purchases and Sales', 'What you sold and what you bought in every month, before tax'],
    ['/reports/bill-profit?order=lowest', 'Bills with the Lowest Profit', 'Bills that earned little or lost money'],
  ] },
  { key: 'lists', label: 'Master Lists', icon: Files, about: 'Your customers, vendors and products, to print or open in Excel', cards: [
    ['/reports/lists?kind=customer', 'Customer List', 'All customers with their details and balance'],
    ['/reports/lists?kind=vendor', 'Vendor List', 'All vendors with their details and balance'],
    ['/reports/lists?kind=product', 'Product List', 'All products with price and stock'],
  ] },
]
const special: Record<string, LucideIcon> = { '/reports/fast-slow?show=slow': ArrowDownWideNarrow, '/reports/fast-slow?show=fast': Gauge, '/reports/vat-details?side=input': BadgePercent }
const colours = ['bg-blue-600', 'bg-indigo-600', 'bg-emerald-600', 'bg-amber-600', 'bg-sky-700', 'bg-rose-600', 'bg-teal-600']
const pathOf = (address: string) => address.split('?')[0]
const home = (key: string) => `/report-groups/${key}`

/** The group of an open report: the card with the same view, or else the first card of the same page. */
function groupOf(address: string) {
  const [path, query] = address.split('?')
  if (!path.startsWith('/reports/')) return undefined
  const open = new URLSearchParams(query)
  const same = (to: string) => pathOf(to) === path && [...new URLSearchParams(to.split('?')[1])].every(([k, v]) => open.get(k) === v)
  const exact = (g: Group) => g.cards.some(([to]) => to.includes('?') && same(to))
  return groups.find(exact) ?? groups.find((g) => g.cards.some(([to]) => pathOf(to) === path))
}

/** What the sidebar lists: one line for all reports and one for each group. */
export const reportMenu: (NavItem & { group?: string })[] = [
  { to: '/reports', label: 'All Reports', icon: LayoutGrid },
  ...groups.map((g) => ({ to: home(g.key), label: g.label, icon: g.icon, group: g.key, covers: (address: string) => groupOf(address)?.key === g.key })),
]

/** Above an open report: back to the cards of its group. */
export function BackToGroup() {
  const { t } = useI18n()
  const at = useLocation()
  const group = groupOf(at.pathname + at.search)
  return group && <Link to={home(group.key)} className="mb-3 inline-flex items-center gap-1.5 text-sm font-medium text-brand hover:underline"><ArrowLeft size={15} className="rtl:rotate-180" /> {t(group.label)}</Link>
}

function Cards({ cards, pages }: { cards: Card[]; pages: NavItem[] }) {
  const { t } = useI18n()
  return (
    <ul className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      {cards.map(([to, name, about], i) => {
        const Icon = special[to] ?? pages.find((p) => p.to === pathOf(to))!.icon
        return (
          <li key={to}>
            <Link to={to} className="flex h-full items-start gap-4 rounded-xl border border-slate-200 p-5 transition hover:border-brand hover:shadow-md focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:outline-none">
              <span className={`grid size-11 shrink-0 place-items-center rounded-lg text-white ${colours[i % colours.length]}`}><Icon size={21} /></span>
              <span className="min-w-0"><span className="block font-semibold">{t(name)}</span><span className="mt-1 block text-sm text-slate-500">{t(about)}</span></span>
            </Link>
          </li>
        )
      })}
    </ul>
  )
}

/** Without `group` every report on one page with a search box, otherwise the cards of one group. */
export function AllReports({ pages, group }: { pages: NavItem[]; group?: string }) {
  const { t } = useI18n()
  const [query, setQuery] = useState('')
  const allowed = (g: Group) => g.cards.filter(([to]) => pages.some((p) => p.to === pathOf(to)))
  const one = groups.find((g) => g.key === group)
  if (one) return <><PageHeader title={one.label} subtitle={one.about} /><Cards cards={allowed(one)} pages={pages} /></>
  const words = query.trim().toLowerCase().split(/\s+/).filter(Boolean)
  const found = groups.map((g) => ({ ...g, cards: allowed(g).filter(([, name, about]) => {
    const text = [g.label, name, about].flatMap((s) => [s, t(s)]).join(' ').toLowerCase()
    return words.every((w) => text.includes(w))
  }) })).filter((g) => g.cards.length)
  return (
    <>
      <PageHeader title="All Reports" subtitle="Every report in one place" />
      <div className="relative mb-6 max-w-md">
        <Search size={16} className="pointer-events-none absolute start-3 top-3 text-slate-400" />
        <Input type="search" autoFocus aria-label={t('Search reports')} placeholder={t('Search reports')} className="ps-9!" value={query} onChange={(e) => setQuery(e.target.value)} />
      </div>
      <div className="space-y-8">
        {found.map((g) => <section key={g.key}><h2 className="mb-3 text-lg font-semibold">{t(g.label)}</h2><Cards cards={g.cards} pages={pages} /></section>)}
        {!found.length && <p className="py-10 text-center text-sm text-slate-500">{t('No matches')}</p>}
      </div>
    </>
  )
}
