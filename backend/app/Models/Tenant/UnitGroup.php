<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class UnitGroup extends Model
{
    protected $fillable = ['company_id', 'name', 'name_ar', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected $attributes = ['is_active' => true];
}
