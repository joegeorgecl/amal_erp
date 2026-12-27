<?php

namespace App\Services\Accounting;

use App\Models\Tenant\Account;
use App\Models\Tenant\Company;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Figures for the reports, worked out from the journal and the documents each time. Nothing is stored. */
class Reports
{
    /** Accounts whose cost is set against sales to get the gross profit. */
    private const COST_OF_SALES = ['cost_of_goods_sold', 'inventory_adjustment'];

    private const LEDGER_LIMIT = 2000;

    public function __construct(private Company $company, private ?int $branchId = null) {}

    public function profitLoss(string $from, string $to): array
    {
        $sections = ['income' => [], 'cost' => [], 'expense' => []];
        foreach ($this->accounts(['income', 'expense'], $from, $to) as $a) {
            $section = $a->type === 'income' ? 'income' : (in_array($a->system_key, self::COST_OF_SALES, true) ? 'cost' : 'expense');
            $sections[$section][] = $this->row($a, $section === 'income' ? bcmul($a->net, '-1', 3) : $a->net);
        }
        $sum = array_map($this->total(...), $sections);
        $gross = bcsub($sum['income'], $sum['cost'], 3);

        return [...$sections, 'totals' => [...$sum, 'gross' => $gross, 'net' => bcsub($gross, $sum['expense'], 3)]];
    }

    public function balanceSheet(string $date): array
    {
        $sections = ['asset' => [], 'liability' => [], 'equity' => []];
        foreach ($this->accounts(['asset', 'liability', 'equity'], null, $date) as $a) {
            $sections[$a->type][] = $this->row($a, $a->type === 'asset' ? $a->net : bcmul($a->net, '-1', 3));
        }
        // Profit belongs to the owner. It is added here, so no closing entry is needed at the end of a year.
        $start = $this->yearStart($date);
        $profit = fn (?string $from, string $to) => bcmul($this->total(array_map(fn ($a) => ['amount' => $a->net], $this->accounts(['income', 'expense'], $from, $to)->all())), '-1', 3);
        $earlier = $profit(null, Carbon::parse($start)->subDay()->toDateString());
        $sections['equity'][] = ['id' => 'earlier', 'code' => '', 'name' => 'Profit of earlier years', 'name_ar' => 'أرباح السنوات السابقة', 'amount' => $earlier];
        $sections['equity'][] = ['id' => 'current', 'code' => '', 'name' => 'Profit of this year', 'name_ar' => 'أرباح السنة الحالية', 'amount' => $profit($start, $date)];
        $sum = array_map($this->total(...), $sections);

        return [...$sections, 'year_start' => $start, 'totals' => [...$sum, 'liability_equity' => bcadd($sum['liability'], $sum['equity'], 3)]];
    }

    public function trialBalance(string $from, string $to): array
    {
        $rows = $this->lines()->where('e.entry_date', '<=', $to)->join('accounts as a', 'a.id', 'l.account_id')->groupBy('a.id')->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, a.name_ar, COALESCE(sum(l.debit - l.credit) FILTER (WHERE e.entry_date < ?), 0) AS opening, COALESCE(sum(l.debit) FILTER (WHERE e.entry_date >= ?), 0) AS debit,
                COALESCE(sum(l.credit) FILTER (WHERE e.entry_date >= ?), 0) AS credit, sum(l.debit - l.credit) AS closing', [$from, $from, $from])->get()
            ->filter(fn ($r) => bccomp($r->opening, '0', 3) || bccomp($r->debit, '0', 3) || bccomp($r->credit, '0', 3))->values();
        $side = fn (string $column, int $sign) => $rows->reduce(fn ($sum, $r) => bccomp($r->$column, '0', 3) === $sign ? bcadd($sum, ltrim($r->$column, '-'), 3) : $sum, '0.000');

        return ['rows' => $rows, 'totals' => [
            'opening_debit' => $side('opening', 1), 'opening_credit' => $side('opening', -1), 'debit' => $side('debit', 1), 'credit' => $side('credit', 1), 'closing_debit' => $side('closing', 1), 'closing_credit' => $side('closing', -1),
        ]];
    }

