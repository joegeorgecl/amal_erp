<?php

namespace App\Services\Accounting;

use App\Models\Tenant\Account;
use App\Support\ApiException;
use Illuminate\Support\Collection;

/** Which accounts hold money, and which accounts people may use by hand. */
class MoneyAccounts
{
    /** Stock is worth what the stock records say, so only those may change these accounts. */
    public const STOCK = ['inventory', 'goods_in_transit', 'goods_delivered', 'goods_received'];

    /** @return Collection<int, Account> the active accounts inside the group of the cash account */
    public static function all(int $companyId): Collection
    {
        $accounts = Account::where('company_id', $companyId)->orderBy('code')->get();
        $inside = [];
        $add = function (int $group) use (&$add, &$inside, $accounts) {
            foreach ($accounts->where('parent_id', $group) as $a) {
                $inside[] = $a->id;
                if ($a->is_group) {
                    $add($a->id);
                }
            }
        };
        if ($group = $accounts->firstWhere('system_key', 'cash')?->parent_id) {
            $add($group);
        }

        return $accounts->filter(fn (Account $a) => ! $a->is_group && $a->is_active && (in_array($a->id, $inside, true) || in_array($a->system_key, ['cash', 'bank', 'card_clearing'], true)))->values();
    }

    public static function find(int $companyId, int $id): Account
    {
        return self::all($companyId)->firstWhere('id', $id) ?? throw new ApiException('invalid_account', 'Choose one of your cash or bank accounts.');
    }

    /** @return Collection<int, Account> what an expense can be recorded under */
    public static function forExpenses(int $companyId): Collection
    {
        $money = self::all($companyId)->pluck('id')->all();

        return Account::where(['company_id' => $companyId, 'is_group' => false, 'is_active' => true])->whereNull('system_key')->whereIn('type', ['expense', 'asset'])->whereNotIn('id', $money)
            ->orderByRaw("type = 'asset'")->orderBy('code')->get();
    }

    /** @return Collection<int, Account> the other side of a receipt or payment that is not from a customer or vendor */
    public static function forVouchers(int $companyId): Collection
    {
        return Account::where(['company_id' => $companyId, 'is_group' => false, 'is_active' => true])
            ->where(fn ($q) => $q->whereNull('system_key')->orWhereNotIn('system_key', [...self::STOCK, 'accounts_receivable', 'accounts_payable']))->orderBy('code')->get();
    }
}
