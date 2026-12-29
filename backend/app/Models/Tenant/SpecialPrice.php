<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** Lower prices for some days. A customer always gets the lowest price that applies, never a higher one than usual. */
class SpecialPrice extends Model
{
    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(SpecialPriceLine::class)->orderBy('id');
    }

    public function status(string $today): string
    {
        return match (true) {
            ! $this->is_active => 'stopped', $this->ends_on < $today => 'ended', $this->starts_on > $today => 'upcoming', default => 'running'
        };
    }

    /**
     * Today's special prices of a branch, by product unit.
     *
     * @param  ?list<int>  $units  only these
     * @return array<int, string>
     */
    public static function today(Branch $branch, ?array $units = null): array
    {
        $today = $branch->company->today();

        return DB::table('special_prices as s')->join('special_price_lines as l', 'l.special_price_id', 's.id')->where(['s.company_id' => $branch->company_id, 's.is_active' => true])
            ->where('s.starts_on', '<=', $today)->where('s.ends_on', '>=', $today)->where(fn ($q) => $q->whereNull('s.branch_id')->orWhere('s.branch_id', $branch->id))
            ->when($units !== null, fn ($q) => $q->whereIn('l.product_unit_id', $units))
            ->groupBy('l.product_unit_id')->selectRaw('l.product_unit_id, min(l.price) AS price')->pluck('price', 'product_unit_id')->all();
    }
}
