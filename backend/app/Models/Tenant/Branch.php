<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Branch extends Model
{
    protected $fillable = ['company_id', 'code', 'name', 'name_ar', 'address', 'city', 'phone', 'receipt_header', 'receipt_footer', 'receipt_width', 'document_paper', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    protected $attributes = ['is_active' => true, 'receipt_width' => 80, 'document_paper' => 'a4'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
