<?php

namespace App\Services\Accounting;

use App\Models\Tenant\Account;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Customer;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\Purchase;
use App\Models\Tenant\PurchasePayment;
use App\Models\Tenant\Sale;
use App\Models\Tenant\SalePayment;
use App\Models\Tenant\User;
use App\Models\Tenant\Vendor;
use App\Models\Tenant\Voucher;
use App\Services\Companies\Sequence;
use App\Services\Inventory\DocumentLines;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Money in (receipt) and money out (payment). Money of a customer or vendor can settle invoices;
 * what is not used for an invoice stays on their account and can be used later.
 */
class VoucherService
{
    /** What the payment rows of an invoice call these accounts. */
    private const METHODS = ['cash' => 'cash', 'card_clearing' => 'card'];

    public function __construct(private DocumentLines $lines, private PostingService $posting) {}

    /** @param  array  $data  uuid, type, party_type, party_id, account_id, amount, voucher_date, reference, note, allocations [{invoice_id, amount}] */
    public function record(User $user, Branch $branch, array $data): Voucher
    {
        return DB::transaction(function () use ($user, $branch, $data) {
            $this->lines->once('voucher', $data['uuid']);
            if ($existing = self::existing($branch->company_id, $data['uuid'])) {
                return $existing;
            }
            $places = PostingService::decimals($branch->company->currency);
            $amount = Money::toMinor($data['amount'], $places);
            if ($amount <= 0) {
                throw new ApiException('invalid_amount', 'Enter an amount.');
            }
            $receipt = $data['type'] === 'receipt';
            $account = MoneyAccounts::find($branch->company_id, $data['account_id']);
            $party = $this->party($branch->company_id, $data, $account);
            $voucher = Voucher::create([
                // Not refused for a closed branch: its invoices still have to be settled.
                'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'client_uuid' => $data['uuid'], 'number' => Sequence::number($branch, $receipt ? 'RV' : 'PV'), 'user_id' => $user->id, 'created_at' => now(),
                'type' => $data['type'], 'party_type' => $data['party_type'],
                ['customer' => 'customer_id', 'vendor' => 'vendor_id', 'account' => 'party_account_id'][$data['party_type']] => $party->id,
                'account_id' => $account->id, 'voucher_date' => $data['voucher_date'], 'amount' => Money::fromMinor($amount, $places),
                'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null,
            ]);
            [$money, $other] = $receipt ? ['debit', 'credit'] : ['credit', 'debit'];
            $this->posting->post($branch->company, $data['voucher_date'], ($receipt ? 'Received from ' : 'Paid to ').Str::limit($party->name, 150).", $voucher->number", 'voucher', $voucher->id, [
                ['account' => $account->id, $money => $voucher->amount],
                [
                    'account' => ['customer' => 'accounts_receivable', 'vendor' => 'accounts_payable', 'account' => $party->id][$data['party_type']], $other => $voucher->amount,
                    'customer_id' => $voucher->customer_id, 'vendor_id' => $voucher->vendor_id, 'description' => $voucher->note ? Str::limit($voucher->note, 200) : null,
                ],
            ], $branch->id);
            $this->settle($user, $voucher, $data['allocations'] ?? [], $places);
            AuditLog::record('created', $voucher, null, $voucher->only('number', 'type', 'amount'), $branch->company_id, $branch->id);

            return $voucher;
        });
    }

    public static function existing(int $companyId, string $uuid): ?Voucher
    {
        return Voucher::where(['company_id' => $companyId, 'client_uuid' => $uuid])->first();
    }

    /** The account a payment method stands for. */
    public static function accountFor(int $companyId, string $method): int
    {
        return Account::where(['company_id' => $companyId, 'system_key' => $method === 'card' ? 'card_clearing' : $method])->value('id');
    }

