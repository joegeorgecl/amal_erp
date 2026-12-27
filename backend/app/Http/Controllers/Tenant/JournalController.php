<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Account;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\Customer;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\JournalLine;
use App\Models\Tenant\User;
use App\Models\Tenant\Vendor;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Accounting\MoneyAccounts;
use App\Services\Accounting\PostingService;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Every accounting entry of a company. People can add their own and reverse those; the others follow from documents. */
class JournalController extends DocumentController
{
    public function __construct(AccessControl $access, private PostingService $posting)
    {
        parent::__construct($access);
    }

    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request, 'accounting.view');
        $filter = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'manual' => 'boolean']);
        $search = $this->search($request);
        $query = JournalEntry::where('company_id', $company->id)->withSum('lines as total', 'debit')
            ->when($request->boolean('manual'), fn ($q) => $q->where(fn ($q) => $q->where('source_type', 'manual')->orWhereIn('reversal_of_id', JournalEntry::where('company_id', $company->id)->where('source_type', 'manual')->select('id'))))
            ->when($filter['from'] ?? null, fn ($q, $d) => $q->where('entry_date', '>=', $d))->when($filter['to'] ?? null, fn ($q, $d) => $q->where('entry_date', '<=', $d))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereLike('description', "%$search%")));

        return $this->page($query, fn (JournalEntry $e) => [...$e->only('id', 'number', 'description', 'source_type', 'total'), 'entry_date' => $e->entry_date->toDateString()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->present($this->entry($request, $id, 'accounting.view'), $request));
    }

    public function options(Request $request): JsonResponse
    {
        $company = $this->company($request, 'accounting.journal.post');
        $accounts = Account::where(['company_id' => $company->id, 'is_group' => false, 'is_active' => true])->where(fn ($q) => $q->whereNull('system_key')->orWhereNotIn('system_key', MoneyAccounts::STOCK))->orderBy('code')->get();
        $people = fn ($query) => $query->where(['company_id' => $company->id, 'is_active' => true])->orderBy('name')->get(['id', 'code', 'name', 'name_ar']);

        return response()->json([
            'accounts' => $accounts->map(fn ($a) => [...$a->only('id', 'code', 'name', 'name_ar', 'type'), 'party' => ['accounts_receivable' => 'customer', 'accounts_payable' => 'vendor'][$a->system_key] ?? null]),
            'customers' => $people(Customer::where('is_walk_in', false)), 'vendors' => $people(Vendor::query()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $company = $this->company($request, 'accounting.journal.post');
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'branch_id' => 'nullable|integer', 'entry_date' => 'required|date_format:Y-m-d|after:2000-01-01|before_or_equal:'.$company->today(), 'description' => 'required|string|max:200',
            'lines' => 'required|array|min:2|max:200', 'lines.*.account_id' => 'required|integer', 'lines.*.debit' => ['nullable', ...self::AMOUNT], 'lines.*.credit' => ['nullable', ...self::AMOUNT],
            'lines.*.party_id' => 'nullable|integer', 'lines.*.description' => 'nullable|string|max:200',
        ]), ['debit', 'credit']);
        if (isset($data['branch_id']) && ! Branch::where('company_id', $company->id)->whereKey($data['branch_id'])->exists()) {
            $this->access->deny();
        }
        $places = PostingService::decimals($company->currency);
        $accounts = Account::where('company_id', $company->id)->whereIn('id', array_column($data['lines'], 'account_id'))->get()->keyBy('id');
        $lines = array_map(fn (array $l) => $this->line($company, $accounts[$l['account_id']] ?? null, $l, $places), $data['lines']);
        $entry = DB::transaction(function () use ($company, $data, $lines) {
            $entry = $this->posting->post($company, $data['entry_date'], $data['description'], 'manual', $data['uuid'], $lines, $data['branch_id'] ?? null);
            if ($entry->wasRecentlyCreated) {
                AuditLog::record('created', $entry, null, $entry->only('number', 'description'), $company->id, $entry->branch_id);
            }

            return $entry;
        });

        return response()->json($this->present($entry, $request), 201);
    }

    public function reverse(Request $request, int $id): JsonResponse
    {
        $entry = $this->entry($request, $id, 'accounting.journal.post');
        if ($entry->source_type !== 'manual') {
            throw new ApiException('not_reversible', 'This entry belongs to a document. Cancel or return that document instead.');
        }
        $company = Company::findOrFail($entry->company_id);
        $data = $request->validate(['date' => "required|date_format:Y-m-d|after_or_equal:{$entry->entry_date->toDateString()}|before_or_equal:{$company->today()}", 'reason' => 'required|string|max:150']);
        $reversal = DB::transaction(function () use ($entry, $data) {
            $reversal = $this->posting->reverse($entry->load('lines'), $data['date'], $data['reason']);
            if ($reversal->wasRecentlyCreated) {
                AuditLog::record('reversed', $entry, null, ['number' => $entry->number, 'reason' => $data['reason']], $entry->company_id, $entry->branch_id);
            }

            return $reversal;
        });

        return response()->json($this->present($reversal, $request), 201);
    }

    /** Cash and bank accounts with what is in them. */
    public function cashAccounts(Request $request): JsonResponse
    {
        $company = $this->company($request, 'accounting.view');
        $accounts = MoneyAccounts::all($company->id);
        $balances = JournalLine::whereIn('account_id', $accounts->pluck('id'))->groupBy('account_id')->selectRaw('account_id, sum(debit - credit) AS balance')->pluck('balance', 'account_id');

        return response()->json(['data' => $accounts->map(fn (Account $a) => [...$a->only('id', 'code', 'name', 'name_ar'), 'balance' => $balances[$a->id] ?? '0.000']), 'group_id' => $accounts->firstWhere('system_key', 'cash')?->parent_id]);
    }

    private function line(Company $company, ?Account $account, array $l, int $places): array
    {
        $debit = Money::toMinor($l['debit'] ?? '0', $places);
        $credit = Money::toMinor($l['credit'] ?? '0', $places);
        if (($debit > 0) === ($credit > 0)) {
            throw new ApiException('invalid_line', 'Every line needs an amount in debit or in credit, not both.');
        }
        if (! $account || in_array($account->system_key, MoneyAccounts::STOCK, true)) {
            throw new ApiException('invalid_account', $account ? "\"$account->name\" follows your stock. Use a stock adjustment to change it." : 'One of the accounts cannot be used.');
        }
        $kind = ['accounts_receivable' => 'customer', 'accounts_payable' => 'vendor'][$account->system_key] ?? null;
        $party = null;
        if ($kind) {
            $party = ($kind === 'customer' ? Customer::where('is_walk_in', false) : Vendor::query())->where('company_id', $company->id)->find($l['party_id'] ?? 0) ?? throw new ApiException('party_missing', "Choose the $kind on every line of \"$account->name\".");
        }

        return [
            'account' => $account->id, 'debit' => Money::fromMinor($debit, $places), 'credit' => Money::fromMinor($credit, $places), 'description' => $l['description'] ?? null,
            'customer_id' => $kind === 'customer' ? $party->id : null, 'vendor_id' => $kind === 'vendor' ? $party->id : null,
        ];
    }

    /** The journal shows the whole company, so access to one branch is not enough. */
    private function company(Request $request, string $permission): Company
    {
        $id = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
        $this->access->authorize($request->user(), $permission, Scope::company($id));

        return Company::findOrFail($id);
    }

    private function entry(Request $request, int $id, string $permission): JournalEntry
    {
        $entry = JournalEntry::find($id);
        if (! $entry || ! $this->access->allows($request->user(), $permission, Scope::company($entry->company_id))) {
            $this->access->deny();
        }

        return $entry;
    }

    private function present(JournalEntry $entry, Request $request): array
    {
        $lines = JournalLine::where('journal_entry_id', $entry->id)->orderBy('id')->get();
        $accounts = Account::whereIn('id', $lines->pluck('account_id'))->get()->keyBy('id');
        $customers = Customer::whereIn('id', $lines->pluck('customer_id')->filter())->pluck('name', 'id');
        $vendors = Vendor::whereIn('id', $lines->pluck('vendor_id')->filter())->pluck('name', 'id');
        $reversal = JournalEntry::where('reversal_of_id', $entry->id)->first(['id', 'number']);

        return [
            ...$entry->only('id', 'number', 'description', 'source_type', 'source_id', 'created_at'), 'entry_date' => $entry->entry_date->toDateString(),
            'branch' => $entry->branch_id ? Branch::whereKey($entry->branch_id)->value('name') : null, 'user' => User::whereKey($entry->created_by)->value('name'),
            'lines' => $lines->map(fn ($l) => [...$l->only('id', 'debit', 'credit', 'description'), 'account' => $accounts[$l->account_id]->only('id', 'code', 'name', 'name_ar'), 'party' => $customers[$l->customer_id] ?? $vendors[$l->vendor_id] ?? null]),
            'total' => $lines->reduce(fn ($sum, $l) => bcadd($sum, $l->debit, 3), '0'),
            'reversed_by' => $reversal, 'reversal_of' => $entry->reversal_of_id ? JournalEntry::whereKey($entry->reversal_of_id)->first(['id', 'number']) : null,
            'can_reverse' => $entry->source_type === 'manual' && ! $reversal && $this->access->allows($request->user(), 'accounting.journal.post', Scope::company($entry->company_id)),
        ];
    }
}
