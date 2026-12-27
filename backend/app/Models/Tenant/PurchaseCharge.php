<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/** Freight, customs or another extra cost on a vendor's invoice. */
class PurchaseCharge extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}
