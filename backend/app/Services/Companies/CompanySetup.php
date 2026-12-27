<?php

namespace App\Services\Companies;

use App\Models\Tenant\Account;
use App\Models\Tenant\Category;
use App\Models\Tenant\Company;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Product;
use App\Models\Tenant\TaxGroup;
use App\Models\Tenant\Unit;
use App\Models\Tenant\UnitGroup;
use Illuminate\Support\Facades\DB;

/** Gives a company everything it needs to start. Safe to run again: it fills only the parts that are empty. */
class CompanySetup
{
    public function run(Company $company): void
    {
        DB::transaction(function () use ($company) {
            $id = $company->id;
            $defaults = config('company_defaults');

            if (! $company->branches()->exists()) {
                $company->branches()->create(['code' => 'MAIN', 'name' => 'Main Branch', 'name_ar' => 'الفرع الرئيسي']);
            }
            if (! TaxGroup::where('company_id', $id)->exists()) {
                foreach ($defaults['tax_groups'][$company->country_code] ?? $defaults['tax_groups']['*'] as [$name, $ar, $rate, $category, $reason]) {
                    TaxGroup::create(['company_id' => $id, 'name' => $name, 'name_ar' => $ar, 'rate' => $rate, 'category' => $category, 'exemption_reason' => $reason]);
                }
            }
            if (! UnitGroup::where('company_id', $id)->exists()) {
                foreach ($defaults['units'] as $group => [$ar, $units]) {
                    $g = UnitGroup::create(['company_id' => $id, 'name' => $group, 'name_ar' => $ar]);
                    foreach ($units as [$code, $name, $unitAr, $factor, $decimals]) {
                        Unit::create(['company_id' => $id, 'unit_group_id' => $g->id, 'code' => $code, 'name' => $name, 'name_ar' => $unitAr, 'factor' => $factor, 'allows_decimals' => $decimals]);
                    }
                }
            }
            if (! Category::where('company_id', $id)->exists()) {
                Category::create(['company_id' => $id, 'name' => 'General', 'name_ar' => 'عام']);
            }
            if (! Customer::where('company_id', $id)->where('is_walk_in', true)->exists()) {
                $walkIn = new Customer(['company_id' => $id, 'code' => 'WALKIN', 'name' => 'Walk-in Customer', 'name_ar' => 'عميل نقدي', 'type' => 'B2C']);
                $walkIn->is_walk_in = true;
                $walkIn->save();
            }
            if (! Account::where('company_id', $id)->exists()) {
                $ids = [];
                foreach ($defaults['accounts'] as [$code, $name, $ar, $type, $parent, $group, $key]) {
                    $account = new Account(['company_id' => $id, 'code' => $code, 'name' => $name, 'name_ar' => $ar, 'type' => $type, 'parent_id' => $parent ? $ids[$parent] : null, 'is_group' => $group]);
                    $account->system_key = $key;
                    $account->save();
                    $ids[$code] = $account->id;
                }
            }
            // Accounts the system needs that were added after this company was created.
            $existing = Account::where('company_id', $id)->get();
            foreach ($defaults['accounts'] as [$code, $name, $ar, $type, $parent, , $key]) {
                if ($key === null || $existing->contains('system_key', $key)) {
                    continue;
                }
                $account = new Account(['company_id' => $id, 'code' => $existing->contains('code', $code) ? "$code-S" : $code, 'name' => $existing->contains('name', $name) ? "$name (system)" : $name,
                    'name_ar' => $ar, 'type' => $type, 'parent_id' => $existing->first(fn ($a) => $a->code === $parent && $a->is_group)?->id, 'is_group' => false]);
                $account->system_key = $key;
                $account->save();
            }
            $this->deliveryCharge($id);
        });
    }

    /** The delivery charge is a service like any other, so tax, returns and reports treat it correctly. */
    private function deliveryCharge(int $id): void
    {
        $category = Category::where('company_id', $id)->orderBy('id')->value('id');
        $tax = TaxGroup::where('company_id', $id)->orderByDesc('rate')->orderBy('id')->value('id');
        $unit = Unit::where('company_id', $id)->orderByRaw("code = 'PCS' DESC")->orderBy('id')->value('id');
        if (! $category || ! $tax || ! $unit || Product::where(['company_id' => $id, 'system_key' => 'delivery'])->exists()) {
            return;
        }
        $sku = 'DELIVERY';
        while (Product::where(['company_id' => $id, 'sku' => $sku])->exists()) {
            $sku .= '-S';
        }
        $product = new Product(['company_id' => $id, 'sku' => $sku, 'name' => 'Delivery charge', 'name_ar' => 'رسوم التوصيل', 'type' => 'service', 'category_id' => $category,
            'tax_group_id' => $tax, 'price_includes_tax' => true, 'cost_price' => 0]);
        $product->system_key = 'delivery';
        $product->save();
        $product->units()->create(['company_id' => $id, 'unit_id' => $unit, 'is_base' => true, 'factor' => 1, 'selling_price' => 0]);
    }
}
