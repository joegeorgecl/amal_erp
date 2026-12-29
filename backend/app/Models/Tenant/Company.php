<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Company extends Model
{
    protected $fillable = [
        'name', 'name_ar', 'registration_number', 'vat_number', 'country_code', 'currency',
        'financial_year_start_month', 'address', 'city', 'phone', 'email', 'sales_terms', 'is_active', 'round_to', 'round_mode',
        ...self::BANK,
    ];

    /** Shown on invoices, so customers know where to pay. */
    public const BANK = ['bank_name', 'bank_account_name', 'bank_account_number', 'bank_iban', 'bank_swift'];

    protected $casts = ['is_active' => 'boolean', 'closed_until' => 'date:Y-m-d'];

    protected $attributes = ['is_active' => true, 'country_code' => 'SA', 'currency' => 'SAR', 'financial_year_start_month' => 1, 'round_to' => '0.000', 'round_mode' => 'nearest'];

    public function timezone(): string
    {
        return config('company_defaults.timezones')[$this->country_code] ?? 'UTC';
    }

    /** Today's date where the company is, for accounting. */
    public function today(): string
    {
        return now($this->timezone())->toDateString();
    }

    /** The last day to pay for somebody who gets so many days from $date. */
    public static function dueAfter(string $date, ?int $days): ?string
    {
        return $days === null ? null : Carbon::parse($date)->addDays($days)->toDateString();
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }
}
