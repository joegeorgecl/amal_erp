<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Finished records: corrected by returns or adjustments, never edited. */
    private const PERMANENT = ['inventory_movements', 'sales', 'sale_lines', 'sale_returns', 'sale_return_lines', 'sale_payments'];

    public function up(): void
    {
        // What each branch holds now, in basic units, and what it cost. Changed only by StockService.
        Schema::create('stock_balances', function (Blueprint $t) {
            $this->owner($t);
            $t->unsignedBigInteger('product_id');
            $t->decimal('quantity', 18, 6)->default(0);
            $t->decimal('value', 18, 3)->default(0);
            $t->primary(['branch_id', 'product_id']);
            $this->ref($t, 'product_id', 'products');
        });
        DB::statement('ALTER TABLE stock_balances ADD CONSTRAINT stock_balances_not_negative CHECK (quantity >= 0 AND value >= 0)');

        Schema::create('inventory_movements', function (Blueprint $t) {
            $t->id();
            $this->owner($t);
            $t->unsignedBigInteger('product_id');
            $t->string('type', 20); // opening, count, damage, sale, return
            $t->decimal('quantity', 18, 6); // negative when stock leaves
            $t->decimal('value', 18, 3);
            $t->string('source_type', 30);
            $t->unsignedBigInteger('source_id')->nullable();
            $t->string('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $this->ref($t, 'product_id', 'products');
            $t->index(['branch_id', 'product_id', 'id']);
        });

        // One cashier's turn at the till, from opening the drawer to counting it.
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $this->owner($t);
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->decimal('opening_cash', 18, 3);
            $t->decimal('expected_cash', 18, 3)->nullable();
            $t->decimal('counted_cash', 18, 3)->nullable();
            $t->string('note')->nullable();
            $t->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('opened_at');
            $t->timestamp('closed_at')->nullable();
            $t->unique(['id', 'company_id']);
        });
        DB::statement('CREATE UNIQUE INDEX shifts_one_open ON shifts (user_id) WHERE closed_at IS NULL');

        Schema::create('sales', function (Blueprint $t) {
            $t->id();
            $this->owner($t);
            $t->unsignedBigInteger('shift_id');
            $t->uuid('client_uuid'); // chosen by the till, so sending a sale twice records it once
            $t->string('number', 40);
            $t->unsignedBigInteger('customer_id');
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->decimal('discount', 18, 3); // line and bill discounts together, as the customer sees them
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
            $t->decimal('tendered', 18, 3); // cash handed over
            $t->decimal('change', 18, 3);
            $t->timestamp('sold_at');
            $this->ref($t, 'shift_id', 'shifts');
            $this->ref($t, 'customer_id', 'customers');
            $t->unique(['id', 'company_id']);
            $t->unique(['company_id', 'number']);
            $t->unique(['company_id', 'client_uuid']);
            $t->index(['branch_id', 'sold_at']);
        });

        // Names, prices and tax are copied, so later product changes never alter an old receipt.
        Schema::create('sale_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('sale_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('unit_id');
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->string('unit_name');
            $t->decimal('factor', 18, 6);
            $t->decimal('quantity', 18, 3);
            $t->decimal('unit_price', 18, 3);
            $t->decimal('discount', 18, 3);
            $t->boolean('price_includes_tax');
            $t->decimal('tax_rate', 6, 3);
            $t->char('tax_category', 1);
            $t->string('exemption_reason')->nullable();
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
            $t->decimal('cost', 18, 3);
            $this->ref($t, 'sale_id', 'sales');
            $this->ref($t, 'product_id', 'products');
            $this->ref($t, 'unit_id', 'units');
            $t->unique(['id', 'sale_id']);
        });

        Schema::create('sale_returns', function (Blueprint $t) {
            $t->id();
            $this->owner($t);
            $t->unsignedBigInteger('sale_id');
            $t->uuid('client_uuid');
            $t->string('number', 40);
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('reason');
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
            $t->timestamp('returned_at');
            $this->ref($t, 'sale_id', 'sales');
            $t->unique(['id', 'sale_id']);
            $t->unique(['company_id', 'number']);
            $t->unique(['company_id', 'client_uuid']);
        });

        Schema::create('sale_return_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sale_return_id');
            $t->unsignedBigInteger('sale_id');
            $t->unsignedBigInteger('sale_line_id')->index();
            $t->decimal('quantity', 18, 3);
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
            $t->decimal('cost', 18, 3); // zero when the goods were not put back on the shelf
            $t->boolean('restocked');
            // Both keys carry the sale, so a return can only contain lines of its own sale.
            $t->foreign(['sale_return_id', 'sale_id'])->references(['id', 'sale_id'])->on('sale_returns')->restrictOnDelete();
            $t->foreign(['sale_line_id', 'sale_id'])->references(['id', 'sale_id'])->on('sale_lines')->restrictOnDelete();
        });

        // Money in, and refunds as negative amounts.
        Schema::create('sale_payments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sale_id')->index();
            $t->unsignedBigInteger('sale_return_id')->nullable();
            $t->foreignId('shift_id')->nullable()->index()->constrained()->restrictOnDelete();
            $t->string('method', 10); // cash, card, bank, credit
            $t->decimal('amount', 18, 3);
            $t->foreign('sale_id')->references('id')->on('sales')->restrictOnDelete();
            $t->foreign(['sale_return_id', 'sale_id'])->references(['id', 'sale_id'])->on('sale_returns')->restrictOnDelete();
        });

        Schema::create('held_bills', function (Blueprint $t) {
            $t->id();
            $this->owner($t);
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('label', 100)->nullable();
            $t->jsonb('cart');
            $t->timestamp('created_at')->useCurrent();
        });

        DB::unprepared("
            CREATE FUNCTION record_is_permanent() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                RAISE EXCEPTION 'Records in % cannot be changed or deleted.', TG_TABLE_NAME;
            END \$\$;
        ");
        foreach (self::PERMANENT as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_permanent BEFORE UPDATE OR DELETE ON $table FOR EACH ROW EXECUTE FUNCTION record_is_permanent()");
        }
    }

    private function owner(Blueprint $t): void
    {
        $t->unsignedBigInteger('company_id');
        $t->unsignedBigInteger('branch_id');
        $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
    }

    private function ref(Blueprint $t, string $column, string $table): void
    {
        $t->foreign([$column, 'company_id'])->references(['id', 'company_id'])->on($table)->restrictOnDelete();
        $t->index($column);
    }

    public function down(): void
    {
        foreach (['held_bills', 'sale_payments', 'sale_return_lines', 'sale_returns', 'sale_lines', 'sales', 'shifts', 'inventory_movements', 'stock_balances'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS record_is_permanent()');
    }
};
