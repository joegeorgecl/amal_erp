<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_units', fn (Blueprint $t) => $t->decimal('min_price', 18, 3)->nullable()); // only the owner may sell for less
        Schema::table('products', fn (Blueprint $t) => $t->decimal('max_stock', 18, 3)->nullable()); // per branch, in the basic unit
    }

    public function down(): void
    {
        Schema::table('product_units', fn (Blueprint $t) => $t->dropColumn('min_price'));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('max_stock'));
    }
};
