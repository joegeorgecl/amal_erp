<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Account;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Vendor;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Accounting\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Reports of a whole company need reports.company.view; those of one branch need reports.branch.view there. */
class ReportController extends Controller
{
    private const PERIOD = ['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from'];

    public function __construct(private AccessControl $access) {}

    public function profitLoss(Request $request): JsonResponse
    {
        $d = $request->validate(self::PERIOD);

        return response()->json($this->reports($request)->profitLoss($d['from'], $d['to']));
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        return response()->json($this->reports($request)->balanceSheet($request->validate(['to' => 'required|date_format:Y-m-d'])['to']));
    }

    public function trialBalance(Request $request): JsonResponse
    {
        $d = $request->validate(self::PERIOD);

        return response()->json($this->reports($request)->trialBalance($d['from'], $d['to']));
    }

    public function ledger(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'kind' => 'required|in:account,customer,vendor', 'id' => 'required|integer']);

        return response()->json($this->reports($request)->ledger("{$d['kind']}_id", (int) $d['id'], $d['from'], $d['to']));
    }

    public function openInvoices(Request $request): JsonResponse
    {
        return response()->json($this->reports($request)->openInvoices($request->validate(['kind' => 'required|in:customer,vendor'])['kind']));
    }

    public function vat(Request $request): JsonResponse
    {
        $d = $request->validate(self::PERIOD);

        return response()->json($this->reports($request)->vat($d['from'], $d['to']));
    }

    public function sales(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'by' => ['required', Rule::in(Reports::SALES_BY)]]);

        return response()->json($this->reports($request)->sales($d['from'], $d['to'], $d['by']));
    }

    /** Names to choose from for a ledger or statement. */
    public function parties(Request $request): JsonResponse
    {
        $this->reports($request);
        $company = $request->integer('company_id');
        $kind = $request->validate(['kind' => 'required|in:account,customer,vendor'])['kind'];
        $query = ['account' => Account::where('is_group', false)->orderBy('code'), 'customer' => Customer::where('is_walk_in', false)->orderBy('name'), 'vendor' => Vendor::orderBy('name')][$kind];

        return response()->json(['data' => $query->where('company_id', $company)->get(['id', 'code', 'name', 'name_ar', ...($kind === 'account' ? ['type'] : [])])]);
    }

    private function reports(Request $request): Reports
    {
        $d = $request->validate(['company_id' => 'required|integer', 'branch_id' => 'nullable|integer']);
        $user = $request->user();
        $whole = $this->access->allows($user, 'reports.company.view', Scope::company((int) $d['company_id']));
        $branch = isset($d['branch_id']) ? Branch::where('company_id', $d['company_id'])->find($d['branch_id']) : null;
        if (isset($d['branch_id']) ? ! $branch || (! $whole && ! $this->access->allows($user, 'reports.branch.view', Scope::branch($branch))) : ! $whole) {
            $this->access->deny();
        }

        return new Reports(Company::findOrFail($d['company_id']), $branch?->id);
    }
}
