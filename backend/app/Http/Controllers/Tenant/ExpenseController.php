<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Expense;
use App\Models\Tenant\TaxGroup;
use App\Services\Access\AccessControl;
use App\Services\Accounting\ExpenseService;
use App\Services\Accounting\MoneyAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends DocumentController
{
    public function __construct(AccessControl $access, private ExpenseService $expenses)
    {
        parent::__construct($access);
    }

    public function index(Request $request): JsonResponse
    {
        $search = $this->search($request);
        $query = $this->visible($request, Expense::query(), 'expenses.view')->with(['branch:id,name', 'user:id,name', 'account:id,name,name_ar', 'lines.account:id,name,name_ar'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereLike('payee', "%$search%")->orWhereLike('reference', "%$search%")
                ->orWhereHas('lines', fn ($l) => $l->whereLike('description', "%$search%")->orWhereHas('account', fn ($a) => $a->whereLike('name', "%$search%")))));

        return $this->page($query, fn (Expense $e) => [
            ...$e->only('id', 'number', 'expense_date', 'payee', 'total', 'cancelled_at'), 'branch' => $e->branch->name, 'user' => $e->user->name, 'account' => $e->account->only('name', 'name_ar'),
            'kinds' => $e->lines->pluck('account')->unique('id')->map->only('name', 'name_ar')->values(),
        ]);
    }

    /** What the form offers. Balances are not shown, because branch staff may enter expenses too. */
    public function options(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'expenses.manage');

        return response()->json([
            'accounts' => MoneyAccounts::all($branch->company_id)->map->only('id', 'code', 'name', 'name_ar'),
            'kinds' => MoneyAccounts::forExpenses($branch->company_id)->map->only('id', 'code', 'name', 'name_ar', 'type'),
            'tax_groups' => TaxGroup::where(['company_id' => $branch->company_id, 'is_active' => true])->orderByDesc('rate')->get(['id', 'name', 'name_ar', 'rate']),
            'recoverable' => $branch->company->vat_number !== null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'expenses.manage');
        $data = $request->validate([
            'uuid' => 'required|uuid', 'account_id' => 'required|integer', 'expense_date' => 'required|date_format:Y-m-d|after:2000-01-01|before_or_equal:'.$branch->company->today(),
            'payee' => 'nullable|string|max:150', 'payee_vat_number' => 'nullable|string|max:30', 'reference' => 'nullable|string|max:100', 'note' => 'nullable|string|max:500',
            'amounts_include_tax' => 'required|boolean', 'expected_total' => ['required', ...self::AMOUNT],
            'lines' => 'required|array|min:1|max:100', 'lines.*.account_id' => 'required|integer', 'lines.*.description' => 'nullable|string|max:200',
            'lines.*.amount' => ['required', ...self::QUANTITY], 'lines.*.tax_group_id' => 'nullable|integer',
        ]);
        $expense = $this->expenses->record($request->user(), $branch, $this->strings($data, ['amount', 'expected_total']));

        return response()->json($this->present($expense, $request), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->present($this->document($request, Expense::class, $id, 'expenses.view'), $request));
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $expense = $this->document($request, Expense::class, $id, 'expenses.manage');
        $this->expenses->cancel($request->user(), $expense, $request->validate(['reason' => 'required|string|max:150'])['reason']);

        return response()->json($this->present($expense, $request));
    }

    private function present(Expense $expense, Request $request): array
    {
        $e = Expense::with(['branch.company', 'user:id,name', 'account', 'lines.account'])->find($expense->id);

        return [
            ...$e->only('id', 'number', 'expense_date', 'payee', 'payee_vat_number', 'reference', 'note', 'net', 'tax', 'total', 'tax_recoverable', 'created_at', 'cancelled_at', 'cancel_reason'),
            'branch' => $e->branch->name, 'user' => $e->user->name, 'account' => $e->account->only('name', 'name_ar'),
            'lines' => $e->lines->map(fn ($l) => [...$l->only('id', 'description', 'tax_rate', 'net', 'tax', 'total'), 'account' => $l->account->only('name', 'name_ar')]),
            'can_cancel' => ! $e->cancelled_at && $this->can($request->user(), 'expenses.manage', $e->branch),
        ];
    }
}
