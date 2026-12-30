<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class SubscriptionPayment extends Model
{
    use CentralConnection;

    protected $fillable = ['tenant_id', 'plan_id', 'plan_name', 'billing_cycle', 'paid_on', 'amount', 'currency', 'method', 'reference', 'note', 'period_from', 'period_to', 'before', 'super_admin_id', 'voided_at', 'voided_by', 'void_reason'];

    protected $casts = ['paid_on' => 'date:Y-m-d', 'period_from' => 'date:Y-m-d', 'period_to' => 'date:Y-m-d', 'amount' => 'decimal:3', 'before' => 'array', 'voided_at' => 'datetime'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(SuperAdmin::class, 'super_admin_id');
    }

    public function number(): string
    {
        return sprintf('PAY-%06d', $this->id);
    }

    /** What the customer may see. */
    public function receipt(): array
    {
        return [
            'id' => $this->id, 'number' => $this->number(), 'plan' => $this->plan_name,
            ...$this->only('billing_cycle', 'amount', 'currency', 'method', 'reference'),
            'paid_on' => $this->paid_on->toDateString(), 'period_from' => $this->period_from->toDateString(), 'period_to' => $this->period_to->toDateString(),
            'cancelled' => $this->voided_at !== null,
        ];
    }
}
