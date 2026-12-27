<?php

namespace App\Services\Accounting;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Company;
use App\Models\Tenant\Customer;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\Vendor;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** What a customer or vendor owed, or was owed, before the shop started with this system. One amount for each of them. */
class OpeningBalances
{
    private const SOURCE = 'opening_balance';

    public function __construct(private PostingService $posting) {}

    /** @return array{amount: string, advance: bool, date: ?string} `advance`: the other way round, such as a customer who paid too much */
    public function current(Customer|Vendor $party): array
    {
        $entry = $this->entry($party);
        $line = $entry?->lines->first(fn ($l) => $l->customer_id !== null || $l->vendor_id !== null);
        if (! $line) {
            return ['amount' => '0.000', 'advance' => false, 'date' => null];
        }
        $debit = bccomp($line->debit, '0', 3) > 0;

        return ['amount' => $debit ? $line->debit : $line->credit, 'advance' => $debit !== ($party instanceof Customer), 'date' => $entry->entry_date->toDateString()];
    }

    /** A posted entry cannot be edited. The old one is cancelled on its own date, so it leaves no trace in any balance. */
    public function set(Customer|Vendor $party, string $amount, bool $advance, string $date): void
    {
        if ($party instanceof Customer && $party->is_walk_in) {
            throw new ApiException('invalid_party', 'The walk-in customer has no account. Choose a named customer.');
        }
        DB::transaction(function () use ($party, $amount, $advance, $date) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['opening:'.$this->key($party)]);
            $company = Company::findOrFail($party->company_id);
            $places = PostingService::decimals($company->currency);
            $amount = Money::fromMinor(Money::toMinor($amount, $places), $places);
            $before = $this->current($party);
            $after = ['amount' => $amount, 'advance' => $advance, 'date' => $date];
            $none = bccomp($amount, '0', 3) === 0;
            if ($before === $after || ($none && $before['date'] === null)) {
                return; // the same form sent twice
            }
            if ($old = $this->entry($party)) {
                $this->posting->reverse($old, $old->entry_date->toDateString(), 'Opening balance changed');
            }
            if (! $none) {
                $customer = $party instanceof Customer;
                [$own, $other] = $customer !== $advance ? ['debit', 'credit'] : ['credit', 'debit'];
                $this->posting->post($company, $date, "Opening balance of $party->name", self::SOURCE, $this->key($party).':'.($this->entries($party)->count() + 1), [
                    ['account' => $customer ? 'accounts_receivable' : 'accounts_payable', $own => $amount, $customer ? 'customer_id' : 'vendor_id' => $party->id],
                    ['account' => 'opening_balance', $other => $amount],
                ]);
            }
            AuditLog::record('updated', $party, ['opening_balance' => $before], ['opening_balance' => $after], $company->id);
        });
    }

    private function entry(Customer|Vendor $party): ?JournalEntry
    {
        return $this->entries($party)->with('lines')->whereNotExists(fn ($q) => $q->from('journal_entries as r')->whereColumn('r.reversal_of_id', 'journal_entries.id'))->first();
    }

    private function entries(Customer|Vendor $party)
    {
        return JournalEntry::where(['company_id' => $party->company_id, 'source_type' => self::SOURCE])->whereLike('source_id', $this->key($party).':%');
    }

    private function key(Customer|Vendor $party): string
    {
        return ($party instanceof Customer ? 'customer' : 'vendor').":$party->id";
    }
}
