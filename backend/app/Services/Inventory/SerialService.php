<?php

namespace App\Services\Inventory;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Product;
use App\Models\Tenant\User;
use App\Support\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Follows every single piece of products with serial numbers. StockService calls this for every movement, while it holds the lock
 * on the balance. Stock from before tracking was switched on has no numbers yet: a number becomes known when its piece is used.
 */
class SerialService
{
    /** Checks for the `serials` of each line of a document. */
    public const RULES = ['lines.*.serials' => 'nullable|array|max:1000', 'lines.*.serials.*' => 'required|string|max:60'];

    /** Where a piece is after it left. */
    private const LEFT = ['sale' => 'sold', 'delivery' => 'sold', 'transfer_out' => 'transit', 'purchase_return' => 'vendor', 'receipt_cancelled' => 'vendor'];

    /** Undoing a document brings back everything on it. */
    private const CANCELLED = ['transfer_cancelled', 'delivery_cancelled'];

    /** Corrections of stock may leave the numbers out, as far as there are pieces without a number. */
    private const CORRECTIONS = ['opening', 'count', 'damage'];

    /**
     * @param  string  $onHand  the stock before these goods left
     * @param  ?list<string>  $numbers
     */
    public function issue(Branch $branch, Product $product, string $quantity, string $onHand, string $type, string $sourceType, ?int $sourceId, ?array $numbers): void
    {
        if (! $product->tracks_serials) {
            return;
        }
        $pieces = $this->pieces($product, $quantity);
        $here = DB::table('serials')->where(['product_id' => $product->id, 'branch_id' => $branch->id, 'status' => 'in_stock']);
        $unnumbered = max(0, (int) $onHand - (clone $here)->count());
        if ($type === 'receipt_cancelled') {
            $numbers = (clone $here)->where(['source_type' => $sourceType, 'source_id' => $sourceId])->orderBy('id')->limit($pieces)->pluck('number')->all();
            if ($pieces - count($numbers) > $unnumbered) {
                throw new ApiException('serial_gone', "Some of \"$product->name\" from this receipt already left. Use a purchase return instead.");
            }
        }
        $numbers = $this->clean($product, $numbers);
        $optional = $type === 'receipt_cancelled' || in_array($type, self::CORRECTIONS, true);
        $rest = $pieces - count($numbers);
        if ($rest < 0 || ($rest > 0 && (! $optional || $rest > $unnumbered))) {
            throw new ApiException('serial_required', "Enter $pieces serial numbers for \"$product->name\". You entered ".count($numbers).'.');
        }
        $unnumbered -= $rest;
        $known = $this->find($product, $numbers);
        foreach ($numbers as $number) {
            $row = $known[$number] ?? null;
            if ($row && $row->status !== 'unknown') {
                if ($row->status !== 'in_stock' || $row->branch_id !== $branch->id) {
                    throw new ApiException('serial_unavailable', "\"$product->name\" with serial number $number is not in stock in this branch.");
                }
            } elseif (--$unnumbered < 0) {
                throw new ApiException('serial_unavailable', "\"$product->name\" with serial number $number is not in stock. Check the number.");
            }
            $this->move($branch, $product, $row, $number, self::LEFT[$type] ?? 'lost', $type, $sourceType, $sourceId);
        }
    }

    /**
     * @param  ?list<string>  $numbers
     * @param  list<array{0: string, 1: int}>  $origins  the documents these goods left with, when they come back
     */
    public function receive(Branch $branch, Product $product, string $quantity, string $type, string $sourceType, ?int $sourceId, ?array $numbers, array $origins): void
    {
        if (! $product->tracks_serials) {
            return;
        }
        if ($origins) {
            $this->back($branch, $product, $quantity, $numbers, $origins, 'in_stock', $type, $sourceType, $sourceId);

            return;
        }
        $pieces = $this->pieces($product, $quantity);
        $numbers = $this->clean($product, $numbers);
        if (count($numbers) > $pieces || (count($numbers) < $pieces && ! in_array($type, self::CORRECTIONS, true))) {
            throw new ApiException('serial_required', "Enter $pieces serial numbers for \"$product->name\". You entered ".count($numbers).'.');
        }
        $known = $this->find($product, $numbers);
        foreach ($numbers as $number) {
            $row = $known[$number] ?? null;
            if ($row && in_array($row->status, ['in_stock', 'transit'], true)) {
                throw new ApiException('serial_exists', "\"$product->name\" with serial number $number is already in stock.");
            }
            $this->move($branch, $product, $row, $number, 'in_stock', $type, $sourceType, $sourceId);
        }
    }

    /** Pieces a customer brought back that are not put on the shelf again. */
    public function discard(Branch $branch, Product $product, string $quantity, string $type, string $sourceType, int $sourceId, ?array $numbers, array $origins): void
    {
        if ($product->tracks_serials) {
            $this->back($branch, $product, $quantity, $numbers, $origins, 'lost', $type, $sourceType, $sourceId);
        }
    }

    /** Pieces that were sent to a branch and never arrived. */
    public function lose(Branch $branch, string $sourceType, int $sourceId): void
    {
        foreach (DB::table('serials')->where(['source_type' => $sourceType, 'source_id' => $sourceId, 'status' => 'transit'])->orderBy('id')->get() as $row) {
            $this->change($branch, $row->id, 'lost', 'transfer_missing', $sourceType, $sourceId);
        }
    }

    /** Tracking was switched on or off, so nobody knows any more which pieces are on the shelf. */
    public function forget(int $productId): void
    {
        DB::table('stock_balances')->where('product_id', $productId)->orderBy('branch_id')->lockForUpdate()->get();
        DB::table('serials')->where('product_id', $productId)->whereIn('status', ['in_stock', 'transit'])->update(['status' => 'unknown']);
    }

