<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A quotation, a sales order, or an invoice that is not finished yet. */
class SalesDocument extends BranchDocument
{
    /** Offers with a last valid day, used up by the order or invoice made from them. */
    public const OFFERS = ['quotation', 'proforma'];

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
        return in_array($this->type, self::OFFERS, true) && $this->status === 'open' && $this->target_date !== null && $this->target_date < $today;
    }
}
