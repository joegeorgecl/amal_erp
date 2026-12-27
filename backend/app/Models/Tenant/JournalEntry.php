<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Written only by PostingService. The database refuses any later change. */
class JournalEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['entry_date' => 'date:Y-m-d'];

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
