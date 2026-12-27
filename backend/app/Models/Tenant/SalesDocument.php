<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A quotation, a sales order, or an invoice that is not finished yet. */
class SalesDocument extends BranchDocument
{
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesperson(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SalesDocumentLine::class)->orderBy('id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class)->orderBy('id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class)->orderBy('id');
    }

    public function isExpired(string $today): bool
    {
        return $this->type === 'quotation' && $this->status === 'open' && $this->target_date !== null && $this->target_date < $today;
    }
}
