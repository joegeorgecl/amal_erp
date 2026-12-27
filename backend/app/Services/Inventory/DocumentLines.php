<?php

namespace App\Services\Inventory;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductUnit;
use App\Models\Tenant\Unit;
use App\Models\Tenant\User;
use App\Services\Accounting\PostingService;
use App\Services\Companies\Sequence;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What purchase and stock documents have in common. */
class DocumentLines
{
    public function __construct(private PostingService $posting) {}

    /** Two copies of the same request wait for each other, so the second finds what the first recorded. */
    public function once(string $kind, string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["$kind:$key"]);
    }

    public function header(User $user, Branch $branch, string $uuid, string $kind): array
    {
        if (! $branch->is_active || ! $branch->company->is_active) {
            throw new ApiException('branch_inactive', 'This branch is no longer active.');
        }

        return ['company_id' => $branch->company_id, 'branch_id' => $branch->id, 'client_uuid' => $uuid, 'number' => Sequence::number($branch, $kind), 'user_id' => $user->id, 'created_at' => now()];
    }

    /** Looks up the product and unit of each line. Only goods that are kept in stock can be used. */
    public function fromUnits(int $companyId, array $input): array
    {
        $units = ProductUnit::with(['product.taxGroup', 'unit'])->where('company_id', $companyId)->whereIn('id', array_column($input, 'product_unit_id'))->get()->keyBy('id');

        return array_map(function (array $l) use ($units) {
            $unit = $units[$l['product_unit_id'] ?? 0] ?? null;
            if (! $unit || ! $unit->product->is_active || $unit->product->type !== 'stock') {
                throw new ApiException('product_unavailable', $unit ? "\"{$unit->product->name}\" cannot be used here." : 'A product or unit no longer exists.');
            }
            $this->checkDecimals($unit->unit, $unit->product->name, $l['quantity']);

            return [...$l, 'product' => $unit->product, 'unit_id' => $unit->unit_id, 'name' => $unit->product->name, 'name_ar' => $unit->product->name_ar, 'unit_name' => $unit->unit->name, 'factor' => $unit->getRawOriginal('factor')];
        }, $input);
    }

    public function row(array $line): array
    {
        return [
            'company_id' => $line['product']->company_id, 'product_id' => $line['product']->id, 'unit_id' => $line['unit_id'], 'name' => $line['name'], 'name_ar' => $line['name_ar'],
            'unit_name' => $line['unit_name'], 'factor' => $line['factor'], 'quantity' => $line['quantity'],
        ];
    }

    /** @return Collection<int, Product> */
    public function products(array $ids): Collection
    {
        return Product::with('taxGroup')->whereIn('id', $ids)->get()->keyBy('id');
    }

    public function checkWhole(int $unitId, string $name, string $quantity): void
    {
        $this->checkDecimals(Unit::find($unitId), $name, $quantity);
    }

    private function checkDecimals(Unit $unit, string $name, string $quantity): void
    {
        if (! $unit->allows_decimals && bccomp($quantity, bcadd($quantity, '0', 0), 3) !== 0) {
            throw new ApiException('invalid_quantity', "\"$name\" is counted in whole units only.");
        }
    }

    /**
     * Posts amounts in the smallest coin, by system account: positive is debit, negative is credit, zero is left out.
     *
     * @param  array<string, int>  $amounts
     */
    public function post(Branch $branch, string $date, string $description, string $source, int $id, int $places, array $amounts, ?int $vendorId = null): void
    {
        $lines = [];
        foreach (array_filter($amounts) as $account => $amount) {
            $lines[] = ['account' => $account, $amount > 0 ? 'debit' : 'credit' => Money::fromMinor(abs($amount), $places), 'vendor_id' => $account === 'accounts_payable' ? $vendorId : null];
        }
        if ($lines) {
            $this->posting->post($branch->company, $date, $description, $source, $id, $lines, $branch->id);
        }
    }
}