    /** @return Collection<int, Collection<int, string>> the numbers on a document, by product */
    public static function of(string $type, ?int $id): Collection
    {
        return DB::table('serial_movements as m')->join('serials as s', 's.id', 'm.serial_id')->where(['m.source_type' => $type, 'm.source_id' => $id])->where('m.type', '!=', 'transfer_missing')
            ->distinct()->orderBy('s.number')->get(['s.product_id', 's.number'])->groupBy('product_id')->map->pluck('number');
    }

    /**
     * The numbers that left with these documents and can still come back, or that came with them and are still here.
     *
     * @param  list<array{0: string, 1: ?int}>  $origins
     */
    public static function open(array $origins, array $statuses = ['sold', 'transit']): Collection
    {
        return self::from($origins, $statuses)->orderBy('number')->get(['product_id', 'number'])->groupBy('product_id')->map->pluck('number');
    }

    /** The pieces of a purchase that are still in its branch, wherever they have been in the meantime. */
    public static function bought(int $branchId, array $origin): Collection
    {
        return DB::table('serials as s')->where(['s.branch_id' => $branchId, 's.status' => 'in_stock'])
            ->whereExists(fn ($q) => $q->from('serial_movements as m')->whereColumn('m.serial_id', 's.id')->where(['m.source_type' => $origin[0], 'm.source_id' => $origin[1]]))
            ->orderBy('number')->get(['product_id', 'number'])->groupBy('product_id')->map->pluck('number');
    }

    /** Shows the numbers of a product once, also when a document has it in two units. */
    public static function onLines(Collection $lines, Collection $byProduct): array
    {
        $seen = [];

        return $lines->mapWithKeys(function ($l) use (&$seen, $byProduct) {
            $first = ! isset($seen[$l->product_id]);
            $seen[$l->product_id] = true;

            return [$l->id => $first ? ($byProduct[$l->product_id] ?? []) : []];
        })->all();
    }

    private static function from(array $origins, array $statuses)
    {
        return DB::table('serials')->whereIn('status', $statuses)->where(function ($q) use ($origins) {
            foreach ($origins as [$type, $id]) {
                $q->orWhere(fn ($q) => $q->where(['source_type' => $type, 'source_id' => $id]));
            }
        });
    }

    private function back(Branch $branch, Product $product, string $quantity, ?array $numbers, array $origins, string $status, string $type, string $sourceType, ?int $sourceId): void
    {
        $out = self::from($origins, ['sold', 'transit'])->where('product_id', $product->id)->orderBy('id')->lockForUpdate()->pluck('id', 'number')->all();
        $pieces = $this->pieces($product, $quantity);
        $numbers = $this->clean($product, $numbers);
        if (! $numbers && ($pieces >= count($out) || in_array($type, self::CANCELLED, true))) {
            // Everything that is still out. Goods that left before tracking have no numbers.
            $numbers = array_map(strval(...), array_slice(array_keys($out), 0, $pieces));
        } elseif (count($numbers) !== min($pieces, count($out))) {
            throw new ApiException('serial_required', "Choose which $pieces serial numbers of \"$product->name\" come back.");
        }
        foreach ($numbers as $number) {
            $id = $out[$number] ?? throw new ApiException('serial_unavailable', "Serial number $number of \"$product->name\" does not belong to this document.");
            $this->change($branch, $id, $status, $type, $sourceType, $sourceId);
        }
    }

    private function pieces(Product $product, string $quantity): int
    {
        if (bccomp($quantity, bcadd($quantity, '0', 0), 6) !== 0) {
            throw new ApiException('invalid_quantity', "\"$product->name\" is counted in whole units only.");
        }

        return (int) $quantity;
    }

    /** @return list<string> scanners and people write the same number differently */
    private function clean(Product $product, ?array $numbers): array
    {
        $numbers = array_values(array_filter(array_map(self::tidy(...), $numbers ?? []), fn ($n) => $n !== ''));
        foreach (array_count_values($numbers) as $number => $times) {
            if ($times > 1) {
                throw new ApiException('serial_twice', "Serial number $number of \"$product->name\" is on the list twice.");
            }
        }

        return $numbers;
    }

    public static function tidy(string $number): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $number));
    }

    private function find(Product $product, array $numbers): Collection
    {
        return DB::table('serials')->where('product_id', $product->id)->whereIn('number', $numbers)->orderBy('id')->lockForUpdate()->get()->keyBy('number');
    }

    private function move(Branch $branch, Product $product, ?object $row, string $number, string $status, string $type, string $sourceType, ?int $sourceId): void
    {
        $id = $row?->id ?? DB::table('serials')->insertGetId(['company_id' => $branch->company_id, 'branch_id' => $branch->id, 'product_id' => $product->id, 'number' => $number, 'status' => $status, 'source_type' => $sourceType, 'source_id' => $sourceId]);
        $this->change($branch, $id, $status, $type, $sourceType, $sourceId);
    }

    private function change(Branch $branch, int $id, string $status, string $type, string $sourceType, ?int $sourceId): void
    {
        $user = request()->user();
        DB::table('serials')->where('id', $id)->update(['branch_id' => $branch->id, 'status' => $status, 'source_type' => $sourceType, 'source_id' => $sourceId, 'moved_at' => now()]);
        DB::table('serial_movements')->insert(['serial_id' => $id, 'branch_id' => $branch->id, 'type' => $type, 'source_type' => $sourceType, 'source_id' => $sourceId, 'created_by' => $user instanceof User ? $user->id : null, 'created_at' => now()]);
    }
}
