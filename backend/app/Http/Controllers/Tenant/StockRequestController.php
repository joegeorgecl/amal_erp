<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Product;
use App\Models\Tenant\StockRequest;
use App\Services\Access\AccessControl;
use App\Services\Inventory\ProductPicks;
use App\Services\Inventory\StockRequestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A branch asks another branch for goods. That branch sends them, all or in parts, or says no. */
class StockRequestController extends DocumentController
{
    public function __construct(AccessControl $access, private StockRequestService $requests)
    {
        parent::__construct($access);
    }

    /** Both branches see a request. `waiting=1`: only those that the user can send goods for. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeAnywhere($user, 'inventory.view');
        $data = $request->validate(['company_id' => 'required|integer', 'status' => 'nullable|in:open,partly,done,rejected,cancelled,closed', 'waiting' => 'nullable|boolean']);
        $search = $this->search($request);
        $mine = fn (string $permission, string $column) => fn (Builder $q) => $this->access->restrict($q->whereRaw('true'), $user, $permission, 'company_id', $column);
        $query = StockRequest::with(['branch', 'fromBranch', 'user:id,name'])->withCount('lines')->where('company_id', $data['company_id'])
            ->where(fn (Builder $q) => $q->where($mine('inventory.view', 'branch_id'))->orWhere($mine('inventory.view', 'from_branch_id')))
            ->when($request->boolean('waiting'), fn ($q) => $q->whereIn('status', StockRequest::LIVE)->where($mine('inventory.transfer', 'from_branch_id')))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereHas('lines', fn ($l) => $l->whereLike('name', "%$search%"))));

        return $this->page($query, fn (StockRequest $r) => [...$r->only('id', 'number', 'created_at', 'status', 'needed_by', 'lines_count'), 'branch' => $r->branch->name, 'from' => $r->fromBranch->name, 'user' => $r->user->name]);
    }

    public function store(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'inventory.transfer');
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'from_branch_id' => 'required|integer|different:branch_id', 'needed_by' => 'nullable|date_format:Y-m-d|after_or_equal:'.$branch->company->today(), 'note' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1|max:300', 'lines.*.product_unit_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY],
        ]), ['quantity']);
        $from = Branch::where(['company_id' => $branch->company_id, 'is_active' => true])->find($data['from_branch_id']) ?? $this->access->deny();

        return response()->json($this->requests->ask($request->user(), $branch, $from, $data)->only('id', 'number'), 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $r = $this->find($request, $id, 'inventory.view', ['branch', 'fromBranch']);
        $user = $request->user();
        $sent = StockRequestService::sent($r->id);
        $asks = $this->can($user, 'inventory.transfer', $r->branch);
        $sends = $this->can($user, 'inventory.transfer', $r->fromBranch);

        return response()->json([
            ...$r->only('id', 'number', 'created_at', 'status', 'needed_by', 'note', 'answer'), 'branch' => $r->branch->name, 'from' => $r->fromBranch->name, 'user' => $r->user->name,
            'lines' => $r->lines->map(fn ($l) => [...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity'), 'sent' => $sent[StockRequestService::key($l->product_id, $l->unit_id)] ?? '0']),
            'transfers' => $r->transfers->map->only('id', 'number', 'created_at', 'status'),
            'can' => [
                'send' => $sends && in_array($r->status, StockRequest::LIVE, true), 'reject' => $sends && $r->status === 'open',
                'cancel' => $asks && $r->status === 'open', 'close' => ($asks || $sends) && $r->status === 'partly',
            ],
        ]);
    }

    /** What is still to be sent, to fill the form of a new transfer. */
    public function form(Request $request, int $id, ProductPicks $picks): JsonResponse
    {
        $r = $this->find($request, $id, 'inventory.transfer', ['fromBranch']);
        $sent = StockRequestService::sent($r->id);
        $products = $picks->present(Product::whereIn('id', $r->lines->pluck('product_id'))->where('is_active', true)->get(), $r->fromBranch)->keyBy('id');
        $lines = $r->lines->map(function ($l) use ($products, $sent) {
            $unit = collect($products[$l->product_id]['units'] ?? [])->firstWhere('unit_id', $l->unit_id);

            return ['product' => $products[$l->product_id] ?? null, 'unit' => $unit['id'] ?? null, 'name' => $l->name, 'quantity' => bcsub($l->quantity, $sent[StockRequestService::key($l->product_id, $l->unit_id)] ?? '0', 3)];
        })->filter(fn ($l) => bccomp($l['quantity'], '0', 3) > 0)->values();

        return response()->json([...$r->only('id', 'number', 'note'), 'from_id' => $r->from_branch_id, 'from' => $r->fromBranch->name, 'to_id' => $r->branch_id, 'to' => $r->branch->name, 'lines' => $lines]);
    }

    public function finish(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['action' => 'required|in:reject,cancel,close', 'reason' => 'nullable|required_if:action,reject|string|max:255']);
        $r = $this->find($request, $id, 'inventory.transfer', ['reject' => ['fromBranch'], 'cancel' => ['branch'], 'close' => ['branch', 'fromBranch']][$data['action']]);

        return response()->json($this->requests->finish($request->user(), $r, $data['action'], $data['reason'] ?? null)->only('id', 'status'));
    }

    /** @param  list<string>  $sides  the user needs the permission in one of these branches */
    private function find(Request $request, int $id, string $permission, array $sides): StockRequest
    {
        $r = StockRequest::with(['branch.company', 'fromBranch.company', 'lines', 'transfers', 'user:id,name'])->find($id);
        if (! $r || ! collect($sides)->contains(fn ($side) => $this->can($request->user(), $permission, $r->$side))) {
            $this->access->deny();
        }

        return $r;
    }
}
