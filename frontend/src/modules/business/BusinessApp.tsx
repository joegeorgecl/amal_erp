import { useQuery } from '@tanstack/react-query'
import { CreditCard, WifiOff, Inbox, ScanBarcode, ArrowLeftRight, BadgePercent, CalendarClock, BellRing, CalendarDays, Coins, Gauge, History, ShoppingCart, TriangleAlert, Banknote, BarChart3, CircleDollarSign, HandCoins, Landmark, NotebookPen, Percent, PieChart, Receipt as ReceiptIcon, TrendingUp, UserRoundMinus, UserRoundPlus, Wallet, BookOpen, Box, Building, Calculator, ClipboardList, Clock, Barcode, Contact, Database, FileMinus, FileQuestion, Hash, LayoutDashboard, MonitorSmartphone, Package, PackageCheck, PackageX, FileText, ReceiptText, Ruler, Scale, ScrollText, Settings, ShieldCheck, ShoppingBag, SlidersHorizontal, Store, Tag, Tags, Truck, Undo2, Users, Shirt, LockKeyhole, TicketPercent, ShoppingBasket } from 'lucide-react'
import { useState, type ReactElement } from 'react'
import { Navigate, Route, Routes } from 'react-router'
import { Shell, type NavItem } from '../../components/Shell'
import { Button, ErrorNote, Select } from '../../components/ui'
import { api, readError, session } from '../../lib/api'
import { useI18n } from '../../lib/i18n'
import { kept } from '../../lib/offline'
import type { Company, Me } from '../../lib/types'
import { Accounts } from './Accounts'
import { MonthClosing } from './MonthClosing'
import { AllReports, BackToGroup, reportMenu } from './AllReports'
import { AuditLog } from './AuditLog'
import { Branches } from './Branches'
import { Companies, CompanyProfile } from './Companies'
import { CompanyContext, MeContext, useCompanies, useMe } from './data'
import { Dashboard } from './Dashboard'
import { DocumentNumbers } from './DocumentNumbers'
import { Employees } from './Employees'
import { ExpensePage, Expenses, NewExpense } from './Expenses'
import { CashBank, Journal, JournalPage, NewJournalEntry } from './Journal'
import { Customers, Vendors } from './masters/Parties'
import { Labels } from './masters/Labels'
import { Products } from './masters/Products'
import { VariantForm, VariantPage, Variants } from './masters/Variants'
import { Brands, Categories, TaxGroups, UnitGroups, Units } from './masters/Simple'
import { AdjustmentPage, Adjustments, NewAdjustment, NewTransfer, TransferPage, Transfers } from './Inventory'
import { VendorNotePage } from './PriceNote'
import { GoodsReceiptPage, GoodsReceipts, NewPurchaseOrder, PurchaseOrderPage, PurchaseOrders } from './PurchaseOrders'
import { NewPurchase, PurchasePage, PurchaseReturns, Purchases } from './Purchases'
import { BalanceSheet, Ledger, OpenInvoices, ProfitLoss, SalesReport, TrialBalance, VatReport } from './Reports'
import { Roles } from './Roles'
import { ExpiryDates } from './Expiry'
import { SerialNumbers, SerialPage } from './SerialNumbers'
import { NewPurchaseRequest, PurchaseRequestPage, PurchaseRequests } from './PurchaseRequests'
import { NewStockRequest, StockRequestPage, StockRequests } from './StockRequests'
import { SalesReturns, Shifts, Stock } from './Sales'
import { Deliveries, DeliveryPage, SalesDocumentPage, SalesDocuments } from './SalesDocuments'
import { SalesFormPage } from './SalesForm'
import { SpecialPriceForm, SpecialPricePage, SpecialPrices } from './SpecialPrices'
import { StartFrom } from './StartFrom'
import { BalanceConfirmation, ExpenseReport, MasterLists, NotInvoiced, OfferResults, VatDetails } from './DocumentReports'
import { AwaitedOrders, DaySummary, MoneySummary, PurchasesAndSales, TransferReport } from './MoreReports'
import { BillProfit, CashBook, DamageReport, DayBook, FastSlow, PurchaseReport, Reorder, StockMovement } from './TradeReports'
import { ReturnPage, SalePage, SalesList } from './SalesInvoices'
import { NewVoucher, VoucherPage, Vouchers } from './Vouchers'
import { useSendBills } from '../pos/OfflineStatus'
import { PosApp } from '../pos/PosApp'
import { MyPlan, PlanBanner } from './MyPlan'
import { OfflineBills } from './OfflineBills'

