<?php

namespace App\Services\Accounting;

use App\Models\Tenant\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Reports about goods: what was sold, bought, moved and lost. Money before tax unless it says otherwise, quantities in the basic unit. */
class TradeReports
{
    public const SALES_BY = ['day', 'product', 'category', 'customer', 'user', 'branch'];

    public const PURCHASES_BY = ['day', 'product', 'category', 'vendor', 'branch'];

    public const TRANSFERS = ['sent', 'received', 'cancelled'];

    public const ADJUSTMENTS = ['opening', 'count', 'damage'];

    /** Where the document number of a stock movement is found. */
    public const SOURCES = [
        'sale' => 'sales', 'sale_return' => 'sale_returns', 'purchase' => 'purchases', 'purchase_return' => 'purchase_returns',
        'goods_receipt' => 'goods_receipts', 'stock_transfer' => 'stock_transfers', 'stock_adjustment' => 'stock_adjustments', 'delivery' => 'deliveries',
    ];

    /** Longer lists would only be slow. The answer says when something was left out; totals always count everything. */
    private const LIMIT = 2000;

    public function __construct(protected Company $company, protected ?int $branchId = null) {}

    /** What was sold, less what came back. Rounding belongs to the bill and not to one product. */
    public function sales(string $from, string $to, string $by): array
    {
        [$key, $name, $nameAr] = [
            'day' => ['x.day::text', 'x.day::text', 'NULL::text'], 'product' => ['p.id', 'p.name', 'p.name_ar'], 'category' => ['g.id', 'g.name', 'g.name_ar'],
            'customer' => ['c.id', 'c.name', 'c.name_ar'], 'user' => ['u.id', 'u.name', 'NULL::text'], 'branch' => ['b.id', 'b.name', 'b.name_ar'],
        ][$by];
        $sums = 'count(DISTINCT x.bill) AS bills, sum(x.quantity) AS quantity, sum(x.net) AS net, sum(x.tax) AS tax, sum(x.total) AS total, sum(x.cost) AS cost, sum(x.net - x.cost) AS profit';
        $query = fn () => $this->sold()->whereBetween('x.day', [$from, $to])->leftJoin('products as p', 'p.id', 'x.product_id')->leftJoin('categories as g', 'g.id', 'p.category_id')
            ->join('customers as c', 'c.id', 'x.customer_id')->join('users as u', 'u.id', 'x.user_id')->join('branches as b', 'b.id', 'x.branch_id');

        return [...$this->list($query()->groupByRaw("$key, $name, $nameAr")->selectRaw("$key AS id, $name AS name, $nameAr AS name_ar, $sums")->orderByRaw($by === 'day' ? '1' : 'sum(x.net) DESC, 1')),
            'totals' => $query()->selectRaw($sums)->first()];
    }

    /** The last seven days for the first page, with yesterday to compare. The same figures as the sales report. */
    public function week(): array
    {
        $today = Carbon::parse($this->company->today());
        $from = $today->copy()->subDays(6)->toDateString();
        $query = fn () => $this->sold($from)->whereBetween('x.day', [$from, $today->toDateString()]);
        $days = $query()->groupBy('x.day')->selectRaw('x.day::text AS day, count(DISTINCT x.bill) AS bills, sum(x.total) AS total, sum(x.net - x.cost) AS profit')->get()->keyBy('day');
        $none = ['bills' => 0, 'total' => '0.000', 'profit' => '0.000'];

        return [
            'days' => collect(range(6, 0))->map(fn (int $ago) => $today->copy()->subDays($ago)->toDateString())->map(fn (string $day) => [...$none, ...(array) ($days[$day] ?? []), 'day' => $day]),
            'best' => $query()->join('products as p', 'p.id', 'x.product_id')->whereNull('p.system_key')->leftJoinSub($this->baseUnits(), 'bu', 'bu.product_id', 'p.id')->groupByRaw('p.id, p.name, p.name_ar, bu.unit')
                ->havingRaw('sum(x.quantity) > 0')->orderByRaw('sum(x.total) DESC, p.id')->limit(5)->selectRaw('p.id, p.name, p.name_ar, bu.unit, sum(x.quantity) AS quantity, sum(x.total) AS total')->get(),
        ];
    }

