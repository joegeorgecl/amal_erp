<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Credit days, salesperson, terms, delivery charge, extra charges on purchases, credit notes and debit notes. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['customers', 'vendors'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unsignedSmallInteger('credit_days')->nullable()); // null: no usual time to pay
        }
        Schema::table('companies', fn (Blueprint $t) => $t->string('sales_terms', 2000)->nullable());
        Schema::table('products', function (Blueprint $t) {
            $t->string('system_key', 30)->nullable(); // 'delivery': the service behind the delivery charge
            $t->unique(['company_id', 'system_key']);
        });
        foreach (['sales', 'sales_documents'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('salesperson_id')->nullable()->index()->constrained('users')->restrictOnDelete(); // null: whoever wrote it
                $t->string('terms', 2000)->nullable();
            });
        }
        // return: goods came back. note: only the price was lowered, so the lines have quantity 0.
        foreach (['sale_returns', 'purchase_returns'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->string('kind', 10)->default('return'));
            DB::statement("ALTER TABLE $table ADD CONSTRAINT {$table}_kind CHECK (kind IN ('return', 'note'))");
        }

        // Freight, customs and the like on a vendor's invoice. They become part of what the goods cost.
        Schema::create('purchase_charges', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('purchase_id')->index();
            $t->foreign(['purchase_id', 'company_id'])->references(['id', 'company_id'])->on('purchases')->restrictOnDelete();
            $t->string('name', 100);
            $t->decimal('amount', 18, 3); // as typed
            $t->decimal('tax_rate', 6, 3);
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
        });
        DB::unprepared('CREATE TRIGGER purchase_charges_permanent BEFORE UPDATE OR DELETE ON purchase_charges FOR EACH ROW EXECUTE FUNCTION record_is_permanent()');
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_charges');
        foreach (['sale_returns', 'purchase_returns'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('kind'));
        }
        foreach (['sales', 'sales_documents'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropConstrainedForeignId('salesperson_id');
                $t->dropColumn('terms');
            });
        }
        Schema::table('products', function (Blueprint $t) {
            $t->dropUnique(['company_id', 'system_key']);
            $t->dropColumn('system_key');
        });
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('sales_terms'));
        foreach (['customers', 'vendors'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('credit_days'));
        }
    }
};
