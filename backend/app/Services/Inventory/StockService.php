<?php

namespace App\Services\Inventory;

use App\Models\Tenant\Branch;
use App\Models\Tenant\InventoryMovement;
use App\Models\Tenant\Product;
use App\Models\Tenant\User;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** The only way to change stock. Call inside a transaction. Goods are valued at their average cost per branch. */
class StockService
{
    public function __construct(public readonly BatchService $batches, public readonly SerialService $serials) {}

    /** Locks the balances in a fixed order, so two sales of the same goods queue up instead of deadlocking. */
    public function lock(Branch $branch, array $productIds): void
    {
        $ids = array_unique($productIds);
        sort($ids);
        foreach ($ids as $id) {
            DB::table('stock_balances')->insertOrIgnore(['company_id' => $branch->company_id, 'branch_id' => $branch->id, 'product_id' => $id]);
        }
        DB::table('stock_balances')->where('branch_id', $branch->id)->whereIn('product_id', $ids)->orderBy('product_id')->lockForUpdate()->get();
    }

    /** How many basic units a quantity of a larger unit contains. */
    public static function base(string $quantity, string|float $factor): string
    {
        return bcadd(bcmul($quantity, number_format((float) $factor, 6, '.', ''), 9), '0.0000005', 6);
    }

    /** @return array{quantity: string, value: string} */
    public function balance(Branch $branch, int $productId): array
    {
        $row = DB::table('stock_balances')->where(['branch_id' => $branch->id, 'product_id' => $productId])->first();

        return ['quantity' => $row->quantity ?? '0', 'value' => $row->value ?? '0'];
    }

    /**
     * Takes goods out and returns what they cost, in the smallest coin.
     *
     * @param  ?array{0: string, 1: int}  $origin  the document that brought these goods, when they go back
     * @param  ?int  $batchId  take only goods of this batch
     * @param  ?list<string>  $serials  which pieces, for products with serial numbers
     */
    public function issue(Branch $branch, Product $product, string $quantity, int $places, string $type, string $sourceType, ?int $sourceId, ?string $note = null, ?array $origin = null, ?int $batchId = null, ?array $serials = null): int
    {
        $this->lock($branch, [$product->id]);
        $balance = $this->balance($branch, $product->id);
        if (bccomp($quantity, $balance['quantity'], 6) > 0) {
            $left = rtrim(rtrim(bcadd($balance['quantity'], '0', 6), '0'), '.');
            throw new ApiException('out_of_stock', "Not enough stock of \"$product->name\". Available: ".($left === '' ? '0' : $left).'.');
        }
        $value = Money::toMinor($balance['value'], $places);
        // The last piece takes whatever value is left, so empty shelves are worth exactly nothing.
        $cost = bccomp($quantity, $balance['quantity'], 6) === 0 ? $value : min($value, Money::mulDiv($value, $quantity, $balance['quantity']));
        $this->serials->issue($branch, $product, $quantity, $balance['quantity'], $type, $sourceType, $sourceId, $serials);
        $batches = $this->batches->take($branch, $product, $quantity, $balance['quantity'], $type, [$origin ?? [$sourceType, $sourceId]], $batchId);
        $this->batches->record($this->move($branch, $product->id, $type, '-'.$quantity, -$cost, $places, $sourceType, $sourceId, $note), $batches);

        return $cost;
    }

    /**
     * @param  list<array{batch_id: int, quantity: string}>  $batches  of new goods, from BatchService::read()
     * @param  list<array{0: string, 1: int}>  $origins  the documents these goods left with, when they come back
     * @param  ?list<string>  $serials
     */
    public function receive(Branch $branch, Product $product, string $quantity, int $value, int $places, string $type, string $sourceType, ?int $sourceId, ?string $note = null, array $batches = [], array $origins = [], ?array $serials = null): InventoryMovement
    {
        $this->lock($branch, [$product->id]);
        $movement = $this->move($branch, $product->id, $type, $quantity, $value, $places, $sourceType, $sourceId, $note);
        $this->serials->receive($branch, $product, $quantity, $type, $sourceType, $sourceId, $serials, $origins);
        $this->batches->record($movement, $batches ?: $this->batches->restore($product, $quantity, $origins));

        return $movement;
    }

    /**
     * The invoice price differs from what the goods were received at. The part still on the shelf changes value;
     * the rest was already sold. Returns how much of the difference went to stock.
     */
    public function revalue(Branch $branch, Product $product, string $received, int $difference, int $places, string $sourceType, int $sourceId): int
    {
        $this->lock($branch, [$product->id]);
        $balance = $this->balance($branch, $product->id);
        $left = bccomp($balance['quantity'], $received, 6) < 0 ? $balance['quantity'] : $received;
        $change = Money::mulDiv(abs($difference), $left, $received);
        $change = $difference < 0 ? -min($change, Money::toMinor($balance['value'], $places)) : $change;
        if ($change !== 0) {
            $this->move($branch, $product->id, 'revaluation', '0', $change, $places, $sourceType, $sourceId, null);
        }

        return $change;
    }

    private function move(Branch $branch, int $productId, string $type, string $quantity, int $value, int $places, string $sourceType, ?int $sourceId, ?string $note): InventoryMovement
    {
        $amount = Money::fromMinor($value, $places);
        DB::update('UPDATE stock_balances SET quantity = quantity + ?, value = value + ? WHERE branch_id = ? AND product_id = ?', [$quantity, $amount, $branch->id, $productId]);
        $user = request()->user();

        return InventoryMovement::create([
            'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'product_id' => $productId, 'type' => $type, 'quantity' => $quantity,
            'value' => $amount, 'source_type' => $sourceType, 'source_id' => $sourceId, 'note' => $note, 'created_by' => $user instanceof User ? $user->id : null,
        ]);
    }
}
