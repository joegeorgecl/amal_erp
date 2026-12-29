<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\InventoryMovement;
use App\Models\Tenant\Product;
use App\Models\Tenant\StockAdjustment;
use App\Models\Tenant\StockTransfer;
use App\Services\Access\AccessControl;
use App\Services\Accounting\TradeReports;
use App\Services\Inventory\BatchService;
use App\Services\Inventory\SerialService;
use App\Services\Inventory\StockDocumentService;
use App\Services\Inventory\StockService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What is on the shelves, its history, corrections, and transfers between branches. */
class StockController extends DocumentController
{
    public function __construct(AccessControl $access, private StockDocumentService $documents, private StockService $stock)
    {
        parent::__construct($access);
    }

    /** @return array{0: int, 1: Collection<int, Branch>} the company, and one branch or all that the user may see */
    private function branches(Request $request): array
    {
        if ($request->filled('branch_id')) {
            $branch = $this->branch($request, 'inventory.view');

            return [$branch->company_id, collect([$branch])];
        }
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
        $branches = Branch::with('company')->where('company_id', $companyId)->get()->filter(fn ($b) => $this->can($request->user(), 'inventory.view', $b));
        if ($branches->isEmpty()) {
            $this->access->deny();
        }

        return [$companyId, $branches];
    }

    /** One branch, or all branches of the company that the user may see, added together. */
    public function index(Request $request): JsonResponse
    {
        [$companyId, $list] = $this->branches($request);
        $branches = $list->pluck('id')->all();
        $branch = $request->filled('branch_id') ? $list->first() : null;
        $held = DB::table('stock_balances')->whereIn('branch_id', $branches)->groupBy('product_id')->selectRaw('product_id, sum(quantity) AS quantity, sum(value) AS value');
        $query = Product::with(['units.unit:id,name'])->where(['products.company_id' => $companyId, 'type' => 'stock', 'is_active' => true])
            ->leftJoinSub($held, 'held', 'held.product_id', 'products.id')
            ->select('products.*', DB::raw('COALESCE(held.quantity, 0) AS stock_quantity'), DB::raw('COALESCE(held.value, 0) AS stock_value'))
            ->where(fn (Builder $q) => $this->matches($q, $this->search($request)))
            ->when($request->boolean('low'), fn ($q) => $q->whereRaw('COALESCE(held.quantity, 0) <= COALESCE(reorder_level, 0)'))
            ->orderBy('name')->orderBy('products.id');

        return response()->json([
            ...$query->paginate(20)->through(fn (Product $p) => [
                ...$p->only('id', 'sku', 'name', 'name_ar', 'cost_price', 'reorder_level', 'tracks_expiry', 'tracks_serials'), 'unit' => $p->units->first()?->unit->name,
                'quantity' => (float) $p->stock_quantity, 'value' => $p->stock_value,
            ])->toArray(),
            'can_adjust' => $branch && $this->can($request->user(), 'inventory.adjust', $branch),
        ]);
    }

