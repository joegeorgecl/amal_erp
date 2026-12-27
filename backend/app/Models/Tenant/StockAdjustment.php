<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;

class StockAdjustment extends BranchDocument
{
    public function lines(): HasMany
    {
        return $this->hasMany(StockAdjustmentLine::class)->orderBy('id');
    }
}
