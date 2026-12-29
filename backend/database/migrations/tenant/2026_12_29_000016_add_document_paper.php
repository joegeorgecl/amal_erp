<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The paper for invoices and other office documents. The width of till receipts is `receipt_width`. */
    public function up(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->string('document_paper', 10)->default('a4'));
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('document_paper'));
    }
};
