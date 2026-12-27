<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money received from or paid to a customer, a vendor or another account. */
class Voucher extends BranchDocument
{
    protected $casts = ['created_at' => 'datetime', 'cancelled_at' => 'datetime'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function partyAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'party_account_id');
    }

    /** The cash or bank account. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
