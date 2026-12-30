<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A bill that a till made without internet. */
class OfflineBill extends BranchDocument
{
    protected $casts = ['payload' => 'array', 'sold_at' => 'datetime', 'decided_at' => 'datetime', 'created_at' => 'datetime'];

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
