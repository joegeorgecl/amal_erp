<?php

namespace App\Services\Tenancy;

use App\Models\Central\ActivityLog;
use App\Models\Central\Plan;
use App\Models\Central\Subscription;
use App\Models\Central\SubscriptionPayment;
use App\Models\Central\SuperAdmin;
use App\Models\Central\Tenant;
use App\Support\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** What a customer pays for the software. A payment moves the end of the subscription. */
class SubscriptionBilling
{
    private const STATE = ['plan_id', 'billing_cycle', 'status', 'starts_at', 'expires_at'];

    public function pay(Tenant $tenant, array $data, SuperAdmin $admin): SubscriptionPayment
    {
        return $this->locked($tenant->id, function (Subscription $sub) use ($tenant, $data, $admin) {
            // The new end was worked out from this end. It also stops the same payment from being recorded twice.
            if ($sub->expires_at->toDateString() !== CarbonImmutable::parse($data['current_end'])->toDateString()) {
                throw new ApiException('subscription_changed', 'This subscription was changed in the meantime, perhaps by this same payment. Close this form and look at the payments first.', 409);
            }
            // Days that are still left are kept, and days used after the end are part of the new period.
            $from = $sub->isUsable() ? $sub->expires_at->copy()->addDay()->startOfDay() : now()->startOfDay();
            $until = CarbonImmutable::parse($data['paid_until'])->endOfDay();
            if ($until->lte($from) || $until->isPast()) {
                throw new ApiException('invalid_period', 'The new end date must be later than the current end date and today.');
            }
            $plan = Plan::findOrFail($data['plan_id']);
            $before = $this->state($sub);
            $sub->update(['plan_id' => $plan->id, 'billing_cycle' => $data['billing_cycle'], 'status' => 'active', 'expires_at' => $until]);
            unset($data['current_end'], $data['paid_until']);
            $payment = SubscriptionPayment::create([
                ...$data, 'tenant_id' => $tenant->id, 'plan_name' => $plan->name, 'period_from' => $from, 'period_to' => $until, 'before' => $before, 'super_admin_id' => $admin->id,
            ]);
            ActivityLog::record('payment.recorded', $tenant->id, ['number' => $payment->number(), 'amount' => "$payment->currency $payment->amount", 'until' => $until->toDateString()]);

            return $payment;
        });
    }

    /** Takes a payment back. Returns whether the subscription went back too: not if it was changed after the payment. */
    public function cancel(SubscriptionPayment $payment, string $reason, SuperAdmin $admin): bool
    {
        return $this->locked($payment->tenant_id, function (Subscription $sub) use ($payment, $reason, $admin) {
            $payment->refresh();
            if ($payment->voided_at) {
                throw new ApiException('already_cancelled', 'This payment is already cancelled.', 409);
            }
            $payment->update(['voided_at' => now(), 'voided_by' => $admin->id, 'void_reason' => $reason]);
            $untouched = $sub->status === 'active' && $sub->plan_id === $payment->plan_id && $sub->billing_cycle === $payment->billing_cycle
                && $sub->expires_at->toDateString() === $payment->period_to->toDateString();
            if ($untouched) {
                $sub->update($payment->before);
            }
            ActivityLog::record('payment.cancelled', $payment->tenant_id, ['number' => $payment->number(), 'reason' => $reason, 'subscription_restored' => $untouched]);

            return $untouched;
        });
    }

    private function locked(string $tenantId, callable $work): mixed
    {
        return DB::connection(config('tenancy.database.central_connection'))->transaction(
            fn () => $work(Subscription::where('tenant_id', $tenantId)->lockForUpdate()->firstOrFail()),
        );
    }

    private function state(Subscription $sub): array
    {
        return array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v, $sub->only(self::STATE));
    }
}
