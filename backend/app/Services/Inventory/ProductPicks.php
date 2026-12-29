<?php

namespace App\Services\Inventory;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Products as the stock and purchase forms need them: with units, and what one branch has. */
class ProductPicks
{
    public function __construct(private BatchService $batches) {}

    /** @param  Collection<int, Product>  $products */
    public function present(Collection $products, Branch $branch): Collection
    {
        $products->loadMissing(['units.unit', 'taxGroup']);
        $held = DB::table('stock_balances')->where('branch_id', $branch->id)->whereIn('product_id', $products->pluck('id'))->pluck('quantity', 'product_id');
        $batches = $this->batches->held($branch->id, $products->where('tracks_expiry', true)->pluck('id')->all())->groupBy('product_id');

        return $products->map(fn (Product $p) => [
            ...$p->only('id', 'sku', 'name', 'name_ar', 'cost_price', 'tracks_expiry', 'tracks_serials'), 'tax_rate' => $p->taxGroup->rate, 'stock' => (float) ($held[$p->id] ?? 0),
            'batches' => ($batches[$p->id] ?? collect())->map(fn ($b) => ['id' => $b->batch_id, 'number' => $b->number, 'expiry_date' => $b->expiry_date, 'quantity' => (float) $b->quantity]),
            'units' => $p->units->map(fn ($u) => [...$u->only('id', 'unit_id', 'factor', 'barcode', 'is_base'), 'name' => $u->unit->name, 'allows_decimals' => $u->unit->allows_decimals]),
        ]);
    }
}
