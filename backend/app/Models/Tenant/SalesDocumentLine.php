<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class SalesDocumentLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['price_includes_tax' => 'boolean'];
}
