<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kept in the database, so that the nightly backup has them too. The browser makes them small before sending.
        Schema::create('product_photos', function (Blueprint $t) {
            $t->foreignId('product_id')->primary()->constrained()->cascadeOnDelete();
            $t->char('key', 32)->unique();
            $t->string('mime', 20);
            $t->binary('data');
        });
        Schema::table('products', fn (Blueprint $t) => $t->char('photo', 32)->nullable()); // the key, so lists need not open the pictures
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('photo'));
        Schema::dropIfExists('product_photos');
    }
};
