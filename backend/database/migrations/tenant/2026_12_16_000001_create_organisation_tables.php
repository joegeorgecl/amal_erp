<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->string('registration_number')->nullable();
            $t->string('vat_number')->nullable();
            $t->char('country_code', 2)->default('SA');
            $t->char('currency', 3)->default('SAR');
            $t->unsignedTinyInteger('financial_year_start_month')->default(1);
            $t->string('address')->nullable();
            $t->string('city')->nullable();
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->string('code', 10);
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->string('address')->nullable();
            $t->string('city')->nullable();
            $t->string('phone')->nullable();
            $t->string('receipt_header')->nullable();
            $t->string('receipt_footer')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->unique(['id', 'company_id']); // target of the composite foreign key below
        });

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('username')->unique();
            $t->string('email')->nullable()->unique();
            $t->string('phone')->nullable();
            $t->string('employee_code')->unique();
            $t->string('password')->nullable(); // null until the employee activates the account
            $t->boolean('is_owner')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        Schema::create('user_activations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('created_at')->useCurrent();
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

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            // Null: usable everywhere in the tenant. Otherwise usable only inside that company.
            $t->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('description')->nullable();
            $t->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX roles_name_unique ON roles (COALESCE(company_id, 0), lower(name))');

        Schema::create('role_permissions', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained()->cascadeOnDelete();
            $t->string('permission');
            $t->primary(['role_id', 'permission']);
        });

        // A role is always granted at a scope: the whole tenant, one company, or one branch.
        Schema::create('role_assignments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('role_id')->constrained()->restrictOnDelete();
            $t->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('branch_id')->nullable()->index();
            $t->timestamps();
            // Guarantees that the branch really belongs to the stated company.
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE role_assignments ADD CONSTRAINT role_assignments_scope CHECK (branch_id IS NULL OR company_id IS NOT NULL)');
        DB::statement('CREATE UNIQUE INDEX role_assignments_unique ON role_assignments (user_id, role_id, COALESCE(company_id, 0), COALESCE(branch_id, 0))');

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action');
            $t->unsignedBigInteger('company_id')->nullable()->index();
            $t->unsignedBigInteger('branch_id')->nullable()->index();
            $t->string('entity_type');
            $t->unsignedBigInteger('entity_id')->nullable();
            $t->jsonb('before')->nullable();
            $t->jsonb('after')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
            $t->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'role_assignments', 'role_permissions', 'roles', 'personal_access_tokens', 'user_activations', 'users', 'branches', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
