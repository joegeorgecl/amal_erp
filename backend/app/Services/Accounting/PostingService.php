<?php

namespace App\Services\Accounting;

use App\Models\Tenant\Account;
use App\Models\Tenant\Company;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\User;
use App\Services\Companies\Sequence;
use App\Support\ApiException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way into the journal. Sales, purchases, stock and payments will all post through here.
 * Amounts are decimal strings and are added with bcmath, never with floats.
 */
class PostingService
{
    /** Currencies whose smallest coin is a thousandth. */
    private const THREE_DECIMALS = ['BHD', 'KWD', 'OMR'];

    public static function decimals(string $currency): int
    {
        return in_array($currency, self::THREE_DECIMALS, true) ? 3 : 2;
    }

    /**
     * Posts a balanced entry. Posting the same source again returns the first entry, so a retry never doubles it.
     *
     * @param  list<array{account: int|string, debit?: string, credit?: string, customer_id?: ?int, vendor_id?: ?int, description?: ?string}>  $lines
     *                                                                                                                                                 account is an id, or a system key such as 'sales'
     */
    public function post(Company $company, string $date, string $description, string $sourceType, string|int $sourceId, array $lines, ?int $branchId = null, ?int $reversalOf = null): JournalEntry
    {
        return DB::transaction(function () use ($company, $date, $description, $sourceType, $sourceId, $lines, $branchId, $reversalOf) {
            // Two requests for the same source wait for each other instead of colliding.
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["journal:$company->id:$sourceType:$sourceId"]);
            $existing = JournalEntry::where(['company_id' => $company->id, 'source_type' => $sourceType, 'source_id' => (string) $sourceId])->first();
            if ($existing) {
                return $existing->load('lines');
            }

            $this->assertOpen($company, $date);
            $rows = $this->prepare($company, $lines, allowInactive: $reversalOf !== null);
            $user = request()->user();
            $entry = JournalEntry::create([
                'company_id' => $company->id,
                'branch_id' => $branchId,
                'number' => 'JV-'.str_pad((string) Sequence::next($company->id, 'journal'), 6, '0', STR_PAD_LEFT),
                'entry_date' => $date,
                'description' => $description,
                'source_type' => $sourceType,
                'source_id' => (string) $sourceId,
                'reversal_of_id' => $reversalOf,
                'created_by' => $user instanceof User ? $user->id : null,
            ]);
            $entry->lines()->createMany($rows);

            return $entry->load('lines');
        });
    }

    /** Cancels an entry by posting its mirror image. The original stays visible. */
    public function reverse(JournalEntry $entry, string $date, string $reason): JournalEntry
    {
        if ($entry->reversal_of_id !== null) {
            throw new ApiException('not_reversible', 'A reversal cannot itself be reversed. Post a new entry instead.');
        }
        $lines = $entry->lines->map(fn ($l) => [
            'account' => $l->account_id, 'debit' => $l->credit, 'credit' => $l->debit,
            'customer_id' => $l->customer_id, 'vendor_id' => $l->vendor_id, 'description' => $l->description,
        ])->all();

        return $this->post(Company::findOrFail($entry->company_id), $date, "Reversal of $entry->number: $reason", 'reversal', $entry->id, $lines, $entry->branch_id, $entry->id);
    }

    /** Reads the row again with a lock, so a month cannot be closed while an entry for it is being written. */
    private function assertOpen(Company $company, string $date): void
    {
        $until = DB::table('companies')->where('id', $company->id)->sharedLock()->value('closed_until');
        if ($until !== null && $date <= $until) {
            $show = fn (string $day) => implode('/', array_reverse(explode('-', $day)));
            throw new ApiException('month_closed', 'The books are closed up to '.$show($until).', and this belongs to '.$show($date).'. Use a later date, or ask the owner to open the month again under Accounting > Month Closing.');
        }
    }

    private function prepare(Company $company, array $lines, bool $allowInactive): array
    {
        $accounts = Account::where('company_id', $company->id)
            ->where(fn ($q) => $q->whereIn('id', array_filter(array_column($lines, 'account'), is_int(...)))
                ->orWhereIn('system_key', array_filter(array_column($lines, 'account'), is_string(...))))
            ->get();
        $places = self::decimals($company->currency);
        $debit = $credit = '0';
        $rows = [];

        foreach ($lines as $line) {
            $account = $accounts->first(fn ($a) => $a->id === $line['account'] || ($a->system_key !== null && $a->system_key === $line['account']));
            if (! $account || $account->is_group || (! $account->is_active && ! $allowInactive)) {
                throw new ApiException('invalid_account', "The account \"{$line['account']}\" cannot be posted to.");
            }
            $d = $this->amount($line['debit'] ?? '0', $places);
            $c = $this->amount($line['credit'] ?? '0', $places);
            if ((bccomp($d, '0', 3) === 0) === (bccomp($c, '0', 3) === 0)) {
                throw new InvalidArgumentException('Each journal line needs either a debit or a credit.');
            }
            $debit = bcadd($debit, $d, 3);
            $credit = bcadd($credit, $c, 3);
            $rows[] = [
                'company_id' => $company->id, 'account_id' => $account->id, 'debit' => $d, 'credit' => $c,
                'customer_id' => $line['customer_id'] ?? null, 'vendor_id' => $line['vendor_id'] ?? null, 'description' => $line['description'] ?? null,
            ];
        }
        if (count($rows) < 2 || bccomp($debit, $credit, 3) !== 0) {
            throw new ApiException('unbalanced', "Total debit ($debit) must equal total credit ($credit).");
        }

        return $rows;
    }

    private function amount(string $value, int $places): string
    {
        if (! preg_match('/^\d{1,15}(\.\d+)?$/', $value) || bccomp($value, bcadd($value, '0', $places), 10) !== 0) {
            throw new InvalidArgumentException("\"$value\" is not a valid amount with at most $places decimals.");
        }

        return bcadd($value, '0', 3);
    }
}
