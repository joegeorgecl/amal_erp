<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Account;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Customer;
use App\Models\Tenant\JournalLine;
use App\Models\Tenant\Vendor;
use App\Models\Tenant\Voucher;
use App\Services\Access\AccessControl;
use App\Services\Accounting\MoneyAccounts;
use App\Services\Accounting\VoucherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Money received and paid: customers, vendors, and anything else. Each of the three has its own permission. */
class VoucherController extends DocumentController
{
    private const MAKE = ['customer' => 'sales.receive_payment', 'vendor' => 'purchases.pay', 'account' => 'accounting.journal.post'];

    private const ALLOCATIONS = ['allocations' => 'array|max:200', 'allocations.*.invoice_id' => 'required|integer|distinct'];

    public function __construct(AccessControl $access, private VoucherService $vouchers)
    {
        parent::__construct($access);
    }

    public function index(Request $request): JsonResponse
    {
        $kind = $this->kind($request);
        $search = $this->search($request);
        $user = $request->user();
        // Those who record these payments can see them, and so can the bookkeeper.
        $permission = $this->access->allowsAnywhere($user, 'accounting.view') ? 'accounting.view' : self::MAKE[$kind];
        $query = $this->visible($request, Voucher::query(), $permission)->where('party_type', $kind)->with(['branch:id,name', 'user:id,name', 'account', 'customer:id,name', 'vendor:id,name', 'partyAccount:id,name'])
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search) {
                $q->whereLike('number', "%$search%")->orWhereLike('reference', "%$search%")->orWhereLike('note', "%$search%");
                foreach (['customer', 'vendor', 'partyAccount'] as $party) {
                    $q->orWhereHas($party, fn ($p) => $p->whereLike('name', "%$search%"));
                }
            }));

        return $this->page($query, fn (Voucher $v) => [
            ...$v->only('id', 'number', 'type', 'party_type', 'voucher_date', 'amount', 'reference', 'cancelled_at'), 'party' => $this->party($v)->name, 'account' => $v->account->only('name', 'name_ar'), 'branch' => $v->branch->name, 'user' => $v->user->name,
        ]);
    }

    /** Who can pay or be paid, with what they owe, and the cash and bank accounts. */
    public function options(Request $request): JsonResponse
    {
        $kind = $this->kind($request);
        $branch = $this->branch($request, self::MAKE[$kind]);
        $company = $branch->company_id;
        $owing = fn (string $column) => JournalLine::where('company_id', $company)->whereNotNull($column)->groupBy($column)->selectRaw("$column AS id, sum(debit - credit) AS balance")->pluck('balance', 'id');
        if ($kind === 'account') {
            $parties = MoneyAccounts::forVouchers($company)->map(fn ($a) => $a->only('id', 'code', 'name', 'name_ar', 'type'));
        } else {
            $balances = $owing($kind.'_id');
            $query = $kind === 'customer' ? Customer::where('is_walk_in', false) : Vendor::query();
            $parties = $query->where('company_id', $company)->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $balances->filter(fn ($b) => bccomp($b, '0', 3) !== 0)->keys()))->orderBy('name')->get()
                ->map(fn ($p) => [...$p->only('id', 'code', 'name', 'name_ar'), 'balance' => $kind === 'customer' ? ($balances[$p->id] ?? '0.000') : bcmul($balances[$p->id] ?? '0', '-1', 3)]);
        }

        return response()->json(['accounts' => MoneyAccounts::all($company)->map->only('id', 'code', 'name', 'name_ar'), 'parties' => $parties->values()]);
    }

    /** Invoices that the money can be used for. */
    public function open(Request $request): JsonResponse
    {
        $data = $request->validate(['party_type' => 'required|in:customer,vendor', 'party_id' => 'required|integer', 'type' => 'required|in:receipt,payment']);
        $branch = $this->branch($request, self::MAKE[$data['party_type']]);

        return response()->json(['data' => VoucherService::open($branch->id, $data['type'], $data['party_type'], (int) $data['party_id'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $kind = $this->kind($request);
        $branch = $this->branch($request, self::MAKE[$kind]);
        $data = $request->validate([
            'uuid' => 'required|uuid', 'party_type' => 'required', 'type' => 'required|in:receipt,payment', 'party_id' => 'required|integer', 'account_id' => 'required|integer', 'amount' => ['required', ...self::QUANTITY],
            'voucher_date' => 'required|date_format:Y-m-d|after:2000-01-01|before_or_equal:'.$branch->company->today(), 'reference' => 'nullable|string|max:100', 'note' => 'nullable|string|max:500',
            ...self::ALLOCATIONS, 'allocations.*.amount' => ['required', ...self::AMOUNT],
        ]);
        $voucher = $this->vouchers->record($request->user(), $branch, $this->strings($data, ['amount']));

        return response()->json($this->present($voucher, $request), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->present($this->voucher($request, $id, view: true), $request));
    }

    public function allocate(Request $request, int $id): JsonResponse
    {
        $voucher = $this->voucher($request, $id);
        $data = $request->validate([...self::ALLOCATIONS, 'allocations' => 'required|array|min:1|max:200', 'allocations.*.amount' => ['required', ...self::AMOUNT]]);
        $this->vouchers->allocate($request->user(), $voucher, $this->strings($data, ['amount'])['allocations']);

        return response()->json($this->present($voucher, $request));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $voucher = $this->voucher($request, $id);
        $this->vouchers->cancel($request->user(), $voucher, $request->validate(['reason' => 'required|string|max:150'])['reason']);

        return response()->json($this->present($voucher, $request));
    }

    private function kind(Request $request): string
    {
        return $request->validate(['party_type' => 'required|in:customer,vendor,account'])['party_type'];
    }

    private function voucher(Request $request, int $id, bool $view = false): Voucher
    {
        $voucher = Voucher::with('branch.company')->find($id);
        if (! $voucher || ! ($this->mayChange($request, $voucher, $voucher->branch) || ($view && $this->can($request->user(), 'accounting.view', $voucher->branch)))) {
            $this->access->deny();
        }

        return $voucher;
    }

    private function mayChange(Request $request, Voucher $voucher, Branch $branch): bool
    {
        return $this->can($request->user(), self::MAKE[$voucher->party_type], $branch);
    }

    private function party(Voucher $v): Customer|Vendor|Account
    {
        return $v->customer ?? $v->vendor ?? $v->partyAccount;
    }

    private function present(Voucher $voucher, Request $request): array
    {
        $v = Voucher::with(['branch.company', 'user:id,name', 'account', 'customer', 'vendor', 'partyAccount'])->find($voucher->id);
        $invoices = $v->cancelled_at || $v->party_type === 'account' ? collect() : VoucherService::settled($v);
        $left = $invoices->reduce(fn ($sum, $i) => bcsub($sum, $i->amount, 3), $v->amount);
        $mine = ! $v->cancelled_at && $this->mayChange($request, $v, $v->branch);

        return [
            ...$v->only('id', 'number', 'type', 'party_type', 'voucher_date', 'amount', 'reference', 'note', 'created_at', 'cancelled_at', 'cancel_reason', 'branch_id'),
            'party' => $this->party($v)->only('id', 'name', 'name_ar', 'vat_number', 'mobile', 'city'), 'account' => $v->account->only('name', 'name_ar'), 'branch' => $v->branch->name, 'user' => $v->user->name,
            'invoices' => $invoices, 'left' => $left, 'can_cancel' => $mine,
            'can_allocate' => $mine && $v->party_type !== 'account' && bccomp($left, '0', 3) > 0 && VoucherService::open($v->branch_id, $v->type, $v->party_type, $v->customer_id ?? $v->vendor_id)->isNotEmpty(),
        ];
    }
}
