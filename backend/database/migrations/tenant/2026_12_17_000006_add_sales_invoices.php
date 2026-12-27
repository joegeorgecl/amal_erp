<?php

use App\Services\Access\AccessControl;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Invoices written in the office. They are sales without a cashier's shift, and may be paid later. */
return new class extends Migration
{
    private const NEW = ['sales.invoice', 'sales.receive_payment'];

    public function up(): void
    {
        Schema::table('sales', function (Blueprint $t) {
            $t->unsignedBigInteger('shift_id')->nullable()->change();
            $t->date('due_date')->nullable();
            $t->string('reference', 100)->nullable(); // the customer's own order number
            $t->string('note', 500)->nullable();
        });
        // Money received after the sale adds two rows: what came in, and the same amount off the credit.
        Schema::table('sale_payments', function (Blueprint $t) {
            $t->uuid('client_uuid')->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $t->date('paid_on')->nullable();
            $t->string('reference', 100)->nullable();
            $t->unique(['sale_id', 'client_uuid']);
        });

        // A role that could do everything before this update can do this too.
        $others = array_values(array_diff(AccessControl::allPermissions(), self::NEW));
        $full = DB::table('role_permissions')->whereIn('permission', $others)->groupBy('role_id')->havingRaw('count(*) = ?', [count($others)])->pluck('role_id');
        foreach (self::NEW as $permission) {
            DB::table('role_permissions')->insertOrIgnore($full->map(fn ($id) => ['role_id' => $id, 'permission' => $permission])->all());
        }
    }

    public function down(): void
    {
        Schema::table('sale_payments', function (Blueprint $t) {
            $t->dropUnique(['sale_id', 'client_uuid']);
            $t->dropConstrainedForeignId('user_id');
            $t->dropColumn(['client_uuid', 'paid_on', 'reference']);
        });
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn(['due_date', 'reference', 'note']));
    }
};
