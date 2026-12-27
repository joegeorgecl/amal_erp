<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class Unit extends Model
{
    protected $fillable = ['company_id', 'name', 'name_ar', 'code', 'unit_group_id', 'factor', 'allows_decimals', 'is_active'];

    protected $casts = ['factor' => 'float', 'allows_decimals' => 'boolean', 'is_active' => 'boolean'];

    protected $attributes = ['is_active' => true];
}
