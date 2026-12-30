<?php

namespace App\Http\Middleware;

use App\Models\Central\Subscription;
use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** An expired subscription makes the business read-only, so its data stays available. */
class EnsureSubscriptionWritable
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }
        $sub = Subscription::where('tenant_id', tenant('id'))->first();
        // A bill that was made without internet before the end is taken: the customer has paid and gone.
        $madeAt = $request->is('api/v1/offline-bills') ? now()->subMilliseconds(max(0, $request->integer('sent_at') - $request->integer('sold_at'))) : now();
        if (! $sub || $sub->status === 'cancelled' || $sub->worksUntil()->lt($madeAt)) {
            throw new ApiException('subscription_expired', 'The subscription has expired. You can view your data but not change it.', 402);
        }

        return $next($request);
    }
}
