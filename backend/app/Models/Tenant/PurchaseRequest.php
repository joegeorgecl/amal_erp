<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Staff of a branch ask for goods to be bought. */
class PurchaseRequest extends BranchDocument
{
    /** Purchase orders can be made from these. */
    public const LIVE = ['approved', 'partly'];

    protected $casts = ['created_at' => 'datetime', 'decided_at' => 'datetime'];

    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseRequestLine::class)->orderBy('id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class)->orderBy('id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
