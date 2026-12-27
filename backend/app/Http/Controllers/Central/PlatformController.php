<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\ActivityLog;
use App\Models\Central\Subscription;
use App\Models\Central\Tenant;
use Illuminate\Http\JsonResponse;

class PlatformController extends Controller
{
    public function dashboard(): JsonResponse
    {
        $byStatus = Tenant::query()->toBase()->selectRaw('status, count(*) AS total')->groupBy('status')->pluck('total', 'status');

        $paying = Subscription::with('plan')->where('status', 'active')->where('expires_at', '>', now())
            ->whereIn('tenant_id', Tenant::where('status', 'active')->select('id'))->get();
        $revenue = $paying->groupBy('plan.currency')->map(fn ($subs) => number_format($subs->sum(
            fn ($s) => $s->billing_cycle === 'annual' ? $s->plan->annual_price / 12 : (float) $s->plan->monthly_price
        ), 2, '.', ''));

        return response()->json([
            'tenants' => [
                'total' => $byStatus->sum(),
                'active' => $byStatus['active'] ?? 0,
                'suspended' => $byStatus['suspended'] ?? 0,
                'failed' => $byStatus['failed'] ?? 0,
            ],
            'trials' => Subscription::where('status', 'trial')->where('expires_at', '>', now())->count(),
            'expiring_soon' => Subscription::where('status', '!=', 'cancelled')->whereBetween('expires_at', [now(), now()->addDays(14)])->count(),
            'monthly_revenue' => $revenue,
            'recent_tenants' => Tenant::latest()->limit(5)->get()->map->only('id', 'name', 'status', 'created_at'),
        ]);
    }

    public function activity(): JsonResponse
    {
        return response()->json(ActivityLog::with('admin:id,name')->latest('id')->paginate(50));
    }
}