    /** The profit of every bill. A return or credit note has its own line on the day it was made, so the total is that of the sales report. */
    public function bills(string $from, string $to, bool $lowestFirst): array
    {
        $sums = 'sum(x.net) AS net, sum(x.cost) AS cost, sum(x.net - x.cost) AS profit';
        $query = fn () => $this->sold()->whereBetween('x.day', [$from, $to]);
        $rows = $query()->join('customers as c', 'c.id', 'x.customer_id')->join('users as u', 'u.id', 'x.user_id')->join('branches as b', 'b.id', 'x.branch_id')
            ->groupByRaw('x.kind, x.document_id, x.number, x.day, c.name, c.name_ar, u.name, b.name')
            ->selectRaw("x.kind, x.document_id, x.number, x.day, c.name AS customer, c.name_ar AS customer_ar, u.name AS seller, b.name AS branch, $sums")
            ->orderByRaw($lowestFirst ? 'sum(x.net - x.cost), x.day DESC, x.document_id DESC' : 'x.day DESC, x.document_id DESC, x.kind');

        return [...$this->list($rows), 'totals' => $query()->selectRaw($sums)->first()];
    }

    /** What was bought, less what went back. Freight, customs and rounding belong to the invoice and not to one product. */
    public function purchases(string $from, string $to, string $by): array
    {
        [$key, $name, $nameAr] = [
            'day' => ['x.day::text', 'x.day::text', 'NULL::text'], 'product' => ['p.id', 'p.name', 'p.name_ar'], 'category' => ['g.id', 'g.name', 'g.name_ar'],
            'vendor' => ['v.id', 'v.name', 'v.name_ar'], 'branch' => ['b.id', 'b.name', 'b.name_ar'],
        ][$by];
        $sums = 'count(DISTINCT x.bill) AS bills, sum(x.quantity) AS quantity, sum(x.net) AS net, sum(x.tax) AS tax, sum(x.total) AS total';
        $query = fn () => $this->bought()->whereBetween('x.day', [$from, $to])->leftJoin('products as p', 'p.id', 'x.product_id')->leftJoin('categories as g', 'g.id', 'p.category_id')
            ->join('vendors as v', 'v.id', 'x.vendor_id')->join('branches as b', 'b.id', 'x.branch_id');

        return [...$this->list($query()->groupByRaw("$key, $name, $nameAr")->selectRaw("$key AS id, $name AS name, $nameAr AS name_ar, $sums")->orderByRaw($by === 'day' ? '1' : 'sum(x.net) DESC, 1')),
            'totals' => $query()->selectRaw($sums)->first()];
    }

    /** Sales and purchases of every month, with the same figures as their own reports. A month without both is left out. */
    public function months(string $from, string $to): array
    {
        $month = "to_char(x.day, 'YYYY-MM')";
        $sums = fn (Builder $q, string $columns) => $q->whereBetween('x.day', [$from, $to])->groupByRaw($month)->selectRaw("$month AS month, $columns")->get()->keyBy('month');
        $sold = $sums($this->sold(), 'sum(x.net) AS net, sum(x.cost) AS cost');
        $bought = $sums($this->bought(), 'sum(x.net) AS net');
        $rows = $sold->keys()->merge($bought->keys())->unique()->sort()->values()->map(function (string $m) use ($sold, $bought) {
            [$sales, $cost, $purchases] = [$sold[$m]->net ?? '0.000', $sold[$m]->cost ?? '0.000', $bought[$m]->net ?? '0.000'];

            return ['month' => $m, 'sales' => $sales, 'cost' => $cost, 'purchases' => $purchases, 'difference' => bcsub($sales, $purchases, 3)];
        });

        return ['rows' => $rows, 'totals' => collect(['sales', 'cost', 'purchases', 'difference'])->mapWithKeys(fn (string $k) => [$k => $rows->reduce(fn (string $sum, array $r) => bcadd($sum, $r[$k], 3), '0.000')])];
    }

