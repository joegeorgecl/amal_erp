<?php

namespace App\Http\Middleware;

use App\Models\Central\Domain;
use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Picks the tenant from the request's domain. Nothing the client sends in the body can change it. */
class ResolveTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = Domain::with('tenant')
            ->where('domain', strtolower($request->getHost()))
            ->where('verification_status', 'verified')
            ->first()?->tenant;

        if (! $tenant) {
            throw new ApiException('tenant_not_found', 'No business is registered at this address.', 404);
        }
        if (in_array($tenant->status, ['provisioning', 'failed'], true)) {
            throw new ApiException('tenant_not_ready', 'This business is still being set up.', 503);
        }
        if ($tenant->status !== 'active') {
            throw new ApiException('tenant_suspended', 'This account is suspended. Please contact support.', 403);
        }

        tenancy()->initialize($tenant);
        try {
            return $next($request);
        } finally {
            tenancy()->end();
        }
    }
}
