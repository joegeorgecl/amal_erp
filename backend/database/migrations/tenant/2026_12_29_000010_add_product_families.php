<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** One article in several sizes or colours. Every variant is a product of its own, with its own stock, price and barcode. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_families', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->jsonb('options'); // [{"name": "Size", "values": ["S", "M"]}], in the order they are chosen
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['id', 'company_id']);
        });
        DB::statement('CREATE UNIQUE INDEX product_families_name_unique ON product_families (company_id, lower(name))');
        Schema::table('products', function (Blueprint $t) {
            $t->unsignedBigInteger('family_id')->nullable()->index();
            $t->foreign(['family_id', 'company_id'])->references(['id', 'company_id'])->on('product_families')->restrictOnDelete();
            $t->jsonb('variant')->nullable(); // one value for each option of the family: ["M", "Red"]
        });
        DB::statement('ALTER TABLE products ADD CONSTRAINT products_variant CHECK ((family_id IS NULL) = (variant IS NULL))');
        DB::statement('CREATE UNIQUE INDEX products_variant_unique ON products (family_id, variant)');
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->dropForeign(['family_id', 'company_id']);
            $t->dropColumn(['family_id', 'variant']);
        });
        Schema::dropIfExists('product_families');
    }
};
