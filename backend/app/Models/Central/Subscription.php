<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class Subscription extends Model
{
    use CentralConnection;

    protected $fillable = ['tenant_id', 'plan_id', 'billing_cycle', 'status', 'starts_at', 'expires_at', 'custom_max_companies', 'custom_max_branches', 'custom_max_users'];

    protected $casts = ['starts_at' => 'datetime', 'expires_at' => 'datetime'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** The agreed limit for this customer, or else the plan's. Null means unlimited. */
    public function limit(string $resource): ?int
    {
        return $this->{"custom_max_$resource"} ?? $this->plan->{"max_$resource"};
    }

    public function limits(): array
    {
        return ['companies' => $this->limit('companies'), 'branches' => $this->limit('branches'), 'users' => $this->limit('users')];
    }

    public function isUsable(): bool
    {
        return $this->status !== 'cancelled' && $this->expires_at->isFuture();
    }
}
