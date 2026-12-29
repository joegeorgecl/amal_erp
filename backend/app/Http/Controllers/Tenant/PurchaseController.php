<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Company;
use App\Models\Tenant\Product;
use App\Models\Tenant\Purchase;
use App\Models\Tenant\PurchaseReturn;
use App\Models\Tenant\PurchaseReturnLine;
use App\Services\Access\AccessControl;
use App\Services\Inventory\BatchService;
use App\Services\Inventory\SerialService;
use App\Services\Purchases\PurchaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Vendor invoices, what was paid for them, and goods sent back. */
class PurchaseController extends DocumentController
{
    private const FIGURES = ['quantity', 'unit_price', 'discount', 'expected_total', 'rounding', 'amount']; // also in charges

    public function __construct(AccessControl $access, private PurchaseService $purchases)
    {
        parent::__construct($access);
    }

    /** What is still to be paid to the vendor. */
    private const DUE = '(purchases.total - COALESCE((SELECT sum(total) FROM purchase_returns r WHERE r.purchase_id = purchases.id), 0) - COALESCE((SELECT sum(amount) FROM purchase_payments p WHERE p.purchase_id = purchases.id), 0))';

    public function index(Request $request): JsonResponse
    {
        $query = $this->filtered($request)->with(['vendor:id,name', 'branch:id,name'])->select('purchases.*')->selectRaw(self::DUE.' AS due')
            ->withSum('returns as returned', 'total');

        return $this->page($query, fn (Purchase $p) => [
            ...$p->only('id', 'number', 'vendor_invoice_number', 'invoice_date', 'due_date', 'total', 'due', 'returned'), 'vendor' => $p->vendor->name, 'branch' => $p->branch->name,
            'overdue' => $p->due_date !== null && (float) $p->due > 0 && $p->due_date < now()->toDateString(),
        ]);
    }

    /** The cards above the list: count and sums of everything the list's filters select, on all pages. */
    public function totals(Request $request): JsonResponse
    {
        $query = $this->filtered($request);
        $today = Company::findOrFail($request->integer('company_id'))->today();
        $row = $query->selectRaw('count(*) AS count, COALESCE(sum(purchases.total), 0) AS total, COALESCE(sum('.self::DUE.'), 0) AS due, COALESCE(sum(CASE WHEN purchases.due_date < ? AND '.self::DUE.' > 0 THEN '.self::DUE.' ELSE 0 END), 0) AS overdue', [$today])->toBase()->first();

        return response()->json(['count' => (int) $row->count, ...array_map(fn ($v) => bcadd((string) $v, '0', 3), ['total' => $row->total, 'due' => $row->due, 'overdue' => $row->overdue])]);
    }