/** Shown instead of the app, for example when the shop is suspended. Signing out lets the computer be used for another shop. */
function Blocked({ message }: { message: string }) {
  const { t } = useI18n()
  return <div className="mx-auto max-w-md space-y-4 p-8"><ErrorNote message={message} /><Button onClick={() => { session.clear(); window.location.assign('/') }}>{t('Sign out')}</Button></div>
}

export function BusinessApp() {
  useSendBills()
  const { data: me, error } = useQuery({ queryKey: ['me'], queryFn: () => kept('me', async () => (await api.get<Me>('user', { timeout: 15_000 })).data) })
  const { data: companies, error: companyError } = useCompanies()
  const failed = error ?? companyError
  if (failed) return <Blocked message={readError(failed).message} />
  if (!me || !companies) return null
  if (!companies.length) return <Blocked message="Your account has no access to any company. Ask your administrator." />
  return <MeContext value={me}><Workspace name={me.business} companies={companies} /></MeContext>
}

/** All a cashier needs. Somebody with nothing beyond this goes straight to the billing screen. */
const counter = ['sales.view_own', 'sales.create', 'sales.hold', 'sales.payment.create', 'sales.return', 'sales.discount.override', 'receipts.print', 'registers.operate', 'products.view', 'customers.view']

function Workspace({ name, companies }: { name: string; companies: Company[] }) {
  const { t } = useI18n()
  const { me, can } = useMe()
  const chosen = `company-${session.shop}`
  const [companyId, setCompanyId] = useState(() => Number(localStorage.getItem(chosen)))
  const company = companies.find((c) => c.id === companyId) ?? companies.find((c) => c.is_active) ?? companies[0]
  const choose = (id: number) => { localStorage.setItem(chosen, String(id)); setCompanyId(id) }
  const oneCompany = companies.length === 1 && me.subscription.limits?.companies === 1

  const canSell = can('sales.create') && can('sales.payment.create') && can('registers.operate')
  const counterOnly = canSell && me.permissions.every((p) => counter.includes(p))

  const here = (p: string) => company.permissions.includes(p)
  const reports = here('reports.company.view') || can('reports.branch.view')

  type Page = NavItem & { show: boolean; cards?: string; element: ReactElement; create?: ReactElement | false; detail?: ReactElement }
  // Hiding a page is only a convenience: the server checks every request again.
  const groups: { label: string; icon: NavItem['icon']; pages: Page[] }[] = [
    { label: 'Masters', icon: Database, pages: [
      { to: '/products', label: 'Products', icon: Box, show: can('products.view'), element: <Products /> },
      { to: '/variants', label: 'Sizes & Colours', icon: Shirt, show: can('products.view') && !counterOnly, element: <Variants />, create: can('products.manage') && <VariantForm />, detail: <VariantPage /> },
      { to: '/special-prices', label: 'Special Prices', icon: TicketPercent, show: can('products.view') && !counterOnly, element: <SpecialPrices />, create: here('products.manage') && <SpecialPriceForm />, detail: <SpecialPricePage /> },
      { to: '/barcode-labels', label: 'Barcode Labels', icon: Barcode, show: can('products.view') && !counterOnly, element: <Labels /> },
      { to: '/categories', label: 'Categories', icon: Tags, show: can('products.view'), element: <Categories /> },
      { to: '/brands', label: 'Brands', icon: Tag, show: can('products.view'), element: <Brands /> },
      { to: '/customers', label: 'Customers', icon: Contact, show: can('customers.view'), element: <Customers /> },
      { to: '/vendors', label: 'Vendors', icon: Truck, show: can('suppliers.view'), element: <Vendors /> },
      { to: '/units', label: 'Units', icon: Ruler, show: can('products.manage'), element: <Units /> },
      { to: '/unit-groups', label: 'Unit Groups', icon: Scale, show: can('products.manage'), element: <UnitGroups /> },
      { to: '/tax-groups', label: 'Tax Groups', icon: BadgePercent, show: can('products.manage') || can('settings.manage'), element: <TaxGroups /> },
    ] },
    { label: 'Sales', icon: ReceiptText, pages: [
      { to: '/quotations', label: 'Quotations', icon: FileQuestion, show: can('sales.view') || can('sales.quote'), element: <SalesDocuments type="quotation" key="quotation" />, create: can('sales.quote') && <SalesFormPage kind="quotation" />, detail: <SalesDocumentPage type="quotation" /> },
      { to: '/proformas', label: 'Proforma Invoices', icon: ReceiptIcon, show: can('sales.view') || can('sales.quote'), element: <SalesDocuments type="proforma" key="proforma" />, create: can('sales.quote') && <SalesFormPage kind="proforma" />, detail: <SalesDocumentPage type="proforma" /> },
      { to: '/sales-orders', label: 'Sales Orders', icon: ClipboardList, show: can('sales.view') || can('sales.quote') || can('sales.deliver'), element: <SalesDocuments type="order" key="order" />, create: can('sales.quote') && <SalesFormPage kind="order" />, detail: <SalesDocumentPage type="order" /> },
      { to: '/deliveries', label: 'Delivery Notes', icon: Truck, show: can('sales.view') || can('sales.quote') || can('sales.deliver'), element: <Deliveries />, create: can('sales.deliver') && <StartFrom kind="delivery" />, detail: <DeliveryPage /> },
      { to: '/sales-invoices', label: 'Sales Invoices', icon: FileText, show: can('sales.view') || can('sales.invoice'), element: <SalesList kind="invoice" />, create: can('sales.invoice') && <SalesFormPage kind="invoice" />, detail: <SalePage base="/sales-invoices" /> },
      { to: '/sales', label: 'POS Sales', icon: ReceiptText, show: can('sales.view') || can('sales.view_own'), element: <SalesList kind="till" />, detail: <SalePage base="/sales" /> },
      { to: '/sales-returns', label: 'Sales Returns', icon: Undo2, show: can('sales.view') || (can('sales.view_own') && can('sales.return')), element: <SalesReturns kind="return" key="return" />, create: can('sales.return') && <StartFrom kind="saleReturn" key="saleReturn" />, detail: <ReturnPage /> },
      { to: '/credit-notes', label: 'Credit Notes', icon: FileMinus, show: can('sales.view') || (can('sales.view_own') && can('sales.return') && can('sales.discount.override')), element: <SalesReturns kind="note" key="note" />, create: can('sales.return') && can('sales.discount.override') && <StartFrom kind="creditNote" key="creditNote" />, detail: <ReturnPage /> },
      { to: '/customer-payments', label: 'Customer Payments', icon: HandCoins, show: can('sales.receive_payment') || can('accounting.view'), element: <Vouchers kind="customer" key="customer" />, create: can('sales.receive_payment') && <NewVoucher kind="customer" key="customer" />, detail: <VoucherPage /> },
      { to: '/offline-bills', label: 'Offline Bills', icon: WifiOff, show: can('sales.view'), element: <OfflineBills /> },
      { to: '/shifts', label: 'Shifts', icon: Clock, show: can('sales.view'), element: <Shifts /> },
    ] },
    { label: 'Purchases', icon: ShoppingBag, pages: [
      { to: '/purchase-requests', label: 'Purchase Requests', icon: ShoppingBasket, show: can('purchases.request') || can('purchases.view') || can('purchases.approve'), element: <PurchaseRequests />, create: can('purchases.request') && <NewPurchaseRequest />, detail: <PurchaseRequestPage /> },
      { to: '/purchase-orders', label: 'Purchase Orders', icon: ClipboardList, show: can('purchases.view'), element: <PurchaseOrders />, create: can('purchases.manage') && <NewPurchaseOrder />, detail: <PurchaseOrderPage /> },
      { to: '/goods-receipts', label: 'Goods Received', icon: PackageCheck, show: can('purchases.view'), element: <GoodsReceipts />, create: can('purchases.manage') && <StartFrom kind="receipt" />, detail: <GoodsReceiptPage /> },
      { to: '/purchases', label: 'Purchase Invoices', icon: ReceiptText, show: can('purchases.view'), element: <Purchases />, create: can('purchases.manage') && <NewPurchase />, detail: <PurchasePage /> },
      { to: '/purchase-returns', label: 'Purchase Returns', icon: PackageX, show: can('purchases.view'), element: <PurchaseReturns kind="return" key="return" />, create: can('purchases.manage') && <StartFrom kind="purchaseReturn" key="purchaseReturn" />, detail: <VendorNotePage /> },
      { to: '/debit-notes', label: 'Debit Notes', icon: FileMinus, show: can('purchases.view'), element: <PurchaseReturns kind="note" key="note" />, create: can('purchases.manage') && <StartFrom kind="debitNote" key="debitNote" />, detail: <VendorNotePage /> },
      { to: '/vendor-payments', label: 'Vendor Payments', icon: Banknote, show: can('purchases.pay') || can('accounting.view'), element: <Vouchers kind="vendor" key="vendor" />, create: can('purchases.pay') && <NewVoucher kind="vendor" key="vendor" />, detail: <VoucherPage /> },
    ] },
    { label: 'Inventory', icon: Package, pages: [
      { to: '/stock', label: 'Stock', icon: ClipboardList, show: can('inventory.view'), element: <Stock /> },
      { to: '/expiry', label: 'Expiry Dates', icon: CalendarClock, show: can('inventory.view'), element: <ExpiryDates /> },
      { to: '/serials', label: 'Serial Numbers', icon: ScanBarcode, show: can('inventory.view'), element: <SerialNumbers />, detail: <SerialPage /> },
      { to: '/stock-requests', label: 'Stock Requests', icon: Inbox, show: can('inventory.view'), element: <StockRequests />, create: can('inventory.transfer') && <NewStockRequest />, detail: <StockRequestPage /> },
      { to: '/transfers', label: 'Transfers', icon: ArrowLeftRight, show: can('inventory.view'), element: <Transfers />, create: can('inventory.transfer') && <NewTransfer />, detail: <TransferPage /> },
      { to: '/adjustments', label: 'Adjustments', icon: SlidersHorizontal, show: can('inventory.view'), element: <Adjustments />, create: can('inventory.adjust') && <NewAdjustment />, detail: <AdjustmentPage /> },
    ] },
    { label: 'Accounting', icon: Calculator, pages: [
      { to: '/expenses', label: 'Expenses', icon: ReceiptIcon, show: can('expenses.view'), element: <Expenses />, create: can('expenses.manage') && <NewExpense />, detail: <ExpensePage /> },
      { to: '/cash-bank', label: 'Cash and Bank', icon: Landmark, show: here('accounting.view'), element: <CashBank /> },
      { to: '/vouchers', label: 'Other Receipts & Payments', icon: Wallet, show: can('accounting.journal.post') || can('accounting.view'), element: <Vouchers kind="account" key="account" />, create: can('accounting.journal.post') && <NewVoucher kind="account" key="account" />, detail: <VoucherPage /> },
      { to: '/journal', label: 'Journal Entries', icon: NotebookPen, show: here('accounting.view'), element: <Journal />, create: here('accounting.journal.post') && <NewJournalEntry />, detail: <JournalPage /> },
      { to: '/accounts', label: 'Chart of Accounts', icon: BookOpen, show: here('accounting.view'), element: <Accounts /> },
      { to: '/month-closing', label: 'Month Closing', icon: LockKeyhole, show: here('accounting.view'), element: <MonthClosing /> },
    ] },
    { label: 'Reports', icon: BarChart3, pages: [
      ...reportMenu.map(({ group, ...item }) => ({ ...item, show: reports, element: <></>, cards: group ?? 'all' })),
      { to: '/reports/sales', label: 'Sales Report', icon: TrendingUp, show: reports, hidden: true, element: <SalesReport /> },
      { to: '/reports/bill-profit', label: 'Profit per Bill', icon: Coins, show: reports, hidden: true, element: <BillProfit /> },
      { to: '/reports/purchases', label: 'Purchase Report', icon: ShoppingCart, show: reports, hidden: true, element: <PurchaseReport /> },
      { to: '/reports/awaited', label: 'Orders Not Received', icon: PackageX, show: reports, hidden: true, element: <AwaitedOrders /> },
      { to: '/reports/purchases-sales', label: 'Purchases and Sales', icon: Scale, show: reports, hidden: true, element: <PurchasesAndSales /> },
      { to: '/reports/offers', label: 'Quotations to Sales', icon: FileQuestion, show: reports, hidden: true, element: <OfferResults /> },
      { to: '/reports/not-invoiced', label: 'Not Invoiced Yet', icon: Truck, show: reports, hidden: true, element: <NotInvoiced /> },
      { to: '/reports/stock-movement', label: 'Stock Movement', icon: History, show: reports, hidden: true, element: <StockMovement /> },
      { to: '/reports/transfers', label: 'Stock Transfers', icon: ArrowLeftRight, show: reports, hidden: true, element: <TransferReport /> },
      { to: '/reports/reorder', label: 'Items to Reorder', icon: BellRing, show: reports, hidden: true, element: <Reorder /> },
      { to: '/reports/fast-slow', label: 'Fast and Slow Items', icon: Gauge, show: reports, hidden: true, element: <FastSlow /> },
      { to: '/reports/damage', label: 'Damage and Adjustments', icon: TriangleAlert, show: reports, hidden: true, element: <DamageReport /> },
      { to: '/reports/lists', label: 'Lists', icon: ClipboardList, show: reports, hidden: true, element: <MasterLists /> },
      { to: '/reports/day-summary', label: 'Day Summary', icon: CalendarDays, show: reports, hidden: true, element: <DaySummary /> },
      { to: '/reports/profit-loss', label: 'Profit and Loss', icon: CircleDollarSign, show: reports, hidden: true, element: <ProfitLoss /> },
      { to: '/reports/expenses', label: 'Expense Report', icon: ReceiptIcon, show: reports, hidden: true, element: <ExpenseReport /> },
      { to: '/reports/receivable', label: 'Who Owes You', icon: UserRoundPlus, show: reports, hidden: true, element: <OpenInvoices kind="customer" key="customer" /> },
      { to: '/reports/payable', label: 'Whom You Owe', icon: UserRoundMinus, show: reports, hidden: true, element: <OpenInvoices kind="vendor" key="vendor" /> },
      { to: '/reports/ledger', label: 'Account Statement', icon: ScrollText, show: reports, hidden: true, element: <Ledger /> },
      { to: '/reports/balance-confirmation', label: 'Balance Confirmation', icon: FileText, show: reports, hidden: true, element: <BalanceConfirmation /> },
      { to: '/reports/receipts-payments', label: 'Receipts and Payments', icon: Wallet, show: reports, hidden: true, element: <MoneySummary /> },
      { to: '/reports/cash-book', label: 'Cash and Bank Book', icon: Landmark, show: reports, hidden: true, element: <CashBook /> },
      { to: '/reports/day-book', label: 'Day Book', icon: CalendarDays, show: reports, hidden: true, element: <DayBook /> },
      { to: '/reports/vat', label: 'VAT Report', icon: Percent, show: reports, hidden: true, element: <VatReport /> },
      { to: '/reports/vat-details', label: 'VAT Details', icon: Percent, show: reports, hidden: true, element: <VatDetails /> },
      { to: '/reports/balance-sheet', label: 'Balance Sheet', icon: PieChart, show: reports, hidden: true, element: <BalanceSheet /> },
      { to: '/reports/trial-balance', label: 'Trial Balance', icon: Scale, show: reports, hidden: true, element: <TrialBalance /> },
    ] },
    { label: 'Settings', icon: Settings, pages: [
      oneCompany
        ? { to: '/company', label: 'Company Profile', icon: Building, show: can('companies.view'), element: <CompanyProfile /> }
        : { to: '/companies', label: 'Companies', icon: Building, show: can('companies.view'), element: <Companies /> },
      { to: '/branches', label: 'Branches', icon: Store, show: can('branches.view'), element: <Branches /> },
      { to: '/document-numbers', label: 'Document Numbers', icon: Hash, show: can('branches.manage'), element: <DocumentNumbers /> },
      { to: '/employees', label: 'Employees', icon: Users, show: can('employees.view'), element: <Employees /> },
      { to: '/roles', label: 'Roles & Permissions', icon: ShieldCheck, show: can('roles.view'), element: <Roles /> },
      { to: '/audit', label: 'Audit Log', icon: ScrollText, show: can('audit.view'), element: <AuditLog /> },
      { to: '/my-plan', label: 'My Plan', icon: CreditCard, show: me.is_owner, element: <MyPlan /> },
    ] },
  ]
  const visible = groups.filter((g) => !counterOnly || g.label === 'Sales').map((g) => ({ ...g, children: g.pages.filter((p) => p.show) })).filter((g) => g.children.length)
  const selector = companies.length > 1 && (
    <Select aria-label={t('Company')} className="!h-9 !w-56" value={company.id} onChange={(e) => choose(Number(e.target.value))}>
      {companies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
    </Select>
  )
  return (
    <CompanyContext value={company}>
      {/* The key resets page state, such as open forms, when the user switches company. */}
      <Routes key={company.id}>
        {canSell && <Route path="/pos" element={<PosApp home={counterOnly ? '/sales' : '/'} />} />}
        <Route element={<Shell title={name} userName={me.name} logoutPath="logout" banner={<PlanBanner />} tools={selector} creates={[...visible.filter((g) => g.label !== 'Masters'), ...visible.filter((g) => g.label === 'Masters')].flatMap((g) => g.children).filter((p) => p.create)} nav={[...(counterOnly ? [] : [{ to: '/', label: 'Dashboard', icon: LayoutDashboard }]), ...(canSell ? [{ to: '/pos', label: 'POS', icon: MonitorSmartphone }] : []), ...visible]} />}>
          <Route index element={counterOnly ? <Navigate to="/pos" replace /> : <Dashboard />} />
          {visible.flatMap((g) => g.children).flatMap((p) => [
            <Route key={p.to} path={p.to} element={p.cards ? <AllReports key={p.cards} group={p.cards} pages={visible.flatMap((g) => g.children)} /> : p.hidden ? <><BackToGroup />{p.element}</> : p.element} />,
            p.create && <Route key={`${p.to}/new`} path={`${p.to}/new`} element={p.create} />,
            p.detail && <Route key={`${p.to}/:id`} path={`${p.to}/:id`} element={p.detail} />,
          ])}
          <Route path="*" element={<Navigate to="/" replace />} />
        </Route>
      </Routes>
    </CompanyContext>
  )
}
