<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One branch asks another for goods. `branch` is the one that asks. */
class StockRequest extends BranchDocument
{
    /** Goods can still be sent for these. */
    public const LIVE = ['open', 'partly'];

    protected $casts = ['created_at' => 'datetime', 'finished_at' => 'datetime'];

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(StockRequestLine::class)->orderBy('id');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(StockTransfer::class)->orderBy('id');
    }
}