    /** status: open | paid | overdue ("unpaid=1" is the old name of open). period: today | week | month, by invoice date. */
    private function filtered(Request $request): Builder
    {
        $request->validate(['status' => 'nullable|in:open,paid,overdue', 'period' => 'nullable|in:today,week,month']);
        $search = $this->search($request);
        $query = $this->visible($request, Purchase::query(), 'purchases.view');
        $status = $request->query('status') ?? ($request->boolean('unpaid') ? 'open' : null);
        $period = $request->query('period');
        $company = $status === 'overdue' || $period ? Company::findOrFail($request->integer('company_id')) : null;

        return $query
            ->when($request->boolean('returnable'), fn ($q) => $q->whereRaw('purchases.total > COALESCE((SELECT sum(total) FROM purchase_returns r WHERE r.purchase_id = purchases.id), 0)'))
            ->when($status === 'open', fn ($q) => $q->whereRaw(self::DUE.' <> 0'))
            ->when($status === 'paid', fn ($q) => $q->whereRaw(self::DUE.' = 0'))
            ->when($status === 'overdue', fn ($q) => $q->whereRaw(self::DUE.' > 0')->where('purchases.due_date', '<', $company->today()))
            ->when($period, function ($q) use ($company, $period) {
                $now = now($company->timezone());
                $from = match ($period) {
                    'today' => $now, 'week' => $now->subDays(6), 'month' => $now->startOfMonth()
                };
                $q->where('purchases.invoice_date', '>=', $from->toDateString());
            })
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereLike('vendor_invoice_number', "%$search%")->orWhereHas('vendor', fn ($v) => $v->whereLike('name', "%$search%"))));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->present($this->document($request, Purchase::class, $id, 'purchases.view'), $request));
    }

    public function store(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'purchases.manage');
        $data = $request->validate([
            'uuid' => 'required|uuid', 'goods_receipt_id' => 'nullable|integer', 'vendor_id' => 'required_without:goods_receipt_id|integer', 'vendor_invoice_number' => 'required|string|max:60',
            'invoice_date' => 'required|date_format:Y-m-d|before_or_equal:'.$branch->company->today(), 'due_date' => 'nullable|date_format:Y-m-d|after_or_equal:invoice_date',
            'with_tax' => 'required|boolean', 'prices_include_tax' => 'required|boolean', 'discount' => ['nullable', ...self::AMOUNT], 'expected_total' => ['required', ...self::AMOUNT],
            'rounding' => 'nullable|numeric|between:-1,1|decimal:0,3', 'note' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1|max:300', 'lines.*.goods_receipt_line_id' => 'required_with:goods_receipt_id|integer|distinct',
            'lines.*.product_unit_id' => 'required_without:goods_receipt_id|integer|distinct', 'lines.*.quantity' => ['required_without:goods_receipt_id', ...self::QUANTITY],
            ...BatchService::RULES, ...SerialService::RULES, 'lines.*.unit_price' => ['required', ...self::AMOUNT], 'lines.*.discount' => ['nullable', ...self::AMOUNT],
            'charges' => 'array|max:20', 'charges.*.name' => 'required|string|max:100', 'charges.*.amount' => ['required', ...self::QUANTITY], 'charges.*.tax_group_id' => 'nullable|integer',
            'payment' => 'nullable|array', 'payment.method' => 'required_with:payment|in:cash,bank', 'payment.amount' => ['required_with:payment', ...self::AMOUNT],
        ]);
        if (isset($data['payment']) && ! $this->can($request->user(), 'purchases.pay', $branch)) {
            $this->access->deny('You are not allowed to pay vendors.');
        }

        return response()->json($this->present($this->purchases->buy($request->user(), $branch, $this->strings($data, self::FIGURES)), $request), 201);
    }

    public function pay(Request $request, int $id): JsonResponse
    {
        $purchase = $this->document($request, Purchase::class, $id, 'purchases.pay');
        $data = $request->validate([
            'uuid' => 'required|uuid', 'method' => 'required|in:cash,bank', 'amount' => ['required', ...self::QUANTITY], 'refund' => 'required|boolean',
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:'.$purchase->branch->company->today(), 'reference' => 'nullable|string|max:100',
        ]);
        $this->purchases->pay($request->user(), $purchase, $this->strings($data, self::FIGURES));

        return response()->json($this->present($purchase, $request), 201);
    }

    public function sendBack(Request $request, int $id): JsonResponse
    {
        $purchase = $this->document($request, Purchase::class, $id, 'purchases.manage');
        $data = $request->validate([
            'uuid' => 'required|uuid', 'reason' => 'required|string|max:255', 'lines' => 'required|array|min:1|max:300',
            'lines.*.purchase_line_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY], ...SerialService::RULES,
        ]);
        $return = $this->purchases->sendBack($request->user(), $purchase, $this->strings($data, self::FIGURES));

        return response()->json($return->only('id', 'number', 'total'), 201);
    }

    /** The vendor lowers the price of an invoice, without goods going back. */
    public function debitNote(Request $request, int $id): JsonResponse
    {
        $purchase = $this->document($request, Purchase::class, $id, 'purchases.manage');
        $data = $request->validate([
            'uuid' => 'required|uuid', 'reason' => 'required|string|max:255', 'lines' => 'required|array|min:1|max:300',
            'lines.*.purchase_line_id' => 'required|integer|distinct', 'lines.*.amount' => ['required', ...self::QUANTITY],
        ]);

        return response()->json($this->purchases->debitNote($request->user(), $purchase, $this->strings($data, self::FIGURES))->only('id', 'number', 'total'), 201);
    }

    public function showReturn(Request $request, int $id): JsonResponse
    {
        $r = $this->document($request, PurchaseReturn::class, $id, 'purchases.view')->load(['purchase.vendor', 'user:id,name', 'lines.line']);
        $serials = SerialService::onLines($r->lines->map->line, SerialService::of('purchase_return', $r->id));

        return response()->json([
            ...$r->only('id', 'kind', 'number', 'created_at', 'reason', 'net', 'tax', 'rounding', 'total', 'purchase_id'), 'branch' => $r->branch->name, 'user' => $r->user->name,
            'purchase_number' => $r->purchase->number, 'vendor_invoice_number' => $r->purchase->vendor_invoice_number, 'invoice_date' => $r->purchase->invoice_date, 'vendor' => $r->purchase->vendor->only('id', 'name', 'vat_number'),
            'lines' => $r->lines->map(fn ($l) => [...$l->line->only('name', 'name_ar', 'unit_name', 'tax_rate'), ...$l->only('id', 'quantity', 'net', 'tax', 'total'), 'serials' => $serials[$l->purchase_line_id]]),
        ]);
    }

    /** kind: return (goods went back) or note (debit notes); both without it. */
    public function returns(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => 'nullable|in:return,note'])['kind'] ?? null;
        $search = $this->search($request);
        $query = $this->visible($request, PurchaseReturn::query(), 'purchases.view')->when($kind, fn ($q) => $q->where('kind', $kind))->with(['purchase.vendor:id,name', 'branch:id,name', 'user:id,name'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")
                ->orWhereHas('purchase', fn ($p) => $p->whereLike('number', "%$search%")->orWhereHas('vendor', fn ($v) => $v->whereLike('name', "%$search%")))));

        return $this->page($query, fn (PurchaseReturn $r) => [
            ...$r->only('id', 'number', 'created_at', 'reason', 'total', 'purchase_id'), 'purchase_number' => $r->purchase->number, 'vendor' => $r->purchase->vendor->name, 'branch' => $r->branch->name, 'user' => $r->user->name,
        ]);
    }

    private function present(Purchase $purchase, Request $request): array
    {
        $p = Purchase::with(['branch.company', 'vendor', 'user:id,name', 'lines', 'charges', 'returns', 'payments', 'receipt:id,number'])->find($purchase->id);
        $returned = PurchaseService::returned($p->id);
        $credited = PurchaseReturnLine::where('purchase_id', $p->id)->groupBy('purchase_line_id')->selectRaw('purchase_line_id, sum(total) AS total')->pluck('total', 'purchase_line_id');
        $user = $request->user();
        $origin = $p->goods_receipt_id ? ['goods_receipt', $p->goods_receipt_id] : ['purchase', $p->id];
        $batches = BatchService::of(...$origin);
        $serials = SerialService::onLines($p->lines, SerialService::of(...$origin));
        $here = SerialService::bought($p->branch_id, $origin);
        $numbered = Product::whereIn('id', $p->lines->pluck('product_id'))->where('tracks_serials', true)->pluck('id')->flip();

        return [
            ...$p->only('id', 'number', 'vendor_invoice_number', 'invoice_date', 'due_date', 'discount', 'net', 'tax', 'rounding', 'total', 'tax_recoverable', 'note', 'created_at'),
            'vendor' => $p->vendor->only('id', 'name', 'vat_number'), 'branch' => $p->branch->name, 'user' => $p->user->name, 'receipt_number' => $p->receipt?->number,
            'lines' => $p->lines->map(fn ($l) => [...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity', 'unit_price', 'discount', 'tax_rate', 'total'), 'returned' => $returned[$l->id] ?? '0', 'credited' => $credited[$l->id] ?? '0', 'batches' => $batches[$l->product_id] ?? [],
                'factor' => (float) $l->factor, 'tracks_serials' => isset($numbered[$l->product_id]), 'serials' => $serials[$l->id], 'serials_here' => $here[$l->product_id] ?? []]),
            'charges' => $p->charges->map->only('id', 'name', 'tax_rate', 'net', 'tax', 'total'),
            'payments' => $p->payments->map->only('id', 'method', 'amount', 'paid_on', 'reference', 'voucher_id'),
            'returns' => $p->returns->map->only('id', 'kind', 'number', 'created_at', 'reason', 'total'),
            'due' => PurchaseService::due($p),
            'can' => ['pay' => $this->can($user, 'purchases.pay', $p->branch), 'return' => $this->can($user, 'purchases.manage', $p->branch)],
        ];
    }
}
