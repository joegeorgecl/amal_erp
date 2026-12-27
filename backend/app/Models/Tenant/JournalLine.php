<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class JournalLine extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['debit' => 'decimal:3', 'credit' => 'decimal:3'];
}
