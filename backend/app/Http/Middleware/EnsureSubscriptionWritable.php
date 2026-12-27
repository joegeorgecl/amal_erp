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
        if (! $request->isMethodSafe() && ! Subscription::where('tenant_id', tenant('id'))->first()?->isUsable()) {
            throw new ApiException('subscription_expired', 'The subscription has expired. You can view your data but not change it.', 402);
        }

        return $next($request);
    }
}
