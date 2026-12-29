<?php

namespace App\Services\Accounting;

use Illuminate\Support\Facades\DB;

/** Reports that go through documents one by one, and plain lists of the master data. */
class DocumentReports extends TradeReports
{
    public const EXPENSES_BY = ['category', 'day', 'payee', 'branch', 'each'];

    /** What was spent. A cancelled expense is left out completely. */
    public function expenses(string $from, string $to, string $by): array
    {
        $sums = 'count(DISTINCT e.id) AS expenses, COALESCE(sum(l.net), 0) AS net, COALESCE(sum(l.tax), 0) AS tax, COALESCE(sum(l.total), 0) AS total';
        $query = fn () => $this->owned('expenses as e', 'e')->whereNull('e.cancelled_at')->whereBetween('e.expense_date', [$from, $to])->join('expense_lines as l', 'l.expense_id', 'e.id')
            ->join('accounts as a', 'a.id', 'l.account_id')->join('branches as b', 'b.id', 'e.branch_id');
        if ($by === 'each') {
            $rows = $query()->orderByDesc('e.expense_date')->orderByDesc('e.id')->orderBy('l.id')
                ->selectRaw('l.id, e.id AS document_id, e.number, e.expense_date AS day, e.payee, a.name, a.name_ar, l.description, b.name AS branch, l.net, l.tax, l.total');
        } else {
            [$key, $name, $nameAr] = ['category' => ['a.id', 'a.name', 'a.name_ar'], 'day' => ['e.expense_date::text', 'e.expense_date::text', 'NULL::text'], 'payee' => ['e.payee', 'e.payee', 'NULL::text'], 'branch' => ['b.id', 'b.name', 'b.name_ar']][$by];
            $rows = $query()->groupByRaw("$key, $name, $nameAr")->selectRaw("$key AS id, $name AS name, $nameAr AS name_ar, $sums")->orderByRaw($by === 'day' ? '1' : 'sum(l.net) DESC, 1');
        }

        return [...$this->list($rows), 'totals' => $query()->selectRaw($sums)->first()];
    }

    /** Goods that left or arrived and still wait for their invoice, oldest first. A delivery is worth what its order says. */
    public function notInvoiced(string $kind): array
    {
        $day = $this->day('d.created_at');
        $waiting = "d.id, d.number, $day AS day, ?::date - $day AS days, p.name, p.name_ar, b.name AS branch, o.number AS order_number, d.value AS cost";
        $today = [$this->company->today()];
        $query = $kind === 'customer'
            ? $this->owned('deliveries as d', 'd')->whereNotExists(fn ($q) => $q->from('sales as s')->whereColumn('s.delivery_id', 'd.id'))->join('customers as p', 'p.id', 'd.customer_id')->join('sales_documents as o', 'o.id', 'd.sales_document_id')
                ->selectRaw("$waiting, (SELECT COALESCE(round(sum(l.quantity * w.net / w.quantity), 3), 0) FROM delivery_lines l JOIN sales_document_lines w ON w.sales_document_id = o.id AND w.product_id = l.product_id AND w.unit_id = l.unit_id WHERE l.delivery_id = d.id) AS net", $today)
            : $this->owned('goods_receipts as d', 'd')->whereNotExists(fn ($q) => $q->from('purchases as s')->whereColumn('s.goods_receipt_id', 'd.id'))->join('vendors as p', 'p.id', 'd.vendor_id')->join('purchase_orders as o', 'o.id', 'd.purchase_order_id')
                ->selectRaw("$waiting, d.value AS net", $today);
        $query->whereNull('d.cancelled_at')->join('branches as b', 'b.id', 'd.branch_id');

        return [...$this->list($query->clone()->orderBy('d.id')), 'totals' => DB::query()->fromSub($query, 'x')->selectRaw('COALESCE(sum(cost), 0) AS cost, COALESCE(sum(net), 0) AS net')->first()];
    }

