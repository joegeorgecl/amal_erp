<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\GoodsReceipt;
use App\Models\Tenant\Product;
use App\Models\Tenant\PurchaseOrder;
use App\Models\Tenant\Vendor;
use App\Services\Access\AccessControl;
use App\Services\Inventory\BatchService;
use App\Services\Inventory\SerialService;
use App\Services\Purchases\PurchaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Orders sent to vendors, and the goods received for them. */
class PurchaseOrderController extends DocumentController
{
    private const FIGURES = ['quantity', 'unit_price', 'discount', 'expected_total'];

    public function __construct(AccessControl $access, private PurchaseService $purchases)
    {
        parent::__construct($access);
    }

    /** Vendors to choose from, for buyers who may not open the vendor list itself. */
    public function vendors(Request $request): JsonResponse
    {
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
        if (! $this->access->allowsWithin($request->user(), 'purchases.manage', $companyId)) {
            $this->access->deny();
        }

        return response()->json(['data' => Vendor::where(['company_id' => $companyId, 'is_active' => true])->orderBy('name')->get(['id', 'name', 'name_ar', 'vat_number', 'credit_days'])]);
    }

    public function index(Request $request): JsonResponse
    {
        $search = $this->search($request);
        $query = $this->visible($request, PurchaseOrder::query(), 'purchases.view')->with(['vendor:id,name', 'branch:id,name'])
            ->withSum('lines as ordered', 'quantity')
            ->addSelect(['received' => DB::table('goods_receipt_lines')->join('goods_receipts', 'goods_receipts.id', 'goods_receipt_id')->whereColumn('purchase_order_id', 'purchase_orders.id')->whereNull('cancelled_at')->selectRaw('sum(quantity)')])
            ->when($request->boolean('receivable'), fn ($q) => $q->where('status', 'approved')->whereRaw('(SELECT COALESCE(sum(l.quantity), 0) FROM purchase_order_lines l WHERE l.purchase_order_id = purchase_orders.id) > (SELECT COALESCE(sum(g.quantity), 0) FROM goods_receipt_lines g JOIN goods_receipts r ON r.id = g.goods_receipt_id WHERE r.purchase_order_id = purchase_orders.id AND r.cancelled_at IS NULL)'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereHas('vendor', fn ($v) => $v->whereLike('name', "%$search%"))));

        return $this->page($query, fn (PurchaseOrder $o) => [
            ...$o->only('id', 'number', 'order_date', 'expected_date', 'total', 'status'), 'vendor' => $o->vendor->name, 'branch' => $o->branch->name,
            'progress' => self::progress((float) $o->received, (float) $o->ordered),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->present($this->document($request, PurchaseOrder::class, $id, 'purchases.view'), $request));
    }

    public function store(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'purchases.manage');
        $data = $this->validated($request, ['uuid' => 'required|uuid', 'purchase_request_id' => 'nullable|integer']);

        return response()->json($this->present($this->purchases->saveOrder($request->user(), $branch, $data, null), $request), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $order = $this->document($request, PurchaseOrder::class, $id, 'purchases.manage');

        return response()->json($this->present($this->purchases->saveOrder($request->user(), $order->branch, $this->validated($request), $order), $request));
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        $action = $request->validate(['action' => 'required|in:approve,cancel,close'])['action'];
        $order = $this->document($request, PurchaseOrder::class, $id, $action === 'approve' ? 'purchases.approve' : 'purchases.manage');

        return response()->json($this->present($this->purchases->setOrderStatus($request->user(), $order, $action), $request));
    }

    public function receive(Request $request, int $id): JsonResponse
    {
        $order = $this->document($request, PurchaseOrder::class, $id, 'purchases.manage');
        $data = $request->validate([
            'uuid' => 'required|uuid', 'delivery_note' => 'nullable|string|max:100', 'lines' => 'required|array|min:1|max:300',
            'lines.*.purchase_order_line_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY], ...BatchService::RULES, ...SerialService::RULES,
        ]);
        $receipt = $this->purchases->receive($request->user(), $order, $this->strings($data, self::FIGURES));

        return response()->json($receipt->only('id', 'number', 'value'), 201);
    }

    public function receipts(Request $request): JsonResponse
    {
        $search = $this->search($request);
        $query = $this->visible($request, GoodsReceipt::query(), 'purchases.view')->with(['vendor:id,name', 'branch:id,name', 'user:id,name', 'order:id,number', 'purchase:id,number,goods_receipt_id'])
            ->when($request->boolean('open'), fn ($q) => $q->whereNull('cancelled_at')->whereDoesntHave('purchase'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereLike('delivery_note', "%$search%")
                ->orWhereHas('vendor', fn ($v) => $v->whereLike('name', "%$search%"))->orWhereHas('order', fn ($o) => $o->whereLike('number', "%$search%"))));

        return $this->page($query, fn (GoodsReceipt $r) => [
            ...$r->only('id', 'number', 'created_at', 'delivery_note', 'value'), 'vendor' => $r->vendor->name, 'branch' => $r->branch->name, 'user' => $r->user->name,
            'order_number' => $r->order->number, 'purchase_number' => $r->purchase?->number, 'status' => self::receiptStatus($r),
        ]);
    }

    public function receipt(Request $request, int $id): JsonResponse
    {
        $r = $this->document($request, GoodsReceipt::class, $id, 'purchases.view');
        $order = $r->order;
        $ordered = $order->lines->keyBy('id');
        $products = Product::with('taxGroup')->whereIn('id', $r->lines->pluck('product_id'))->get()->keyBy('id');
        $orderedCost = $order->lines->sum(fn ($l) => (float) $l->net + ($r->branch->company->vat_number === null ? (float) $l->tax : 0));
        $vendor = $r->vendor;
        $batches = BatchService::of('goods_receipt', $r->id);
        $serials = SerialService::onLines($r->lines, SerialService::of('goods_receipt', $r->id));

        return response()->json([
            ...$r->only('id', 'number', 'created_at', 'delivery_note', 'value', 'branch_id'), 'vendor' => $vendor->only('id', 'name', 'vat_number'), 'branch' => $r->branch->name, 'user' => $r->user->name,
            'order_number' => $order->number, 'purchase_number' => $r->purchase?->number, 'status' => self::receiptStatus($r),
            'with_tax' => $order->with_tax, 'prices_include_tax' => $order->prices_include_tax, 'discount' => $orderedCost > 0 ? bcdiv(bcmul($order->discount, $r->value, 6), (string) round($orderedCost, 3), 2) : '0',
            'lines' => $r->lines->map(fn ($l) => [
                ...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity', 'cost'), 'unit_price' => $ordered[$l->purchase_order_line_id]->unit_price, 'tax_rate' => $products[$l->product_id]->taxGroup->rate, 'batches' => $batches[$l->product_id] ?? [], 'serials' => $serials[$l->id],
                // A line discount was given on the whole ordered quantity, so this delivery gets its share.
                'discount' => bcdiv(bcmul($ordered[$l->purchase_order_line_id]->discount, $l->quantity, 6), $ordered[$l->purchase_order_line_id]->quantity, 2),
            ]),
            'can_manage' => $this->can($request->user(), 'purchases.manage', $r->branch),
        ]);
    }

    public function cancelReceipt(Request $request, int $id): JsonResponse
    {
        $receipt = $this->purchases->cancelReceipt($request->user(), $this->document($request, GoodsReceipt::class, $id, 'purchases.manage'));

        return response()->json($receipt->only('id', 'number'));
    }

    private function validated(Request $request, array $more = []): array
    {
        $data = $request->validate([
            ...$more, 'vendor_id' => 'required|integer', 'order_date' => 'required|date_format:Y-m-d', 'expected_date' => 'nullable|date_format:Y-m-d|after_or_equal:order_date',
            'with_tax' => 'required|boolean', 'prices_include_tax' => 'required|boolean', 'discount' => ['nullable', ...self::AMOUNT], 'expected_total' => ['required', ...self::AMOUNT], 'note' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1|max:300', 'lines.*.product_unit_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY],
            'lines.*.unit_price' => ['required', ...self::AMOUNT], 'lines.*.discount' => ['nullable', ...self::AMOUNT],
        ]);

        return $this->strings($data, self::FIGURES);
    }

