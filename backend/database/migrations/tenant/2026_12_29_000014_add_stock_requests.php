<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One branch asks another for goods. Stock changes only with the transfers made from it.
        Schema::create('stock_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id'); // the branch that asks
            $t->unsignedBigInteger('from_branch_id')->index(); // the branch that has the goods
            $t->uuid('client_uuid');
            $t->string('number', 60);
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('open'); // open, partly, done, rejected, cancelled, closed
            $t->date('needed_by')->nullable();
            $t->string('note', 500)->nullable();
            $t->string('answer')->nullable(); // why it was rejected
            $t->foreignId('finished_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('finished_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->foreign(['from_branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->unique(['company_id', 'client_uuid']);
            $t->unique(['company_id', 'number']);
            $t->unique(['id', 'company_id']);
            $t->index(['branch_id', 'status']);
        });
        DB::statement('ALTER TABLE stock_requests ADD CONSTRAINT stock_requests_two_branches CHECK (branch_id <> from_branch_id)');
        Schema::create('stock_request_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('stock_request_id')->index();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('unit_id');
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->string('unit_name');
            $t->decimal('factor', 18, 6);
            $t->decimal('quantity', 18, 3);
            $t->foreign(['stock_request_id', 'company_id'])->references(['id', 'company_id'])->on('stock_requests')->restrictOnDelete();
            $t->foreign(['product_id', 'company_id'])->references(['id', 'company_id'])->on('products')->restrictOnDelete();
            $t->foreign(['unit_id', 'company_id'])->references(['id', 'company_id'])->on('units')->restrictOnDelete();
            $t->unique(['stock_request_id', 'product_id', 'unit_id']);
        });
        Schema::table('stock_transfers', function (Blueprint $t) {
            $t->unsignedBigInteger('stock_request_id')->nullable()->index();
            $t->foreign(['stock_request_id', 'company_id'])->references(['id', 'company_id'])->on('stock_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $t) {
            $t->dropForeign(['stock_request_id', 'company_id']);
            $t->dropColumn('stock_request_id');
        });
        Schema::dropIfExists('stock_request_lines');
        Schema::dropIfExists('stock_requests');
    }
};
