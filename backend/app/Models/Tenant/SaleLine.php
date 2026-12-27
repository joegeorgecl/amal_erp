<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SaleLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['price_includes_tax' => 'boolean', 'quantity' => 'decimal:3', 'tax_rate' => 'float'];

    public function returned(): HasMany
    {
        return $this->hasMany(SaleReturnLine::class);
    }
}
