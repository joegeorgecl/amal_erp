<?php

use App\Services\Access\AccessControl;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Money received and paid (vouchers), and expenses. */
return new class extends Migration
{
    private const NEW = ['expenses.view', 'expenses.manage'];

    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $t) {
            $this->document($t);
            $t->string('type', 10); // receipt: money in, payment: money out
            $t->string('party_type', 10); // customer, vendor, account
            foreach (['customer_id' => 'customers', 'vendor_id' => 'vendors', 'party_account_id' => 'accounts'] as $column => $table) {
                $t->unsignedBigInteger($column)->nullable()->index();
                $t->foreign([$column, 'company_id'])->references(['id', 'company_id'])->on($table)->restrictOnDelete();
            }
            $this->ref($t, 'account_id', 'accounts'); // the cash or bank account
            $t->date('voucher_date');
            $t->decimal('amount', 18, 3);
            $t->string('reference', 100)->nullable();
            $t->string('note', 500)->nullable();
            $this->cancelling($t);
        });
        DB::statement("ALTER TABLE vouchers ADD CONSTRAINT vouchers_one_party CHECK (amount > 0 AND type IN ('receipt', 'payment')
            AND (customer_id IS NOT NULL) = (party_type = 'customer') AND (vendor_id IS NOT NULL) = (party_type = 'vendor') AND (party_account_id IS NOT NULL) = (party_type = 'account'))");
        // Which invoices the money was used for. Cancelling adds the opposite rows.
        Schema::table('sale_payments', fn (Blueprint $t) => $t->foreignId('voucher_id')->nullable()->index()->constrained()->restrictOnDelete());
        Schema::table('purchase_payments', fn (Blueprint $t) => $t->foreignId('voucher_id')->nullable()->index()->constrained()->restrictOnDelete());

        Schema::create('expenses', function (Blueprint $t) {
            $this->document($t);
            $this->ref($t, 'account_id', 'accounts'); // paid from
            $t->date('expense_date');
            $t->string('payee', 150)->nullable();
            $t->string('payee_vat_number', 30)->nullable();
            $t->string('reference', 100)->nullable();
            $t->string('note', 500)->nullable();
            $t->boolean('amounts_include_tax');
            $t->boolean('tax_recoverable'); // without a VAT number the tax is part of the expense
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
            $this->cancelling($t);
        });
        Schema::create('expense_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $this->ref($t, 'expense_id', 'expenses');
            $this->ref($t, 'account_id', 'accounts');
            $t->string('description')->nullable();
            $t->decimal('amount', 18, 3); // as typed
            $t->decimal('tax_rate', 6, 3);
            $t->char('tax_category', 1);
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
        });
        DB::unprepared('CREATE TRIGGER expense_lines_permanent BEFORE UPDATE OR DELETE ON expense_lines FOR EACH ROW EXECUTE FUNCTION record_is_permanent()');

        // Roles that could do everything, or already keep the books, get the new permissions.
        $others = array_values(array_diff(AccessControl::allPermissions(), self::NEW));
        $full = DB::table('role_permissions')->whereIn('permission', $others)->groupBy('role_id')->havingRaw('count(*) = ?', [count($others)])->pluck('role_id');
        $books = DB::table('role_permissions')->where('permission', 'accounting.manage')->pluck('role_id');
        foreach (self::NEW as $permission) {
            DB::table('role_permissions')->insertOrIgnore($full->merge($books)->unique()->values()->map(fn ($id) => ['role_id' => $id, 'permission' => $permission])->all());
        }
    }

    private function document(Blueprint $t): void
    {
        $t->id();
        $t->unsignedBigInteger('company_id');
        $t->unsignedBigInteger('branch_id');
        $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
        $t->uuid('client_uuid');
        $t->string('number', 40);
        $t->foreignId('user_id')->constrained()->restrictOnDelete();
        $t->timestamp('created_at')->useCurrent();
        $t->unique(['id', 'company_id']);
        $t->unique(['company_id', 'number']);
        $t->unique(['company_id', 'client_uuid']);
        $t->index(['branch_id', 'id']);
    }

    private function cancelling(Blueprint $t): void
    {
        $t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
        $t->timestamp('cancelled_at')->nullable();
        $t->string('cancel_reason')->nullable();
    }

    private function ref(Blueprint $t, string $column, string $table): void
    {
        $t->unsignedBigInteger($column)->index();
        $t->foreign([$column, 'company_id'])->references(['id', 'company_id'])->on($table)->restrictOnDelete();
    }

    public function down(): void
    {
        Schema::table('sale_payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('voucher_id'));
        Schema::table('purchase_payments', fn (Blueprint $t) => $t->dropConstrainedForeignId('voucher_id'));
        foreach (['expense_lines', 'expenses', 'vouchers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