    /** Every movement on one account, or with one customer or vendor. `balance` counts debit as positive. */
    public function ledger(string $column, int $id, string $from, string $to): array
    {
        $base = fn () => $this->lines()->where("l.$column", $id);
        $opening = bcadd((string) $base()->where('e.entry_date', '<', $from)->sum(DB::raw('l.debit - l.credit')), '0', 3);
        $period = fn () => $base()->whereBetween('e.entry_date', [$from, $to]);
        $sum = $period()->selectRaw('COALESCE(sum(l.debit), 0) AS debit, COALESCE(sum(l.credit), 0) AS credit, count(*) AS n')->first();
        $balance = $opening;
        $rows = $period()->leftJoin('customers as c', 'c.id', 'l.customer_id')->leftJoin('vendors as v', 'v.id', 'l.vendor_id')->orderBy('e.entry_date')->orderBy('e.id')->orderBy('l.id')->limit(self::LEDGER_LIMIT)
            ->get(['l.id', 'e.id as entry_id', 'e.number', 'e.entry_date', 'e.description', 'e.source_type', 'e.source_id', 'l.description as note', 'l.debit', 'l.credit', DB::raw('COALESCE(c.name, v.name) AS party')])
            ->each(function ($r) use (&$balance) {
                $r->balance = $balance = bcadd($balance, bcsub($r->debit, $r->credit, 3), 3);
            });

        return ['opening' => $opening, 'rows' => $rows, 'debit' => $sum->debit, 'credit' => $sum->credit, 'closing' => bcadd($opening, bcsub($sum->debit, $sum->credit, 3), 3), 'complete' => $sum->n <= self::LEDGER_LIMIT];
    }

