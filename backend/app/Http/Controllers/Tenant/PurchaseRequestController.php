<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Product;
use App\Models\Tenant\PurchaseRequest;
use App\Services\Access\AccessControl;
use App\Services\Inventory\ProductPicks;
use App\Services\Purchases\PurchaseRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Staff ask for goods to be bought, somebody approves it, and a buyer makes the orders. */
class PurchaseRequestController extends DocumentController
{
    /** The permission that each step needs. */
    private const NEEDS = ['approve' => 'purchases.approve', 'reject' => 'purchases.approve', 'cancel' => 'purchases.request', 'close' => 'purchases.manage'];

    private const READERS = ['purchases.request', 'purchases.view', 'purchases.approve'];

    public function __construct(AccessControl $access, private PurchaseRequestService $requests)
    {
        parent::__construct($access);
    }

    /** `waiting=1`: only those where the user has the next step, to approve or to order. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate(['company_id' => 'required|integer', 'status' => 'nullable|in:open,approved,partly,done,rejected,cancelled,closed', 'waiting' => 'nullable|boolean']);
        if (! collect(self::READERS)->contains(fn ($p) => $this->access->allowsWithin($user, $p, (int) $data['company_id']))) {
            $this->access->deny();
        }
        $search = $this->search($request);
        $mine = fn (string $permission) => fn (Builder $q) => $this->access->restrict($q->whereRaw('true'), $user, $permission, 'company_id', 'branch_id');
        $query = PurchaseRequest::with(['branch:id,name', 'user:id,name'])->withCount('lines')->where('company_id', $data['company_id'])
            ->where(function (Builder $q) use ($mine) {
                foreach (self::READERS as $permission) {
                    $q->orWhere($mine($permission));
                }
            })
            ->when($request->boolean('waiting'), fn ($q) => $q->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('status', 'open')->where($mine('purchases.approve')))
                ->orWhere(fn (Builder $q) => $q->whereIn('status', PurchaseRequest::LIVE)->where($mine('purchases.manage')))))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereHas('lines', fn ($l) => $l->whereLike('name', "%$search%"))));

        return $this->page($query, fn (PurchaseRequest $r) => [...$r->only('id', 'number', 'created_at', 'status', 'needed_by', 'lines_count'), 'branch' => $r->branch->name, 'user' => $r->user->name]);
    }

    public function store(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'purchases.request');
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'needed_by' => 'nullable|date_format:Y-m-d|after_or_equal:'.$branch->company->today(), 'note' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1|max:300', 'lines.*.product_unit_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY],
        ]), ['quantity']);

        return response()->json($this->requests->ask($request->user(), $branch, $data)->only('id', 'number'), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $r = $this->read($request, $id);
        $user = $request->user();
        $ordered = PurchaseRequestService::ordered($r->id);
        $buyer = $this->can($user, 'purchases.manage', $r->branch) || $this->can($user, 'purchases.view', $r->branch);
        // Where each product was bought last, because an order goes to one vendor.
        $vendors = $buyer ? DB::table('purchase_lines as l')->join('purchases as p', 'p.id', 'l.purchase_id')->join('vendors as v', 'v.id', 'p.vendor_id')->whereIn('l.product_id', $r->lines->pluck('product_id'))
            ->orderBy('l.product_id')->orderByDesc('p.invoice_date')->orderByDesc('p.id')->selectRaw('DISTINCT ON (l.product_id) l.product_id, v.name')->pluck('name', 'product_id') : [];

        return response()->json([
            ...$r->only('id', 'number', 'created_at', 'status', 'needed_by', 'note', 'answer', 'decided_at'), 'branch' => $r->branch->name, 'user' => $r->user->name, 'decided_by' => $r->decider?->name,
            'lines' => $r->lines->map(fn ($l) => [...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity'), 'ordered' => bcdiv($ordered[$l->product_id] ?? '0', $l->factor, 3), 'vendor' => $vendors[$l->product_id] ?? null]),
            'orders' => $buyer ? $r->orders->map(fn ($o) => [...$o->only('id', 'number', 'order_date', 'status'), 'vendor' => $o->vendor->name]) : [],
            'can' => [
                ...collect(self::NEEDS)->map(fn ($permission, $action) => in_array($r->status, PurchaseRequestService::ACTIONS[$action], true) && $this->can($user, $permission, $r->branch)),
                'order' => in_array($r->status, PurchaseRequest::LIVE, true) && $this->can($user, 'purchases.manage', $r->branch),
            ],
        ]);
    }

    /** What is still to be ordered, to fill the form of a new purchase order. */
    public function form(Request $request, int $id, ProductPicks $picks): JsonResponse
    {
        $r = $this->document($request, PurchaseRequest::class, $id, 'purchases.manage');
        $ordered = PurchaseRequestService::ordered($r->id);
        $products = $picks->present(Product::whereIn('id', $r->lines->pluck('product_id'))->where('is_active', true)->get(), $r->branch)->keyBy('id');
        $lines = $r->lines->map(function ($l) use ($products, $ordered) {
            $unit = collect($products[$l->product_id]['units'] ?? [])->firstWhere('unit_id', $l->unit_id);
            $left = bcdiv(bcsub(bcmul($l->quantity, $l->factor, 6), $ordered[$l->product_id] ?? '0', 6), $l->factor, 3);
            // Part of a carton was ordered in pieces: a whole one is suggested for the rest.
            $whole = $unit && ! $unit['allows_decimals'] && bccomp($left, bcadd($left, '0', 0), 3) > 0;

            return ['product' => $products[$l->product_id] ?? null, 'unit' => $unit['id'] ?? null, 'name' => $l->name, 'quantity' => $whole ? bcadd($left, '1', 0) : $left];
        })->filter(fn ($l) => bccomp($l['quantity'], '0', 3) > 0)->values();

        return response()->json([...$r->only('id', 'number', 'note', 'needed_by', 'branch_id'), 'branch' => $r->branch->name, 'lines' => $lines]);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(array_keys(self::NEEDS))], 'reason' => 'nullable|required_if:action,reject|string|max:255']);
        $r = $this->document($request, PurchaseRequest::class, $id, self::NEEDS[$data['action']]);

        return response()->json($this->requests->decide($request->user(), $r, $data['action'], $data['reason'] ?? null)->only('id', 'status'));
    }

    private function read(Request $request, int $id): PurchaseRequest
    {
        $r = PurchaseRequest::with(['branch.company', 'lines', 'orders.vendor:id,name', 'user:id,name', 'decider:id,name'])->find($id);
        if (! $r || ! collect(self::READERS)->contains(fn ($p) => $this->can($request->user(), $p, $r->branch))) {
            $this->access->deny();
        }

        return $r;
    }
}
