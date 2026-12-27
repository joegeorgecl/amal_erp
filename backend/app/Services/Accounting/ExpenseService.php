<?php

namespace App\Services\Accounting;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Expense;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\TaxGroup;
use App\Models\Tenant\User;
use App\Services\Inventory\DocumentLines;
use App\Services\Sales\SaleCalculator;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Rent, electricity, cleaning and the like: paid at once, from cash or a bank account. */
class ExpenseService
{
    public function __construct(private DocumentLines $lines, private PostingService $posting) {}

    public function record(User $user, Branch $branch, array $data): Expense
    {
        return DB::transaction(function () use ($user, $branch, $data) {
            $this->lines->once('expense', $data['uuid']);
            if ($existing = Expense::where(['company_id' => $branch->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $company = $branch->company;
            $places = PostingService::decimals($company->currency);
            $money = fn (int $minor) => Money::fromMinor($minor, $places);
            $account = MoneyAccounts::find($company->id, $data['account_id']);
            $allowed = MoneyAccounts::forExpenses($company->id)->keyBy('id');
            $taxes = TaxGroup::where(['company_id' => $company->id, 'is_active' => true])->get()->keyBy('id');

            $rows = [];
            foreach ($data['lines'] as $l) {
                if (! isset($allowed[$l['account_id']])) {
                    throw new ApiException('invalid_account', 'This kind of expense cannot be used.');
                }
                $tax = isset($l['tax_group_id']) ? ($taxes[$l['tax_group_id']] ?? throw new ApiException('invalid_tax', 'This tax group cannot be used.')) : null;
                $rows[] = [...$l, 'rate' => (string) ($tax->rate ?? '0'), 'category' => $tax->category ?? 'O'];
            }
            $bill = SaleCalculator::calculate(array_map(fn ($l) => ['price' => $l['amount'], 'quantity' => '1', 'discount' => '0', 'rate' => $l['rate'], 'includes_tax' => $data['amounts_include_tax']], $rows), '0', $places);
            if (min(array_column($bill['lines'], 'net')) <= 0) {
                throw new ApiException('invalid_amount', 'Enter an amount on every line.');
            }
            if ($bill['total'] !== Money::toMinor($data['expected_total'], $places)) {
                throw new ApiException('total_changed', 'The total on your screen is out of date. Open the page again.', 409);
            }

            $recoverable = $company->vat_number !== null;
            $expense = Expense::create([
                ...$this->lines->header($user, $branch, $data['uuid'], 'EXP'), 'account_id' => $account->id, 'expense_date' => $data['expense_date'],
                'payee' => $data['payee'] ?? null, 'payee_vat_number' => $data['payee_vat_number'] ?? null, 'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null,
                'amounts_include_tax' => $data['amounts_include_tax'], 'tax_recoverable' => $recoverable,
                'net' => $money($bill['net']), 'tax' => $money($bill['tax']), 'total' => $money($bill['total']),
            ]);
            $entry = [];
            foreach ($rows as $i => $l) {
                $sum = $bill['lines'][$i];
                $expense->lines()->create([
                    'company_id' => $company->id, 'account_id' => $l['account_id'], 'description' => $l['description'] ?? null, 'amount' => $money($sum['gross']),
                    'tax_rate' => $l['rate'], 'tax_category' => $l['category'], 'net' => $money($sum['net']), 'tax' => $money($sum['tax']), 'total' => $money($sum['total']),
                ]);
                $entry[] = ['account' => $l['account_id'], 'debit' => $money($recoverable ? $sum['net'] : $sum['total']), 'description' => $l['description'] ?? null];
            }
            if ($recoverable && $bill['tax'] > 0) {
                $entry[] = ['account' => 'vat_input', 'debit' => $money($bill['tax'])];
            }
            $entry[] = ['account' => $account->id, 'credit' => $money($bill['total'])];
            $this->posting->post($company, $data['expense_date'], "Expense $expense->number".($expense->payee ? ", $expense->payee" : ''), 'expense', $expense->id, $entry, $branch->id);
            AuditLog::record('created', $expense, null, $expense->only('number', 'payee', 'total'), $company->id, $branch->id);

            return $expense;
        });
    }

    public function cancel(User $user, Expense $expense, string $reason): void
    {
        DB::transaction(function () use ($user, $expense, $reason) {
            $expense = Expense::with('branch.company')->lockForUpdate()->findOrFail($expense->id);
            if ($expense->cancelled_at) {
                throw new ApiException('cancelled', 'This expense was already cancelled.');
            }
            $entry = JournalEntry::where(['company_id' => $expense->company_id, 'source_type' => 'expense', 'source_id' => (string) $expense->id])->firstOrFail();
            $this->posting->reverse($entry, $expense->branch->company->today(), $reason);
            $expense->update(['cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
            AuditLog::record('cancelled', $expense, null, ['number' => $expense->number, 'reason' => $reason], $expense->company_id, $expense->branch_id);
        });
    }
}
