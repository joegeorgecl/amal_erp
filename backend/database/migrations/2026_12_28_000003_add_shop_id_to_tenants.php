<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Everybody uses one web address, and staff type the number of their shop when they sign in.
 * The old web address names stay in the database, but nothing needs them any more.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE tenants_shop_id_seq START 1001');
        DB::statement('ALTER TABLE tenants ADD COLUMN shop_id integer');
        foreach (DB::table('tenants')->orderBy('created_at')->orderBy('id')->pluck('id') as $id) {
            DB::update("UPDATE tenants SET shop_id = nextval('tenants_shop_id_seq') WHERE id = ?", [$id]);
        }
        DB::statement("ALTER TABLE tenants ALTER COLUMN shop_id SET DEFAULT nextval('tenants_shop_id_seq'), ALTER COLUMN shop_id SET NOT NULL, ADD CONSTRAINT tenants_shop_id_unique UNIQUE (shop_id)");
        DB::statement('ALTER SEQUENCE tenants_shop_id_seq OWNED BY tenants.shop_id');
        DB::statement('ALTER TABLE tenants ALTER COLUMN slug DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement("UPDATE tenants SET slug = 'shop-' || shop_id WHERE slug IS NULL");
        DB::statement('ALTER TABLE tenants ALTER COLUMN slug SET NOT NULL');
        DB::statement('ALTER TABLE tenants DROP COLUMN shop_id');
    }
};
