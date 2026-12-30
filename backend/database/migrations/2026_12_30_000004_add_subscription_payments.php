<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row: who sells the software. Customers see it on their plan page and on receipts.
        Schema::create('platform_settings', function (Blueprint $t) {
            $t->id();
            $t->string('business_name')->nullable();
            $t->string('address')->nullable();
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->string('vat_number')->nullable();
            $t->text('payment_instructions')->nullable();
            $t->unsignedInteger('grace_days')->default(3);
            $t->timestamps();
        });
        DB::table('platform_settings')->insert(['grace_days' => 3, 'created_at' => now(), 'updated_at' => now()]);

        // What customers paid for the software. Rows are never changed or deleted, only cancelled.
        Schema::create('subscription_payments', function (Blueprint $t) {
            $t->id();
            $t->string('tenant_id')->index();
            $t->foreignId('plan_id')->constrained()->restrictOnDelete();
            $t->string('plan_name');
            $t->string('billing_cycle');
            $t->date('paid_on')->index();
            $t->decimal('amount', 12, 3);
            $t->char('currency', 3);
            $t->string('method'); // cash, bank, card, other
            $t->string('reference')->nullable();
            $t->text('note')->nullable();
            $t->date('period_from');
            $t->date('period_to');
            $t->jsonb('before'); // the subscription as it was, to go back to when the payment is cancelled
            $t->foreignId('super_admin_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('voided_at')->nullable();
            $t->foreignId('voided_by')->nullable()->constrained('super_admins')->nullOnDelete();
            $t->string('void_reason')->nullable();
            $t->timestamps();
            $t->foreign('tenant_id')->references('id')->on('tenants')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('platform_settings');
    }
};
