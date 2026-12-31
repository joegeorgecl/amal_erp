<?php

use App\Http\Controllers\Central\PaymentController;
use App\Http\Controllers\Central\PlanController;
use App\Http\Controllers\Central\PlatformAuthController;
use App\Http\Controllers\Central\PlatformController;
use App\Http\Controllers\Central\TenantController;
use App\Http\Controllers\Tenant\AuditLogController;
use App\Http\Controllers\Tenant\AuthController;
use App\Http\Controllers\Tenant\BranchController;
use App\Http\Controllers\Tenant\CompanyController;
use App\Http\Controllers\Tenant\DocumentSeriesController;
use App\Http\Controllers\Tenant\EmployeeController;
use App\Http\Controllers\Tenant\ExpenseController;
use App\Http\Controllers\Tenant\JournalController;
use App\Http\Controllers\Tenant\Masters;
use App\Http\Controllers\Tenant\OfflineBillController;
use App\Http\Controllers\Tenant\PeriodController;
use App\Http\Controllers\Tenant\PosController;
use App\Http\Controllers\Tenant\ProductPhotoController;
use App\Http\Controllers\Tenant\PurchaseController;
use App\Http\Controllers\Tenant\PurchaseOrderController;
use App\Http\Controllers\Tenant\PurchaseRequestController;
use App\Http\Controllers\Tenant\ReportController;
use App\Http\Controllers\Tenant\RoleController;
use App\Http\Controllers\Tenant\SaleController;
use App\Http\Controllers\Tenant\SalesDocumentController;
use App\Http\Controllers\Tenant\SalesInvoiceController;
use App\Http\Controllers\Tenant\SerialController;
use App\Http\Controllers\Tenant\SpecialPriceController;
use App\Http\Controllers\Tenant\StockController;
use App\Http\Controllers\Tenant\StockRequestController;
use App\Http\Controllers\Tenant\SubscriptionController;
use App\Http\Controllers\Tenant\VoucherController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureSubscriptionWritable;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Route;

// ---- Super Admin. These accounts and their tokens are in the central database.
Route::prefix('platform')->group(function () {
    Route::post('login', [PlatformAuthController::class, 'login'])->middleware('throttle:login');

    Route::middleware(['auth:sanctum', EnsureAccountActive::class, 'throttle:api'])->group(function () {
        Route::get('user', [PlatformAuthController::class, 'user']);
        Route::post('logout', [PlatformAuthController::class, 'logout']);
        Route::get('dashboard', [PlatformController::class, 'dashboard']);
        Route::get('activity', [PlatformController::class, 'activity']);

        Route::get('plans', [PlanController::class, 'index']);
        Route::post('plans', [PlanController::class, 'store']);
        Route::put('plans/{id}', [PlanController::class, 'update'])->whereNumber('id');

        Route::get('payments', [PaymentController::class, 'index']);
        Route::post('payments/{id}/cancel', [PaymentController::class, 'cancel'])->whereNumber('id');
        Route::post('tenants/{id}/payments', [PaymentController::class, 'store']);
        Route::get('settings', [PaymentController::class, 'settings']);
        Route::put('settings', [PaymentController::class, 'updateSettings']);
        Route::get('renewals', [TenantController::class, 'renewals']);

        Route::get('tenants', [TenantController::class, 'index']);
        Route::post('tenants', [TenantController::class, 'store']);
        Route::get('tenants/{id}', [TenantController::class, 'show']);
        Route::put('tenants/{id}', [TenantController::class, 'update']);
        Route::post('tenants/{id}/status', [TenantController::class, 'setStatus']);
        Route::post('tenants/{id}/retry', [TenantController::class, 'retry']);
        Route::post('tenants/{id}/activation-link', [TenantController::class, 'activationLink']);
        Route::put('tenants/{id}/subscription', [TenantController::class, 'updateSubscription']);
    });
});

