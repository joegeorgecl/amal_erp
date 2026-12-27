<?php

use App\Services\Access\AccessControl;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Finished records: corrected by returns, never edited. The function was created with the sales tables. */
    private const PERMANENT = ['goods_receipt_lines', 'purchases', 'purchase_lines', 'purchase_returns', 'purchase_return_lines', 'purchase_payments', 'stock_adjustments', 'stock_adjustment_lines'];

    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $t) {
            $this->document($t);
            $this->ref($t, 'vendor_id', 'vendors');
            $t->string('status', 20)->default('draft'); // draft, approved, closed, cancelled
            $t->date('order_date');
            $t->date('expected_date')->nullable();
            $this->pricing($t);
            $t->string('note', 500)->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('approved_at')->nullable();
        });
        Schema::create('purchase_order_lines', function (Blueprint $t) {
            $this->line($t, 'purchase_order_id', 'purchase_orders');
            $this->priced($t);
        });

        // Goods that arrived for an order, before the vendor's invoice.
        Schema::create('goods_receipts', function (Blueprint $t) {
            $this->document($t);
            $this->ref($t, 'vendor_id', 'vendors');
            $this->ref($t, 'purchase_order_id', 'purchase_orders');
            $t->string('delivery_note', 100)->nullable();
            $t->decimal('value', 18, 3);
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('cancelled_at')->nullable();
        });
        Schema::create('goods_receipt_lines', function (Blueprint $t) {
            $this->line($t, 'goods_receipt_id', 'goods_receipts');
            $this->ref($t, 'purchase_order_line_id', 'purchase_order_lines');
            $t->decimal('cost', 18, 3); // expected from the order, until the invoice gives the real price
        });

        Schema::create('purchases', function (Blueprint $t) {
            $this->document($t);
            $this->ref($t, 'vendor_id', 'vendors');
            $t->unsignedBigInteger('goods_receipt_id')->nullable()->unique(); // empty: the goods arrived with the invoice
            $t->foreign(['goods_receipt_id', 'company_id'])->references(['id', 'company_id'])->on('goods_receipts')->restrictOnDelete();
            $t->string('vendor_invoice_number', 60);
            $t->date('invoice_date');
            $t->date('due_date')->nullable();
            $this->pricing($t);
            $t->decimal('rounding', 18, 3)->default(0);
            $t->boolean('tax_recoverable'); // without a VAT number the tax is part of what the goods cost
            $t->string('note', 500)->nullable();
            $t->index(['vendor_id', 'vendor_invoice_number']);
        });
        Schema::create('purchase_lines', function (Blueprint $t) {
            $this->line($t, 'purchase_id', 'purchases');
            $this->priced($t);
            $t->decimal('cost', 18, 3);
            $t->unique(['id', 'purchase_id']);
        });

        Schema::create('purchase_returns', function (Blueprint $t) {
            $this->document($t);
            $this->ref($t, 'purchase_id', 'purchases');
            $t->string('reason');
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('rounding', 18, 3)->default(0);
            $t->decimal('total', 18, 3);
            $t->unique(['id', 'purchase_id']);
        });
        Schema::create('purchase_return_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('purchase_return_id')->index();
            $t->unsignedBigInteger('purchase_id');
            $t->unsignedBigInteger('purchase_line_id')->index();
            $t->decimal('quantity', 18, 3);
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
            $t->decimal('cost', 18, 3); // what the goods were worth in stock
            $t->foreign(['purchase_return_id', 'purchase_id'])->references(['id', 'purchase_id'])->on('purchase_returns')->restrictOnDelete();
            $t->foreign(['purchase_line_id', 'purchase_id'])->references(['id', 'purchase_id'])->on('purchase_lines')->restrictOnDelete();
        });
        // Money paid to the vendor. Money the vendor gives back is negative.
        Schema::create('purchase_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $this->ref($t, 'purchase_id', 'purchases');
            $t->uuid('client_uuid');
            $t->string('method', 10); // cash, bank
            $t->decimal('amount', 18, 3);
            $t->date('paid_on');
            $t->string('reference', 100)->nullable();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['company_id', 'client_uuid']);
        });

        Schema::create('stock_transfers', function (Blueprint $t) {
            $this->document($t); // the branch that sends
            $t->unsignedBigInteger('to_branch_id')->index();
            $t->foreign(['to_branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->string('status', 20)->default('sent'); // sent, received, cancelled
            $t->decimal('value', 18, 3);
            $t->string('note', 500)->nullable();
            $t->foreignId('finished_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('finished_at')->nullable();
        });
        DB::statement('ALTER TABLE stock_transfers ADD CONSTRAINT stock_transfers_two_branches CHECK (branch_id <> to_branch_id)');
        Schema::create('stock_transfer_lines', function (Blueprint $t) {
            $this->line($t, 'stock_transfer_id', 'stock_transfers');
            $t->decimal('cost', 18, 3);
            $t->decimal('received_quantity', 18, 3)->nullable();
        });

        Schema::create('stock_adjustments', function (Blueprint $t) {
            $this->document($t);
            $t->string('type', 20); // opening, count, damage
            $t->decimal('value', 18, 3);
            $t->string('note')->nullable();
        });
        Schema::create('stock_adjustment_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $this->ref($t, 'stock_adjustment_id', 'stock_adjustments');
            $this->ref($t, 'product_id', 'products');
            $t->string('name');
            $t->string('unit_name');
            $t->decimal('before', 18, 6);
            $t->decimal('after', 18, 6);
            $t->decimal('value', 18, 3);
        });

        foreach (self::PERMANENT as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_permanent BEFORE UPDATE OR DELETE ON $table FOR EACH ROW EXECUTE FUNCTION record_is_permanent()");
        }

        // A role that could do everything before this update can also pay vendors.
        $others = array_values(array_diff(AccessControl::allPermissions(), ['purchases.pay']));
        $full = DB::table('role_permissions')->whereIn('permission', $others)->groupBy('role_id')->havingRaw('count(*) = ?', [count($others)])->pluck('role_id');
        DB::table('role_permissions')->insertOrIgnore($full->map(fn ($id) => ['role_id' => $id, 'permission' => 'purchases.pay'])->all());
    }

    private function document(Blueprint $t): void
    {
        $t->id();
        $t->unsignedBigInteger('company_id');
        $t->unsignedBigInteger('branch_id');
        $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
        $t->uuid('client_uuid'); // chosen by the screen, so sending a form twice records it once
        $t->string('number', 40);
        $t->foreignId('user_id')->constrained()->restrictOnDelete();
        $t->timestamp('created_at')->useCurrent();
        $t->unique(['id', 'company_id']);
        $t->unique(['company_id', 'number']);
        $t->unique(['company_id', 'client_uuid']);
        $t->index(['branch_id', 'id']);
    }

    /** Names and factors are copied, so later product changes never alter an old document. */
    private function line(Blueprint $t, string $parent, string $table): void
    {
        $t->id();
        $t->unsignedBigInteger('company_id');
        $this->ref($t, $parent, $table);
        $this->ref($t, 'product_id', 'products');
        $this->ref($t, 'unit_id', 'units');
        $t->string('name');
        $t->string('name_ar')->nullable();
        $t->string('unit_name');
        $t->decimal('factor', 18, 6);
        $t->decimal('quantity', 18, 3);
        $t->unique(['id', 'company_id']);
    }

    private function pricing(Blueprint $t): void
    {
        $t->boolean('with_tax');
        $t->boolean('prices_include_tax');
        $t->decimal('discount', 18, 3); // on the whole document, as typed
        $t->decimal('net', 18, 3);
        $t->decimal('tax', 18, 3);
        $t->decimal('total', 18, 3);
    }

    private function priced(Blueprint $t): void
    {
        $t->decimal('unit_price', 18, 3);
        $t->decimal('discount', 18, 3); // on this line, as typed
        $t->decimal('tax_rate', 6, 3);
        $t->decimal('net', 18, 3);
        $t->decimal('tax', 18, 3);
        $t->decimal('total', 18, 3);
    }

    private function ref(Blueprint $t, string $column, string $table): void
    {
        $t->unsignedBigInteger($column)->index();
        $t->foreign([$column, 'company_id'])->references(['id', 'company_id'])->on($table)->restrictOnDelete();
    }

    public function down(): void
    {
        foreach (['stock_adjustment_lines', 'stock_adjustments', 'stock_transfer_lines', 'stock_transfers', 'purchase_payments', 'purchase_return_lines', 'purchase_returns', 'purchase_lines', 'purchases', 'goods_receipt_lines', 'goods_receipts', 'purchase_order_lines', 'purchase_orders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
