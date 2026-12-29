<?php

namespace App\Services\Inventory;

use App\Models\Tenant\Branch;
use App\Models\Tenant\InventoryMovement;
use App\Models\Tenant\Product;
use App\Support\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which part of the stock expires when, for products that track it. StockService calls this for every movement, while it holds
 * the lock on the balance. Stock without a date (from before tracking was switched on) counts as the oldest.
 */
class BatchService
{
    /** Goods that go to a customer. These may not be expired. */
    private const SELLING = ['sale', 'delivery'];

    /** Checks for the `batches` of each line of a document. */
    public const RULES = [
        'lines.*.batches' => 'nullable|array|max:20', 'lines.*.batches.*.expiry_date' => 'required|date_format:Y-m-d|after:2000-01-01|before:2100-01-01',
        'lines.*.batches.*.number' => 'nullable|string|max:60', 'lines.*.batches.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'],
    ];

    /**
     * Splits a line over the batches that were typed in. One batch without a quantity takes the whole line.
     *
     * @return list<array{batch_id: int, quantity: string}> in basic units
     */
    public function read(Branch $branch, Product $product, ?array $input, string $quantity, string|float $factor, bool $required = true): array
    {
        if (! $product->tracks_expiry) {
            return [];
        }
        if (! $input) {
            return $required ? throw new ApiException('expiry_required', "Enter the expiry date of \"$product->name\".") : [];
        }
        $given = '0';
        $left = StockService::base($quantity, $factor);
        $out = [];
        foreach (array_values($input) as $i => $b) {
            $part = $b['quantity'] ?? (count($input) === 1 ? $quantity : throw new ApiException('batch_quantity', "Enter the quantity of each expiry date of \"$product->name\"."));
            if ($required && $b['expiry_date'] < $branch->company->today()) {
                throw new ApiException('already_expired', "\"$product->name\" with this date is already expired. Check the expiry date.");
            }
            $given = bcadd($given, $part, 3);
            $base = $i === count($input) - 1 ? $left : StockService::base($part, $factor);
            $left = bcsub($left, $base, 6);
            $out[] = ['batch_id' => $this->batch($product, $b['expiry_date'], $b['number'] ?? null), 'quantity' => $base];
        }
        if (bccomp($given, $quantity, 3) !== 0) {
            throw new ApiException('batch_quantity', "The quantities per expiry date of \"$product->name\" do not add up to ".(float) $quantity.'.');
        }

        return $out;
    }

    /**
     * Decides which batches leave: first those that came with the same document, then the oldest. The rest of the quantity has no date.
     *
     * @param  list<array{0: string, 1: ?int}>  $origins
     * @return list<array{batch_id: int, quantity: string, origin: array}>
     */
    public function take(Branch $branch, Product $product, string $quantity, string $onHand, string $type, array $origins, ?int $batchId = null): array
    {
        if (! $product->tracks_expiry) {
            return [];
        }
        $today = $branch->company->today();
        $held = $this->held($branch->id, [$product->id]);
        $left = $held->pluck('quantity', 'batch_id')->all();
        $undated = bcsub($onHand, $held->reduce(fn ($sum, $b) => bcadd($sum, $b->quantity, 6), '0'), 6);
        $undated = bccomp($undated, '0', 6) > 0 ? $undated : '0';
        $out = [];
        $use = function (int|string $id, string $limit, array $origin) use (&$quantity, &$left, &$out) {
            $part = array_reduce([$limit, $left[$id] ?? '0'], fn ($a, $b) => bccomp($a, $b, 6) < 0 ? $a : $b, $quantity);
            if (bccomp($part, '0', 6) > 0) {
                $out[] = ['batch_id' => $id, 'quantity' => '-'.$part, 'origin' => $origin];
                $quantity = bcsub($quantity, $part, 6);
                $left[$id] = bcsub($left[$id], $part, 6);
            }
        };
        $own = end($origins);
        if ($batchId !== null) {
            $use($batchId, $quantity, $own);

            return bccomp($quantity, '0', 6) === 0 ? $out : throw new ApiException('out_of_stock', "There is less of \"$product->name\" with this expiry date.");
        }
        foreach ($origins as $origin) {
            foreach ($this->outstanding($product->id, $origin) as $id => $net) {
                $use($id, $net, $origin);
            }
        }
        [$expired, $fresh] = $held->partition(fn ($b) => $b->expiry_date < $today)->map(fn ($part) => $part->pluck('batch_id')->all())->all();
        $order = match (true) {
            in_array($type, self::SELLING, true) => [0, ...$fresh],
            $type === 'damage' => [...$expired, 0, ...$fresh],
            default => [0, ...$fresh, ...$expired],
        };
        foreach ($order as $id) {
            if ($id !== 0) {
                $use($id, $quantity, $own);
            } else {
                $quantity = bccomp($quantity, $undated, 6) > 0 ? bcsub($quantity, $undated, 6) : '0';
            }
        }
        if (bccomp($quantity, '0', 6) > 0) {
            throw new ApiException('expired_stock', "The rest of \"$product->name\" is expired and cannot be sold. Take it out of stock in Inventory > Expiry Dates.");
        }

        return $out;
    }

    /**
     * Goods that come back belong to the batches they left with, the one that expires first before the others.
     *
     * @param  list<array{0: string, 1: ?int}>  $origins
     * @return list<array{batch_id: int, quantity: string, origin: array}>
     */
    public function restore(Product $product, string $quantity, array $origins): array
    {
        $out = [];
        foreach ($product->tracks_expiry ? $origins : [] as $origin) {
            foreach ($this->outstanding($product->id, $origin) as $id => $net) {
                $gone = bcmul($net, '-1', 6);
                $part = bccomp($gone, $quantity, 6) < 0 ? $gone : $quantity;
                if (bccomp($part, '0', 6) > 0) {
                    $out[] = ['batch_id' => $id, 'quantity' => $part, 'origin' => $origin];
                    $quantity = bcsub($quantity, $part, 6);
                }
            }
        }

        return $out;
    }

    /** @param  list<array{batch_id: int, quantity: string, origin?: array}>  $parts */
    public function record(InventoryMovement $movement, array $parts): void
    {
        foreach ($parts as $p) {
            [$type, $id] = $p['origin'] ?? [$movement->source_type, $movement->source_id];
            DB::table('batch_movements')->insert(['movement_id' => $movement->id, 'batch_id' => $p['batch_id'], 'product_id' => $movement->product_id, 'quantity' => $p['quantity'], 'origin_type' => $type, 'origin_id' => $id]);
            $this->change($movement->company_id, $movement->branch_id, $movement->product_id, $p['batch_id'], $p['quantity']);
        }
    }

    /** Gives stock another expiry date: goods that had none yet, or a typing mistake. The quantity in stock stays the same. */
    public function setDate(Branch $branch, Product $product, ?int $from, string $quantity, string $date, ?string $number): void
    {
        $held = $this->held($branch->id, [$product->id]);
        $available = $from === null
            ? bcsub(DB::table('stock_balances')->where(['branch_id' => $branch->id, 'product_id' => $product->id])->value('quantity') ?? '0', $held->reduce(fn ($sum, $b) => bcadd($sum, $b->quantity, 6), '0'), 6)
            : ($held->firstWhere('batch_id', $from)->quantity ?? '0');
        if (bccomp($quantity, $available, 6) > 0) {
            throw new ApiException('out_of_stock', "There is less of \"$product->name\" with this expiry date.");
        }
        if ($from !== null) {
            $this->change($branch->company_id, $branch->id, $product->id, $from, '-'.$quantity);
        }
        $this->change($branch->company_id, $branch->id, $product->id, $this->batch($product, $date, $number), $quantity);
    }

    /** Tracking was switched on or off, so the dates known so far no longer say anything about what is on the shelf. */
    public function forget(int $productId): void
    {
        DB::table('stock_balances')->where('product_id', $productId)->orderBy('branch_id')->lockForUpdate()->get();
        DB::table('batch_balances')->where('product_id', $productId)->delete();
    }

    /** What is in a branch, the first to expire first. */
    public function held(int $branchId, array $productIds): Collection
    {
        return DB::table('batch_balances')->join('batches', 'batches.id', 'batch_id')->where('branch_id', $branchId)->whereIn('batch_balances.product_id', $productIds)->where('quantity', '>', 0)
            ->orderBy('expiry_date')->orderBy('batch_id')->get(['batch_id', 'batch_balances.product_id', 'quantity', 'expiry_date', 'number']);
    }

    /** @return Collection<int, string> expired quantity by product, which is in stock but cannot be sold */
    public function expired(Branch $branch): Collection
    {
        return DB::table('batch_balances')->join('batches', 'batches.id', 'batch_id')->join('products', 'products.id', 'batches.product_id')->where('products.tracks_expiry', true)
            ->where('branch_id', $branch->id)->where('expiry_date', '<', $branch->company->today())->groupBy('batches.product_id')->selectRaw('batches.product_id, sum(quantity) AS quantity')->pluck('quantity', 'product_id');
    }

    /** The batches of a document, for its page and print: a list per product. */
    public static function of(string $type, ?int $id): Collection
    {
        return self::texts(fn ($q) => $q->where(['m.source_type' => $type, 'm.source_id' => $id]), 'm.product_id');
    }

    public static function texts(callable $where, string $key): Collection
    {
        return DB::table('batch_movements as x')->join('inventory_movements as m', 'm.id', 'x.movement_id')->join('batches as b', 'b.id', 'x.batch_id')->tap($where)
            ->groupBy('m.type', $key, 'b.id')->orderBy('b.expiry_date')->orderBy('b.id')->selectRaw("$key AS key, m.type, b.id, b.number, b.expiry_date, abs(sum(x.quantity)) AS quantity")->get()
            ->groupBy('key')->map(fn ($rows) => $rows->unique('id')->map(fn ($r) => ['id' => $r->id, 'number' => $r->number, 'expiry_date' => $r->expiry_date, 'quantity' => (float) $r->quantity])->values());
    }

    /** @return array<int, string> net quantity by batch that this document brought (positive) or still has out (negative), the first to expire first */
    private function outstanding(int $productId, array $origin): array
    {
        return DB::table('batch_movements')->join('batches', 'batches.id', 'batch_id')->where(['origin_type' => $origin[0], 'origin_id' => $origin[1], 'batch_movements.product_id' => $productId])
            ->groupBy('batch_id', 'expiry_date')->orderBy('expiry_date')->orderBy('batch_id')->selectRaw('batch_id, sum(quantity) AS net')->pluck('net', 'batch_id')->all();
    }

    private function batch(Product $product, string $date, ?string $number): int
    {
        $key = ['product_id' => $product->id, 'expiry_date' => $date, 'number' => trim((string) $number)];
        DB::table('batches')->insertOrIgnore(['company_id' => $product->company_id, ...$key]);

        return DB::table('batches')->where($key)->value('id');
    }

    private function change(int $companyId, int $branchId, int $productId, int $batchId, string $quantity): void
    {
        DB::table('batch_balances')->insertOrIgnore(['company_id' => $companyId, 'branch_id' => $branchId, 'product_id' => $productId, 'batch_id' => $batchId]);
        DB::update('UPDATE batch_balances SET quantity = quantity + ? WHERE branch_id = ? AND batch_id = ?', [$quantity, $branchId, $batchId]);
    }
}