    /** Uses money that was received or paid earlier for invoices. */
    public function allocate(User $user, Voucher $voucher, array $allocations): void
    {
        DB::transaction(function () use ($user, $voucher, $allocations) {
            $voucher = Voucher::with('branch.company')->lockForUpdate()->findOrFail($voucher->id);
            $this->assertOpen($voucher);
            $this->settle($user, $voucher, $allocations, PostingService::decimals($voucher->branch->company->currency));
            AuditLog::record('updated', $voucher, null, ['number' => $voucher->number, 'invoices' => count($allocations)], $voucher->company_id, $voucher->branch_id);
        });
    }

    /** The money did not arrive after all, or the voucher was a mistake. Its invoices are open again. */
    public function cancel(User $user, Voucher $voucher, string $reason): void
    {
        DB::transaction(function () use ($user, $voucher, $reason) {
            $voucher = Voucher::with('branch.company')->lockForUpdate()->findOrFail($voucher->id);
            $this->assertOpen($voucher);
            $today = $voucher->branch->company->today();
            $undo = fn ($p) => ['amount' => bcmul($p->amount, '-1', 3), 'user_id' => $user->id, 'paid_on' => $today];
            $sales = SalePayment::where('voucher_id', $voucher->id)->orderBy('id')->get();
            Sale::whereIn('id', $sales->pluck('sale_id'))->orderBy('id')->lockForUpdate()->get();
            foreach ($sales as $p) {
                SalePayment::create([...$p->only('sale_id', 'method', 'reference', 'voucher_id'), ...$undo($p)]);
            }
            $purchases = PurchasePayment::where('voucher_id', $voucher->id)->orderBy('id')->get();
            Purchase::whereIn('id', $purchases->pluck('purchase_id'))->orderBy('id')->lockForUpdate()->get();
            foreach ($purchases as $p) {
                PurchasePayment::create([...$p->only('company_id', 'purchase_id', 'method', 'reference', 'voucher_id'), ...$undo($p), 'client_uuid' => (string) Str::uuid(), 'created_at' => now()]);
            }
            $entry = JournalEntry::where(['company_id' => $voucher->company_id, 'source_type' => 'voucher', 'source_id' => (string) $voucher->id])->firstOrFail();
            $this->posting->reverse($entry, $today, $reason);
            $voucher->update(['cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            AuditLog::record('cancelled', $voucher, null, ['number' => $voucher->number, 'reason' => $reason], $voucher->company_id, $voucher->branch_id);
        });
    }

    /** @return Collection<int, object> the invoices that were settled, with `amount` */
    public static function settled(Voucher $voucher): Collection
    {
        return $voucher->party_type === 'customer'
            ? DB::table('sale_payments as p')->join('sales as s', 's.id', 'p.sale_id')->where('p.voucher_id', $voucher->id)->where('p.method', '<>', 'credit')->where('p.amount', '>', 0)
                ->groupBy('s.id')->orderBy('s.id')->selectRaw("s.id, s.number, to_char(s.sold_at, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS date, s.total, s.shift_id IS NULL AS is_invoice, sum(p.amount) AS amount")->get()
            : DB::table('purchase_payments as p')->join('purchases as s', 's.id', 'p.purchase_id')->where('p.voucher_id', $voucher->id)->where('p.amount', $voucher->type === 'payment' ? '>' : '<', 0)
                ->groupBy('s.id')->orderBy('s.id')->selectRaw('s.id, s.number, s.vendor_invoice_number, s.invoice_date AS date, s.total, abs(sum(p.amount)) AS amount')->get();
    }

    /** @return Collection<int, object> invoices of this branch that a new voucher could settle, oldest first */
    public static function open(int $branchId, string $type, string $partyType, int $partyId): Collection
    {
        if ($partyType === 'customer') {
            return $type === 'payment' ? collect() : DB::query()->fromSub(DB::table('sales')->where(['branch_id' => $branchId, 'customer_id' => $partyId])
                ->selectRaw("id, number, to_char(sold_at, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS date, due_date, total, (SELECT sum(amount) FROM sale_payments p WHERE p.sale_id = sales.id AND method = 'credit') AS due"), 's')->where('due', '>', 0)->orderBy('id')->get();
        }

        return DB::query()->fromSub(DB::table('purchases')->where(['branch_id' => $branchId, 'vendor_id' => $partyId])->selectRaw('id, number, vendor_invoice_number, invoice_date AS date, due_date, total, total
            - COALESCE((SELECT sum(total) FROM purchase_returns r WHERE r.purchase_id = purchases.id), 0) - COALESCE((SELECT sum(amount) FROM purchase_payments p WHERE p.purchase_id = purchases.id), 0) AS due'), 's')
            ->where('due', $type === 'payment' ? '>' : '<', 0)->orderBy('date')->orderBy('id')->get()->each(fn ($p) => $p->due = ltrim($p->due, '-'));
    }

    private function settle(User $user, Voucher $voucher, array $allocations, int $places): void
    {
        $wanted = [];
        foreach ($allocations as $a) {
            if ($minor = Money::toMinor($a['amount'], $places)) {
                $wanted[$a['invoice_id']] = $minor;
            }
        }
        if (! $wanted) {
            return;
        }
        $used = Money::signed((string) self::settled($voucher)->reduce(fn ($sum, $i) => bcadd($sum, $i->amount, 3), '0'), $places);
        if ($used + array_sum($wanted) > Money::signed($voucher->amount, $places)) {
            throw new ApiException('too_much', 'The invoices add up to more than the amount of money.');
        }
        // Locked first and read afterwards, so two payments never settle the same invoice twice.
        ($voucher->party_type === 'customer' ? Sale::class : Purchase::class)::whereIn('id', array_keys($wanted))->orderBy('id')->lockForUpdate()->get();
        $partyId = $voucher->customer_id ?? $voucher->vendor_id;
        $open = $partyId ? self::open($voucher->branch_id, $voucher->type, $voucher->party_type, $partyId)->keyBy('id') : collect();
        $row = ['method' => self::METHODS[$voucher->account->system_key] ?? 'bank', 'user_id' => $user->id, 'paid_on' => $voucher->voucher_date, 'reference' => $voucher->reference, 'voucher_id' => $voucher->id];
        foreach ($wanted as $id => $minor) {
            $invoice = $open[$id] ?? throw new ApiException('overpaid', 'One of the invoices is no longer open. Open this page again.');
            if ($minor > Money::signed($invoice->due, $places)) {
                throw new ApiException('overpaid', 'Only '.bcadd($invoice->due, '0', $places)." is open on $invoice->number.");
            }
            $money = Money::fromMinor($minor, $places);
            if ($voucher->party_type === 'customer') {
                SalePayment::create([...$row, 'sale_id' => $id, 'amount' => $money]);
                SalePayment::create([...$row, 'sale_id' => $id, 'method' => 'credit', 'amount' => "-$money"]);
            } else {
                PurchasePayment::create([...$row, 'company_id' => $voucher->company_id, 'purchase_id' => $id, 'client_uuid' => (string) Str::uuid(), 'amount' => $voucher->type === 'payment' ? $money : "-$money", 'created_at' => now()]);
            }
        }
    }

    private function assertOpen(Voucher $voucher): void
    {
        if ($voucher->cancelled_at) {
            throw new ApiException('cancelled', 'This payment was already cancelled.');
        }
    }

    private function party(int $companyId, array $data, Account $money): Customer|Vendor|Account
    {
        $party = match ($data['party_type']) {
            'customer' => Customer::where('company_id', $companyId)->find($data['party_id']),
            'vendor' => Vendor::where('company_id', $companyId)->find($data['party_id']),
            'account' => MoneyAccounts::forVouchers($companyId)->firstWhere('id', $data['party_id']),
        };
        if (! $party) {
            throw new ApiException('invalid_party', "This {$data['party_type']} cannot be used here.");
        }
        if ($party instanceof Account && $party->id === $money->id) {
            throw new ApiException('invalid_party', 'Choose two different accounts.');
        }
        if ($party instanceof Customer && $party->is_walk_in && empty($data['allocations'])) {
            throw new ApiException('invalid_party', 'The walk-in customer has no account. Choose a named customer.');
        }

        return $party;
    }
}
