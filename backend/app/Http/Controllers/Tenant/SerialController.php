<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Branch;
use App\Services\Accounting\TradeReports;
use App\Services\Inventory\SerialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Finds one single piece by its serial number: where it is, who bought it, and everything that happened to it. */
class SerialController extends DocumentController
{
    /** Anybody who sends goods out may see which numbers are on the shelf. */
    private const USERS = ['sales.create', 'sales.invoice', 'sales.deliver', 'inventory.transfer', 'inventory.adjust', 'purchases.manage'];

    /** Who is on the other side of a document. */
    private const PARTIES = [
        'sale' => 'SELECT d.id, c.name FROM sales d JOIN customers c ON c.id = d.customer_id', 'delivery' => 'SELECT d.id, c.name FROM deliveries d JOIN customers c ON c.id = d.customer_id',
        'sale_return' => 'SELECT d.id, c.name FROM sale_returns d JOIN sales s ON s.id = d.sale_id JOIN customers c ON c.id = s.customer_id',
        'purchase' => 'SELECT d.id, v.name FROM purchases d JOIN vendors v ON v.id = d.vendor_id', 'goods_receipt' => 'SELECT d.id, v.name FROM goods_receipts d JOIN vendors v ON v.id = d.vendor_id',
        'purchase_return' => 'SELECT d.id, v.name FROM purchase_returns d JOIN purchases p ON p.id = d.purchase_id JOIN vendors v ON v.id = p.vendor_id',
        'stock_transfer' => 'SELECT d.id, b.name FROM stock_transfers d JOIN branches b ON b.id = d.to_branch_id',
    ];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => 'required|integer', 'branch_id' => 'nullable|integer', 'status' => 'nullable|in:in_stock,sold,transit,vendor,lost']);
        $branches = $this->branches($request, (int) $data['company_id']);
        $search = $this->search($request);
        $page = $this->query()->where('s.company_id', $data['company_id'])->whereIn('s.branch_id', isset($data['branch_id']) ? $branches->intersect([(int) $data['branch_id']]) : $branches)
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('s.status', $status), fn ($q) => $q->when($search === '', fn ($q) => $q->where('s.status', '!=', 'unknown')))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('s.number', '%'.SerialService::tidy($search).'%')->orWhereLike('p.name', "%$search%")->orWhereLike('p.sku', "%$search%")))
            ->orderByDesc('s.moved_at')->orderByDesc('s.id')->paginate(20);
        $documents = $this->documents($page->getCollection());

        return response()->json($page->through(fn ($s) => [...(array) $s, 'moved_at' => self::time($s->moved_at), ...$documents["$s->source_type-$s->source_id"] ?? ['document' => null, 'party' => null]]));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $serial = $this->query()->where('s.id', $id)->first();
        if (! $serial || ! $this->branches($request, $serial->company_id)->contains($serial->branch_id)) {
            $this->access->deny();
        }
        $rows = DB::table('serial_movements as m')->join('branches as b', 'b.id', 'm.branch_id')->leftJoin('users as u', 'u.id', 'm.created_by')->where('m.serial_id', $id)->orderByDesc('m.id')
            ->get(['m.id', 'm.type', 'm.source_type', 'm.source_id', 'm.created_at', 'b.name as branch', 'u.name as user']);
        $documents = $this->documents($rows);
        $left = $serial->status === 'sold' ? $rows->first(fn ($r) => in_array($r->type, ['sale', 'delivery'], true)) : null;
        $warranty = $left && $serial->warranty_months ? now()->parse($left->created_at, 'UTC')->setTimezone(Branch::with('company')->find($serial->branch_id)->company->timezone())->addMonthsNoOverflow($serial->warranty_months)->toDateString() : null;

        return response()->json([
            ...(array) $serial, 'moved_at' => self::time($serial->moved_at), 'warranty_until' => $warranty, ...$documents["$serial->source_type-$serial->source_id"] ?? ['document' => null, 'party' => null],
            'history' => $rows->map(fn ($r) => [...(array) $r, 'created_at' => self::time($r->created_at), ...$documents["$r->source_type-$r->source_id"] ?? ['document' => null, 'party' => null]]),
        ]);
    }

    /** The numbers on the shelf of one branch: of one product to choose from, or the products that a scanned number belongs to. */
    public function available(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => 'required|integer', 'product_id' => 'required_without:number|integer', 'number' => 'nullable|string|max:60']);
        $branch = Branch::find($data['branch_id']);
        if (! $branch || ! collect(self::USERS)->contains(fn ($p) => $this->can($request->user(), $p, $branch))) {
            $this->access->deny();
        }
        $rows = DB::table('serials')->where(['branch_id' => $branch->id, 'status' => 'in_stock'])
            ->when($data['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
            ->when($data['number'] ?? null, fn ($q, $number) => $q->where('number', SerialService::tidy($number)))
            ->orderBy('id')->limit(500)->get(['product_id', 'number']);

        return response()->json(['data' => $rows]);
    }

    private function query()
    {
        return DB::table('serials as s')->join('products as p', 'p.id', 's.product_id')->join('branches as b', 'b.id', 's.branch_id')
            ->select('s.id', 's.company_id', 's.branch_id', 's.product_id', 's.number', 's.status', 's.source_type', 's.source_id', 's.moved_at', 'p.name', 'p.name_ar', 'p.sku', 'p.warranty_months', 'b.name as branch');
    }

    private function branches(Request $request, int $companyId): Collection
    {
        $ids = Branch::where('company_id', $companyId)->get()->filter(fn ($b) => $this->can($request->user(), 'inventory.view', $b))->pluck('id');
        if ($ids->isEmpty()) {
            $this->access->deny();
        }

        return $ids;
    }

    /** @return array<string, array{document: ?string, party: ?string}> */
    private function documents(Collection $rows): array
    {
        $found = [];
        foreach ($rows->whereNotNull('source_id')->groupBy('source_type') as $type => $list) {
            if (! isset(TradeReports::SOURCES[$type])) {
                continue;
            }
            $ids = $list->pluck('source_id')->unique()->values();
            $parties = isset(self::PARTIES[$type]) ? DB::table(DB::raw('('.self::PARTIES[$type].') AS d'))->whereIn('id', $ids)->pluck('name', 'id') : collect();
            foreach (DB::table(TradeReports::SOURCES[$type])->whereIn('id', $ids)->pluck('number', 'id') as $id => $number) {
                $found["$type-$id"] = ['document' => $number, 'party' => $parties[$id] ?? null];
            }
        }

        return $found;
    }

    private static function time(string $value): string
    {
        return now()->parse($value, 'UTC')->toJSON();
    }
}