    /** Every product that was sent to another branch. One branch sees what it sent and what was sent to it. Cancelled ones only when asked for. */
    public function transfers(string $from, string $to, ?string $status): array
    {
        $day = $this->day('t.created_at');
        $query = fn () => DB::table('stock_transfers as t')->where('t.company_id', $this->company->id)->when($this->branchId, fn ($q) => $q->where(fn ($q) => $q->where('t.branch_id', $this->branchId)->orWhere('t.to_branch_id', $this->branchId)))
            ->when($status, fn ($q) => $q->where('t.status', $status), fn ($q) => $q->where('t.status', '<>', 'cancelled'))->whereRaw("$day BETWEEN ? AND ?", [$from, $to])->join('stock_transfer_lines as l', 'l.stock_transfer_id', 't.id');

        return [...$this->list($query()->join('branches as b', 'b.id', 't.branch_id')->join('branches as c', 'c.id', 't.to_branch_id')->orderByDesc('t.id')->orderBy('l.id')
            ->selectRaw("l.id, t.id AS document_id, t.number, $day AS day, t.status, b.name AS from_branch, c.name AS to_branch, l.name, l.name_ar, l.unit_name AS unit, l.quantity, l.received_quantity AS received, l.quantity - l.received_quantity AS missing, l.cost AS value")),
            'totals' => $query()->selectRaw('COALESCE(sum(l.cost), 0) AS value')->first()];
    }

