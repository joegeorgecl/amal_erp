<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lower prices for some days, in one branch or in all. The usual prices of the products do not change.
        Schema::create('special_prices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('branch_id')->nullable(); // empty: every branch
            $t->string('name', 100);
            $t->date('starts_on');
            $t->date('ends_on');
            $t->boolean('is_active')->default(true);
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->timestamps();
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->index(['company_id', 'ends_on']);
        });
        DB::statement('ALTER TABLE special_prices ADD CONSTRAINT special_prices_dates CHECK (ends_on >= starts_on)');
        Schema::create('special_price_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('special_price_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_unit_id')->index()->constrained()->cascadeOnDelete(); // a unit taken off a product has no price any more
            $t->decimal('price', 18, 3);
            $t->unique(['special_price_id', 'product_unit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('special_price_lines');
        Schema::dropIfExists('special_prices');
    }
};
