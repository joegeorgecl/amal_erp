<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Account;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\Customer;
use App\Models\Tenant\JournalLine;
use App\Models\Tenant\Product;
use App\Models\Tenant\Vendor;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Accounting\DocumentReports;
use App\Services\Accounting\MoneyAccounts;
use App\Services\Accounting\Reports;
use App\Services\Accounting\TradeReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Reports of a whole company need reports.company.view; those of one branch need reports.branch.view there. */
class ReportController extends Controller
{
    private const PERIOD = ['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from'];

    public function __construct(private AccessControl $access) {}

    /** The first page: how the last days went, and what needs attention. */
    public function dashboard(Request $request): JsonResponse
    {
        [$company, $branch] = $this->scope($request);
        $reports = new Reports($company, $branch);
        $trade = new TradeReports($company, $branch);
        $party = function (string $kind) use ($reports) {
            $open = $reports->openInvoices($kind);
            $late = $open['rows']->filter(fn ($r) => array_sum([$r['d30'], $r['d60'], $r['d90'], $r['older']]) > 0);

            return ['balance' => $open['totals']['balance'], 'late' => $late->count()];
        };

        return response()->json([
            ...$trade->week(), 'customers' => $party('customer'), 'vendors' => $party('vendor'), 'reorder' => count($trade->reorder()['rows']),
            // Money in the bank belongs to the whole company, not to one branch.
            'money' => $branch ? null : bcadd((string) JournalLine::whereIn('account_id', MoneyAccounts::all($company->id)->pluck('id'))->selectRaw('sum(debit - credit) AS balance')->value('balance'), '0', 3),
        ]);
    }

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
        $d = $request->validate([...self::PERIOD, 'by' => ['required', Rule::in(TradeReports::SALES_BY)]]);

        return response()->json($this->trade($request)->sales($d['from'], $d['to'], $d['by']));
    }

    public function bills(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'order' => 'nullable|in:newest,lowest']);

        return response()->json($this->trade($request)->bills($d['from'], $d['to'], ($d['order'] ?? '') === 'lowest'));
    }

    public function purchases(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'by' => ['required', Rule::in(TradeReports::PURCHASES_BY)]]);

        return response()->json($this->trade($request)->purchases($d['from'], $d['to'], $d['by']));
    }

    public function stockMovement(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'product_id' => 'nullable|integer']);
        $reports = $this->trade($request);

        return response()->json(isset($d['product_id']) ? $reports->history((int) $d['product_id'], $d['from'], $d['to']) : $reports->movement($d['from'], $d['to']));
    }

    public function reorder(Request $request): JsonResponse
    {
        return response()->json($this->trade($request)->reorder());
    }

    public function speed(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'show' => 'required|in:fast,slow']);

        return response()->json($this->trade($request)->speed($d['from'], $d['to'], $d['show'] === 'slow'));
    }

    public function adjustments(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'type' => ['nullable', Rule::in(TradeReports::ADJUSTMENTS)]]);

        return response()->json($this->trade($request)->adjustments($d['from'], $d['to'], $d['type'] ?? null));
    }

    public function transfers(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'status' => ['nullable', Rule::in(TradeReports::TRANSFERS)]]);

        return response()->json($this->trade($request)->transfers($d['from'], $d['to'], $d['status'] ?? null));
    }

    public function awaited(Request $request): JsonResponse
    {
        return response()->json($this->trade($request)->awaited());
    }

    public function months(Request $request): JsonResponse
    {
        $d = $request->validate(self::PERIOD);

        return response()->json($this->trade($request)->months($d['from'], $d['to']));
    }

    public function money(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'by' => 'required|in:account,reason']);
        $reports = $this->reports($request);

        return response()->json($d['by'] === 'account' ? $reports->money($d['from'], $d['to']) : $reports->moneyReasons($d['from'], $d['to']));
    }

    public function dayBook(Request $request): JsonResponse
    {
        $d = $request->validate(self::PERIOD);

        return response()->json($this->reports($request)->dayBook($d['from'], $d['to']));
    }

    public function vatDetails(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'side' => 'required|in:output,input', 'type' => 'nullable|in:B2B,B2C']);

        return response()->json($this->reports($request)->vatDetails($d['from'], $d['to'], $d['side'], $d['type'] ?? null));
    }

    public function expenses(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'by' => ['required', Rule::in(DocumentReports::EXPENSES_BY)]]);

        return response()->json($this->documents($request)->expenses($d['from'], $d['to'], $d['by']));
    }

    public function notInvoiced(Request $request): JsonResponse
    {
        return response()->json($this->documents($request)->notInvoiced($request->validate(['kind' => 'required|in:customer,vendor'])['kind']));
    }

    public function offers(Request $request): JsonResponse
    {
        $d = $request->validate([...self::PERIOD, 'type' => 'required|in:quotation,proforma,order']);

        return response()->json($this->documents($request)->offers($d['from'], $d['to'], $d['type']));
    }

    public function lists(Request $request): JsonResponse
    {
        return response()->json($this->documents($request)->lists($request->validate(['kind' => 'required|in:customer,vendor,product'])['kind']));
    }

    /** Names to choose from for a statement, cash book or stock history. */
    public function parties(Request $request): JsonResponse
    {
        $this->reports($request);
        $company = $request->integer('company_id');
        $kind = $request->validate(['kind' => 'required|in:account,customer,vendor,cash,product'])['kind'];
        if ($kind === 'cash') {
            return response()->json(['data' => MoneyAccounts::all($company)->map->only('id', 'code', 'name', 'name_ar')]);
        }
        if ($kind === 'product') {
            return response()->json(['data' => Product::where(['company_id' => $company, 'type' => 'stock'])->orderBy('name')->get(['id', 'sku as code', 'name', 'name_ar'])]);
        }
        $query = ['account' => Account::where('is_group', false)->orderBy('code'), 'customer' => Customer::where('is_walk_in', false)->orderBy('name'), 'vendor' => Vendor::orderBy('name')][$kind];

        return response()->json(['data' => $query->where('company_id', $company)->get(['id', 'code', 'name', 'name_ar', ...($kind === 'account' ? ['type'] : [])])]);
    }

    private function reports(Request $request): Reports
    {
        return new Reports(...$this->scope($request));
    }

    private function trade(Request $request): TradeReports
    {
        return new TradeReports(...$this->scope($request));
    }

    private function documents(Request $request): DocumentReports
    {
        return new DocumentReports(...$this->scope($request));
    }

    /** @return array{Company, ?int} the company and, for the report of one branch, its id */
    private function scope(Request $request): array
    {
        $d = $request->validate(['company_id' => 'required|integer', 'branch_id' => 'nullable|integer']);
        $user = $request->user();
        $whole = $this->access->allows($user, 'reports.company.view', Scope::company((int) $d['company_id']));
        $branch = isset($d['branch_id']) ? Branch::where('company_id', $d['company_id'])->find($d['branch_id']) : null;
        if (isset($d['branch_id']) ? ! $branch || (! $whole && ! $this->access->allows($user, 'reports.branch.view', Scope::branch($branch))) : ! $whole) {
            $this->access->deny();
        }

        return [Company::findOrFail($d['company_id']), $branch?->id];
    }
}
