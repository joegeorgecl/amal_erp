<?php

namespace App\Models\Tenant;

use App\Services\Access\Scope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoleAssignment extends Model
{
    protected $fillable = ['user_id', 'role_id', 'company_id', 'branch_id'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function scope(): Scope
    {
        return new Scope($this->company_id, $this->branch_id);
    }
}
