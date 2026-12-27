<?php

namespace App\Http\Middleware;

use App\Support\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CentralOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array(strtolower($request->getHost()), config('tenancy.central_domains'), true)) {
            throw new ApiException('not_found', 'Not found.', 404);
        }

        return $next($request);
    }
}
