<?php

use App\Services\Access\AccessControl;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const NEW = 'purchases.request';

    private const TRANSPORT = ['driver_phone' => 30, 'vehicle_number' => 30, 'carrier' => 100, 'waybill' => 60, 'ship_to' => 255];

    public function up(): void
    {
        // Staff ask for goods to be bought. Once approved, one or more purchase orders are made from it.
        Schema::create('purchase_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('branch_id');
            $t->uuid('client_uuid');
            $t->string('number', 60);
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('status', 20)->default('open'); // open, approved, partly, done, rejected, cancelled, closed
            $t->date('needed_by')->nullable();
            $t->string('note', 500)->nullable();
            $t->string('answer')->nullable(); // why it was rejected
            $t->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete(); // who approved or rejected it
            $t->timestamp('decided_at')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
            $t->unique(['company_id', 'client_uuid']);
            $t->unique(['company_id', 'number']);
            $t->unique(['id', 'company_id']);
            $t->index(['branch_id', 'status']);
        });
        Schema::create('purchase_request_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('purchase_request_id');
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('unit_id');
            $t->string('name');
            $t->string('name_ar')->nullable();
            $t->string('unit_name');
            $t->decimal('factor', 18, 6);
            $t->decimal('quantity', 18, 3);
            $t->foreign(['purchase_request_id', 'company_id'])->references(['id', 'company_id'])->on('purchase_requests')->restrictOnDelete();
            $t->foreign(['product_id', 'company_id'])->references(['id', 'company_id'])->on('products')->restrictOnDelete();
            $t->foreign(['unit_id', 'company_id'])->references(['id', 'company_id'])->on('units')->restrictOnDelete();
            $t->unique(['purchase_request_id', 'product_id']); // the order may use another unit, so a product is counted as a whole
        });
        Schema::table('purchase_orders', function (Blueprint $t) {
            $t->unsignedBigInteger('purchase_request_id')->nullable()->index();
            $t->foreign(['purchase_request_id', 'company_id'])->references(['id', 'company_id'])->on('purchase_requests')->restrictOnDelete();
        });
        Schema::table('deliveries', function (Blueprint $t) {
            foreach (self::TRANSPORT as $column => $length) {
                $t->string($column, $length)->nullable();
            }
        });

        // Who could already buy or move goods may also ask for them, and a role with everything keeps everything.
        $others = array_values(array_diff(AccessControl::allPermissions(), [self::NEW]));
        $full = DB::table('role_permissions')->whereIn('permission', $others)->groupBy('role_id')->havingRaw('count(*) = ?', [count($others)])->pluck('role_id');
        $roles = DB::table('role_permissions')->whereIn('permission', ['purchases.manage', 'inventory.transfer'])->pluck('role_id')->merge($full)->unique();
        DB::table('role_permissions')->insertOrIgnore($roles->values()->map(fn ($id) => ['role_id' => $id, 'permission' => self::NEW])->all());
    }

    public function down(): void
    {
        DB::table('role_permissions')->where('permission', self::NEW)->delete();
        Schema::table('deliveries', fn (Blueprint $t) => $t->dropColumn(array_keys(self::TRANSPORT)));
        Schema::table('purchase_orders', function (Blueprint $t) {
            $t->dropForeign(['purchase_request_id', 'company_id']);
            $t->dropColumn('purchase_request_id');
        });
        Schema::dropIfExists('purchase_request_lines');
        Schema::dropIfExists('purchase_requests');
    }
};
