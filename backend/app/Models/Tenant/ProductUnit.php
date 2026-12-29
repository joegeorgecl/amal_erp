<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductUnit extends Model
{
    protected $fillable = ['company_id', 'product_id', 'unit_id', 'is_base', 'factor', 'selling_price', 'wholesale_price', 'min_price', 'barcode'];

    protected $casts = ['is_base' => 'boolean', 'factor' => 'float', 'selling_price' => 'decimal:3', 'wholesale_price' => 'decimal:3', 'min_price' => 'decimal:3'];

    /** Today's special price in the branch that sells. Only set while a sale is worked out. */
    public ?string $special = null;

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
