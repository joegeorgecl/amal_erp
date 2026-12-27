<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class Account extends Model
{
    public const TYPES = ['asset', 'liability', 'equity', 'income', 'expense'];

    // system_key is not fillable: only company setup creates accounts that postings rely on.
    protected $fillable = ['company_id', 'code', 'name', 'name_ar', 'type', 'parent_id', 'is_group', 'is_active'];

    protected $casts = ['is_group' => 'boolean', 'is_active' => 'boolean'];

    protected $attributes = ['is_group' => false, 'is_active' => true];
}