    /** What became of quotations, proforma invoices or orders. Invoices count too when they were made from a later document in the same chain. */
    public function offers(string $from, string $to, string $type): array
    {
        $invoiced = '(WITH RECURSIVE t(id) AS (SELECT d.id UNION ALL SELECT n.id FROM sales_documents n JOIN t ON n.source_id = t.id) SELECT COALESCE(sum(s.total), 0) FROM sales s JOIN t ON t.id = s.sales_document_id)';
        $lost = "d.status = 'cancelled'".($type === 'order' ? '' : " OR (d.status = 'open' AND d.target_date < ?::date)");
        $documents = $this->owned('sales_documents as d', 'd')->where('d.type', $type)->whereBetween('d.document_date', [$from, $to])->join('customers as c', 'c.id', 'd.customer_id')->join('branches as b', 'b.id', 'd.branch_id')
            ->join('users as u', fn ($j) => $j->whereRaw('u.id = COALESCE(d.salesperson_id, d.user_id)'))
            ->selectRaw("d.id, d.number, d.document_date AS day, c.name, c.name_ar, u.name AS seller, b.name AS branch, d.total, $invoiced AS invoiced, ($lost) AS over", $type === 'order' ? [] : [$this->company->today()]);
        $result = "CASE WHEN invoiced > 0 THEN 'sold' WHEN over THEN 'lost' ELSE 'open' END";

        return [...$this->list(DB::query()->fromSub($documents, 'x')->orderByDesc('day')->orderByDesc('id')->selectRaw("id, number, day, name, name_ar, seller, branch, total, invoiced, $result AS result")),
            'totals' => DB::query()->fromSub($documents, 'x')->selectRaw('count(*) AS documents, count(*) FILTER (WHERE invoiced > 0) AS sold, COALESCE(sum(total), 0) AS total, COALESCE(sum(invoiced), 0) AS invoiced')->first()];
    }

    /** Everybody the company sells to or buys from with the balance, or all products with stock. */
    public function lists(string $kind): array
    {
        if ($kind === 'product') {
            $held = $this->owned('stock_balances as h', 'h')->groupBy('h.product_id')->selectRaw('h.product_id, sum(h.quantity) AS quantity, sum(h.value) AS value');
            $query = DB::table('products as p')->where('p.company_id', $this->company->id)->whereNull('p.system_key')->leftJoinSub($held, 'h', 'h.product_id', 'p.id')->leftJoin('categories as g', 'g.id', 'p.category_id')
                ->leftJoin('product_units as pu', fn ($j) => $j->on('pu.product_id', 'p.id')->where('pu.is_base', true))->leftJoin('units as un', 'un.id', 'pu.unit_id')
                ->selectRaw("p.id, p.sku AS code, p.name, p.name_ar, p.is_active, g.name AS category, g.name_ar AS category_ar, un.name AS unit, pu.barcode, pu.selling_price AS price,
                    CASE WHEN p.type = 'stock' THEN COALESCE(h.quantity, 0) END AS stock, CASE WHEN p.type = 'stock' THEN COALESCE(h.value, 0) END AS amount");
        } else {
            $sign = $kind === 'customer' ? 1 : -1;
            $balances = $this->owned('journal_entries as e', 'e')->join('journal_lines as l', 'l.journal_entry_id', 'e.id')->whereNotNull("l.{$kind}_id")->groupBy("l.{$kind}_id")->selectRaw("l.{$kind}_id AS id, $sign * sum(l.debit - l.credit) AS amount");
            $query = DB::table("{$kind}s as p")->where('p.company_id', $this->company->id)->when($kind === 'customer', fn ($q) => $q->where('p.is_walk_in', false))->leftJoinSub($balances, 'h', 'h.id', 'p.id')
                ->selectRaw('p.id, p.code, p.name, p.name_ar, p.is_active, p.mobile, p.email, p.city, p.vat_number, COALESCE(h.amount, 0) AS amount'.($kind === 'customer' ? ', p.type, p.credit_limit' : ''));
        }

        return [...$this->list($query->clone()->orderBy('p.name')->orderBy('p.id')), 'totals' => DB::query()->fromSub($query, 'x')->selectRaw('count(*) AS n, COALESCE(sum(amount), 0) AS amount')->first()];
    }
}
