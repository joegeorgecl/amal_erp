<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\InventoryMovement;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductUnit;
use App\Services\Companies\Sequence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductController extends MasterController
{
    protected string $model = Product::class;

    protected string $viewPermission = 'products.view';

    protected string $managePermission = 'products.manage';

    protected array $search = ['name', 'name_ar', 'sku'];

    protected function query(): Builder
    {
        return Product::with(['units.unit:id,name,name_ar,code,allows_decimals', 'category:id,name,name_ar', 'brand:id,name', 'taxGroup:id,name,rate']);
    }

    protected function applySearch(Builder $q, string $search): void
    {
        parent::applySearch($q, $search);
        $q->orWhereHas('units', fn ($u) => $u->where('barcode', $search));
    }

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            ...$this->names(),
            'sku' => ['nullable', 'string', 'max:50', $this->unique('sku', $companyId, $record)],
            'description' => 'nullable|string|max:2000',
            'type' => 'required|in:stock,service',
            'category_id' => ['required', 'integer', $this->ref('categories', $companyId)],
            'brand_id' => ['nullable', 'integer', $this->ref('brands', $companyId)],
            'tax_group_id' => ['required', 'integer', $this->ref('tax_groups', $companyId)],
            'price_includes_tax' => 'required|boolean',
            'cost_price' => 'nullable|numeric|min:0|max:999999999|decimal:0,4',
            'reorder_level' => 'nullable|numeric|min:0|max:999999999|decimal:0,3',
            'units' => 'required|array|min:1|max:10',
            'units.*.unit_id' => ['required', 'integer', 'distinct', $this->ref('units', $companyId)],
            'units.*.is_base' => 'required|boolean',
            'units.*.factor' => 'required|numeric|gt:0|max:999999999|decimal:0,6',
            'units.*.selling_price' => 'required|numeric|min:0|max:999999999|decimal:0,3',
            'units.*.wholesale_price' => 'nullable|numeric|min:0|max:999999999|decimal:0,3',
            'units.*.barcode' => ['nullable', 'string', 'max:50', 'distinct', function ($attribute, $value, $fail) use ($companyId, $record) {
                $other = ProductUnit::where('company_id', $companyId)->where('barcode', $value)->when($record, fn ($q) => $q->where('product_id', '!=', $record->id))->exists();
                if ($other) {
                    $fail("The barcode $value belongs to another product.");
                }
            }],
        ];
    }

    protected function check(array $data, int $companyId, ?Model $record): void
    {
        $base = array_values(array_filter($data['units'], fn ($u) => $u['is_base']));
        if (count($base) !== 1 || (float) $base[0]['factor'] !== 1.0) {
            throw ValidationException::withMessages(['units' => 'Choose exactly one basic unit, with a quantity of 1.']);
        }
        if ($record?->system_key && $data['type'] !== 'service') {
            throw ValidationException::withMessages(['type' => 'The delivery charge is always a service.']);
        }
        if ($record && InventoryMovement::where('product_id', $record->id)->exists()) {
            if ($data['type'] !== $record->type) {
                throw ValidationException::withMessages(['type' => 'This product has stock history, so its type cannot change.']);
            }
            if ($base[0]['unit_id'] !== $record->units->firstWhere('is_base', true)?->unit_id) {
                throw ValidationException::withMessages(['units' => 'This product has stock history, so its basic unit cannot change.']);
            }
        }
    }

    protected function save(Model $record, array $data): Model
    {
        $companyId = $record->company_id ?? $data['company_id'];
        $data['cost_price'] ??= $record->cost_price ?? 0;
        if (empty($data['sku'])) {
            unset($data['sku']);
            while (! $record->sku) {
                $sku = (string) (1000 + Sequence::next($companyId, 'products'));
                if (! Product::where('company_id', $companyId)->where('sku', $sku)->exists()) {
                    $record->sku = $sku;
                }
            }
        }
        parent::save($record, $data);

        // Clear first, so that swapping barcodes or the basic unit between rows cannot collide on the way.
        $record->units()->whereNotIn('unit_id', array_column($data['units'], 'unit_id'))->delete();
        ProductUnit::where('product_id', $record->id)->update(['barcode' => null, 'is_base' => false]);
        foreach ($data['units'] as $unit) {
            ProductUnit::updateOrCreate(
                ['product_id' => $record->id, 'unit_id' => $unit['unit_id']],
                [
                    'company_id' => $companyId, 'is_base' => $unit['is_base'], 'factor' => $unit['factor'], 'selling_price' => $unit['selling_price'],
                    'wholesale_price' => $unit['wholesale_price'] ?? null, 'barcode' => $unit['barcode'] ?? null,
                ],
            );
        }

        return $record->unsetRelation('units');
    }

    /** Gives products without a barcode one of the shop's own. Manufacturers never use numbers that start with 29. */
    public function barcodes(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => 'required|integer', 'unit_ids' => 'required|array|min:1|max:500', 'unit_ids.*' => 'integer|distinct']);
        if (! $this->access->allowsWithin($request->user(), $this->managePermission, (int) $data['company_id'])) {
            $this->access->deny();
        }
        $made = DB::transaction(fn () => ProductUnit::where('company_id', $data['company_id'])->whereIn('id', $data['unit_ids'])->whereNull('barcode')->orderBy('id')->lockForUpdate()->get()
            ->mapWithKeys(function (ProductUnit $unit) {
                do {
                    $code = self::ean13('29'.str_pad((string) Sequence::next($unit->company_id, 'barcodes'), 10, '0', STR_PAD_LEFT));
                } while (ProductUnit::where(['company_id' => $unit->company_id, 'barcode' => $code])->exists());
                $unit->update(['barcode' => $code]);
                AuditLog::record('barcode', $unit->product, null, ['barcode' => $code], $unit->company_id);

                return [$unit->id => $code];
            }));

        return response()->json(['data' => (object) $made->all()]);
    }

    /** Adds the check digit to 12 digits. */
    private static function ean13(string $digits): string
    {
        $sum = 0;
        foreach (str_split($digits) as $i => $d) {
            $sum += (int) $d * ($i % 2 ? 3 : 1);
        }

        return $digits.((10 - $sum % 10) % 10);
    }

    protected function snapshot(Model $record): array
    {
        return [
            ...$record->attributesToArray(),
            'units' => $record->units()->get()->map->only('unit_id', 'is_base', 'factor', 'selling_price', 'wholesale_price', 'barcode')->all(),
        ];
    }

    protected function present(Model $record, Request $request): array
    {
        $out = $record->toArray();
        $user = $request->user();
        // Cashiers can see products but not what the shop paid for them.
        if (! $this->access->allowsWithin($user, 'products.manage', $record->company_id) && ! $this->access->allowsWithin($user, 'purchases.view', $record->company_id)) {
            unset($out['cost_price']);
        }

        return $out;
    }
}
