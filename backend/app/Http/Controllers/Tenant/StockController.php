<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Branch;
use App\Models\Tenant\InventoryMovement;
use App\Models\Tenant\Product;
use App\Models\Tenant\StockAdjustment;
use App\Models\Tenant\StockTransfer;
use App\Services\Access\AccessControl;
use App\Services\Inventory\StockDocumentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What is on the shelves, its history, corrections, and transfers between branches. */
class StockController extends DocumentController
{
    /** Where the document number of a movement is found. */
    private const SOURCES = [
        'sale' => 'sales', 'sale_return' => 'sale_returns', 'purchase' => 'purchases', 'purchase_return' => 'purchase_returns',
        'goods_receipt' => 'goods_receipts', 'stock_transfer' => 'stock_transfers', 'stock_adjustment' => 'stock_adjustments', 'delivery' => 'deliveries',
    ];

    public function __construct(AccessControl $access, private StockDocumentService $documents)
    {
        parent::__construct($access);
    }

    /** One branch, or all branches of the company that the user may see, added together. */
    public function index(Request $request): JsonResponse
    {
        if ($request->filled('branch_id')) {
            $branch = $this->branch($request, 'inventory.view');
            [$companyId, $branches] = [$branch->company_id, [$branch->id]];
        } else {
            $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
            $branches = Branch::where('company_id', $companyId)->get()->filter(fn ($b) => $this->can($request->user(), 'inventory.view', $b))->pluck('id')->all();
            if (! $branches) {
                $this->access->deny();
            }
        }
        $held = DB::table('stock_balances')->whereIn('branch_id', $branches)->groupBy('product_id')->selectRaw('product_id, sum(quantity) AS quantity, sum(value) AS value');
        $query = Product::with(['units.unit:id,name'])->where(['products.company_id' => $companyId, 'type' => 'stock', 'is_active' => true])
            ->leftJoinSub($held, 'held', 'held.product_id', 'products.id')
            ->select('products.*', DB::raw('COALESCE(held.quantity, 0) AS stock_quantity'), DB::raw('COALESCE(held.value, 0) AS stock_value'))
            ->where(fn (Builder $q) => $this->matches($q, $this->search($request)))
            ->when($request->boolean('low'), fn ($q) => $q->whereRaw('COALESCE(held.quantity, 0) <= COALESCE(reorder_level, 0)'))
            ->orderBy('name')->orderBy('products.id');

        return response()->json([
            ...$query->paginate(20)->through(fn (Product $p) => [
                ...$p->only('id', 'sku', 'name', 'name_ar', 'cost_price', 'reorder_level'), 'unit' => $p->units->first()?->unit->name,
                'quantity' => (float) $p->stock_quantity, 'value' => $p->stock_value,
            ])->toArray(),
            'can_adjust' => isset($branch) && $this->can($request->user(), 'inventory.adjust', $branch),
        ]);
    }

    /** Products to put on an order, invoice, transfer or adjustment. */
    public function products(Request $request): JsonResponse
    {
        $branch = Branch::find($request->validate(['branch_id' => 'required|integer'])['branch_id']);
        $user = $request->user();
        if (! $branch || ! collect(['purchases.manage', 'inventory.transfer', 'inventory.adjust'])->contains(fn ($p) => $this->can($user, $p, $branch))) {
            $this->access->deny();
        }
        $rows = Product::with(['units.unit', 'taxGroup'])->where(['products.company_id' => $branch->company_id, 'type' => 'stock', 'is_active' => true])
            ->where(fn (Builder $q) => $this->matches($q, $this->search($request)))->orderBy('name')->orderBy('id')->limit(20)->get();
        $held = DB::table('stock_balances')->where('branch_id', $branch->id)->whereIn('product_id', $rows->pluck('id'))->pluck('quantity', 'product_id');

        return response()->json(['data' => $rows->map(fn (Product $p) => [
            ...$p->only('id', 'sku', 'name', 'name_ar', 'cost_price'), 'tax_rate' => $p->taxGroup->rate, 'stock' => (float) ($held[$p->id] ?? 0),
            'units' => $p->units->map(fn ($u) => [...$u->only('id', 'factor', 'barcode', 'is_base'), 'name' => $u->unit->name, 'allows_decimals' => $u->unit->allows_decimals]),
        ])]);
    }

