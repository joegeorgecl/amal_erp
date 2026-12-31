<?php

namespace App\Services\Inventory;

use App\Models\Tenant\Product;
use App\Models\Tenant\ProductUnit;
use App\Services\Companies\Sequence;

/** Saves a product with its units. Used by the product form and by the import. The values must be checked already. */
class ProductWriter
{
    public function __construct(private BatchService $batches, private SerialService $serials, private ProductPhotos $photos) {}

    public const FAMILY_MESSAGE = 'This product is one of several sizes or colours. Change its name, category, brand, tax, reorder level and basic unit in Masters > Sizes & Colours.';

    /** All sizes and colours of an article share these. They are changed on the article, not on one size. */
    public static function changesFamily(Product $product, array $data): bool
    {
        foreach (['name', 'name_ar', 'type', 'category_id', 'brand_id', 'tax_group_id', 'price_includes_tax'] as $column) {
            if (array_key_exists($column, $data) && $data[$column] != $product->{$column}) {
                return true;
            }
        }
        $base = collect($data['units'])->firstWhere('is_base', true);

        return (float) ($data['reorder_level'] ?? 0) !== (float) $product->reorder_level
            || ($base && $base['unit_id'] !== $product->units->firstWhere('is_base', true)?->unit_id);
    }

    public function save(Product $record, array $data): Product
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
        $record->fill($data);
        $switched = $record->exists && $record->isDirty('tracks_expiry');
        $numbered = $record->exists && $record->isDirty('tracks_serials');
        $record->save();
        // The import and the sizes page do not send a picture, so they leave it as it is.
        if (array_key_exists('photo', $data)) {
            $this->photos->save($record, $data['photo']);
        }
        if ($switched) {
            $this->batches->forget($record->id);
        }
        if ($numbered) {
            $this->serials->forget($record->id);
        }

        // Clear first, so that swapping barcodes or the basic unit between rows cannot collide on the way.
        $record->units()->whereNotIn('unit_id', array_column($data['units'], 'unit_id'))->delete();
        ProductUnit::where('product_id', $record->id)->update(['barcode' => null, 'is_base' => false]);
        foreach ($data['units'] as $unit) {
            ProductUnit::updateOrCreate(
                ['product_id' => $record->id, 'unit_id' => $unit['unit_id']],
                [
                    'company_id' => $companyId, 'is_base' => $unit['is_base'], 'factor' => $unit['factor'], 'selling_price' => $unit['selling_price'],
                    'wholesale_price' => $unit['wholesale_price'] ?? null, 'barcode' => $unit['barcode'] ?? null,
                    // The import and the sizes page do not know this price, so they leave it as it is.
                    ...(array_key_exists('min_price', $unit) ? ['min_price' => $unit['min_price']] : []),
                ],
            );
        }

        return $record->unsetRelation('units');
    }

    /** What the audit log keeps. */
    public function snapshot(Product $record): array
    {
        return [
            ...$record->attributesToArray(),
            'units' => $record->units()->get()->map->only('unit_id', 'is_base', 'factor', 'selling_price', 'wholesale_price', 'min_price', 'barcode')->all(),
        ];
    }
}