    private function present(PurchaseOrder $order, Request $request): array
    {
        $order = PurchaseOrder::with(['branch.company', 'vendor', 'user:id,name', 'lines', 'receipts', 'request:id,number'])->find($order->id);
        $received = PurchaseService::received($order->id);
        $dated = Product::whereIn('id', $order->lines->pluck('product_id'))->where('tracks_expiry', true)->pluck('id')->flip();
        $numbered = Product::whereIn('id', $order->lines->pluck('product_id'))->where('tracks_serials', true)->pluck('id')->flip();
        $units = DB::table('product_units')->whereIn('product_id', $order->lines->pluck('product_id'))->get()->keyBy(fn ($u) => "$u->product_id-$u->unit_id");
        $user = $request->user();
        $live = $order->receipts->whereNull('cancelled_at');
        $manage = $this->can($user, 'purchases.manage', $order->branch);

        return [
            ...$order->only('id', 'number', 'status', 'order_date', 'expected_date', 'with_tax', 'prices_include_tax', 'discount', 'net', 'tax', 'total', 'note', 'branch_id', 'created_at', 'purchase_request_id'), 'request_number' => $order->request?->number,
            'vendor' => $order->vendor->only('id', 'name', 'vat_number'), 'branch' => $order->branch->name, 'user' => $order->user->name,
            'lines' => $order->lines->map(fn ($l) => [
                ...$l->only('id', 'product_id', 'name', 'name_ar', 'unit_name', 'quantity', 'unit_price', 'discount', 'tax_rate', 'total'), 'received' => $received[$l->id] ?? '0',
                'product_unit_id' => $units["$l->product_id-$l->unit_id"]->id ?? null, 'tracks_expiry' => isset($dated[$l->product_id]), 'tracks_serials' => isset($numbered[$l->product_id]), 'factor' => (float) $l->factor,
            ]),
            'receipts' => $order->receipts->map(fn ($r) => [...$r->only('id', 'number', 'created_at'), 'cancelled' => $r->cancelled_at !== null])->values(),
            'can' => [
                'edit' => $manage && $order->status === 'draft',
                'approve' => $order->status === 'draft' && $this->can($user, 'purchases.approve', $order->branch),
                'receive' => $manage && $order->status === 'approved' && $order->lines->contains(fn ($l) => bccomp($received[$l->id] ?? '0', $l->quantity, 3) < 0),
                'cancel' => $manage && in_array($order->status, ['draft', 'approved'], true) && $live->isEmpty(),
                'close' => $manage && $order->status === 'approved' && $live->isNotEmpty() && $order->lines->contains(fn ($l) => bccomp($received[$l->id] ?? '0', $l->quantity, 3) < 0),
            ],
        ];
    }

    private static function progress(float $received, float $ordered): string
    {
        return $received <= 0 ? 'none' : ($received < $ordered ? 'part' : 'all');
    }

    private static function receiptStatus(GoodsReceipt $r): string
    {
        return $r->cancelled_at ? 'cancelled' : ($r->purchase ? 'invoiced' : 'open');
    }
}
