<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

class PlatformSetting extends Model
{
    use CentralConnection;

    protected $fillable = ['business_name', 'address', 'phone', 'email', 'vat_number', 'payment_instructions', 'grace_days'];

    protected $casts = ['grace_days' => 'integer'];

    public static function current(): self
    {
        return static::firstOrFail();
    }

    /** What customers may see. */
    public function seller(): array
    {
        return $this->only('business_name', 'address', 'phone', 'email', 'vat_number', 'payment_instructions');
    }
}
