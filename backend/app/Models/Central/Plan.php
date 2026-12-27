<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class Plan extends Model
{
    use CentralConnection;

    protected $fillable = ['name', 'monthly_price', 'annual_price', 'currency', 'trial_days', 'max_companies', 'max_branches', 'max_users', 'features', 'is_active'];

    protected $casts = ['features' => 'array', 'is_active' => 'boolean', 'monthly_price' => 'decimal:2', 'annual_price' => 'decimal:2'];
}
