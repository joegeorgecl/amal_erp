<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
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

    /** Until when the customer can work. Somebody who pays gets a few more days, so that a late payment does not stop the tills. */
    public function worksUntil(): Carbon
    {
        return $this->status === 'active' ? $this->expires_at->copy()->addDays(PlatformSetting::current()->grace_days) : $this->expires_at;
    }

    public function isUsable(): bool
    {
        return $this->status !== 'cancelled' && ($this->expires_at->isFuture() || $this->worksUntil()->isFuture());
    }

    /** trial, active, grace (ended, but still working), expired or cancelled */
    public function state(): string
    {
        return match (true) {
            $this->status === 'cancelled' || $this->expires_at->isFuture() => $this->status,
            default => $this->isUsable() ? 'grace' : 'expired',
        };
    }

    public function standing(): array
    {
        $state = $this->state();
        $days = (int) now()->startOfDay()->diffInDays($this->expires_at->copy()->startOfDay());

        return [
            'state' => $state, 'usable' => ! in_array($state, ['expired', 'cancelled'], true), 'ends_on' => $this->expires_at->toDateString(), 'works_until' => $this->worksUntil()->toDateString(),
            // Less than nothing when it has ended.
            'days_left' => $days,
            'remind' => $state === 'grace' || (in_array($state, ['trial', 'active'], true) && $days <= ($state === 'active' && $this->billing_cycle === 'annual' ? 30 : 7)),
        ];
    }
}
