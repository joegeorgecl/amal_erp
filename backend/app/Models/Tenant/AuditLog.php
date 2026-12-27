<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['before' => 'array', 'after' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function record(string $action, Model $entity, ?array $before = null, ?array $after = null, ?int $companyId = null, ?int $branchId = null): void
    {
        $user = request()->user();

        static::create([
            'user_id' => $user instanceof User ? $user->id : null,
            'action' => $action,
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'entity_type' => strtolower(class_basename($entity)),
            'entity_id' => $entity->getKey(),
            'before' => $before,
            'after' => $after,
            'ip' => request()->ip(),
        ]);
    }
}
