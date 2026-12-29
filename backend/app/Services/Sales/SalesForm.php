<?php

namespace App\Services\Sales;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Delivery;
use App\Models\Tenant\JournalLine;
use App\Models\Tenant\Product;
use App\Models\Tenant\SalesDocument;
use App\Models\Tenant\SpecialPrice;
use App\Models\Tenant\User;
use App\Services\Accounting\PostingService;
use App\Services\Inventory\BatchService;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What the forms for invoices, quotations and orders need to know. */
class SalesForm
{
    /** @param  Collection<int, Product>  $products */
    public function products(Collection $products, int $branchId): Collection
    {
        $products->loadMissing(['units.unit', 'taxGroup']);
        $branch = Branch::with('company')->find($branchId);
        $expired = app(BatchService::class)->expired($branch);
        $special = SpecialPrice::today($branch, $products->flatMap(fn ($p) => $p->units->pluck('id'))->all());
        $held = DB::table('stock_balances')->where('branch_id', $branchId)->whereIn('product_id', $products->pluck('id'))->pluck('quantity', 'product_id');

        return $products->map(fn (Product $p) => [
            ...$p->only('id', 'sku', 'name', 'name_ar', 'tracks_serials'), 'tax_rate' => $p->taxGroup->rate, 'includes_tax' => $p->price_includes_tax,
            // Expired goods are still on the shelf, but cannot be sold.
            'stock' => $p->type === 'stock' ? (float) bcsub($held[$p->id] ?? '0', $expired[$p->id] ?? '0', 6) : null,
            'units' => $p->units->map(fn ($u) => [
                ...$u->only('id', 'unit_id', 'factor', 'barcode', 'is_base', 'selling_price', 'wholesale_price', 'min_price'), 'special_price' => $special[$u->id] ?? null, 'name' => $u->unit->name, 'allows_decimals' => $u->unit->allows_decimals,
            ]),
        ]);
    }

    /** @param  Collection<int, Customer>  $customers */
    public function customers(Collection $customers): Collection
    {
        $owed = JournalLine::whereIn('customer_id', $customers->pluck('id'))->groupBy('customer_id')->selectRaw('customer_id, sum(debit - credit) AS owed')->pluck('owed', 'customer_id');

        return $customers->map(fn (Customer $c) => [
            ...$c->only('id', 'code', 'name', 'name_ar', 'mobile', 'vat_number', 'type', 'price_level', 'credit_limit', 'credit_days', 'is_walk_in'), 'owed' => $owed[$c->id] ?? '0',
        ]);
    }

    /** @return Collection<int, User> active people of this company, to choose who made the sale */
    public static function sellers(int $companyId): Collection
    {
        return User::where('is_active', true)->where(fn ($q) => $q->where('is_owner', true)
            ->orWhereHas('assignments', fn ($a) => $a->whereNull('company_id')->orWhere('company_id', $companyId)))->orderBy('name')->get(['id', 'name']);
    }

    /**
     * Fills a form from a document: all of a quotation or draft, what is left of an order, or the goods of one delivery.
     * Discounts are shared out by quantity, rounded down so that the parts never give more than was agreed.
     */
    public function fill(SalesDocument $document, ?Delivery $delivery): array
    {
        $branch = $document->branch;
        $places = PostingService::decimals($branch->company->currency);
        $taken = $delivery || $document->type !== 'order' ? [] : self::fulfilled($document->id);
        $delivered = $delivery?->lines->keyBy(fn ($l) => self::key($l));
        $products = $this->products(Product::whereIn('id', $document->lines->pluck('product_id'))->get(), $branch->id)->keyBy('id');
        $lines = [];
        $part = $whole = 0;
        foreach ($document->lines as $l) {
            $quantity = $delivered ? ($delivered[self::key($l)]->quantity ?? '0') : bcsub($l->quantity, $taken[self::key($l)] ?? '0', 3);
            $whole += self::value($l->unit_price, $l->quantity, $l->discount, $places);
            if (bccomp($quantity, '0', 3) <= 0) {
                continue;
            }
            $discount = bcdiv(bcmul($l->discount, $quantity, 6), $l->quantity, $places);
            $part += self::value($l->unit_price, $quantity, $discount, $places);
            $product = $products[$l->product_id];
            $unit = collect($product['units'])->firstWhere('unit_id', $l->unit_id);
            $lines[] = ['product' => $product, 'unit' => $unit['id'] ?? null, 'name' => $l->name, 'quantity' => $quantity, 'price' => $l->unit_price, 'discount' => $discount];
        }

        return [
            'branch_id' => $branch->id, 'number' => $delivery->number ?? $document->number, 'customer' => $document->customer ? $this->customers(collect([$document->customer]))[0] : null,
            ...$document->only('type', 'document_date', 'target_date', 'reference', 'note', 'terms', 'salesperson_id'), 'lines' => $lines,
            'discount' => $whole > 0 ? bcdiv(bcmul($document->discount, (string) $part, 6), (string) $whole, $places) : '0',
        ];
    }

    /** @return array<string, string> quantity of each product and unit of an order that was delivered or invoiced */
    public static function fulfilled(int $orderId): array
    {
        return DB::query()->fromSub(
            DB::table('delivery_lines')->join('deliveries', 'deliveries.id', 'delivery_id')->where('sales_document_id', $orderId)->whereNull('cancelled_at')->select('product_id', 'unit_id', 'quantity')
                ->unionAll(DB::table('sale_lines')->join('sales', 'sales.id', 'sale_id')->where('sales_document_id', $orderId)->whereNull('delivery_id')->select('product_id', 'unit_id', 'quantity')), 'done')
            ->groupBy('product_id', 'unit_id')->selectRaw("product_id || '-' || unit_id AS key, sum(quantity) AS quantity")->pluck('quantity', 'key')->all();
    }

    /** A document has each product and unit only once. */
    public static function key(object $line): string
    {
        return "$line->product_id-$line->unit_id";
    }

    public static function plain(string $quantity): string
    {
        return rtrim(rtrim(bcadd($quantity, '0', 3), '0'), '.');
    }

    /** Price times quantity less the line discount, in the smallest coin. */
    public static function value(string $price, string $quantity, string $discount, int $places): int
    {
        return Money::mulDiv(bcmul($price, $quantity, 6), bcpow('10', (string) $places), 1) - Money::toMinor($discount, $places);
    }
}