// ---- Customer business, chosen by the Shop ID that the app sends along
Route::middleware(ResolveTenant::class)->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('activate', [AuthController::class, 'activate'])->middleware('throttle:10,1');
    Route::get('photos/{shop}/{key}', [ProductPhotoController::class, 'show'])->where(['shop' => '[0-9]{1,9}', 'key' => '[a-z0-9]{32}']);

    Route::middleware(['auth:sanctum', EnsureAccountActive::class, 'throttle:api'])->group(function () {
        Route::get('user', [AuthController::class, 'user']);
        Route::post('logout', [AuthController::class, 'logout']);

        Route::get('subscription', [SubscriptionController::class, 'show']);

        Route::middleware(EnsureSubscriptionWritable::class)->group(function () {
            Route::get('companies', [CompanyController::class, 'index']);
            Route::post('companies', [CompanyController::class, 'store']);
            Route::put('companies/{id}', [CompanyController::class, 'update'])->whereNumber('id');

            Route::get('branches', [BranchController::class, 'index']);
            Route::post('branches', [BranchController::class, 'store']);
            Route::put('branches/{id}', [BranchController::class, 'update'])->whereNumber('id');

            Route::get('employees', [EmployeeController::class, 'index']);
            Route::post('employees', [EmployeeController::class, 'store']);
            Route::put('employees/{id}', [EmployeeController::class, 'update'])->whereNumber('id');
            Route::post('employees/{id}/activation-link', [EmployeeController::class, 'activationLink'])->whereNumber('id');

            Route::get('permissions', [RoleController::class, 'permissions']);
            Route::get('roles', [RoleController::class, 'index']);
            Route::post('roles', [RoleController::class, 'store']);
            Route::put('roles/{id}', [RoleController::class, 'update'])->whereNumber('id');
            Route::delete('roles/{id}', [RoleController::class, 'destroy'])->whereNumber('id');

            // Master data of one company: list, add, edit. Records are deactivated, not deleted.
            foreach ([
                'products' => Masters\ProductController::class,
                'product-families' => Masters\ProductFamilyController::class,
                'categories' => Masters\CategoryController::class,
                'brands' => Masters\BrandController::class,
                'units' => Masters\UnitController::class,
                'unit-groups' => Masters\UnitGroupController::class,
                'tax-groups' => Masters\TaxGroupController::class,
                'customers' => Masters\CustomerController::class,
                'vendors' => Masters\VendorController::class,
                'accounts' => Masters\AccountController::class,
            ] as $path => $controller) {
                Route::get($path, [$controller, 'index']);
                Route::post($path, [$controller, 'store']);
                Route::put("$path/{id}", [$controller, 'update'])->whereNumber('id');
            }

            foreach (['customers' => Masters\CustomerController::class, 'vendors' => Masters\VendorController::class] as $path => $controller) {
                Route::get("$path/{id}/opening-balance", [$controller, 'openingBalance'])->whereNumber('id');
                Route::put("$path/{id}/opening-balance", [$controller, 'setOpeningBalance'])->whereNumber('id');
            }

            // Billing screen
            Route::get('pos/shift', [PosController::class, 'current']);
            Route::post('pos/shift', [PosController::class, 'openShift']);
            Route::get('pos/catalog', [PosController::class, 'catalog']);
            Route::get('pos/customers', [PosController::class, 'customers']);
            Route::post('pos/customers', [PosController::class, 'addCustomer']);
            Route::get('pos/held-bills', [PosController::class, 'held']);
            Route::post('pos/held-bills', [PosController::class, 'hold']);
            Route::post('pos/held-bills/{id}/resume', [PosController::class, 'resume'])->whereNumber('id');
            Route::get('offline-bills', [OfflineBillController::class, 'index']);
            Route::post('offline-bills', [OfflineBillController::class, 'store']);
            Route::get('offline-bills/{id}', [OfflineBillController::class, 'show'])->whereNumber('id');
            Route::post('offline-bills/{id}/retry', [OfflineBillController::class, 'retry'])->whereNumber('id');
            Route::post('offline-bills/{id}/discard', [OfflineBillController::class, 'discard'])->whereNumber('id');
            Route::get('shifts', [PosController::class, 'shifts']);
            Route::post('shifts/{id}/close', [PosController::class, 'closeShift'])->whereNumber('id');

            Route::get('sales', [SaleController::class, 'index']);
            Route::post('sales', [SaleController::class, 'store']);
            Route::get('sales/summary', [SaleController::class, 'summary']);
            Route::get('sales/totals', [SaleController::class, 'totals']);
            Route::get('sales/{id}', [SaleController::class, 'show'])->whereNumber('id');
            Route::post('sales/{id}/returns', [SaleController::class, 'returnGoods'])->whereNumber('id');
            Route::post('sales/{id}/credit-notes', [SaleController::class, 'creditNote'])->whereNumber('id');
            Route::post('sales/{id}/payments', [SalesInvoiceController::class, 'pay'])->whereNumber('id');
            Route::post('sales-invoices', [SalesInvoiceController::class, 'store']);
            Route::get('sales-invoices/products', [SalesInvoiceController::class, 'products']);
            Route::get('sales-invoices/customers', [SalesInvoiceController::class, 'customers']);
            Route::get('sales-invoices/options', [SalesInvoiceController::class, 'options']);
            Route::get('sale-returns', [SaleController::class, 'returns']);
            Route::get('sale-returns/{id}', [SaleController::class, 'showReturn'])->whereNumber('id');

            // Quotations, sales orders and unfinished invoices
            Route::get('sales-documents', [SalesDocumentController::class, 'index']);
            Route::post('sales-documents', [SalesDocumentController::class, 'store']);
            Route::get('sales-documents/{id}', [SalesDocumentController::class, 'show'])->whereNumber('id');
            Route::put('sales-documents/{id}', [SalesDocumentController::class, 'update'])->whereNumber('id');
            Route::delete('sales-documents/{id}', [SalesDocumentController::class, 'destroy'])->whereNumber('id');
            Route::get('sales-documents/{id}/form', [SalesDocumentController::class, 'form'])->whereNumber('id');
            Route::post('sales-documents/{id}/status', [SalesDocumentController::class, 'setStatus'])->whereNumber('id');
            Route::post('sales-documents/{id}/deliveries', [SalesDocumentController::class, 'deliver'])->whereNumber('id');
            Route::get('deliveries', [SalesDocumentController::class, 'deliveries']);
            Route::get('deliveries/{id}', [SalesDocumentController::class, 'delivery'])->whereNumber('id');
            Route::get('deliveries/{id}/form', [SalesDocumentController::class, 'deliveryForm'])->whereNumber('id');
            Route::put('deliveries/{id}/transport', [SalesDocumentController::class, 'transport'])->whereNumber('id');
            Route::post('deliveries/{id}/cancel', [SalesDocumentController::class, 'cancelDelivery'])->whereNumber('id');

            Route::get('document-series', [DocumentSeriesController::class, 'index']);
            Route::put('document-series', [DocumentSeriesController::class, 'update']);
            Route::post('products/barcodes', [Masters\ProductController::class, 'barcodes']);
            Route::get('product-families/{id}', [Masters\ProductFamilyController::class, 'show'])->whereNumber('id');
            Route::post('products/import', [Masters\ProductController::class, 'import']);

            Route::get('special-prices', [SpecialPriceController::class, 'index']);
            Route::post('special-prices', [SpecialPriceController::class, 'store']);
            Route::get('special-prices/products', [SpecialPriceController::class, 'products']);
            Route::get('special-prices/{id}', [SpecialPriceController::class, 'show'])->whereNumber('id');
            Route::put('special-prices/{id}', [SpecialPriceController::class, 'update'])->whereNumber('id');

            Route::get('stock', [StockController::class, 'index']);
            Route::post('stock/adjust', [StockController::class, 'adjust']);
            Route::get('stock/products', [StockController::class, 'products']);
            Route::get('stock/expiry', [StockController::class, 'expiry']);
            Route::post('stock/expiry', [StockController::class, 'setExpiry']);
            Route::get('serials', [SerialController::class, 'index']);
            Route::get('serials/available', [SerialController::class, 'available']);
            Route::get('serials/{id}', [SerialController::class, 'show'])->whereNumber('id');
            Route::get('stock/{id}/movements', [StockController::class, 'movements'])->whereNumber('id');
            Route::get('stock-adjustments', [StockController::class, 'adjustments']);
            Route::post('stock-adjustments', [StockController::class, 'storeAdjustment']);
            Route::get('stock-adjustments/{id}', [StockController::class, 'adjustment'])->whereNumber('id');
            Route::get('stock-requests', [StockRequestController::class, 'index']);
            Route::post('stock-requests', [StockRequestController::class, 'store']);
            Route::get('stock-requests/{id}', [StockRequestController::class, 'show'])->whereNumber('id');
            Route::get('stock-requests/{id}/form', [StockRequestController::class, 'form'])->whereNumber('id');
            Route::post('stock-requests/{id}/finish', [StockRequestController::class, 'finish'])->whereNumber('id');
            Route::get('stock-transfers', [StockController::class, 'transfers']);
            Route::post('stock-transfers', [StockController::class, 'storeTransfer']);
            Route::get('stock-transfers/destinations', [StockController::class, 'destinations']);
            Route::get('stock-transfers/{id}', [StockController::class, 'transfer'])->whereNumber('id');
            Route::post('stock-transfers/{id}/receive', [StockController::class, 'receiveTransfer'])->whereNumber('id');
            Route::post('stock-transfers/{id}/cancel', [StockController::class, 'cancelTransfer'])->whereNumber('id');

            Route::get('purchase-vendors', [PurchaseOrderController::class, 'vendors']);
            Route::get('purchase-requests', [PurchaseRequestController::class, 'index']);
            Route::post('purchase-requests', [PurchaseRequestController::class, 'store']);
            Route::get('purchase-requests/{id}', [PurchaseRequestController::class, 'show'])->whereNumber('id');
            Route::get('purchase-requests/{id}/form', [PurchaseRequestController::class, 'form'])->whereNumber('id');
            Route::post('purchase-requests/{id}/decide', [PurchaseRequestController::class, 'decide'])->whereNumber('id');
            Route::get('purchase-orders', [PurchaseOrderController::class, 'index']);
            Route::post('purchase-orders', [PurchaseOrderController::class, 'store']);
            Route::get('purchase-orders/{id}', [PurchaseOrderController::class, 'show'])->whereNumber('id');
            Route::put('purchase-orders/{id}', [PurchaseOrderController::class, 'update'])->whereNumber('id');
            Route::post('purchase-orders/{id}/status', [PurchaseOrderController::class, 'setStatus'])->whereNumber('id');
            Route::post('purchase-orders/{id}/receipts', [PurchaseOrderController::class, 'receive'])->whereNumber('id');
            Route::get('goods-receipts', [PurchaseOrderController::class, 'receipts']);
            Route::get('goods-receipts/{id}', [PurchaseOrderController::class, 'receipt'])->whereNumber('id');
            Route::post('goods-receipts/{id}/cancel', [PurchaseOrderController::class, 'cancelReceipt'])->whereNumber('id');

            Route::get('purchases', [PurchaseController::class, 'index']);
            Route::get('purchases/totals', [PurchaseController::class, 'totals']);
            Route::post('purchases', [PurchaseController::class, 'store']);
            Route::get('purchases/{id}', [PurchaseController::class, 'show'])->whereNumber('id');
            Route::post('purchases/{id}/payments', [PurchaseController::class, 'pay'])->whereNumber('id');
            Route::post('purchases/{id}/returns', [PurchaseController::class, 'sendBack'])->whereNumber('id');
            Route::post('purchases/{id}/debit-notes', [PurchaseController::class, 'debitNote'])->whereNumber('id');
            Route::get('purchase-returns', [PurchaseController::class, 'returns']);
            Route::get('purchase-returns/{id}', [PurchaseController::class, 'showReturn'])->whereNumber('id');

            // Accounting
            Route::get('expenses', [ExpenseController::class, 'index']);
            Route::post('expenses', [ExpenseController::class, 'store']);
            Route::get('expenses/options', [ExpenseController::class, 'options']);
            Route::get('expenses/{id}', [ExpenseController::class, 'show'])->whereNumber('id');
            Route::post('expenses/{id}/cancel', [ExpenseController::class, 'cancel'])->whereNumber('id');
            Route::get('vouchers', [VoucherController::class, 'index']);
            Route::post('vouchers', [VoucherController::class, 'store']);
            Route::get('vouchers/options', [VoucherController::class, 'options']);
            Route::get('vouchers/open', [VoucherController::class, 'open']);
            Route::get('vouchers/{id}', [VoucherController::class, 'show'])->whereNumber('id');
            Route::post('vouchers/{id}/allocations', [VoucherController::class, 'allocate'])->whereNumber('id');
            Route::post('vouchers/{id}/cancel', [VoucherController::class, 'cancel'])->whereNumber('id');
            Route::get('journal', [JournalController::class, 'index']);
            Route::post('journal', [JournalController::class, 'store']);
            Route::get('journal/options', [JournalController::class, 'options']);
            Route::get('journal/{id}', [JournalController::class, 'show'])->whereNumber('id');
            Route::post('journal/{id}/reverse', [JournalController::class, 'reverse'])->whereNumber('id');
            Route::get('periods', [PeriodController::class, 'index']);
            Route::get('periods/check', [PeriodController::class, 'check']);
            Route::post('periods/close', [PeriodController::class, 'close']);
            Route::post('periods/reopen', [PeriodController::class, 'reopen']);
            Route::get('cash-accounts', [JournalController::class, 'cashAccounts']);
            Route::get('reports/parties', [ReportController::class, 'parties']);
            foreach (['dashboard' => 'dashboard', 'profit-loss' => 'profitLoss', 'balance-sheet' => 'balanceSheet', 'trial-balance' => 'trialBalance', 'ledger' => 'ledger', 'open-invoices' => 'openInvoices', 'vat' => 'vat', 'day-book' => 'dayBook',
                'sales' => 'sales', 'bills' => 'bills', 'purchases' => 'purchases', 'stock-movement' => 'stockMovement', 'reorder' => 'reorder', 'speed' => 'speed', 'adjustments' => 'adjustments',
                'transfers' => 'transfers', 'awaited' => 'awaited', 'months' => 'months', 'money' => 'money',
                'vat-details' => 'vatDetails', 'expenses' => 'expenses', 'not-invoiced' => 'notInvoiced', 'offers' => 'offers', 'lists' => 'lists'] as $path => $action) {
                Route::get("reports/$path", [ReportController::class, $action]);
            }

            Route::get('audit-logs', [AuditLogController::class, 'index']);
        });
    });
});
