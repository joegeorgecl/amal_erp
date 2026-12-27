<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'company_id', 'sku', 'name', 'name_ar', 'description', 'type', 'category_id', 'brand_id', 'tax_group_id',
        'price_includes_tax', 'cost_price', 'reorder_level', 'is_active',
    ];

    // Prices stay decimal strings: binary floats cannot hold money exactly.
    protected $casts = ['price_includes_tax' => 'boolean', 'is_active' => 'boolean', 'cost_price' => 'decimal:4'];

    protected $attributes = ['is_active' => true];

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
