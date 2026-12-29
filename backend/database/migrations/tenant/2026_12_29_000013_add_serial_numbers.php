<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->boolean('tracks_serials')->default(false);
            $t->unsignedSmallInteger('warranty_months')->nullable();
        });
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_serials_or_expiry CHECK (NOT (tracks_serials AND tracks_expiry))');

        // One single piece, such as a phone with its IMEI. Says where it is now. Changed only by SerialService.
        Schema::create('serials', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id'); // where it is, or where it left from
            $t->unsignedBigInteger('product_id');
            $t->string('number', 60);
            $t->string('status', 10); // in_stock, sold, transit, vendor, lost, unknown
            $t->string('source_type', 30); // the document that moved it last
            $t->unsignedBigInteger('source_id')->nullable();
            $t->timestamp('moved_at')->useCurrent();
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->foreign(['product_id', 'company_id'])->references(['id', 'company_id'])->on('products')->restrictOnDelete();
            $t->unique(['product_id', 'number']);
            $t->index(['company_id', 'number']);
            $t->index(['branch_id', 'product_id', 'status']);
            $t->index(['source_type', 'source_id']);
        });

        Schema::create('serial_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('serial_id')->index()->constrained()->restrictOnDelete();
            $t->foreignId('branch_id')->constrained()->restrictOnDelete();
            $t->string('type', 20);
            $t->string('source_type', 30);
            $t->unsignedBigInteger('source_id')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['source_type', 'source_id']);
        });
        DB::unprepared('CREATE TRIGGER serial_movements_permanent BEFORE UPDATE OR DELETE ON serial_movements FOR EACH ROW EXECUTE FUNCTION record_is_permanent()');
    }

    public function down(): void
    {
        Schema::dropIfExists('serial_movements');
        Schema::dropIfExists('serials');
        DB::statement('ALTER TABLE products DROP CONSTRAINT products_serials_or_expiry');
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['tracks_serials', 'warranty_months']));
    }
};
