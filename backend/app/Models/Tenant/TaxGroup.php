<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class TaxGroup extends Model
{
    protected $fillable = ['company_id', 'name', 'name_ar', 'rate', 'category', 'exemption_reason', 'is_active'];

    protected $casts = ['rate' => 'float', 'is_active' => 'boolean'];

    protected $attributes = ['is_active' => true];
}
