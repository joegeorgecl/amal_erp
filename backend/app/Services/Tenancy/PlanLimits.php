<?php

namespace App\Services\Tenancy;

use App\Models\Central\Subscription;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\User;
use App\Support\ApiException;
use Illuminate\Support\Facades\DB;

class PlanLimits
{
    private const MODELS = ['companies' => Company::class, 'branches' => Branch::class, 'users' => User::class];

    /** Call inside a transaction, before adding or reactivating a record. */
    public function assertCanAdd(string $resource): void
    {
        // Serialises concurrent requests so two of them cannot both take the last free place.
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["limit:$resource"]);

        $limit = Subscription::with('plan')->where('tenant_id', tenant('id'))->first()?->limit($resource);
        if ($limit !== null && self::MODELS[$resource]::where('is_active', true)->count() >= $limit) {
            throw new ApiException('plan_limit', "Your plan allows $limit active $resource. Upgrade the plan to add more.");
        }
    }

    public function usage(): array
    {
        return array_map(fn ($model) => $model::where('is_active', true)->count(), self::MODELS);
    }
}
