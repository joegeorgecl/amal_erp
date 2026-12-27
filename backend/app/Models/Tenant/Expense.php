<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Expense extends BranchDocument
{
    protected $casts = ['created_at' => 'datetime', 'cancelled_at' => 'datetime', 'amounts_include_tax' => 'boolean', 'tax_recoverable' => 'boolean'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ExpenseLine::class)->orderBy('id');
    }
}
