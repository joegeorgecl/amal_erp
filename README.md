# POS ERP

Multi-tenant POS and ERP: Laravel 12 API (`backend`), React + TypeScript app (`frontend`), PostgreSQL 17 with one database per customer.

## Run locally (Windows)

Double-click `start.cmd`, then open:

- Super Admin: http://localhost:5173/admin (sign-in details: `DEV_ADMIN_*` in `backend/.env`)
- Shops: http://localhost:5173, with the Shop ID that Super Admin shows, a username and a password

`stop.cmd` stops the database. Requires PHP 8.2+, Composer and Node. PostgreSQL runs from `tools/postgres`; data is in `pgdata`.

In Git Bash, run `. tools/env.sh` before any `php`, `composer` or `npm` command. It enables the PostgreSQL extensions for this project only.

## Tests

    . tools/env.sh && bash tools/db-start.sh && cd backend && php artisan test

Faster, in three groups side by side: `cd backend && bash tests/parallel.sh`

They create and drop real tenant databases (`pos_test_tenant_*`, side by side `pos_test1_tenant_*` and so on) and only run against `pos_central_test` or `pos_central_<n>_test`.

## How access works

- All shops use one address. The **Shop ID** (`tenants.shop_id`, sent as `X-Shop-Id`) decides the tenant. `ResolveTenant` runs before sign-in, and each tenant's users and tokens are in its own database, so a token is worth nothing with another Shop ID.
- Super Admin is the same app under `/admin`, with its own token.
- A role is a set of permissions (`config/permissions.php`). It is granted for the whole business, one company, or one branch.
- `App\Services\Access\AccessControl` makes every access decision. Nobody can grant permissions they lack, or manage an account with more access than theirs.
- After a migration is added to `database/migrations/tenant`, run `php artisan tenants:migrate`.

## Production notes

Create the first admin with `php artisan platform:create-admin EMAIL NAME`. Set `APP_ENV=production`, `APP_DEBUG=false` and `APP_URL`. Use a database user other than `postgres` (it needs CREATEDB).

## Step 2: master data and accounting

- A new company gets a Main Branch, tax groups for its country, units, a General category, a walk-in customer and a chart of accounts (`backend/config/company_defaults.php`, `CompanySetup`).
- After updating an existing installation run, from `backend/`: `php artisan migrate`, `php artisan tenants:migrate`, `php artisan tenants:run companies:setup`.
- All accounting entries go through `App\Services\Accounting\PostingService`. Posted entries cannot be edited or deleted, only reversed; the database enforces this and that debit equals credit.
- Limits for a single customer: Super Admin > Tenants > Manage > Subscription > Edit. Empty means the plan's limit.

## Step 3: billing, sales and stock

- `/pos` is the billing screen. Selling needs an open shift; closing it counts the drawer and books any difference.
- `SaleService` records a sale or return in one transaction: bill, payments, stock and journal entry. `StockService` is the only way to change stock (average cost per branch, never below zero).
- Totals are calculated in the till (`frontend/src/modules/pos/cart.ts`) and again on the server (`SaleCalculator.php`). Change both together; the server refuses a sale whose total differs.
- Every sale carries a UUID, so sending it twice records it once.
- Sales, returns, payments and stock movements cannot be edited or deleted, which the database enforces.
- The API runs on port 8010.

## Step 4: purchases and inventory

- To update an existing installation run, from `backend/`: `php artisan tenants:migrate`, then `php artisan tenants:run companies:setup`.
- Purchase order > goods received > vendor invoice, or a purchase invoice directly, which adds the goods to stock itself. One vendor invoice covers one whole goods receipt.
- `PurchaseService` books purchases, payments and returns; `StockDocumentService` books transfers and adjustments.
- Goods in a transfer belong to neither branch until they are received (account "Goods in Transit"). Anything missing on arrival is a loss.
- VAT on purchases is reclaimed only if the company has a VAT number. Otherwise it becomes part of the cost.
- A cash payment to a vendor does not come out of a cashier's shift.
- Paying vendors needs its own permission, `purchases.pay`.

## Sales invoices and document pages

- `/sales-invoices` is for invoices written in the office. They are `sales` without a shift: prices can be changed, part or all can stay on credit, and payments are recorded later (`SaleService::invoice`, `receive`).
- Money taken there is not part of a cashier's drawer, so it needs its own permissions: `sales.invoice` and `sales.receive_payment`.
- Documents with many lines use a full page (`components/DocPage.tsx`); short forms use the side panel (`FormSheet`). F4 saves.
- A4 printing is in `modules/business/PrintSheet.tsx`, in English and Arabic.

## Quotations, orders and delivery notes

- Quotations, sales orders and unfinished invoices are `sales_documents`. They move neither stock nor money (`SalesDocumentService`).
- A delivery note takes goods out of stock. Their cost waits in account 1330 "Goods Delivered Not Invoiced" until the invoice is made. Each delivery note gets one invoice.
- How much of an order is sent or invoiced is worked out from its deliveries and invoices (`SalesForm::fulfilled`), not stored.
- Permissions: `sales.quote` writes quotations and orders, `sales.deliver` sends goods.
- Document numbers are set per branch on `/document-numbers` (`Sequence`). A next number can only go up. `{YY}` or `{YYYY}` starts again at 1 each year.
- `/barcode-labels` prints Code 128 labels on rolls or A4 sheets. Barcodes the shop makes itself start with 29.
- Receipts are 80 or 58 mm wide, set per branch.
- After an update, run `php artisan tenants:migrate --force` and `php artisan tenants:run companies:setup`.

## Expenses, payments, journal and reports

- A voucher (`VoucherService`) is money in or out: customer payments, vendor payments, and everything else (owner, loans, moving cash to the bank). It can settle several invoices; what is left can be used for later invoices.
- A payment recorded on an invoice page also makes a voucher (RV or PV number). Money taken while the invoice is made does not.
- Expenses (`ExpenseService`) have one or more lines, each with its own account and tax. VAT is reclaimed only if the company has a VAT number.
- Nothing is edited after saving. Cancelling reverses the entry and opens the invoices again. Only entries written by hand can be reversed from the journal.
- Reports (`Services/Accounting/Reports.php`) are read from the journal, except the sales report. Excel download is a CSV file.
- Permissions: `expenses.view`, `expenses.manage`, `sales.receive_payment`, `purchases.pay`, `accounting.view`, `accounting.journal.post`, `reports.company.view`, `reports.branch.view`, `reports.export`.

## Plan

1. Tenants, sign-in, companies, branches, roles (done)
2. Master data, chart of accounts, posting (done)
3. Billing, sales, returns, stock (done)
4. Purchases and inventory (done)
5. Trade documents and printing (done)
6. Accounting screens and reports (done)
7. Offline selling, ZATCA, subscriptions, release

Payroll is left until after launch.

## Putting it on a server

See [deploy/README.md](deploy/README.md).
