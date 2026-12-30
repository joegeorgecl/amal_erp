<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Central\PlatformSetting;
use App\Models\Central\Subscription;
use App\Models\Central\SubscriptionPayment;
use App\Services\Tenancy\PlanLimits;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The owner's own plan: what is used, until when it is paid, how to pay, and earlier payments. */
class SubscriptionController extends Controller
{
    public function show(Request $request, PlanLimits $limits): JsonResponse
    {
        if (! $request->user()->is_owner) {
            throw new ApiException('forbidden', 'Only the owner can see the plan.', 403);
        }
        $sub = Subscription::with('plan')->where('tenant_id', tenant('id'))->firstOrFail();

        return response()->json([
            'shop_id' => tenant('shop_id'), 'business' => tenant('name'), 'plan' => $sub->plan->name, 'billing_cycle' => $sub->billing_cycle, ...$sub->standing(),
            'limits' => $sub->limits(), 'usage' => $limits->usage(), 'seller' => PlatformSetting::current()->seller(),
            'payments' => SubscriptionPayment::where('tenant_id', tenant('id'))->latest('paid_on')->latest('id')->limit(100)->get()->map->receipt(),
        ]);
    }
}
