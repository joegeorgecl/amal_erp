<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;

class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase;

    public static function getCustomColumns(): array
    {
        return ['id', 'tenant_code', 'name', 'slug', 'shop_id', 'status', 'contact_name', 'contact_email', 'contact_phone', 'created_at', 'updated_at'];
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function provisioningLogs(): HasMany
    {
        return $this->hasMany(ProvisioningLog::class)->orderBy('id');
    }

    /** Where somebody sets a password. The app puts its own address in front, so the server needs no setting for it. */
    public function activationPath(string $token): string
    {
        return "/activate#$this->shop_id.$token";
    }
}
