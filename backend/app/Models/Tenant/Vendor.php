<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class Vendor extends Model
{
    protected $fillable = ['company_id', 'name', 'name_ar', 'code', 'vat_number', 'registration_number', 'mobile', 'email', 'building_number', 'street', 'district', 'city', 'postal_code', 'country_code', 'credit_days', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected $attributes = ['is_active' => true];
}
