<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->date('closed_until')->nullable(); // nothing can be posted on or before this day
            $t->string('bank_name', 100)->nullable();
            $t->string('bank_account_name', 150)->nullable();
            $t->string('bank_account_number', 40)->nullable();
            $t->string('bank_iban', 34)->nullable();
            $t->string('bank_swift', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['closed_until', 'bank_name', 'bank_account_name', 'bank_account_number', 'bank_iban', 'bank_swift']));
    }
};
