<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class ActivityLog extends Model
{
    use CentralConnection;

    public const UPDATED_AT = null;

    protected $table = 'platform_activity_logs';

    protected $fillable = ['super_admin_id', 'tenant_id', 'action', 'details', 'ip'];

    protected $casts = ['details' => 'array'];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(SuperAdmin::class, 'super_admin_id');
    }

    public static function record(string $action, ?string $tenantId = null, array $details = []): void
    {
        $user = request()->user();

        static::create([
            'super_admin_id' => $user instanceof SuperAdmin ? $user->id : null,
            'tenant_id' => $tenantId,
            'action' => $action,
            'details' => $details ?: null,
            'ip' => request()->ip(),
        ]);
    }
}