    /** Everything that went in or out of one product in one branch. */
    public function movements(Request $request, int $productId): JsonResponse
    {
        $branch = $this->branch($request, 'inventory.view');
        $history = InventoryMovement::query()->where(['branch_id' => $branch->id, 'product_id' => $productId])->select('*')->selectRaw('sum(quantity) OVER (ORDER BY id) AS balance');
        $page = InventoryMovement::query()->fromSub($history, 'inventory_movements')->orderByDesc('id')->paginate(20);
        $numbers = $page->getCollection()->whereNotNull('source_id')->groupBy('source_type')->map(
            fn ($rows, $type) => isset(self::SOURCES[$type]) ? DB::table(self::SOURCES[$type])->whereIn('id', $rows->pluck('source_id'))->pluck('number', 'id') : collect()
        );
        $users = DB::table('users')->whereIn('id', $page->getCollection()->pluck('created_by')->filter())->pluck('name', 'id');

        return response()->json($page->through(fn ($m) => [
            ...$m->only('id', 'type', 'note', 'value', 'created_at'), 'quantity' => (float) $m->quantity, 'balance' => (float) $m->balance,
            'number' => $numbers[$m->source_type][$m->source_id] ?? null, 'user' => $users[$m->created_by] ?? null,
        ]));
    }

    /** Sets the quantity of one product, straight from the stock list. */
    public function adjust(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'inventory.adjust');
        $data = $this->strings($request->validate([
            'uuid' => 'nullable|uuid', 'product_id' => 'required|integer', 'quantity' => ['required', ...self::AMOUNT], 'type' => 'required|in:opening,count,damage',
            'unit_cost' => 'nullable|numeric|min:0|max:999999999|decimal:0,4', 'note' => 'nullable|string|max:255',
        ]), ['quantity', 'unit_cost']);
        $document = $this->documents->adjust($request->user(), $branch, $data['uuid'] ?? (string) Str::uuid(), $data['type'],
            [['product_id' => $data['product_id'], 'quantity' => $data['quantity'], 'unit_cost' => $data['unit_cost'] ?? null]], $data['note'] ?? null);

