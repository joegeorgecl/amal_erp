<?php

namespace App\Http\Controllers;

use App\Models\Central\Domain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContextController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $host = strtolower($request->getHost());
        if (in_array($host, config('tenancy.central_domains'), true)) {
            return response()->json(['mode' => 'platform', 'name' => config('app.name')]);
        }
        $tenant = Domain::with('tenant')->where('domain', $host)->where('verification_status', 'verified')->first()?->tenant;

        return $tenant
            ? response()->json(['mode' => 'tenant', 'name' => $tenant->name, 'status' => $tenant->status])
            : response()->json(['mode' => 'unknown', 'name' => null], 404);
    }
}
