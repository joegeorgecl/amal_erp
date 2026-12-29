<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An article that is sold in several sizes, colours and so on. */
class ProductFamily extends Model
{
    protected $fillable = ['company_id', 'name', 'name_ar', 'options', 'is_active'];

    protected $casts = ['options' => 'array', 'is_active' => 'boolean'];

    protected $attributes = ['is_active' => true];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'family_id')->orderBy('id');
    }
}
