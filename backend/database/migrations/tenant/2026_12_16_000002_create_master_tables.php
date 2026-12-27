<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master data belongs to one company. Every reference between these tables includes company_id,
 * so the database itself refuses to mix the records of two companies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $t) {
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('key');
            $t->unsignedBigInteger('last_value');
            $t->primary(['company_id', 'key']);
        });

        $this->master('tax_groups', function (Blueprint $t) {
            $t->decimal('rate', 6, 3);
            $t->char('category', 1); // ZATCA / UN 5305: S standard, Z zero rated, E exempt, O outside scope
            $t->string('exemption_reason')->nullable();
        });

        $this->master('unit_groups', fn (Blueprint $t) => null);

        $this->master('units', function (Blueprint $t) {
            $t->string('code', 10);
            $t->unsignedBigInteger('unit_group_id');
            // How many of the group's basic unit this is. Null when it differs per product, such as a carton.
            $t->decimal('factor', 18, 6)->nullable();
            $t->boolean('allows_decimals')->default(false);
            $this->ref($t, 'unit_group_id', 'unit_groups');
            $t->unique(['company_id', 'code']);
        });

        $this->master('brands', fn (Blueprint $t) => null);

        $this->master('categories', function (Blueprint $t) {
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('tax_group_id')->nullable();
            $this->ref($t, 'tax_group_id', 'tax_groups');
        }, uniqueName: false);
        Schema::table('categories', fn (Blueprint $t) => $this->ref($t, 'parent_id', 'categories'));
        DB::statement('CREATE UNIQUE INDEX categories_name_unique ON categories (company_id, COALESCE(parent_id, 0), lower(name))');

        $this->master('products', function (Blueprint $t) {
            $t->string('sku', 50);
            $t->text('description')->nullable();
            $t->string('type')->default('stock'); // stock, service
            $t->unsignedBigInteger('category_id');
            $t->unsignedBigInteger('brand_id')->nullable();
            $t->unsignedBigInteger('tax_group_id');
            $t->boolean('price_includes_tax')->default(true);
            $t->decimal('cost_price', 18, 4)->default(0); // per basic unit, before tax
            $t->decimal('reorder_level', 18, 3)->nullable();
            $this->ref($t, 'category_id', 'categories');
            $this->ref($t, 'brand_id', 'brands');
            $this->ref($t, 'tax_group_id', 'tax_groups');
            $t->unique(['company_id', 'sku']);
            $t->index(['company_id', 'name']);
        }, uniqueName: false);

        // The units a product is sold in, each with its own price and barcode.
        Schema::create('product_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('product_id');
            $t->unsignedBigInteger('unit_id');
            $t->boolean('is_base')->default(false);
            $t->decimal('factor', 18, 6); // how many basic units it contains
            $t->decimal('selling_price', 18, 3);
            $t->decimal('wholesale_price', 18, 3)->nullable();
            $t->string('barcode', 50)->nullable();
            $t->timestamps();
            $t->foreign(['product_id', 'company_id'])->references(['id', 'company_id'])->on('products')->cascadeOnDelete();
            $this->ref($t, 'unit_id', 'units');
            $t->unique(['product_id', 'unit_id']);
            $t->unique(['company_id', 'barcode']);
        });
        DB::statement('CREATE UNIQUE INDEX product_units_one_base ON product_units (product_id) WHERE is_base');
        DB::statement('ALTER TABLE product_units ADD CONSTRAINT product_units_factor CHECK (factor > 0 AND (NOT is_base OR factor = 1))');

        foreach (['customers', 'vendors'] as $table) {
            $this->master($table, function (Blueprint $t) use ($table) {
                $t->string('code', 30);
                $t->string('vat_number', 50)->nullable();
                $t->string('registration_number', 50)->nullable();
                $t->string('mobile', 30)->nullable();
                $t->string('email')->nullable();
                // Split up because Saudi e-invoices need each part separately.
                $t->string('building_number', 20)->nullable();
                $t->string('street')->nullable();
                $t->string('district')->nullable();
                $t->string('city')->nullable();
                $t->string('postal_code', 20)->nullable();
                $t->char('country_code', 2)->nullable();
                if ($table === 'customers') {
                    $t->string('type')->default('B2C'); // B2B, B2C
                    $t->string('price_level')->default('retail'); // retail, wholesale
                    $t->decimal('credit_limit', 18, 3)->nullable(); // null: no limit set
                    $t->boolean('is_walk_in')->default(false);
                }
                $t->unique(['company_id', 'code']);
                $t->index(['company_id', 'mobile']);
            }, uniqueName: false);
        }
        DB::statement('CREATE UNIQUE INDEX customers_one_walk_in ON customers (company_id) WHERE is_walk_in');
    }

    private function master(string $name, callable $columns, bool $uniqueName = true): void
    {
        Schema::create($name, function (Blueprint $t) use ($columns) {
            $t->id();
            $t->foreignId('company_id')->constrained()->cascadeOnDelete();
            $t->string('name');
            $t->string('name_ar')->nullable();
            $columns($t);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['id', 'company_id']); // target of the composite foreign keys
        });
        if ($uniqueName) {
            DB::statement("CREATE UNIQUE INDEX {$name}_name_unique ON $name (company_id, lower(name))");
        }
    }

    private function ref(Blueprint $t, string $column, string $table): void
    {
        $t->foreign([$column, 'company_id'])->references(['id', 'company_id'])->on($table)->restrictOnDelete();
        $t->index($column);
    }

    public function down(): void
    {
        foreach (['vendors', 'customers', 'product_units', 'products', 'categories', 'brands', 'units', 'unit_groups', 'tax_groups', 'document_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