    /** Stock by expiry date, the first to expire first, and how much is expired or soon will be. `days` looks that far ahead. */
    public function expiry(Request $request): JsonResponse
    {
        [$companyId, $branches] = $this->branches($request);
        $filter = $request->validate(['show' => 'nullable|in:expired,soon,dated,undated', 'days' => 'nullable|integer|min:1|max:3650']);
        $day = now()->parse($today = $branches->first()->company->today());
        $limit = $day->copy()->addDays((int) ($filter['days'] ?? 30))->toDateString();
        $stock = DB::table('stock_balances as s')->join('products as p', 'p.id', 's.product_id')->where(['p.tracks_expiry' => true, 's.company_id' => $companyId])->whereIn('s.branch_id', $branches->pluck('id'))->where('s.quantity', '>', 0);
        // Each batch is worth its share of the average cost. Whatever has no batch has no date yet.
        $rows = DB::query()->fromSub(
            (clone $stock)->join('batch_balances as x', fn ($j) => $j->on('x.branch_id', 's.branch_id')->on('x.product_id', 's.product_id'))->join('batches as b', 'b.id', 'x.batch_id')->where('x.quantity', '>', 0)
                ->selectRaw('s.branch_id, s.product_id, b.id AS batch_id, b.number, b.expiry_date, x.quantity, round(s.value * x.quantity / s.quantity, 3) AS value')
                ->unionAll((clone $stock)->leftJoinSub(DB::table('batch_balances')->groupBy('branch_id', 'product_id')->selectRaw('branch_id, product_id, sum(quantity) AS dated'), 'd', fn ($j) => $j->on('d.branch_id', 's.branch_id')->on('d.product_id', 's.product_id'))
                    ->whereRaw('s.quantity > COALESCE(d.dated, 0)')
                    ->selectRaw('s.branch_id, s.product_id, NULL, NULL, NULL, s.quantity - COALESCE(d.dated, 0), round(s.value * (s.quantity - COALESCE(d.dated, 0)) / s.quantity, 3)')), 'r');
        $kinds = ['expired' => fn ($q) => $q->where('expiry_date', '<', $today), 'soon' => fn ($q) => $q->whereBetween('expiry_date', [$today, $limit]),
            'dated' => fn ($q) => $q->whereNotNull('expiry_date'), 'undated' => fn ($q) => $q->whereNull('expiry_date')];
        $summary = [];
        foreach (['expired', 'soon', 'undated'] as $kind) {
            $summary[$kind] = (clone $rows)->tap($kinds[$kind])->selectRaw('count(*) AS count, COALESCE(sum(value), 0) AS value')->first();
        }
        $page = $rows->join('products as p', 'p.id', 'r.product_id')->join('branches as br', 'br.id', 'r.branch_id')
            ->join('product_units as pu', fn ($j) => $j->on('pu.product_id', 'p.id')->where('pu.is_base', true))->join('units as u', 'u.id', 'pu.unit_id')
            ->tap($kinds[$filter['show'] ?? 'dated'])
            ->when($this->search($request) !== '', fn ($q) => $q->where(fn ($q) => $q->whereIn('p.id', Product::where('company_id', $companyId)->search($this->search($request))->select('id'))->orWhereLike('r.number', '%'.$this->search($request).'%')))
            ->orderBy('expiry_date')->orderBy('p.name')->orderBy('r.product_id')->orderBy('r.branch_id')->orderBy('r.batch_id')
            ->select('r.*', 'p.name', 'p.name_ar', 'p.sku', 'br.name as branch', 'u.name as unit')->paginate(20);
        $adjust = $branches->filter(fn ($b) => $this->can($request->user(), 'inventory.adjust', $b))->pluck('id')->flip();

        return response()->json([
            ...$page->through(fn ($r) => [
                ...(array) $r, 'id' => "$r->branch_id-$r->product_id-$r->batch_id", 'quantity' => (float) $r->quantity,
                'days' => $r->expiry_date ? (int) $day->diffInDays(now()->parse($r->expiry_date), false) : null, 'can_adjust' => isset($adjust[$r->branch_id]),
            ])->toArray(), 'summary' => $summary,
        ]);
    }

