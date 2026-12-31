<?php

namespace App\Http\Middleware;

use App\Models\Central\Tenant;
use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens the database of the shop named in the X-Shop-Id header. The number only says where to look: accounts and
 * sign-in tokens are in that database, so a token of one shop is worth nothing with the number of another.
 */
class ResolveTenant
{
    public const HEADER = 'X-Shop-Id';

    public function handle(Request $request, Closure $next): Response
    {
        // The address of a picture has the number in it, because an <img> cannot send headers.
        $id = (string) ($request->route('shop') ?? $request->header(self::HEADER));
        $tenant = preg_match('/^[0-9]{1,9}$/', $id) ? Tenant::where('shop_id', (int) $id)->first() : null;

        if (! $tenant) {
            throw new ApiException('tenant_not_found', 'There is no shop with this Shop ID.', 404);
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
