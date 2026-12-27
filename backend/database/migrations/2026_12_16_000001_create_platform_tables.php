<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('super_admins', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable()->index();
            $t->timestamps();
        });

        Schema::create('tenants', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->string('tenant_code')->unique();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('status')->default('provisioning')->index(); // provisioning, failed, active, suspended, deactivated
            $t->string('contact_name');
            $t->string('contact_email');
            $t->string('contact_phone')->nullable();
            $t->timestamps();
            $t->json('data')->nullable();
        });

        Schema::create('domains', function (Blueprint $t) {
            $t->id();
            $t->string('domain')->unique();
            $t->string('tenant_id');
            $t->boolean('is_primary')->default(false);
            $t->string('verification_status')->default('pending'); // pending, verified
            $t->string('verification_token');
            $t->timestamps();
            $t->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        Schema::create('plans', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->decimal('monthly_price', 12, 2)->default(0);
            $t->decimal('annual_price', 12, 2)->default(0);
            $t->char('currency', 3)->default('SAR');
            $t->unsignedInteger('trial_days')->default(0);
            // Null means unlimited.
            $t->unsignedInteger('max_companies')->nullable();
            $t->unsignedInteger('max_branches')->nullable();
            $t->unsignedInteger('max_users')->nullable();
            $t->jsonb('features')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->string('tenant_id')->unique();
            $t->foreignId('plan_id')->constrained()->restrictOnDelete();
            $t->string('billing_cycle')->default('monthly'); // monthly, annual
            $t->string('status')->default('active'); // trial, active, cancelled
            $t->timestamp('starts_at');
            $t->timestamp('expires_at')->index();
            $t->timestamps();
            $t->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        Schema::create('tenant_provisioning_logs', function (Blueprint $t) {
            $t->id();
            $t->string('tenant_id')->index();
            $t->string('operation');
            $t->string('status'); // completed, failed
            $t->text('error_message')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('platform_activity_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('super_admin_id')->nullable()->constrained()->nullOnDelete();
            $t->string('tenant_id')->nullable()->index();
            $t->string('action');
            $t->jsonb('details')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['platform_activity_logs', 'tenant_provisioning_logs', 'subscriptions', 'plans', 'domains', 'tenants', 'personal_access_tokens', 'super_admins'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
