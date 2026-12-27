<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase, HasDomains;

    public static function getCustomColumns(): array
    {
        return ['id', 'tenant_code', 'name', 'slug', 'status', 'contact_name', 'contact_email', 'contact_phone', 'created_at', 'updated_at'];
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function provisioningLogs(): HasMany
    {
        return $this->hasMany(ProvisioningLog::class)->orderBy('id');
    }

    /** Link to a page of the React app on this tenant's primary domain. */
    public function frontendUrl(string $path = '/'): string
    {
        $domain = $this->domains()->where('verification_status', 'verified')->orderByDesc('is_primary')->value('domain');
        $port = config('platform.frontend_port');

        return config('platform.frontend_scheme').'://'.$domain.($port ? ":$port" : '').$path;
    }
}
