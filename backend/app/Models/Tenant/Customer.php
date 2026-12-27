<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    protected $fillable = ['company_id', 'name', 'name_ar', 'code', 'type', 'vat_number', 'registration_number', 'mobile', 'email', 'building_number', 'street', 'district', 'city', 'postal_code', 'country_code', 'price_level', 'credit_limit', 'credit_days', 'is_active'];

    protected $casts = ['is_walk_in' => 'boolean', 'is_active' => 'boolean'];

    protected $attributes = ['is_active' => true];
}
