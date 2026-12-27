<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null means "use the plan's limit".
        Schema::table('subscriptions', function (Blueprint $t) {
            $t->unsignedInteger('custom_max_companies')->nullable();
            $t->unsignedInteger('custom_max_branches')->nullable();
            $t->unsignedInteger('custom_max_users')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', fn (Blueprint $t) => $t->dropColumn(['custom_max_companies', 'custom_max_branches', 'custom_max_users']));
    }
};
