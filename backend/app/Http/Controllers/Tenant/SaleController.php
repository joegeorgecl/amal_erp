<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Company;
use App\Models\Tenant\OfflineBill;
use App\Models\Tenant\Sale;
use App\Models\Tenant\SaleReturn;
use App\Models\Tenant\Shift;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Inventory\SerialService;
use App\Services\Sales\SaleService;
use App\Support\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    public function __construct(private AccessControl $access, private SaleService $sales) {}

    /** What a receipt shows. A till without internet prints receipts too, so it gets the same. */
    public const RECEIPT = [
        'company' => ['name', 'name_ar', 'vat_number', 'registration_number', 'currency', 'country_code', 'round_to', 'round_mode'],
        'branch' => ['name', 'name_ar', 'address', 'city', 'phone', 'receipt_header', 'receipt_footer', 'receipt_width'],
        'customer' => ['name', 'name_ar', 'vat_number', 'type', 'is_walk_in', 'mobile', 'building_number', 'street', 'district', 'city', 'postal_code'],
    ];

    /** What the customer still owes on a sale. */
    private const DUE = "COALESCE((SELECT sum(amount) FROM sale_payments p WHERE p.sale_id = sales.id AND p.method = 'credit'), 0)";

    public function index(Request $request): JsonResponse
    {
        $query = $this->filtered($request)->with(['branch:id,name', 'user:id,name', 'salesperson:id,name', 'customer:id,name', 'payments' => fn ($q) => $q->whereNull('sale_return_id')])
            ->withSum('returns as returned', 'total')->withExists(['returns as goods_back' => fn ($q) => $q->where('kind', 'return')])->withSum(['payments as due' => fn ($q) => $q->where('method', 'credit')], 'amount')->orderByDesc('id');

        return response()->json($query->paginate(20)->through(fn (Sale $s) => [
            ...$s->only('id', 'number', 'sold_at', 'total', 'returned', 'goods_back', 'due_date', 'reference'), 'due' => $s->due ?? '0', 'is_invoice' => $s->shift_id === null, 'customer' => $s->customer->name, 'branch' => $s->branch->name, 'cashier' => ($s->salesperson ?? $s->user)->name,
            'overdue' => $s->due > 0 && $s->due_date && $s->due_date < now()->toDateString(), 'methods' => array_keys($this->methods($s)),
        ]));
    }

    /** The cards above the list: count and sums of everything the list's filters select, on all pages. */
    public function totals(Request $request): JsonResponse
    {
        $query = $this->filtered($request);
        $today = Company::findOrFail($request->integer('company_id'))->today();
        $row = $query->selectRaw('count(*) AS count, COALESCE(sum(sales.total), 0) AS total, COALESCE(sum('.self::DUE.'), 0) AS due, COALESCE(sum(CASE WHEN sales.due_date < ? THEN '.self::DUE.' ELSE 0 END), 0) AS overdue', [$today])->toBase()->first();

        return response()->json(['count' => (int) $row->count, ...array_map(fn ($v) => bcadd((string) $v, '0', 3), ['total' => $row->total, 'due' => $row->due, 'overdue' => $row->overdue])]);
    }

    /**
     * The sales a list shows. kind: invoice | till. status: open | paid | overdue ("unpaid=1" is the old name of open).
     * period: today | week | month, counted in the company's own time zone.
     */
    private function filtered(Request $request): Builder
    {
        $request->validate(['status' => 'nullable|in:open,paid,overdue', 'period' => 'nullable|in:today,week,month']);
        $search = trim((string) $request->query('search'));
        $query = $this->visible($request, Sale::query());
        $status = $request->query('status') ?? ($request->boolean('unpaid') ? 'open' : null);
        $period = $request->query('period');
        $company = $status === 'overdue' || $period ? Company::findOrFail($request->integer('company_id')) : null;

        return $query
            ->when($request->query('kind') === 'invoice', fn ($q) => $q->whereNull('shift_id'))->when($request->query('kind') === 'till', fn ($q) => $q->whereNotNull('shift_id'))
            ->when($request->boolean('returnable'), fn ($q) => $q->whereRaw('sales.total > COALESCE((SELECT sum(total) FROM sale_returns r WHERE r.sale_id = sales.id), 0)'))
            ->when($status === 'open', fn ($q) => $q->whereRaw(self::DUE.' > 0'))
            ->when($status === 'paid', fn ($q) => $q->whereRaw(self::DUE.' <= 0'))
            ->when($status === 'overdue', fn ($q) => $q->whereRaw(self::DUE.' > 0')->where('sales.due_date', '<', $company->today()))
            ->when($period, function ($q) use ($company, $period) {
                $now = now($company->timezone());
                $from = match ($period) {
                    'today' => $now->startOfDay(), 'week' => $now->subDays(6)->startOfDay(), 'month' => $now->startOfMonth()
                };
                $q->where('sales.sold_at', '>=', $from->utc());
            })
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereIn('id', OfflineBill::whereNotNull('sale_id')->whereLike('number', "%$search%")->select('sale_id'))->orWhereLike('reference', "%$search%")->orWhereHas('customer', fn ($c) => $c->whereLike('name', "%$search%")->orWhereLike('mobile', "%$search%"))));
    }

    public function summary(Request $request): JsonResponse
    {
        $company = Company::findOrFail($request->integer('company_id'));
        $from = now($company->timezone())->startOfDay()->utc();

        return response()->json([
            'count' => $this->visible($request, Sale::query())->where('sold_at', '>=', $from)->count(),
            'sales' => bcadd((string) $this->visible($request, Sale::query())->where('sold_at', '>=', $from)->sum('total'), '0', 3),
            'returns' => bcadd((string) SaleReturn::whereHas('sale', fn ($q) => $this->visible($request, $q))->where('returned_at', '>=', $from)->sum('total'), '0', 3),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $sale = $this->visible($request, Sale::query(), anyCompany: true)->findOrFail($id);

        return response()->json($this->present($sale, $request));
    }

    public function store(Request $request): JsonResponse
    {
        $amount = ['numeric', 'min:0', 'max:999999999', 'decimal:0,3'];
        $data = $request->validate([
            'uuid' => 'required|uuid', 'shift_id' => 'required|integer', 'customer_id' => 'nullable|integer',
            'discount' => ['nullable', ...$amount], 'expected_total' => ['required', ...$amount],
            'lines' => 'required|array|min:1|max:300', 'lines.*.product_unit_id' => 'required|integer',
            'lines.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3', 'lines.*.discount' => ['nullable', ...$amount], ...SerialService::RULES,
            'payments' => 'present|array|max:10', 'payments.*.method' => 'required|in:cash,card,bank,credit', 'payments.*.amount' => ['required', ...$amount],
        ]);
        $this->stringify($data, ['discount', 'expected_total']);
        foreach ($data['lines'] as &$line) {
            $this->stringify($line, ['quantity', 'discount']);
        }
        foreach ($data['payments'] as &$payment) {
            $this->stringify($payment, ['amount']);
        }
        unset($line, $payment);

        $user = $request->user();
        $shift = Shift::with('branch')->where('user_id', $user->id)->find($data['shift_id']) ?? throw new ApiException('no_shift', 'Open a shift first.');
        $at = Scope::branch($shift->branch);
        if (! $this->access->holdsAll($user, ['sales.create', 'sales.payment.create', 'registers.operate'], $at)) {
            $this->access->deny();
        }
        $discounted = bccomp($data['discount'] ?? '0', '0', 3) > 0 || collect($data['lines'])->contains(fn ($l) => bccomp($l['discount'] ?? '0', '0', 3) > 0);
        if ($discounted && ! $this->access->allows($user, 'sales.discount.override', $at)) {
            $this->access->deny('You are not allowed to give a discount.');
        }

        return response()->json($this->present($this->sales->sell($user, $shift->id, $data), $request), 201);
    }

    public function returnGoods(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'uuid' => 'required|uuid', 'reason' => 'required|string|max:255', 'method' => 'required|in:cash,card,bank',
            'lines' => 'required|array|min:1|max:300', 'lines.*.sale_line_id' => 'required|integer|distinct',
            'lines.*.quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3', 'lines.*.restock' => 'required|boolean', ...SerialService::RULES,
        ]);
        foreach ($data['lines'] as &$line) {
            $this->stringify($line, ['quantity']);
        }
        unset($line);
        $sale = Sale::with('branch')->find($id);
        if (! $sale || ! $this->access->allows($request->user(), 'sales.return', Scope::branch($sale->branch))) {
            $this->access->deny();
        }
        $return = $this->sales->takeBack($request->user(), $sale, $data);

        return response()->json($return->only('id', 'number', 'total'), 201);
    }

    /** Lowers the price of an invoice afterwards, without goods coming back. */
    public function creditNote(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'uuid' => 'required|uuid', 'reason' => 'required|string|max:255', 'method' => 'required|in:cash,card,bank',
            'lines' => 'required|array|min:1|max:300', 'lines.*.sale_line_id' => 'required|integer|distinct', 'lines.*.amount' => 'required|numeric|gt:0|max:999999999|decimal:0,3',
        ]);
        foreach ($data['lines'] as &$line) {
            $this->stringify($line, ['amount']);
        }
        unset($line);
        $sale = Sale::with('branch')->find($id);
        if (! $sale || ! $this->access->holdsAll($request->user(), ['sales.return', 'sales.discount.override'], Scope::branch($sale->branch))) {
            $this->access->deny();
        }

        return response()->json($this->sales->creditNote($request->user(), $sale, $data)->only('id', 'number', 'total'), 201);
    }

    /** kind: return (goods came back) or note (credit notes); both without it. */
    public function returns(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => 'nullable|in:return,note'])['kind'] ?? null;
        $search = trim((string) $request->query('search'));
        $query = SaleReturn::with(['sale.customer:id,name', 'branch:id,name', 'user:id,name', 'payments'])->when($kind, fn ($q) => $q->where('kind', $kind))->whereHas('sale', fn ($q) => $this->visible($request, $q))->orderByDesc('id')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereHas('sale', fn ($s) => $s->whereLike('number', "%$search%"))));

        return response()->json($query->paginate(20)->through(fn (SaleReturn $r) => [
            ...$r->only('id', 'number', 'returned_at', 'total', 'reason', 'sale_id'), 'sale_number' => $r->sale->number, 'customer' => $r->sale->customer->name,
            'branch' => $r->branch->name, 'user' => $r->user->name, 'methods' => $r->payments->pluck('method'),
        ]));
    }

    /** A credit note: what came back, with the bill it belongs to. */
    public function showReturn(Request $request, int $id): JsonResponse
    {
        $return = SaleReturn::with(['lines.line', 'payments', 'user:id,name'])->whereHas('sale', fn ($q) => $this->visible($request, $q, anyCompany: true))->findOrFail($id);

        $serials = SerialService::onLines($return->lines->sortBy('id')->map->line, SerialService::of('sale_return', $return->id));

        return response()->json([
            ...$return->only('id', 'kind', 'number', 'returned_at', 'reason', 'net', 'tax', 'rounding', 'total'), 'user' => $return->user->name, 'sale' => $this->present($return->sale, $request),
            'lines' => $return->lines->sortBy('id')->values()->map(fn ($l) => [...$l->line->only('name', 'name_ar', 'unit_name', 'unit_price', 'tax_rate', 'exemption_reason'), ...$l->only('id', 'quantity', 'net', 'tax', 'total'), 'serials' => $serials[$l->sale_line_id]]),
            'refunds' => $return->payments->map(fn ($p) => ['method' => $p->method, 'amount' => ltrim($p->amount, '-')]),
        ]);
    }

    /** Managers see the sales of their branches; cashiers with only "view own" see what they sold themselves. */
    private function visible(Request $request, Builder $query, bool $anyCompany = false): Builder
    {
        $user = $request->user();
        if (! $this->access->allowsAnywhere($user, 'sales.view')) {
            $this->access->authorizeAnywhere($user, 'sales.view_own');
        }

        return $query->when(! $anyCompany, fn ($q) => $q->where('sales.company_id', $request->integer('company_id')))
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $this->access->restrict($q->whereRaw('true'), $user, 'sales.view', 'sales.company_id', 'sales.branch_id'))
                ->orWhere(fn (Builder $q) => $this->access->restrict($q->where('sales.user_id', $user->id), $user, 'sales.view_own', 'sales.company_id', 'sales.branch_id')));
    }

    private function present(Sale $sale, Request $request): array
    {
        $sale->load(['branch.company', 'user:id,name', 'salesperson:id,name', 'customer', 'lines', 'payments' => fn ($q) => $q->whereNull('sale_return_id')->orderBy('id'), 'returns']);
        $gone = DB::table('sale_return_lines')->where('sale_id', $sale->id)->groupBy('sale_line_id')->selectRaw('sale_line_id, sum(quantity) AS quantity, sum(total) AS total')->get()->keyBy('sale_line_id');
        $at = Scope::branch($sale->branch);
        $user = $request->user();
        $origins = [['sale', $sale->id], ...($sale->delivery_id ? [['delivery', $sale->delivery_id]] : [])];
        $serials = SerialService::onLines($sale->lines, SerialService::of(...end($origins)));
        $out = SerialService::open($origins);
        $due = bcadd((string) $sale->payments()->where('method', 'credit')->sum('amount'), '0', 3);

        return [
            ...$sale->only('id', 'number', 'sold_at', 'discount', 'net', 'tax', 'rounding', 'total', 'tendered', 'change', 'due_date', 'reference', 'note', 'terms'), 'is_invoice' => $sale->shift_id === null,
            // The number on the customer's receipt, when it is another one than ours.
            'offline_number' => $sale->shift_id === null ? null : OfflineBill::where('sale_id', $sale->id)->where('number', '!=', $sale->number)->value('number'), 'document_number' => $sale->document?->number, 'delivery_number' => $sale->delivery?->number, 'due' => $due,
            'company' => $sale->branch->company->only(...self::RECEIPT['company'], ...($sale->shift_id === null ? Company::BANK : [])),
            'branch' => $sale->branch->only(self::RECEIPT['branch']),
            'cashier' => $sale->user->name, 'salesperson' => ($sale->salesperson ?? $sale->user)->name,
            'customer' => $sale->customer->only(self::RECEIPT['customer']),
            // The cost stays on the server: cashiers read this too.
            'lines' => $sale->lines->map(fn ($l) => [
                ...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity', 'unit_price', 'discount', 'price_includes_tax', 'tax_rate', 'tax_category', 'exemption_reason', 'net', 'tax', 'total'),
                'returned' => $gone[$l->id]->quantity ?? '0', 'credited' => $gone[$l->id]->total ?? '0',
                'factor' => (float) $l->factor, 'serials' => $serials[$l->id], 'serials_out' => $out[$l->product_id] ?? [],
            ]),
            'payments' => collect($this->methods($sale))->map(fn ($amount, $method) => ['method' => $method, 'amount' => $amount])->values(),
            'received' => $sale->payments->where('method', '!=', 'credit')->map->only('id', 'method', 'amount', 'paid_on', 'reference', 'voucher_id')->values(),
            'returns' => $sale->returns->map->only('id', 'kind', 'number', 'returned_at', 'total', 'reason'),
            'can_receive' => $due > 0 && $this->access->allows($user, 'sales.receive_payment', $at),
            'can_return' => $this->access->allows($user, 'sales.return', $at),
            'can_credit' => $this->access->holdsAll($user, ['sales.return', 'sales.discount.override'], $at),
            'can_print' => $this->access->allows($user, 'receipts.print', $at),
        ];
    }

    /** @return array<string, string> what was paid by each method, after later payments */
    private function methods(Sale $sale): array
    {
        return $sale->payments->groupBy('method')->map(fn ($rows) => $rows->reduce(fn ($sum, $p) => bcadd($sum, $p->amount, 3), '0'))->filter(fn ($sum) => bccomp($sum, '0', 3) > 0)->all();
    }

    private function stringify(array &$data, array $keys): void
    {
        foreach ($keys as $key) {
            if (isset($data[$key])) {
                $data[$key] = is_float($data[$key]) ? number_format($data[$key], 3, '.', '') : (string) $data[$key];
            }
        }
    }
}