    /** Enters the expiry date of goods that have none, or corrects a wrong one. */
    public function setExpiry(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'inventory.adjust');
        $data = $this->strings($request->validate([
            'product_id' => 'required|integer', 'batch_id' => 'nullable|integer', 'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,6'],
            'expiry_date' => 'required|date_format:Y-m-d|after:2000-01-01|before:2100-01-01', 'number' => 'nullable|string|max:60',
        ]), []);
        $product = Product::where(['company_id' => $branch->company_id, 'tracks_expiry' => true])->find($data['product_id']) ?? $this->access->deny();
        DB::transaction(function () use ($branch, $product, $data) {
            $this->stock->lock($branch, [$product->id]);
            $old = isset($data['batch_id']) ? DB::table('batches')->where(['id' => $data['batch_id'], 'product_id' => $product->id])->first(['number', 'expiry_date']) : null;
            $quantity = number_format((float) $data['quantity'], 6, '.', '');
            $this->stock->batches->setDate($branch, $product, $data['batch_id'] ?? null, $quantity, $data['expiry_date'], $data['number'] ?? null);
            AuditLog::record('expiry date', $product, $old ? (array) $old : null, ['number' => $data['number'] ?? null, 'expiry_date' => $data['expiry_date'], 'quantity' => (float) $quantity], $branch->company_id, $branch->id);
        });

        return response()->json(['ok' => true]);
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

        $batches = $this->stock->batches->held($branch->id, $rows->where('tracks_expiry', true)->pluck('id')->all())->groupBy('product_id');

        return response()->json(['data' => $rows->map(fn (Product $p) => [
            ...$p->only('id', 'sku', 'name', 'name_ar', 'cost_price', 'tracks_expiry', 'tracks_serials'), 'batches' => ($batches[$p->id] ?? collect())->map(fn ($b) => ['id' => $b->batch_id, 'number' => $b->number, 'expiry_date' => $b->expiry_date, 'quantity' => (float) $b->quantity]), 'tax_rate' => $p->taxGroup->rate, 'stock' => (float) ($held[$p->id] ?? 0),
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
            fn ($rows, $type) => isset(TradeReports::SOURCES[$type]) ? DB::table(TradeReports::SOURCES[$type])->whereIn('id', $rows->pluck('source_id'))->pluck('number', 'id') : collect()
        );
        $users = DB::table('users')->whereIn('id', $page->getCollection()->pluck('created_by')->filter())->pluck('name', 'id');
        $batches = BatchService::texts(fn ($q) => $q->whereIn('m.id', $page->getCollection()->pluck('id')), 'm.id');

        return response()->json($page->through(fn ($m) => [
            ...$m->only('id', 'type', 'note', 'value', 'created_at'), 'quantity' => (float) $m->quantity, 'balance' => (float) $m->balance,
            'number' => $numbers[$m->source_type][$m->source_id] ?? null, 'user' => $users[$m->created_by] ?? null, 'batches' => $batches[$m->id] ?? [],
        ]));
    }

    /** Sets the quantity of one product, straight from the stock list. */
    public function adjust(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'inventory.adjust');
        $data = $this->strings($request->validate([
            'uuid' => 'nullable|uuid', 'product_id' => 'required|integer', 'quantity' => ['required', ...self::AMOUNT], 'type' => 'required|in:opening,count,damage',
            'unit_cost' => 'nullable|numeric|min:0|max:999999999|decimal:0,4', 'note' => 'nullable|string|max:255',
            'expiry_date' => 'nullable|date_format:Y-m-d|after:2000-01-01|before:2100-01-01', 'batch_number' => 'nullable|string|max:60',
        ]), ['quantity', 'unit_cost']);
        $batches = isset($data['expiry_date']) ? [['expiry_date' => $data['expiry_date'], 'number' => $data['batch_number'] ?? null]] : null;
        $document = $this->documents->adjust($request->user(), $branch, $data['uuid'] ?? (string) Str::uuid(), $data['type'],
            [['product_id' => $data['product_id'], 'quantity' => $data['quantity'], 'unit_cost' => $data['unit_cost'] ?? null, 'batches' => $batches]], $data['note'] ?? null);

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
        $serials = SerialService::of('stock_adjustment', $a->id);

        return response()->json([
            ...$a->only('id', 'number', 'created_at', 'type', 'value', 'note'), 'branch' => $a->branch->name, 'user' => $a->user->name,
            'lines' => $a->lines->map(fn ($l) => [...$l->only('id', 'name', 'unit_name', 'value'), 'before' => (float) $l->before, 'after' => (float) $l->after, 'serials' => $serials[$l->product_id] ?? []]),
        ]);
    }

    /** Many products at once: opening stock, a count, or damaged goods. */
    public function storeAdjustment(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'inventory.adjust');
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'type' => 'required|in:opening,count,damage', 'note' => 'nullable|string|max:255', 'lines' => 'required|array|min:1|max:300',
            'lines.*.product_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::AMOUNT], 'lines.*.unit_cost' => 'nullable|numeric|min:0|max:999999999|decimal:0,4',
            ...BatchService::RULES, ...SerialService::RULES, 'lines.*.batch_id' => 'nullable|integer',
        ]), ['quantity', 'unit_cost']);
        $lines = array_map(fn ($l) => $data['type'] === 'damage' ? ['product_id' => $l['product_id'], 'lost' => $l['quantity'], 'batch_id' => $l['batch_id'] ?? null, 'serials' => $l['serials'] ?? null] : [...$l, 'batch_id' => null], $data['lines']);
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
            'lines.*.product_unit_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY], ...SerialService::RULES,
        ]), ['quantity']);
        $to = Branch::where(['company_id' => $from->company_id, 'is_active' => true])->find($data['to_branch_id']) ?? $this->access->deny();

        return response()->json($this->presentTransfer($this->documents->send($request->user(), $from, $to, $data), $request), 201);
    }

    public function receiveTransfer(Request $request, int $id): JsonResponse
    {
        $transfer = $this->findTransfer($request, $id, 'inventory.transfer', side: 'toBranch');
        $data = $this->strings($request->validate(['lines' => 'required|array', 'lines.*.id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::AMOUNT], ...SerialService::RULES]), ['quantity']);

        return response()->json($this->presentTransfer($this->documents->receive($request->user(), $transfer, array_column($data['lines'], 'quantity', 'id'), array_column($data['lines'], 'serials', 'id')), $request));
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
        $all = SerialService::of('stock_transfer', $t->id);
        $serials = SerialService::onLines($t->lines, $all);

        return [
            ...$t->only('id', 'number', 'created_at', 'finished_at', 'status', 'value', 'note'), 'from' => $t->branch->name, 'to' => $t->toBranch->name, 'user' => $t->user->name,
            'lines' => $t->lines->map(fn ($l) => [...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity', 'received_quantity'), 'factor' => (float) $l->factor, 'serials' => $serials[$l->id], 'serials_sent' => $all[$l->product_id] ?? []]),
            'can_receive' => $t->status === 'sent' && $this->can($user, 'inventory.transfer', $t->toBranch),
            'can_cancel' => $t->status === 'sent' && $this->can($user, 'inventory.transfer', $t->branch),
        ];
    }

    private function matches(Builder $query, string $search): void
    {
        $query->whereRaw('true');
        if ($search !== '') {
            $query->search($search);
        }
    }
}
