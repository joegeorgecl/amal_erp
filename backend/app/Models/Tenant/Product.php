<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'company_id', 'sku', 'name', 'name_ar', 'description', 'type', 'category_id', 'brand_id', 'tax_group_id',
        'price_includes_tax', 'cost_price', 'reorder_level', 'max_stock', 'is_active', 'family_id', 'variant', 'tracks_expiry', 'tracks_serials', 'warranty_months',
    ];

    // Prices stay decimal strings: binary floats cannot hold money exactly.
    protected $casts = ['price_includes_tax' => 'boolean', 'tracks_expiry' => 'boolean', 'tracks_serials' => 'boolean', 'is_active' => 'boolean', 'cost_price' => 'decimal:4', 'variant' => 'array'];

    protected $attributes = ['is_active' => true, 'tracks_expiry' => false, 'tracks_serials' => false];

    /** Every word must be somewhere in the name or SKU, so "shirt red" finds "T-shirt - M / Red". A barcode must be complete. */
    public function scopeSearch(Builder $query, string $text): void
    {
        $words = array_slice(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 10);
        $query->where(function (Builder $q) use ($words, $text) {
            $q->where(function (Builder $all) use ($words) {
                foreach ($words as $word) {
                    $all->where(fn (Builder $one) => $one->whereLike('name', "%$word%")->orWhereLike('name_ar', "%$word%")->orWhereLike('sku', "%$word%"));
                }
            })->when($words, fn (Builder $q) => $q->orWhereHas('units', fn ($u) => $u->where('barcode', trim($text))));
        });
    }

    public function units(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->orderByDesc('is_base')->orderBy('factor');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function taxGroup(): BelongsTo
    {
        return $this->belongsTo(TaxGroup::class);
    }
}
