<?php

use App\Services\Access\AccessControl;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Quotations, sales orders, unfinished invoices and delivery notes; document number settings; receipt width. */
return new class extends Migration
{
    private const NEW = ['sales.quote', 'sales.deliver'];

    public function up(): void
    {
        // Nothing here moves stock or money. An invoice or a delivery note made from it does.
        Schema::create('sales_documents', function (Blueprint $t) {
            $this->document($t);
            $t->string('type', 20); // quotation, order, draft
            $t->string('status', 20)->default('open'); // open, accepted (quotation), closed (order), cancelled
            $t->unsignedBigInteger('customer_id')->nullable()->index(); // only a draft may have none
            $t->foreign(['customer_id', 'company_id'])->references(['id', 'company_id'])->on('customers')->restrictOnDelete();
            $t->foreignId('source_id')->nullable()->constrained('sales_documents')->restrictOnDelete(); // the quotation of an order
            $t->date('document_date');
            $t->date('target_date')->nullable(); // valid until, deliver by, or pay before
            $t->string('reference', 100)->nullable();
            $t->string('note', 500)->nullable();
            $t->decimal('discount', 18, 3); // on the whole document, as typed
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
        });
        DB::statement("ALTER TABLE sales_documents ADD CONSTRAINT sales_documents_complete CHECK (type = 'draft' OR (customer_id IS NOT NULL AND number IS NOT NULL))");
        Schema::create('sales_document_lines', function (Blueprint $t) {
            $this->line($t, 'sales_document_id', 'sales_documents', true);
            $t->decimal('unit_price', 18, 3);
            $t->decimal('discount', 18, 3); // on this line, as typed
            $t->decimal('tax_rate', 6, 3);
            $t->boolean('price_includes_tax');
            $t->decimal('net', 18, 3);
            $t->decimal('tax', 18, 3);
            $t->decimal('total', 18, 3);
            $t->unique(['sales_document_id', 'product_id', 'unit_id']);
        });

        // Goods that left the shop for an order, before the invoice.
        Schema::create('deliveries', function (Blueprint $t) {
            $this->document($t);
            $this->ref($t, 'sales_document_id', 'sales_documents');
            $this->ref($t, 'customer_id', 'customers');
            $t->string('driver', 100)->nullable();
            $t->string('note', 500)->nullable();
            $t->decimal('value', 18, 3); // at cost
            $t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('cancelled_at')->nullable();
        });
        Schema::create('delivery_lines', function (Blueprint $t) {
            $this->line($t, 'delivery_id', 'deliveries');
            $t->decimal('cost', 18, 3);
            $t->unique(['delivery_id', 'product_id', 'unit_id']);
        });
        DB::unprepared('CREATE TRIGGER delivery_lines_permanent BEFORE UPDATE OR DELETE ON delivery_lines FOR EACH ROW EXECUTE FUNCTION record_is_permanent()');

        Schema::table('sales', function (Blueprint $t) {
            $t->unsignedBigInteger('sales_document_id')->nullable()->index(); // made from this quotation or order
            $t->foreign(['sales_document_id', 'company_id'])->references(['id', 'company_id'])->on('sales_documents')->restrictOnDelete();
            $t->unsignedBigInteger('delivery_id')->nullable()->unique(); // the goods had already left with this delivery note
            $t->foreign(['delivery_id', 'company_id'])->references(['id', 'company_id'])->on('deliveries')->restrictOnDelete();
        });

        Schema::create('document_series', function (Blueprint $t) {
            $t->id();
            $t->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10);
            $t->string('prefix', 30);
            $t->unsignedSmallInteger('digits');
            $t->unique(['branch_id', 'kind']);
        });
        // A counter now belongs to its prefix (INV:MAIN-INV-), so two branches with the same prefix never use one number twice.
        DB::statement("UPDATE document_sequences SET key = split_part(key, ':', 1) || ':' || split_part(key, ':', 2) || '-' || split_part(key, ':', 1) || '-' WHERE key LIKE '%:%'");

        Schema::table('branches', fn (Blueprint $t) => $t->unsignedSmallInteger('receipt_width')->default(80)); // millimetres

        // A role that could do everything before this update can do this too.
        $others = array_values(array_diff(AccessControl::allPermissions(), self::NEW));
        $full = DB::table('role_permissions')->whereIn('permission', $others)->groupBy('role_id')->havingRaw('count(*) = ?', [count($others)])->pluck('role_id');
        foreach (self::NEW as $permission) {
            DB::table('role_permissions')->insertOrIgnore($full->map(fn ($id) => ['role_id' => $id, 'permission' => $permission])->all());
        }
    }

    private function document(Blueprint $t): void
    {
        $t->id();
        $t->unsignedBigInteger('company_id');
        $t->unsignedBigInteger('branch_id');
        $t->foreign(['branch_id', 'company_id'])->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
        $t->uuid('client_uuid');
        $t->string('number', 40)->nullable(); // a draft has no number yet
        $t->foreignId('user_id')->constrained()->restrictOnDelete();
        $t->timestamp('created_at')->useCurrent();
        $t->unique(['id', 'company_id']);
        $t->unique(['company_id', 'number']);
        $t->unique(['company_id', 'client_uuid']);
        $t->index(['branch_id', 'id']);
    }

    /** Names and factors are copied, so later product changes never alter an old document. */
    private function line(Blueprint $t, string $parent, string $table, bool $cascade = false): void
    {
        $t->id();
        $t->unsignedBigInteger('company_id');
        $this->ref($t, $parent, $table, $cascade);
        $this->ref($t, 'product_id', 'products');
        $this->ref($t, 'unit_id', 'units');
        $t->string('name');
        $t->string('name_ar')->nullable();
        $t->string('unit_name');
        $t->decimal('factor', 18, 6);
        $t->decimal('quantity', 18, 3);
    }

    private function ref(Blueprint $t, string $column, string $table, bool $cascade = false): void
    {
        $t->unsignedBigInteger($column)->index();
        $t->foreign([$column, 'company_id'])->references(['id', 'company_id'])->on($table)->onDelete($cascade ? 'cascade' : 'restrict');
    }

    public function down(): void
    {
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn('receipt_width'));
        Schema::table('sales', function (Blueprint $t) {
            $t->dropForeign(['sales_document_id', 'company_id']);
            $t->dropForeign(['delivery_id', 'company_id']);
            $t->dropColumn(['sales_document_id', 'delivery_id']);
        });
        foreach (['document_series', 'delivery_lines', 'deliveries', 'sales_document_lines', 'sales_documents'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
