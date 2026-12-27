<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class ProvisioningLog extends Model
{
    use CentralConnection;

    public const UPDATED_AT = null;

    protected $table = 'tenant_provisioning_logs';

    protected $fillable = ['tenant_id', 'operation', 'status', 'error_message'];
}
