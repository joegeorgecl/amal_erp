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

    /** Every entry in the books, day by day, with all its lines. */
    public function dayBook(string $from, string $to): array
    {
        $period = fn () => $this->lines()->whereBetween('e.entry_date', [$from, $to]);
        $sum = $period()->selectRaw('COALESCE(sum(l.debit), 0) AS debit, COALESCE(sum(l.credit), 0) AS credit, count(*) AS n')->first();
        $rows = $period()->join('accounts as a', 'a.id', 'l.account_id')->leftJoin('customers as c', 'c.id', 'l.customer_id')->leftJoin('vendors as v', 'v.id', 'l.vendor_id')
            ->orderBy('e.entry_date')->orderBy('e.id')->orderBy('l.id')->limit(self::LEDGER_LIMIT)
            ->get(['l.id', 'e.id as entry_id', 'e.number', 'e.entry_date', 'e.description', 'a.code', 'a.name', 'a.name_ar', 'l.debit', 'l.credit', DB::raw('COALESCE(c.name, v.name) AS party')]);

        return ['rows' => $rows, 'debit' => $sum->debit, 'credit' => $sum->credit, 'complete' => $sum->n <= self::LEDGER_LIMIT];
    }

    /** Every cash and bank account: what was there, what came in, what went out, and what is left. */
    public function money(string $from, string $to): array
    {
        $accounts = MoneyAccounts::all($this->company->id);
        $sums = $this->lines()->whereIn('l.account_id', $accounts->pluck('id'))->where('e.entry_date', '<=', $to)->groupBy('l.account_id')
            ->selectRaw('l.account_id, COALESCE(sum(l.debit - l.credit) FILTER (WHERE e.entry_date < ?), 0) AS opening, COALESCE(sum(l.debit) FILTER (WHERE e.entry_date >= ?), 0) AS came, COALESCE(sum(l.credit) FILTER (WHERE e.entry_date >= ?), 0) AS went', [$from, $from, $from])->get()->keyBy('account_id');
        $rows = $accounts->map(function ($a) use ($sums) {
            [$opening, $came, $went] = [$sums[$a->id]->opening ?? '0', $sums[$a->id]->came ?? '0', $sums[$a->id]->went ?? '0'];

            return [...$a->only('id', 'code', 'name', 'name_ar'), 'opening' => bcadd($opening, '0', 3), 'came' => bcadd($came, '0', 3), 'went' => bcadd($went, '0', 3), 'closing' => bcadd($opening, bcsub($came, $went, 3), 3)];
        });

        return ['rows' => $rows, 'totals' => $this->sums($rows, ['opening', 'came', 'went', 'closing'])];
    }

    /** The same money by what it was for. Money that only moved between the shop's own accounts is not in here. A reversal belongs to what it reversed. */
    public function moneyReasons(string $from, string $to): array
    {
        // Payments of customers and vendors are vouchers too, so the entry itself tells whose money it was.
        $with = fn (string $party) => "EXISTS (SELECT 1 FROM journal_lines z WHERE z.journal_entry_id = e.id AND z.{$party}_id IS NOT NULL)";
        $type = 'COALESCE(o.source_type, e.source_type)';
        $reason = "CASE WHEN $type <> 'voucher' THEN $type WHEN {$with('customer')} THEN 'sale_payment' WHEN {$with('vendor')} THEN 'purchase_payment' ELSE 'voucher' END";
        $entries = $this->lines()->whereIn('l.account_id', MoneyAccounts::all($this->company->id)->pluck('id'))->whereBetween('e.entry_date', [$from, $to])->leftJoin('journal_entries as o', 'o.id', 'e.reversal_of_id')
            ->groupByRaw('e.id, o.source_type, e.source_type')->selectRaw("$reason AS reason, sum(l.debit - l.credit) AS net");
        $rows = DB::query()->fromSub($entries, 'x')->where('net', '<>', 0)->groupBy('reason')->orderByRaw('sum(abs(net)) DESC, reason')
            ->selectRaw('reason, COALESCE(sum(net) FILTER (WHERE net > 0), 0) AS came, COALESCE(-sum(net) FILTER (WHERE net < 0), 0) AS went, sum(net) AS change')->get()->map(fn ($r) => (array) $r);

        return ['rows' => $rows, 'totals' => $this->sums($rows, ['came', 'went', 'change'])];
    }

    /** @param  list<string>  $columns */
    private function sums(Collection $rows, array $columns): array
    {
        return array_combine($columns, array_map(fn (string $c) => $rows->reduce(fn (string $sum, array $r) => bcadd($sum, $r[$c], 3), '0.000'), $columns));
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
        $rows = $this->taxed($from, $to)->groupBy('side', 'kind', 'rate', 'category')->orderByRaw("array_position(ARRAY['sales', 'purchases', 'returns', 'expenses'], kind), rate DESC, category")
            ->selectRaw("side, kind || ' ' || rate || ' ' || category AS id, kind, rate, category, sum(net) AS net, sum(tax) AS tax")->get()->groupBy('side')
            ->map(fn ($rows) => $rows->map(fn ($r) => array_diff_key((array) $r, ['side' => 1]))->all());
        $output = $rows['output'] ?? [];
        $input = $rows['input'] ?? [];
        $tax = fn (array $rows) => array_reduce($rows, fn ($sum, $r) => bcadd($sum, $r['tax'], 3), '0.000');
        // Entries typed by hand are shown apart, because some of them (paying the tax) do not belong on a return.
        $manual = $this->lines()->whereBetween('e.entry_date', [$from, $to])->join('accounts as a', 'a.id', 'l.account_id')->whereIn('a.system_key', ['vat_output', 'vat_input'])
            ->leftJoin('journal_entries as o', 'o.id', 'e.reversal_of_id')->whereRaw("COALESCE(o.source_type, e.source_type) IN ('manual', 'voucher')")->sum(DB::raw('l.credit - l.debit'));

        return ['output' => $output, 'input' => $input, 'totals' => ['output' => $tax($output), 'input' => $tax($input), 'due' => bcsub($tax($output), $tax($input), 3), 'manual' => bcadd((string) $manual, '0', 3)]];
    }

    /** The documents behind the VAT report, one row for each document and rate. `$type` picks business or private customers. */
    public function vatDetails(string $from, string $to, string $side, ?string $type): array
    {
        $query = fn () => $this->taxed($from, $to)->where('side', $side)->when($type, fn ($q) => $q->where('party_type', $type));
        $rows = $query()->groupByRaw('page, document_id, number, reference, day, party, party_ar, vat_number, rate, category')->orderBy('day')->orderBy('number')->orderByDesc('rate')->limit(self::LEDGER_LIMIT + 1)
            ->selectRaw('page, document_id, number, reference, day, party, party_ar, vat_number, rate, category, sum(net) AS net, sum(tax) AS tax, sum(net + tax) AS total')->get();

        return ['rows' => $rows->take(self::LEDGER_LIMIT), 'complete' => $rows->count() <= self::LEDGER_LIMIT,
            'totals' => $query()->selectRaw('COALESCE(sum(net), 0) AS net, COALESCE(sum(tax), 0) AS tax, COALESCE(sum(net + tax), 0) AS total')->first()];
    }

    /** Every taxed line by the date it was booked; what came back or was cancelled has a minus. `page` says what kind of document it is on. */
    private function taxed(string $from, string $to): Builder
    {
        $booked = fn () => DB::table('journal_entries as e')->where('e.company_id', $this->company->id)->when($this->branchId, fn ($q) => $q->where('e.branch_id', $this->branchId))->whereBetween('e.entry_date', [$from, $to]);
        $period = fn (string $source, string $documents) => $booked()->where('e.source_type', $source)->join("$documents as s", fn ($j) => $j->whereRaw('s.id::text = e.source_id'));
        $pick = fn (Builder $q, string $side, string $kind, string $page, string $number, string $party, string $line, string $category, int $sign = 1) => $q
            ->selectRaw("'$side' AS side, '$kind' AS kind, $page AS page, s.id AS document_id, $number, e.entry_date AS day, $party, l.tax_rate AS rate, $category AS category, $sign * $line.net AS net, $sign * $line.tax AS tax");

        $customer = 'c.name AS party, c.name_ar AS party_ar, c.vat_number, c.type AS party_type';
        $vendor = 'c.name AS party, c.name_ar AS party_ar, c.vat_number, NULL::text AS party_type';
        $payee = 's.payee AS party, NULL::text AS party_ar, s.payee_vat_number AS vat_number, NULL::text AS party_type';
        // Without a VAT number at that time nothing could be claimed back.
        $bought = fn () => $period('purchase', 'purchases')->where('s.tax_recoverable', true)->join('vendors as c', 'c.id', 's.vendor_id');
        $spent = fn (Builder $q) => $q->where('s.tax_recoverable', true)->join('expense_lines as l', 'l.expense_id', 's.id')->where('l.tax_category', '<>', 'O');
        $undone = $booked()->join('journal_entries as o', 'o.id', 'e.reversal_of_id')->where('o.source_type', 'expense')->join('expenses as s', fn ($j) => $j->whereRaw('s.id::text = o.source_id'));

        $parts = [
            $pick($period('sale', 'sales')->join('customers as c', 'c.id', 's.customer_id')->join('sale_lines as l', 'l.sale_id', 's.id'),
                'output', 'sales', "CASE WHEN s.shift_id IS NULL THEN 'invoice' ELSE 'till' END", 's.number, s.reference', $customer, 'l', 'l.tax_category::text'),
            $pick($period('sale_return', 'sale_returns')->join('sales as p', 'p.id', 's.sale_id')->join('customers as c', 'c.id', 'p.customer_id')->join('sale_return_lines as r', 'r.sale_return_id', 's.id')->join('sale_lines as l', 'l.id', 'r.sale_line_id'),
                'output', 'returns', 's.kind', 's.number, p.number AS reference', $customer, 'r', 'l.tax_category::text', -1),
            $pick($bought()->join('purchase_lines as l', 'l.purchase_id', 's.id'), 'input', 'purchases', "'purchase'", 's.number, s.vendor_invoice_number AS reference', $vendor, 'l', "''::text"),
            $pick($bought()->join('purchase_charges as l', 'l.purchase_id', 's.id'), 'input', 'purchases', "'purchase'", 's.number, s.vendor_invoice_number AS reference', $vendor, 'l', "''::text"),
            $pick($period('purchase_return', 'purchase_returns')->join('purchases as p', 'p.id', 's.purchase_id')->where('p.tax_recoverable', true)->join('vendors as c', 'c.id', 'p.vendor_id')
                ->join('purchase_return_lines as r', 'r.purchase_return_id', 's.id')->join('purchase_lines as l', 'l.id', 'r.purchase_line_id'), 'input', 'returns', "'purchase_' || s.kind", 's.number, p.vendor_invoice_number AS reference', $vendor, 'r', "''::text", -1),
            $pick($spent($period('expense', 'expenses')), 'input', 'expenses', "'expense'", 's.number, s.reference', $payee, 'l', "''::text"),
            $pick($spent($undone), 'input', 'expenses', "'expense_cancelled'", 's.number, s.reference', $payee, 'l', "''::text", -1),
        ];

        return DB::query()->fromSub(array_reduce(array_slice($parts, 1), fn (Builder $all, Builder $part) => $all->unionAll($part), $parts[0]), 'x');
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
}