        return response()->json($document->only('id', 'number', 'value'), 201);
    }

    public function adjustments(Request $request): JsonResponse
    {
        $search = $this->search($request);
        $query = $this->visible($request, StockAdjustment::query(), 'inventory.view')->with(['branch:id,name', 'user:id,name'])->withCount('lines')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereHas('lines', fn ($l) => $l->whereLike('name', "%$search%"))));

        return $this->page($query, fn (StockAdjustment $a) => [...$a->only('id', 'number', 'created_at', 'type', 'value', 'note', 'lines_count'), 'branch' => $a->branch->name, 'user' => $a->user->name]);
    }

    public function adjustment(Request $request, int $id): JsonResponse
    {
        $a = $this->document($request, StockAdjustment::class, $id, 'inventory.view');

        return response()->json([
            ...$a->only('id', 'number', 'created_at', 'type', 'value', 'note'), 'branch' => $a->branch->name, 'user' => $a->user->name,
            'lines' => $a->lines->map(fn ($l) => [...$l->only('id', 'name', 'unit_name', 'value'), 'before' => (float) $l->before, 'after' => (float) $l->after]),
        ]);
    }

    /** Many products at once: opening stock, a count, or damaged goods. */
    public function storeAdjustment(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'inventory.adjust');
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'type' => 'required|in:opening,count,damage', 'note' => 'nullable|string|max:255', 'lines' => 'required|array|min:1|max:300',
            'lines.*.product_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::AMOUNT], 'lines.*.unit_cost' => 'nullable|numeric|min:0|max:999999999|decimal:0,4',
        ]), ['quantity', 'unit_cost']);
        $lines = array_map(fn ($l) => $data['type'] === 'damage' ? ['product_id' => $l['product_id'], 'lost' => $l['quantity']] : $l, $data['lines']);
        $document = $this->documents->adjust($request->user(), $branch, $data['uuid'], $data['type'], $lines, $data['note'] ?? null);

        return response()->json($document->only('id', 'number', 'value'), 201);
    }

    /** Branches goods can be sent to. Staff of one branch know the others only by name. */
    public function destinations(Request $request): JsonResponse
    {
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
        if (! $this->access->allowsWithin($request->user(), 'inventory.transfer', $companyId)) {
            $this->access->deny();
        }

        return response()->json(['data' => Branch::where(['company_id' => $companyId, 'is_active' => true])->orderBy('name')->get(['id', 'name'])]);
    }

    /** Both the sending and the receiving branch see a transfer. */
    public function transfers(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeAnywhere($user, 'inventory.view');
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
        $search = $this->search($request);
        $query = StockTransfer::with(['branch', 'toBranch'])->where('company_id', $companyId)
            ->where(fn (Builder $q) => $q->where(fn ($q) => $this->access->restrict($q->whereRaw('true'), $user, 'inventory.view', 'company_id', 'branch_id'))
                ->orWhere(fn ($q) => $this->access->restrict($q->whereRaw('true'), $user, 'inventory.view', 'company_id', 'to_branch_id')))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereHas('lines', fn ($l) => $l->whereLike('name', "%$search%"))));

        return $this->page($query, fn (StockTransfer $t) => [...$t->only('id', 'number', 'created_at', 'status', 'value'), 'from' => $t->branch->name, 'to' => $t->toBranch->name]);
    }

    public function transfer(Request $request, int $id): JsonResponse
    {
        return response()->json($this->presentTransfer($this->findTransfer($request, $id, 'inventory.view', either: true), $request));
    }

    public function storeTransfer(Request $request): JsonResponse
    {
        $from = $this->branch($request, 'inventory.transfer');
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'to_branch_id' => 'required|integer|different:branch_id', 'note' => 'nullable|string|max:500', 'lines' => 'required|array|min:1|max:300',
            'lines.*.product_unit_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY],
        ]), ['quantity']);
        $to = Branch::where(['company_id' => $from->company_id, 'is_active' => true])->find($data['to_branch_id']) ?? $this->access->deny();

        return response()->json($this->presentTransfer($this->documents->send($request->user(), $from, $to, $data), $request), 201);
    }

    public function receiveTransfer(Request $request, int $id): JsonResponse
    {
        $transfer = $this->findTransfer($request, $id, 'inventory.transfer', side: 'toBranch');
        $data = $this->strings($request->validate(['lines' => 'required|array', 'lines.*.id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::AMOUNT]]), ['quantity']);

        return response()->json($this->presentTransfer($this->documents->receive($request->user(), $transfer, array_column($data['lines'], 'quantity', 'id')), $request));
    }

    public function cancelTransfer(Request $request, int $id): JsonResponse
    {
        return response()->json($this->presentTransfer($this->documents->cancel($request->user(), $this->findTransfer($request, $id, 'inventory.transfer')), $request));
    }

    private function findTransfer(Request $request, int $id, string $permission, string $side = 'branch', bool $either = false): StockTransfer
    {
        $transfer = StockTransfer::with(['branch.company', 'toBranch.company'])->find($id);
        $branches = ! $transfer ? [] : ($either ? [$transfer->branch, $transfer->toBranch] : [$transfer->$side]);
        if (! collect($branches)->contains(fn ($b) => $this->can($request->user(), $permission, $b))) {
            $this->access->deny();
        }

        return $transfer;
    }

    private function presentTransfer(StockTransfer $transfer, Request $request): array
    {
        $t = StockTransfer::with(['branch', 'toBranch', 'user:id,name', 'lines'])->find($transfer->id);
        $user = $request->user();

        return [
            ...$t->only('id', 'number', 'created_at', 'finished_at', 'status', 'value', 'note'), 'from' => $t->branch->name, 'to' => $t->toBranch->name, 'user' => $t->user->name,
            'lines' => $t->lines->map->only('id', 'name', 'name_ar', 'unit_name', 'quantity', 'received_quantity'),
            'can_receive' => $t->status === 'sent' && $this->can($user, 'inventory.transfer', $t->toBranch),
            'can_cancel' => $t->status === 'sent' && $this->can($user, 'inventory.transfer', $t->branch),
        ];
    }

    private function matches(Builder $query, string $search): void
    {
        $query->whereRaw('true');
        if ($search !== '') {
            $query->where(fn (Builder $q) => $q->whereLike('name', "%$search%")->orWhereLike('name_ar', "%$search%")->orWhereLike('sku', "%$search%")->orWhereHas('units', fn ($u) => $u->where('barcode', $search)));
        }
    }
}