    /** What is still expected on approved purchase orders today. The latest promise comes last, orders without a date after that. */
    public function awaited(): array
    {
        $received = DB::table('goods_receipt_lines as l')->join('goods_receipts as r', 'r.id', 'l.goods_receipt_id')->whereNull('r.cancelled_at')->groupBy('l.purchase_order_line_id')->selectRaw('l.purchase_order_line_id AS id, sum(l.quantity) AS quantity');
        $query = fn () => $this->owned('purchase_orders as o', 'o')->where('o.status', 'approved')->join('purchase_order_lines as l', 'l.purchase_order_id', 'o.id')->leftJoinSub($received, 'r', 'r.id', 'l.id')->whereRaw('l.quantity > COALESCE(r.quantity, 0)');
        $value = 'round(l.net * (l.quantity - COALESCE(r.quantity, 0)) / l.quantity, 3)';

        return [...$this->list($query()->join('vendors as v', 'v.id', 'o.vendor_id')->join('branches as b', 'b.id', 'o.branch_id')->orderByRaw('o.expected_date NULLS LAST, o.id, l.id')
            ->selectRaw("l.id, o.id AS document_id, o.number, o.order_date, o.expected_date, NULLIF(GREATEST(?::date - o.expected_date, 0), 0) AS days_late, v.name AS vendor, v.name_ar AS vendor_ar, b.name AS branch, l.name, l.name_ar, l.unit_name AS unit,
                l.quantity AS ordered, COALESCE(r.quantity, 0) AS received, l.quantity - COALESCE(r.quantity, 0) AS missing, $value AS value", [$this->company->today()])),
            'totals' => $query()->selectRaw("COALESCE(sum($value), 0) AS value")->first()];
    }

    /** Every bought line as `x`, and every line that went back with a minus. Charges and rounding are lines without a product. */
    private function bought(): Builder
    {
        $day = $this->day('r.created_at');
        $bill = 's.id AS bill, s.branch_id, s.vendor_id';

        return DB::query()->fromSub($this->union([
            $this->owned('purchases as s', 's')->join('purchase_lines as l', 'l.purchase_id', 's.id')->selectRaw("s.invoice_date AS day, $bill, l.product_id, l.quantity * l.factor AS quantity, l.net, l.tax, l.total"),
            $this->owned('purchases as s', 's')->join('purchase_charges as l', 'l.purchase_id', 's.id')->selectRaw("s.invoice_date AS day, $bill, NULL::bigint AS product_id, 0::numeric AS quantity, l.net, l.tax, l.total"),
            $this->owned('purchases as s', 's')->where('s.rounding', '<>', 0)->selectRaw("s.invoice_date AS day, $bill, NULL::bigint AS product_id, 0::numeric AS quantity, 0::numeric AS net, 0::numeric AS tax, s.rounding AS total"),
            $this->owned('purchases as s', 's')->join('purchase_returns as r', 'r.purchase_id', 's.id')->join('purchase_return_lines as z', 'z.purchase_return_id', 'r.id')->join('purchase_lines as l', 'l.id', 'z.purchase_line_id')
                ->selectRaw("$day AS day, NULL::bigint AS bill, s.branch_id, s.vendor_id, l.product_id, -z.quantity * l.factor AS quantity, -z.net, -z.tax, -z.total"),
            $this->owned('purchases as s', 's')->join('purchase_returns as r', 'r.purchase_id', 's.id')->where('r.rounding', '<>', 0)
                ->selectRaw("$day AS day, NULL::bigint AS bill, s.branch_id, s.vendor_id, NULL::bigint AS product_id, 0::numeric AS quantity, 0::numeric AS net, 0::numeric AS tax, -r.rounding AS total"),
        ]), 'x');
    }

    /** For every product: what there was, what came in, what went out, and what is left. */
    public function movement(string $from, string $to): array
    {
        $day = $this->day('m.created_at');
        $in = fn (string $types, string $name) => "COALESCE(sum(m.quantity) FILTER (WHERE $day >= ? AND m.type IN ($types)), 0) AS $name";
        $query = $this->owned('inventory_movements as m', 'm')->whereRaw("$day <= ?", [$to])->join('products as p', 'p.id', 'm.product_id')->leftJoinSub($this->baseUnits(), 'bu', 'bu.product_id', 'p.id')
            ->groupByRaw('p.id, p.sku, p.name, p.name_ar, bu.unit')->havingRaw("sum(m.quantity) <> 0 OR sum(m.value) <> 0 OR count(*) FILTER (WHERE $day >= ?) > 0", [$from])
            ->selectRaw("p.id, p.sku, p.name, p.name_ar, bu.unit, COALESCE(sum(m.quantity) FILTER (WHERE $day < ?), 0) AS opening, "
                .$in("'purchase', 'purchase_return', 'receipt', 'receipt_cancelled'", 'bought').', '.$in("'sale', 'return', 'delivery', 'delivery_cancelled'", 'sold').', '
                .$in("'transfer_out', 'transfer_in', 'transfer_cancelled'", 'moved').', '.$in("'opening', 'count', 'damage'", 'adjusted').', sum(m.quantity) AS closing, sum(m.value) AS value', array_fill(0, 5, $from));

        return [...$this->list($query->clone()->orderBy('p.name')->orderBy('p.id')), 'totals' => DB::query()->fromSub($query, 'x')->selectRaw('COALESCE(sum(value), 0) AS value')->first()];
    }

    /** Everything that went in or out of one product. */
    public function history(int $productId, string $from, string $to): array
    {
        $day = $this->day('m.created_at');
        $base = fn () => $this->owned('inventory_movements as m', 'm')->where('m.product_id', $productId);
        $opening = $base()->whereRaw("$day < ?", [$from])->selectRaw('COALESCE(sum(quantity), 0) AS quantity')->value('quantity');
        $period = fn () => $base()->whereRaw("$day BETWEEN ? AND ?", [$from, $to]);
        $list = $this->list($period()->join('branches as b', 'b.id', 'm.branch_id')->orderBy('m.id')->selectRaw("m.id, $day AS day, m.type, m.quantity, m.value, m.note, m.source_type, m.source_id, b.name AS branch"));
        $sums = $period()->selectRaw('COALESCE(sum(quantity) FILTER (WHERE quantity > 0), 0) AS came, COALESCE(-sum(quantity) FILTER (WHERE quantity < 0), 0) AS went')->first();
        $numbers = $list['rows']->whereNotNull('source_id')->groupBy('source_type')->map(
            fn ($rows, $type) => isset(self::SOURCES[$type]) ? DB::table(self::SOURCES[$type])->whereIn('id', $rows->pluck('source_id')->unique())->pluck('number', 'id') : collect()
        );
        $balance = $opening;
        foreach ($list['rows'] as $r) {
            $r->number = $numbers[$r->source_type][$r->source_id] ?? null;
            $r->balance = $balance = bcadd($balance, $r->quantity, 6);
        }

        return [...$list, 'opening' => $opening, 'came' => $sums->came, 'went' => $sums->went, 'closing' => bcadd($opening, bcsub($sums->came, $sums->went, 6), 6)];
    }

    /** Products at or below their reorder level in each branch, with what is already on its way. `short` fills up to the maximum, if there is one. */
    public function reorder(): array
    {
        $branches = fn (Builder $q, string $column) => $q->when($this->branchId, fn ($q) => $q->where($column, $this->branchId));
        $received = DB::table('goods_receipt_lines as l')->join('goods_receipts as r', 'r.id', 'l.goods_receipt_id')->whereNull('r.cancelled_at')->groupBy('l.purchase_order_line_id')->selectRaw('l.purchase_order_line_id AS id, sum(l.quantity) AS quantity');
        $ordered = $this->owned('purchase_orders as o', 'o')->where('o.status', 'approved')->join('purchase_order_lines as l', 'l.purchase_order_id', 'o.id')->leftJoinSub($received, 'r', 'r.id', 'l.id')
            ->selectRaw('o.branch_id, l.product_id, GREATEST(l.quantity - COALESCE(r.quantity, 0), 0) * l.factor AS quantity');
        $moving = $branches(DB::table('stock_transfers as t')->where('t.company_id', $this->company->id), 't.to_branch_id')->where('t.status', 'sent')->join('stock_transfer_lines as l', 'l.stock_transfer_id', 't.id')
            ->selectRaw('t.to_branch_id AS branch_id, l.product_id, l.quantity * l.factor AS quantity');
        $coming = DB::query()->fromSub($ordered->unionAll($moving), 'y')->groupBy('branch_id', 'product_id')->selectRaw('branch_id, product_id, sum(quantity) AS quantity');

        return $this->list($branches(DB::table('products as p')->where(['p.company_id' => $this->company->id, 'p.type' => 'stock', 'p.is_active' => true])->whereNotNull('p.reorder_level')
            ->join('branches as b', fn ($j) => $j->on('b.company_id', 'p.company_id')->where('b.is_active', true)), 'b.id')
            ->leftJoin('stock_balances as s', fn ($j) => $j->on('s.product_id', 'p.id')->on('s.branch_id', 'b.id'))
            ->leftJoinSub($coming, 'c', fn ($j) => $j->on('c.product_id', 'p.id')->on('c.branch_id', 'b.id'))->leftJoinSub($this->baseUnits(), 'bu', 'bu.product_id', 'p.id')
            ->whereRaw('COALESCE(s.quantity, 0) <= p.reorder_level')->orderBy('p.name')->orderBy('p.id')->orderBy('b.id')
            ->selectRaw("p.id || '-' || b.id AS id, p.sku, p.name, p.name_ar, bu.unit, b.name AS branch, COALESCE(s.quantity, 0) AS stock, p.reorder_level, COALESCE(c.quantity, 0) AS coming,
                GREATEST(COALESCE(p.max_stock, p.reorder_level) - COALESCE(s.quantity, 0) - COALESCE(c.quantity, 0), 0) AS short,
                (SELECT v.name FROM purchase_lines l JOIN purchases s ON s.id = l.purchase_id JOIN vendors v ON v.id = s.vendor_id WHERE l.product_id = p.id ORDER BY s.invoice_date DESC, s.id DESC LIMIT 1) AS vendor"));
    }

    /** How quickly products sell. The slow list has only goods that are still on the shelf, because those tie up money. */
    public function speed(string $from, string $to, bool $slow): array
    {
        $sold = $this->sold()->where('x.day', '<=', $to)->groupBy('x.product_id')
            ->selectRaw('x.product_id, COALESCE(sum(x.quantity) FILTER (WHERE x.day >= ?), 0) AS quantity, COALESCE(sum(x.net) FILTER (WHERE x.day >= ?), 0) AS net, max(x.day) FILTER (WHERE x.bill IS NOT NULL) AS last_sold', [$from, $from]);
        $held = $this->owned('stock_balances as h', 'h')->groupBy('h.product_id')->selectRaw('h.product_id, sum(h.quantity) AS quantity, sum(h.value) AS value');
        $days = (int) Carbon::parse($from)->diffInDays(Carbon::parse(min($to, $this->company->today()))) + 1;
        $query = DB::table('products as p')->where(['p.company_id' => $this->company->id, 'p.type' => 'stock'])->leftJoinSub($sold, 's', 's.product_id', 'p.id')->leftJoinSub($held, 'h', 'h.product_id', 'p.id')
            ->leftJoinSub($this->baseUnits(), 'bu', 'bu.product_id', 'p.id')
            ->whereRaw($slow ? 'h.quantity > 0' : 's.quantity > 0')->orderByRaw($slow ? 'COALESCE(s.quantity, 0) / h.quantity, h.value DESC, p.id' : 's.quantity DESC, p.id')
            ->selectRaw('p.id, p.sku, p.name, p.name_ar, bu.unit, COALESCE(s.quantity, 0) AS quantity, COALESCE(s.net, 0) AS net, s.last_sold, COALESCE(h.quantity, 0) AS stock, COALESCE(h.value, 0) AS value,
                CASE WHEN s.quantity > 0 THEN floor(COALESCE(h.quantity, 0) * ? / s.quantity) END AS days_left', [max($days, 1)]);

        return $this->list($query);
    }

    /** Goods that were lost, found at a count, or entered as opening stock. */
    public function adjustments(string $from, string $to, ?string $type): array
    {
        $day = $this->day('m.created_at');
        $query = fn () => $this->owned('inventory_movements as m', 'm')->whereIn('m.type', $type ? [$type] : self::ADJUSTMENTS)->whereRaw("$day BETWEEN ? AND ?", [$from, $to]);

        return [...$this->list($query()->join('products as p', 'p.id', 'm.product_id')->join('branches as b', 'b.id', 'm.branch_id')->leftJoin('users as u', 'u.id', 'm.created_by')->leftJoinSub($this->baseUnits(), 'bu', 'bu.product_id', 'p.id')
            ->leftJoin('stock_adjustments as a', fn ($j) => $j->on('a.id', 'm.source_id')->where('m.source_type', 'stock_adjustment'))->orderByDesc('m.id')
            ->selectRaw("m.id, $day AS day, a.id AS document_id, a.number, m.type, p.sku, p.name, p.name_ar, bu.unit, b.name AS branch, m.quantity, m.value, m.note, u.name AS user_name")),
            'totals' => $query()->selectRaw('COALESCE(sum(m.value), 0) AS value')->first()];
    }

    /**
     * Every sold line as `x`, and every returned line with a minus. The rounding of a bill is a line without a product.
     * With `since`, older documents are not read at all, which keeps the first page quick in a shop with years of sales.
     */
    private function sold(?string $since = null): Builder
    {
        // A day earlier, because the calendar day at the shop is not the one in UTC.
        $after = fn (string $column) => fn (Builder $q) => $q->when($since, fn ($q) => $q->where($column, '>=', Carbon::parse($since)->subDay()));
        $who = 's.branch_id, COALESCE(s.salesperson_id, s.user_id) AS user_id, s.customer_id, l.product_id';
        $sold = $this->owned('sales as s', 's')->join('sale_lines as l', 'l.sale_id', 's.id')->tap($after('s.sold_at'))
            ->selectRaw("CASE WHEN s.shift_id IS NULL THEN 'invoice' ELSE 'till' END AS kind, s.id AS document_id, s.number, {$this->day('s.sold_at')} AS day, s.id AS bill, $who, l.quantity * l.factor AS quantity, l.net, l.tax, l.total, l.cost");
        $back = $this->owned('sales as s', 's')->join('sale_returns as r', 'r.sale_id', 's.id')->join('sale_return_lines as z', 'z.sale_return_id', 'r.id')->join('sale_lines as l', 'l.id', 'z.sale_line_id')->tap($after('r.returned_at'))
            ->selectRaw("r.kind, r.id AS document_id, r.number, {$this->day('r.returned_at')} AS day, NULL::bigint AS bill, $who, -z.quantity * l.factor AS quantity, -z.net, -z.tax, -z.total, -z.cost");

        $who = 's.branch_id, COALESCE(s.salesperson_id, s.user_id) AS user_id, s.customer_id, NULL::bigint AS product_id, 0::numeric AS quantity, 0::numeric AS net, 0::numeric AS tax';
        $rounded = $this->owned('sales as s', 's')->where('s.rounding', '<>', 0)->tap($after('s.sold_at'))
            ->selectRaw("CASE WHEN s.shift_id IS NULL THEN 'invoice' ELSE 'till' END AS kind, s.id AS document_id, s.number, {$this->day('s.sold_at')} AS day, s.id AS bill, $who, s.rounding AS total, 0::numeric AS cost");
        $roundedBack = $this->owned('sales as s', 's')->join('sale_returns as r', 'r.sale_id', 's.id')->where('r.rounding', '<>', 0)->tap($after('r.returned_at'))
            ->selectRaw("r.kind, r.id AS document_id, r.number, {$this->day('r.returned_at')} AS day, NULL::bigint AS bill, $who, -r.rounding AS total, 0::numeric AS cost");

        return DB::query()->fromSub($this->union([$sold, $back, $rounded, $roundedBack]), 'x');
    }

    /** The name of each product's basic unit. */
    protected function baseUnits(): Builder
    {
        return DB::table('product_units as pu')->join('units as un', 'un.id', 'pu.unit_id')->where(['pu.company_id' => $this->company->id, 'pu.is_base' => true])->select('pu.product_id', 'un.name as unit');
    }

    protected function owned(string $table, string $alias): Builder
    {
        return DB::table($table)->where("$alias.company_id", $this->company->id)->when($this->branchId, fn ($q) => $q->where("$alias.branch_id", $this->branchId));
    }

    /** @param  list<Builder>  $parts */
    private function union(array $parts): Builder
    {
        return array_reduce(array_slice($parts, 1), fn (Builder $all, Builder $part) => $all->unionAll($part), $parts[0]->clone());
    }

    /** The calendar day at the shop of a moment stored in UTC. */
    protected function day(string $column): string
    {
        return "($column AT TIME ZONE 'UTC' AT TIME ZONE '{$this->company->timezone()}')::date";
    }

    protected function list(Builder $query): array
    {
        $rows = $query->limit(self::LIMIT + 1)->get();

        return ['rows' => $rows->take(self::LIMIT)->values(), 'complete' => $rows->count() <= self::LIMIT];
    }
}
