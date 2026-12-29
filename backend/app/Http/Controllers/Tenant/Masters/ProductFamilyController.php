<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\InventoryMovement;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductFamily;
use App\Models\Tenant\ProductUnit;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Inventory\ProductWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Products in several sizes or colours, entered on one page. */
class ProductFamilyController extends MasterController
{
    protected string $model = ProductFamily::class;

    protected string $viewPermission = 'products.view';

    protected string $managePermission = 'products.manage';

    public function __construct(AccessControl $access, private ProductWriter $writer)
    {
        parent::__construct($access);
    }

    protected function query(): Builder
    {
        return ProductFamily::with(['products.units.unit:id,name', 'products.category:id,name,name_ar']);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $family = $this->query()->findOrFail($id);
        $this->authorizeView($request, $family->company_id);

        return response()->json($this->present($family, $request));
    }

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            'name' => ['required', 'string', 'max:100', $this->unique('name', $companyId, $record)],
            'name_ar' => 'nullable|string|max:100',
            'options' => 'required|array|min:1|max:3',
            'options.*.name' => 'required|string|max:30|distinct:ignore_case',
            'options.*.values' => 'required|array|min:1|max:30',
            'options.*.values.*' => 'required|string|max:30',
            'category_id' => ['required', 'integer', $this->ref('categories', $companyId)],
            'brand_id' => ['nullable', 'integer', $this->ref('brands', $companyId)],
            'tax_group_id' => ['required', 'integer', $this->ref('tax_groups', $companyId)],
            'unit_id' => ['required', 'integer', $this->ref('units', $companyId)],
            'price_includes_tax' => 'required|boolean',
            'reorder_level' => 'nullable|numeric|min:0|max:999999999|decimal:0,3',
            'variants' => 'required|array|min:1|max:200',
            'variants.*.id' => 'nullable|integer|distinct',
            'variants.*.values' => 'required|array|min:1|max:3',
            'variants.*.values.*' => 'required|string|max:30',
            'variants.*.sku' => 'nullable|string|max:50|distinct:ignore_case',
            'variants.*.barcode' => 'nullable|string|max:50|distinct',
            'variants.*.selling_price' => 'required|numeric|min:0|max:999999999|decimal:0,3',
            'variants.*.cost_price' => 'nullable|numeric|min:0|max:999999999|decimal:0,4',
            'variants.*.is_active' => 'required|boolean',
        ];
    }

    protected function check(array $data, int $companyId, ?Model $record): void
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        foreach ($data['options'] as $o) {
            if (count(array_unique(array_map(mb_strtolower(...), $o['values']))) !== count($o['values'])) {
                $fail('options', "\"{$o['name']}\" has the same value twice.");
            }
        }
        $own = $record ? $record->products()->with('units')->get()->keyBy('id') : collect();
        if ($record && count($record->options) !== count($data['options'])) {
            $fail('options', 'An option cannot be added or removed any more. You can change its name and its values.');
        }
        $sent = collect($data['variants'])->pluck('id')->filter();
        if ($sent->diff($own->keys())->isNotEmpty() || $own->keys()->diff($sent)->isNotEmpty()) {
            $fail('variants', 'This product was changed in the meantime. Open it again.');
        }
        $seen = [];
        foreach ($data['variants'] as $i => $v) {
            $label = implode(' / ', $v['values']);
            $known = count($v['values']) === count($data['options']);
            foreach ($data['options'] as $j => $o) {
                $known = $known && in_array($v['values'][$j] ?? null, $o['values'], true);
            }
            // A size that is not offered any more stays with its old value, but cannot be sold.
            if ((! $known && $v['is_active']) || count($v['values']) !== count($data['options']) || isset($seen[$label])) {
                $fail("variants.$i.values", "\"$label\" does not fit the options.");
            }
            $seen[$label] = true;
            if (mb_strlen(self::title($data['name'], $v['values'])) > 150 || mb_strlen(self::title($data['name_ar'] ?? '', $v['values'])) > 150) {
                $fail('name', "The name with \"$label\" is too long.");
            }
            if (! empty($v['sku']) && Product::where('company_id', $companyId)->whereRaw('lower(sku) = lower(?)', [$v['sku']])->when($v['id'] ?? null, fn ($q, $id) => $q->whereKeyNot($id))->exists()) {
                $fail("variants.$i.sku", "The SKU {$v['sku']} is already in use.");
            }
            if (! empty($v['barcode']) && ProductUnit::where(['company_id' => $companyId, 'barcode' => $v['barcode']])->where(fn ($q) => $q->where('is_base', false)->orWhereNotIn('product_id', $own->keys()))->exists()) {
                $fail("variants.$i.barcode", "The barcode {$v['barcode']} belongs to another product.");
            }
        }
        if (! array_filter($data['variants'], fn ($v) => $v['is_active'])) {
            $fail('variants', 'Choose at least one size or colour.');
        }
        $unit = $own->first()?->units->firstWhere('is_base', true)?->unit_id;
        if ($unit && $unit !== $data['unit_id'] && InventoryMovement::whereIn('product_id', $own->keys())->exists()) {
            $fail('unit_id', 'This product has stock history, so its basic unit cannot change.');
        }
        if ($unit && $unit !== $data['unit_id'] && $own->contains(fn (Product $p) => $p->units->count() > 1)) {
            $fail('unit_id', 'Some of these have packs, so the basic unit cannot change here.');
        }
    }

    /** @param  ProductFamily  $record */
    protected function save(Model $record, array $data): Model
    {
        $record->fill([...collect($data)->only('company_id', 'name', 'name_ar', 'options')->all(), 'is_active' => true])->save();
        $own = $record->products()->with('units')->get()->keyBy('id');
        // Clear first, so that barcodes and sizes can change places.
        ProductUnit::whereIn('product_id', $own->keys())->where('is_base', true)->update(['barcode' => null]);
        foreach ($own as $p) {
            DB::update('UPDATE products SET variant = ?::jsonb WHERE id = ?', [json_encode(["\u{1}$p->id"]), $p->id]);
        }
        foreach ($data['variants'] as $v) {
            $product = $own[$v['id'] ?? 0] ?? new Product;
            $before = $product->exists ? $this->writer->snapshot(Product::with('units')->find($product->id)) : null;
            if ($before) {
                $before['variant'] = $product->variant;
                $before['units'] = $product->units->map->only('unit_id', 'is_base', 'factor', 'selling_price', 'wholesale_price', 'barcode')->all();
            }
            if ($before) {
                // The database has the placeholder now, so the model must see the size as changed even when it is the same.
                $product->setRawAttributes([...$product->getAttributes(), 'variant' => null], true);
            }
            $base = $product->units->firstWhere('is_base', true);
            $packs = $product->units->where('is_base', false)->map(fn ($u) => [...$u->only('unit_id', 'is_base', 'selling_price', 'wholesale_price', 'barcode'), 'factor' => $u->getRawOriginal('factor')])->values()->all();
            $this->writer->save($product, [
                'company_id' => $record->company_id, 'family_id' => $record->id, 'variant' => $v['values'],
                'name' => self::title($record->name, $v['values']), 'name_ar' => $record->name_ar ? self::title($record->name_ar, $v['values']) : null,
                'type' => 'stock', 'is_active' => $v['is_active'], 'sku' => $v['sku'] ?? null, 'cost_price' => $v['cost_price'] ?? null,
                ...collect($data)->only('category_id', 'brand_id', 'tax_group_id', 'price_includes_tax', 'reorder_level')->all(),
                'units' => [['unit_id' => $data['unit_id'], 'is_base' => true, 'factor' => 1, 'selling_price' => $v['selling_price'], 'wholesale_price' => $base?->wholesale_price, 'barcode' => $v['barcode'] ?? null], ...$packs],
            ]);
            $after = $this->writer->snapshot($product->refresh());
            $changed = $before ? array_flip(array_filter(array_keys($after), fn ($k) => $k !== 'updated_at' && $after[$k] !== ($before[$k] ?? null))) : $after;
            if ($changed) {
                AuditLog::record($before ? 'updated' : 'created', $product, $before ? array_intersect_key($before, $changed) : null, array_intersect_key($after, $changed), $record->company_id);
            }
        }

        return $record->unsetRelation('products');
    }

    protected function present(Model $record, Request $request): array
    {
        /** @var ProductFamily $record */
        $ids = $record->products->pluck('id');
        $costs = $this->access->allowsWithin($request->user(), 'products.manage', $record->company_id) || $this->access->allowsWithin($request->user(), 'purchases.view', $record->company_id);
        $stock = $request->user()->is_owner || $this->access->allows($request->user(), 'inventory.view', Scope::company($record->company_id))
            ? DB::table('stock_balances')->whereIn('product_id', $ids)->groupBy('product_id')->selectRaw('product_id, sum(quantity) AS quantity')->pluck('quantity', 'product_id') : null;
        $first = $record->products->first();

        return [
            ...$record->only('id', 'name', 'name_ar', 'options', 'is_active'), 'category' => $first?->category,
            ...($first ? $first->only('category_id', 'brand_id', 'tax_group_id', 'price_includes_tax', 'reorder_level') : []), 'unit_id' => $first?->units->firstWhere('is_base', true)?->unit_id,
            'variants' => $record->products->map(function (Product $p) use ($costs, $stock) {
                $base = $p->units->firstWhere('is_base', true);

                return [...$p->only('id', 'sku', 'is_active'), 'values' => $p->variant, 'selling_price' => $base?->selling_price, 'barcode' => $base?->barcode,
                    ...($costs ? ['cost_price' => $p->cost_price] : []), 'stock' => $stock ? (float) ($stock[$p->id] ?? 0) : null];
            })->all(),
        ];
    }

    private static function title(string $name, array $values): string
    {
        return "$name - ".implode(' / ', $values);
    }
}
