<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->boolean('tracks_expiry')->default(false));

        // Goods of one product that expire on the same day.
        Schema::create('batches', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('product_id');
            $t->string('number', 60)->default(''); // as printed on the box; not everything has one
            $t->date('expiry_date');
            $t->foreign(['product_id', 'company_id'])->references(['id', 'company_id'])->on('products')->restrictOnDelete();
            $t->unique(['product_id', 'expiry_date', 'number']);
        });

        // How much of stock_balances belongs to which batch, in basic units. The rest has no expiry date yet. Changed only by BatchService.
        Schema::create('batch_balances', function (Blueprint $t) {
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->unsignedBigInteger('product_id');
            $t->foreignId('batch_id')->constrained()->restrictOnDelete();
            $t->decimal('quantity', 18, 6)->default(0);
            $t->primary(['branch_id', 'batch_id']);
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->index(['branch_id', 'product_id']);
        });
        DB::statement('ALTER TABLE batch_balances ADD CONSTRAINT batch_balances_not_negative CHECK (quantity >= 0)');

        // Which batches a stock movement took or brought. The origin is the document whose goods these are: a return belongs to its sale.
        Schema::create('batch_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('movement_id')->index()->constrained('inventory_movements')->restrictOnDelete();
            $t->foreignId('batch_id')->index()->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('product_id');
            $t->decimal('quantity', 18, 6); // negative when stock leaves
            $t->string('origin_type', 30);
            $t->unsignedBigInteger('origin_id')->nullable();
            $t->index(['origin_type', 'origin_id', 'product_id']);
        });
        DB::unprepared('CREATE TRIGGER batch_movements_permanent BEFORE UPDATE OR DELETE ON batch_movements FOR EACH ROW EXECUTE FUNCTION record_is_permanent()');
    }

    public function down(): void
    {
        foreach (['batch_movements', 'batch_balances', 'batches'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('tracks_expiry'));
    }
};
