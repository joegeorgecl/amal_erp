<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Role extends Model
{
    protected $fillable = ['company_id', 'name', 'description'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    public function permissionRows(): HasMany
    {
        return $this->hasMany(RolePermission::class);
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return $this->permissionRows->pluck('permission')->sort()->values()->all();
    }

    public function syncPermissions(array $permissions): void
    {
        DB::table('role_permissions')->where('role_id', $this->id)->delete();
        DB::table('role_permissions')->insert(array_map(
            fn ($p) => ['role_id' => $this->id, 'permission' => $p],
            array_values(array_unique($permissions)),
        ));
        $this->unsetRelation('permissionRows');
    }
}
