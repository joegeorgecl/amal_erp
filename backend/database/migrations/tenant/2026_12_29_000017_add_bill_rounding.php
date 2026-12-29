<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['sales', 'sale_returns', 'sales_documents'];

    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->decimal('round_to', 8, 3)->default(0); // the smallest coin customers pay with; 0 = totals are not rounded
            $t->string('round_mode', 10)->default('nearest'); // nearest | down
        });
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->decimal('rounding', 18, 3)->default(0)); // total = net + tax + rounding
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('rounding'));
        }
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['round_to', 'round_mode']));
    }
};
