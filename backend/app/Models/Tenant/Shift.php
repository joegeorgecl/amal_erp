<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Shift extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['opening_cash' => 'decimal:3', 'expected_cash' => 'decimal:3', 'counted_cash' => 'decimal:3', 'opened_at' => 'datetime', 'closed_at' => 'datetime'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