    /** Who owes the shop (customer) or whom the shop owes (vendor), today, by how late the invoices are. */
    public function openInvoices(string $kind): array
    {
        $today = $this->company->today();
        $customer = $kind === 'customer';
        $zone = $this->company->timezone();
        $invoices = $customer
            ? DB::table('sales as s')->where('s.company_id', $this->company->id)->selectRaw("s.customer_id AS party_id, COALESCE(s.due_date, (s.sold_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date) AS due_on,
                (SELECT sum(amount) FROM sale_payments p WHERE p.sale_id = s.id AND p.method = 'credit') AS due", [$zone])
            : DB::table('purchases as s')->where('s.company_id', $this->company->id)->selectRaw('s.vendor_id AS party_id, COALESCE(s.due_date, s.invoice_date) AS due_on, s.total - COALESCE((SELECT sum(total) FROM purchase_returns r WHERE r.purchase_id = s.id), 0)
                - COALESCE((SELECT sum(amount) FROM purchase_payments p WHERE p.purchase_id = s.id), 0) AS due');
        $late = DB::query()->fromSub($invoices->when($this->branchId, fn ($q) => $q->where('s.branch_id', $this->branchId)), 'i')->where('due', '>', 0)->groupBy('party_id')
            ->selectRaw('party_id, COALESCE(sum(due) FILTER (WHERE due_on >= ?::date), 0) AS d0, COALESCE(sum(due) FILTER (WHERE ?::date - due_on BETWEEN 1 AND 30), 0) AS d30, COALESCE(sum(due) FILTER (WHERE ?::date - due_on BETWEEN 31 AND 60), 0) AS d60,
                COALESCE(sum(due) FILTER (WHERE ?::date - due_on BETWEEN 61 AND 90), 0) AS d90, COALESCE(sum(due) FILTER (WHERE ?::date - due_on > 90), 0) AS older, sum(due) AS invoices', array_fill(0, 5, $today))->get()->keyBy('party_id');
        // The journal has the last word on the balance. The difference is money not used for an invoice yet.
        $balances = $this->lines()->whereNotNull("l.{$kind}_id")->groupBy("l.{$kind}_id")->selectRaw("l.{$kind}_id AS id, sum(l.debit - l.credit) AS net")->pluck('net', 'id');
        $zero = ['d0' => '0.000', 'd30' => '0.000', 'd60' => '0.000', 'd90' => '0.000', 'older' => '0.000'];
        $rows = DB::table($customer ? 'customers' : 'vendors')->whereIn('id', $balances->keys()->merge($late->keys())->unique())->orderBy('name')->get(['id', 'code', 'name', 'name_ar', 'mobile'])->map(function ($p) use ($balances, $late, $customer, $zero) {
            $balance = bcmul($balances[$p->id] ?? '0', $customer ? '1' : '-1', 3);
            $i = $late[$p->id] ?? null;

            return [...(array) $p, ...($i ? array_intersect_key((array) $i, $zero) : $zero), 'unused' => bcsub($i->invoices ?? '0', $balance, 3), 'balance' => $balance];
        })->filter(fn ($r) => bccomp($r['balance'], '0', 3) || bccomp($r['unused'], '0', 3))->values();
        $totals = [];
        foreach ([...array_keys($zero), 'unused', 'balance'] as $key) {
            $totals[$key] = $rows->reduce(fn ($sum, $r) => bcadd($sum, $r[$key], 3), '0.000');
        }

        return ['date' => $today, 'rows' => $rows, 'totals' => $totals];
    }

    /** Figures for the VAT return, by the date each document was booked. */
    public function vat(string $from, string $to): array
    {
        $period = fn (string $source, string $documents, string $alias) => DB::table('journal_entries as e')->where('e.company_id', $this->company->id)->when($this->branchId, fn ($q) => $q->where('e.branch_id', $this->branchId))
            ->whereBetween('e.entry_date', [$from, $to])->where('e.source_type', $source)->join("$documents as $alias", fn ($j) => $j->whereRaw("$alias.id::text = e.source_id"));
        $sum = fn (Builder $q, string $rate, string $category, string $line, int $sign = 1) => $q->groupByRaw("$rate, $category")->selectRaw("$rate AS rate, $category AS category, $sign * sum($line.net) AS net, $sign * sum($line.tax) AS tax")->get();

        $sales = $sum($period('sale', 'sales', 's')->join('sale_lines as l', 'l.sale_id', 's.id'), 'l.tax_rate', 'l.tax_category', 'l');
        $returned = $sum($period('sale_return', 'sale_returns', 's')->join('sale_return_lines as r', 'r.sale_return_id', 's.id')->join('sale_lines as l', 'l.id', 'r.sale_line_id'), 'l.tax_rate', 'l.tax_category', 'r', -1);
        // Without a VAT number at that time nothing could be claimed back.
        $bought = $sum($period('purchase', 'purchases', 's')->where('s.tax_recoverable', true)->join('purchase_lines as l', 'l.purchase_id', 's.id'), 'l.tax_rate', "''::text", 'l');
        $charged = $sum($period('purchase', 'purchases', 's')->where('s.tax_recoverable', true)->join('purchase_charges as l', 'l.purchase_id', 's.id'), 'l.tax_rate', "''::text", 'l');
        $sentBack = $sum($period('purchase_return', 'purchase_returns', 's')->join('purchases as p', 'p.id', 's.purchase_id')->where('p.tax_recoverable', true)->join('purchase_return_lines as r', 'r.purchase_return_id', 's.id')->join('purchase_lines as l', 'l.id', 'r.purchase_line_id'), 'l.tax_rate', "''::text", 'r', -1);
        $spent = $sum($period('expense', 'expenses', 's')->where('s.tax_recoverable', true)->join('expense_lines as l', 'l.expense_id', 's.id')->where('l.tax_category', '<>', 'O'), 'l.tax_rate', "''::text", 'l');
        $undone = $sum(DB::table('journal_entries as e')->where('e.company_id', $this->company->id)->when($this->branchId, fn ($q) => $q->where('e.branch_id', $this->branchId))->whereBetween('e.entry_date', [$from, $to])
            ->join('journal_entries as o', 'o.id', 'e.reversal_of_id')->where('o.source_type', 'expense')->join('expenses as s', fn ($j) => $j->whereRaw('s.id::text = o.source_id'))->where('s.tax_recoverable', true)
            ->join('expense_lines as l', 'l.expense_id', 's.id')->where('l.tax_category', '<>', 'O'), 'l.tax_rate', "''::text", 'l', -1);

        $output = $this->merge(['sales' => $sales, 'returns' => $returned]);
        $input = $this->merge(['purchases' => $bought->concat($charged), 'returns' => $sentBack, 'expenses' => $spent->concat($undone)]);
        $tax = fn (array $rows) => array_reduce($rows, fn ($sum, $r) => bcadd($sum, $r['tax'], 3), '0.000');
        // Entries typed by hand are shown apart, because some of them (paying the tax) do not belong on a return.
        $manual = $this->lines()->whereBetween('e.entry_date', [$from, $to])->join('accounts as a', 'a.id', 'l.account_id')->whereIn('a.system_key', ['vat_output', 'vat_input'])
            ->leftJoin('journal_entries as o', 'o.id', 'e.reversal_of_id')->whereRaw("COALESCE(o.source_type, e.source_type) IN ('manual', 'voucher')")->sum(DB::raw('l.credit - l.debit'));

        return ['output' => $output, 'input' => $input, 'totals' => ['output' => $tax($output), 'input' => $tax($input), 'due' => bcsub($tax($output), $tax($input), 3), 'manual' => bcadd((string) $manual, '0', 3)]];
    }

    public const SALES_BY = ['day', 'product', 'category', 'customer', 'user', 'branch'];

    /** What was sold, less what came back. Amounts are before tax unless they say otherwise. */
    public function sales(string $from, string $to, string $by): array
    {
        [$key, $name, $nameAr] = [
            'day' => ['x.day::text', 'x.day::text', 'NULL::text'], 'product' => ['p.id', 'p.name', 'p.name_ar'], 'category' => ['g.id', 'g.name', 'g.name_ar'],
            'customer' => ['c.id', 'c.name', 'c.name_ar'], 'user' => ['u.id', 'u.name', 'NULL::text'], 'branch' => ['b.id', 'b.name', 'b.name_ar'],
        ][$by];
        $day = fn (string $column) => "($column AT TIME ZONE 'UTC' AT TIME ZONE '{$this->company->timezone()}')::date";
        $where = fn (Builder $q) => $q->where('s.company_id', $this->company->id)->when($this->branchId, fn ($q) => $q->where('s.branch_id', $this->branchId));
        $sold = $where(DB::table('sales as s'))->join('sale_lines as l', 'l.sale_id', 's.id')->selectRaw("{$day('s.sold_at')} AS day, s.id AS bill, s.branch_id, COALESCE(s.salesperson_id, s.user_id) AS user_id, s.customer_id, l.product_id, l.quantity * l.factor AS quantity, l.net, l.tax, l.total, l.cost");
        $back = $where(DB::table('sales as s'))->join('sale_returns as r', 'r.sale_id', 's.id')->join('sale_return_lines as z', 'z.sale_return_id', 'r.id')->join('sale_lines as l', 'l.id', 'z.sale_line_id')
            ->selectRaw("{$day('r.returned_at')} AS day, NULL::bigint AS bill, s.branch_id, COALESCE(s.salesperson_id, s.user_id) AS user_id, s.customer_id, l.product_id, -z.quantity * l.factor AS quantity, -z.net, -z.tax, -z.total, -z.cost");
        $sums = 'count(DISTINCT x.bill) AS bills, sum(x.quantity) AS quantity, sum(x.net) AS net, sum(x.tax) AS tax, sum(x.total) AS total, sum(x.cost) AS cost, sum(x.net - x.cost) AS profit';
        $query = fn () => DB::query()->fromSub($sold->clone()->unionAll($back->clone()), 'x')->whereBetween('x.day', [$from, $to])->join('products as p', 'p.id', 'x.product_id')->leftJoin('categories as g', 'g.id', 'p.category_id')
            ->join('customers as c', 'c.id', 'x.customer_id')->join('users as u', 'u.id', 'x.user_id')->join('branches as b', 'b.id', 'x.branch_id');
        $rows = $query()->groupByRaw("$key, $name, $nameAr")->selectRaw("$key AS id, $name AS name, $nameAr AS name_ar, $sums")->orderByRaw($by === 'day' ? '1' : 'sum(x.net) DESC, 1')->limit(1000)->get();

        return ['rows' => $rows, 'totals' => $query()->selectRaw($sums)->first()];
    }

    public function yearStart(string $date): string
    {
        $day = Carbon::parse($date);
        $start = $day->copy()->setDate($day->year, $this->company->financial_year_start_month, 1);

        return ($start->gt($day) ? $start->subYear() : $start)->toDateString();
    }

    private function lines(): Builder
    {
        return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', 'l.journal_entry_id')->where('e.company_id', $this->company->id)->when($this->branchId, fn ($q) => $q->where('e.branch_id', $this->branchId));
    }

    /** @return Collection<int, object> accounts that are not zero, with `net` = debit less credit */
    private function accounts(array $types, ?string $from, string $to): Collection
    {
        return $this->lines()->join('accounts as a', 'a.id', 'l.account_id')->whereIn('a.type', $types)->when($from, fn ($q) => $q->where('e.entry_date', '>=', $from))->where('e.entry_date', '<=', $to)
            ->groupBy('a.id')->havingRaw('sum(l.debit - l.credit) <> 0')->orderBy('a.code')->selectRaw('a.id, a.code, a.name, a.name_ar, a.type, a.system_key, sum(l.debit - l.credit) AS net')->get();
    }

    private function row(object $a, string $amount): array
    {
        return ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'name_ar' => $a->name_ar, 'amount' => bcadd($amount, '0', 3)];
    }

    private function total(array $rows): string
    {
        return array_reduce($rows, fn ($sum, $r) => bcadd($sum, $r['amount'], 3), '0.000');
    }

    /** @param  array<string, Collection>  $parts  one row for each kind of document, rate and tax category */
    private function merge(array $parts): array
    {
        $out = [];
        foreach ($parts as $kind => $rows) {
            foreach ($rows as $r) {
                $key = "$kind $r->rate $r->category";
                $out[$key] ??= ['id' => $key, 'kind' => $kind, 'rate' => $r->rate, 'category' => $r->category, 'net' => '0', 'tax' => '0'];
                $out[$key]['net'] = bcadd($out[$key]['net'], $r->net, 3);
                $out[$key]['tax'] = bcadd($out[$key]['tax'], $r->tax, 3);
            }
        }

        return array_values($out);
    }
}
