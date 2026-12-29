<?php

namespace Tests\Feature;

use App\Models\Central\Tenant;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AccountingTest extends TestCase
{
    private Tenant $t;

    private string $owner;

    private int $company;

    private int $branch;

    private array $accounts;

    private int $customer;

    private int $vendor;

    private int $unit;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
        $this->t->run(fn () => DB::table('companies')->update(['vat_number' => '300000000000003']));
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
        $this->accounts = $this->ids('accounts');
        $this->today = now('Asia/Riyadh')->toDateString();
        $this->customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2B', 'price_level' => 'retail', 'credit_limit' => '10000'])->assertCreated()->json('id');
        $this->vendor = $this->send('POST', 'vendors', ['company_id' => $this->company, 'name' => 'Pepsi', 'vat_number' => '310000000000003'])->assertCreated()->json('id');
        $this->unit = $this->send('POST', 'products', [
            'company_id' => $this->company, 'name' => 'Water', 'type' => 'stock', 'category_id' => $this->ids('categories')['General'], 'tax_group_id' => $this->ids('tax-groups')['VAT 15%'],
            'price_includes_tax' => false, 'cost_price' => '5', 'units' => [['unit_id' => $this->ids('units')['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '10', 'barcode' => '111']],
        ])->assertCreated()->json('units.0.id');
    }

    private function send(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $token ?? $this->owner);
    }

    private function ids(string $path): array
    {
        return array_column($this->send('GET', "$path?company_id=$this->company&all=1")->json('data'), 'id', 'name');
    }

    private function staff(string $role, bool $wholeCompany = false): string
    {
        $name = Str::lower(Str::random(8));
        $this->t->run(fn () => User::create(['name' => $name, 'username' => $name, 'employee_code' => $name, 'password' => self::PASSWORD])
            ->assignments()->create(['role_id' => Role::where('name', $role)->first()->id, 'company_id' => $this->company, 'branch_id' => $wholeCompany ? null : $this->branch]));

        return $this->login('alpha', $name);
    }

    private function buy(string $quantity, string $total, array $more = []): int
    {
        static $n = 0;

        return $this->send('POST', 'purchases', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'vendor_id' => $this->vendor, 'with_tax' => true, 'prices_include_tax' => false, 'expected_total' => $total,
            'vendor_invoice_number' => 'T-'.++$n, 'invoice_date' => $this->today, 'lines' => [['product_unit_id' => $this->unit, 'quantity' => $quantity, 'unit_price' => '5', 'discount' => '0']], ...$more])->assertCreated()->json('id');
    }

    private function invoice(string $quantity, string $total): int
    {
        return $this->send('POST', 'sales-invoices', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'customer_id' => $this->customer, 'expected_total' => $total, 'discount' => '0',
            'lines' => [['product_unit_id' => $this->unit, 'quantity' => $quantity, 'discount' => '0', 'price' => '10', 'unit_price' => '10']]])->assertCreated()->json('id');
    }

    private function voucher(string $party, string $type, int $id, string $amount, array $allocations = [], array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'vouchers', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'party_type' => $party, 'type' => $type, 'party_id' => $id, 'account_id' => $this->accounts['Bank Account'], 'amount' => $amount,
            'voucher_date' => $this->today, 'allocations' => array_map(fn ($i, $a) => ['invoice_id' => $i, 'amount' => $a], array_keys($allocations), $allocations), ...$more], $token);
    }

    private function expense(array $lines, string $total, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'expenses', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'account_id' => $this->accounts['Cash on Hand'], 'expense_date' => $this->today, 'amounts_include_tax' => true, 'expected_total' => $total,
            'lines' => array_map(fn ($l) => ['account_id' => $this->accounts[$l[0]], 'amount' => $l[1], 'tax_group_id' => isset($l[2]) ? $this->ids('tax-groups')[$l[2]] : null], $lines), ...$more], $token);
    }

    private function balance(string $account): float
    {
        return (float) array_column($this->send('GET', "accounts?company_id=$this->company&all=1")->json('data'), 'balance', 'name')[$account];
    }

    private function report(string $name, array $query = [], ?string $token = null): TestResponse
    {
        return $this->send('GET', "reports/$name?".http_build_query(['company_id' => $this->company, 'from' => '2026-01-01', 'to' => $this->today, ...$query]), [], $token);
    }

    /** What customers and vendors owe must be the same in their invoices and in the books. */
    private function assertBooksAgree(): void
    {
        foreach (['customer', 'vendor'] as $kind) {
            $open = $this->report('open-invoices', ['kind' => $kind])->assertOk()->json();
            $this->assertEquals($this->balance($kind === 'customer' ? 'Accounts Receivable' : 'Accounts Payable'), (float) $open['totals']['balance'], $kind);
        }
        $sheet = $this->report('balance-sheet')->assertOk()->json('totals');
        $this->assertSame($sheet['asset'], $sheet['liability_equity']);
        $trial = $this->report('trial-balance')->assertOk()->json('totals');
        $this->assertSame($trial['debit'], $trial['credit']);
        $this->assertSame($trial['closing_debit'], $trial['closing_credit']);
    }

    public function test_customer_money_settles_invoices_and_the_rest_waits(): void
    {
        $this->buy('100', '575.00');
        [$a, $b] = [$this->invoice('10', '115.00'), $this->invoice('10', '115.00')];

        $this->voucher('customer', 'receipt', $this->customer, '100', [$a => '115'])->assertStatus(422)->assertJsonPath('code', 'too_much');
        $this->voucher('customer', 'receipt', $this->customer, '200', [$a => '115.01'])->assertStatus(422)->assertJsonPath('code', 'overpaid');
        $uuid = ['uuid' => (string) Str::uuid()];
        $v = $this->voucher('customer', 'receipt', $this->customer, '200', [$a => '115', $b => '35'], $uuid)->assertCreated()->assertJsonPath('left', '50.000')->json();
        $this->voucher('customer', 'receipt', $this->customer, '200', [$a => '115', $b => '35'], $uuid)->assertCreated()->assertJsonPath('id', $v['id']);
        $this->assertSame('0.000', $this->send('GET', "sales/$a")->json('due'));
        $this->assertSame('80.000', $this->send('GET', "sales/$b")->json('due'));
        $this->assertSame(30.0, $this->balance('Accounts Receivable'));
        $this->report('open-invoices', ['kind' => 'customer'])->assertJsonPath('rows.0.unused', '50.000')->assertJsonPath('rows.0.balance', '30.000')->assertJsonPath('rows.0.d0', '80.000');

        // The waiting money is used later, without a new accounting entry.
        $this->send('POST', "vouchers/{$v['id']}/allocations", ['allocations' => [['invoice_id' => $b, 'amount' => '50.01']]])->assertStatus(422);
        $this->send('POST', "vouchers/{$v['id']}/allocations", ['allocations' => [['invoice_id' => $b, 'amount' => '50']]])->assertOk()->assertJsonPath('left', '0.000');
        $this->assertSame('30.000', $this->send('GET', "sales/$b")->json('due'));
        $this->assertSame(30.0, $this->balance('Accounts Receivable'));
        $this->assertSame(200.0, $this->balance('Bank Account'));

        // A bounced transfer opens the invoices again.
        $this->send('POST', "vouchers/{$v['id']}/cancel", ['reason' => 'Bounced'])->assertOk()->assertJsonPath('can_cancel', false);
        $this->send('POST', "vouchers/{$v['id']}/cancel", ['reason' => 'Again'])->assertStatus(422);
        $this->assertSame(['115.000', '115.000'], [$this->send('GET', "sales/$a")->json('due'), $this->send('GET', "sales/$b")->json('due')]);
        $this->assertSame(0.0, $this->balance('Bank Account'));
        $this->assertBooksAgree();

        // Paying on the invoice itself makes a voucher too.
        $this->send('POST', "sales/$a/payments", ['uuid' => (string) Str::uuid(), 'method' => 'card', 'amount' => '15', 'paid_on' => $this->today])->assertCreated();
        $this->assertSame(15.0, $this->balance('Card Payments Clearing'));
        $this->send('GET', "vouchers?company_id=$this->company&party_type=customer")->assertJsonPath('total', 2)->assertJsonPath('data.0.number', 'MAIN-RV-000002');
        $this->assertBooksAgree();
    }

    public function test_opening_balances_can_be_set_changed_and_paid(): void
    {
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Old friend', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '1000'])->assertCreated()->json('id');
        $vendor = $this->send('POST', 'vendors', ['company_id' => $this->company, 'name' => 'Old supplier'])->assertCreated()->json('id');
        $start = ['receivable' => $this->balance('Accounts Receivable'), 'payable' => $this->balance('Accounts Payable'), 'opening' => $this->balance('Opening Balances')];
        $set = fn (string $path, string $amount, bool $advance = false, ?string $token = null) => $this->send('PUT', "$path/opening-balance", ['amount' => $amount, 'advance' => $advance, 'date' => '2026-06-30'], $token);

        $set("customers/$customer", '500', false, $this->staff('Branch Manager'))->assertForbidden();
        $set("customers/$customer", '500')->assertOk()->assertJsonPath('amount', '500.000')->assertJsonPath('date', '2026-06-30');
        $set("customers/$customer", '500')->assertOk();
        $this->assertSame($start['receivable'] + 500, $this->balance('Accounts Receivable'));
        // Changed twice, once to the same amount as at first
        $set("customers/$customer", '450')->assertOk();
        $set("customers/$customer", '500')->assertOk();
        $set("vendors/$vendor", '80', true)->assertOk()->assertJsonPath('advance', true);
        $set("vendors/$vendor", '200')->assertOk()->assertJsonPath('advance', false);
        $this->send('GET', "customers/$customer/opening-balance")->assertJsonPath('amount', '500.000');
        $this->assertSame([$start['receivable'] + 500, $start['payable'] + 200, $start['opening'] + 300], [$this->balance('Accounts Receivable'), $this->balance('Accounts Payable'), $this->balance('Opening Balances')]);
        $this->report('ledger', ['kind' => 'customer', 'id' => $customer, 'from' => '2026-07-01'])->assertJsonPath('opening', '500.000');

        // The old debt is paid with a receipt that names no invoice
        $this->voucher('customer', 'receipt', $customer, '500')->assertCreated();
        $this->assertSame($start['receivable'], $this->balance('Accounts Receivable'));
        $set("vendors/$vendor", '0')->assertOk()->assertJsonPath('date', null);
        $this->assertSame($start['payable'], $this->balance('Accounts Payable'));
        $this->assertBooksAgree();
        $walkIn = $this->ids('customers')['Walk-in Customer'];
        $set("customers/$walkIn", '5')->assertStatus(422);
    }

    public function test_vendor_payments_and_refunds(): void
    {
        [$a, $b] = [$this->buy('10', '57.50'), $this->buy('20', '115.00')];
        $this->voucher('vendor', 'payment', $this->vendor, '157.50', [$a => '57.5', $b => '100'])->assertCreated()->assertJsonPath('number', 'MAIN-PV-000001')->assertJsonPath('left', '0.000');
        $this->assertSame(['0.000', '15.000'], [$this->send('GET', "purchases/$a")->json('due'), $this->send('GET', "purchases/$b")->json('due')]);
        $this->voucher('vendor', 'payment', $this->vendor, '20', [$a => '1'])->assertStatus(422);

        // Goods of the paid invoice go back, and the vendor returns the money.
        $line = $this->send('GET', "purchases/$a")->json('lines.0.id');
        $this->send('POST', "purchases/$a/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Broken', 'lines' => [['purchase_line_id' => $line, 'quantity' => '2']]])->assertCreated();
        $open = "vouchers/open?branch_id=$this->branch&party_type=vendor&party_id=$this->vendor&type=";
        $this->assertSame([$b], array_column($this->send('GET', $open.'payment')->json('data'), 'id'));
        $this->send('GET', $open.'receipt')->assertJsonPath('data.0.id', $a)->assertJsonPath('data.0.due', '11.500');
        $this->voucher('vendor', 'receipt', $this->vendor, '11.50', [$a => '11.50'])->assertCreated();
        $this->assertSame('0.000', $this->send('GET', "purchases/$a")->json('due'));
        $this->assertSame(15.0, $this->balance('Accounts Payable'));
        $this->assertSame(-146.0, $this->balance('Bank Account'));
        $this->assertBooksAgree();
    }

    public function test_other_money_goes_between_accounts(): void
    {
        $this->voucher('account', 'receipt', $this->accounts['Owner Capital'], '1000')->assertCreated();
        $this->voucher('account', 'payment', $this->accounts['Cash on Hand'], '300')->assertCreated();
        $this->assertSame([700.0, 300.0, 1000.0], [$this->balance('Bank Account'), $this->balance('Cash on Hand'), $this->balance('Owner Capital')]);
        $this->voucher('account', 'payment', $this->accounts['Bank Account'], '1')->assertStatus(422);
        $this->voucher('account', 'payment', $this->accounts['Merchandise Inventory'], '1')->assertStatus(422);
        $this->voucher('account', 'payment', $this->accounts['Accounts Payable'], '1')->assertStatus(422);
        $this->voucher('account', 'payment', $this->accounts['Rent'], '1', [], ['account_id' => $this->accounts['Sales']])->assertStatus(422);

        // A second bank is simply another account in the same group.
        $second = $this->send('POST', 'accounts', ['company_id' => $this->company, 'code' => '1121', 'name' => 'Second Bank', 'type' => 'asset', 'parent_id' => $this->accounts['Cash and Bank']])->assertCreated()->json('id');
        $this->voucher('account', 'receipt', $this->accounts['Bank Account'], '50', [], ['account_id' => $second])->assertCreated();
        $cash = array_column($this->send('GET', "cash-accounts?company_id=$this->company")->json('data'), 'balance', 'name');
        $this->assertSame(['300.000', '650.000', '50.000'], [$cash['Cash on Hand'], $cash['Bank Account'], $cash['Second Bank']]);
    }

    public function test_expenses_with_and_without_vat(): void
    {
        $uuid = ['uuid' => (string) Str::uuid(), 'payee' => 'Landlord'];
        $e = $this->expense([['Rent', '115', 'VAT 15%'], ['Supplies', '20']], '135', $uuid)->assertCreated()->assertJsonPath('net', '120.000')->assertJsonPath('tax', '15.000')->json();
        $this->expense([['Rent', '115', 'VAT 15%'], ['Supplies', '20']], '135', $uuid)->assertCreated()->assertJsonPath('id', $e['id']);
        $this->assertSame([100.0, 20.0, 15.0, -135.0], [$this->balance('Rent'), $this->balance('Supplies'), $this->balance('VAT on Purchases'), $this->balance('Cash on Hand')]);
        $this->expense([['Rent', '115', 'VAT 15%']], '115.01')->assertStatus(409);
        $this->expense([['Cost of Goods Sold', '1']], '1')->assertStatus(422);
        $this->expense([['Bank Account', '1']], '1')->assertStatus(422);
        $this->expense([['Rent', '1']], '1', ['expense_date' => now()->addDays(3)->toDateString()])->assertStatus(422);
        $this->report('vat')->assertJsonPath('totals.input', '15.000')->assertJsonPath('totals.due', '-15.000')->assertJsonPath('input.0.net', '100.000');

        $this->send('POST', "expenses/{$e['id']}/cancel", ['reason' => 'Typed twice'])->assertOk()->assertJsonPath('can_cancel', false);
        $this->send('POST', "expenses/{$e['id']}/cancel", ['reason' => 'Again'])->assertStatus(422);
        $this->assertSame([0.0, 0.0], [$this->balance('Rent'), $this->balance('Cash on Hand')]);
        $this->report('vat')->assertJsonPath('totals.input', '0.000');

        // Without a VAT number the whole amount is the expense.
        $this->t->run(fn () => DB::table('companies')->update(['vat_number' => null]));
        $this->expense([['Rent', '115', 'VAT 15%']], '115')->assertCreated();
        $this->assertSame([115.0, 0.0], [$this->balance('Rent'), $this->balance('VAT on Purchases')]);
        $this->assertBooksAgree();
    }

    public function test_a_closed_month_cannot_be_changed(): void
    {
        $day = now('Asia/Riyadh')->startOfMonth()->subMonths(2)->addDays(9);
        $old = $day->toDateString();
        $month = $day->format('Y-m');
        $next = $day->copy()->startOfMonth()->addMonth();
        $periods = fn (string $what, array $data, ?string $token = null) => $this->send('POST', "periods/$what", ['company_id' => $this->company, ...$data], $token);
        $on = fn (string $date) => ['expense_date' => $date];
        $e = $this->expense([['Rent', '10']], '10', $on($old))->assertCreated()->json();
        $this->send('GET', "periods?company_id=$this->company")->assertOk()->assertJsonPath('closed_until', null)->assertJsonCount(2, 'months')->assertJsonPath('months.1', ['month' => $month, 'entries' => 1, 'closed' => false]);

        $periods('close', ['month' => now('Asia/Riyadh')->format('Y-m')])->assertStatus(422)->assertJsonPath('code', 'month_not_finished');
        $periods('close', ['month' => $month], $this->staff('Branch Manager'))->assertForbidden();
        $accountant = $this->staff('Accountant', true);
        $periods('close', ['month' => $month], $accountant)->assertOk()->assertJsonPath('closed_until', $next->copy()->subDay()->toDateString())->assertJsonPath('months.1.closed', true)->assertJsonPath('months.0.closed', false)->assertJsonPath('can_reopen', false);

        $this->expense([['Rent', '10']], '10', $on($old))->assertStatus(422)->assertJsonPath('code', 'month_closed');
        $this->expense([['Rent', '10']], '10', $on($next->copy()->subDay()->toDateString()))->assertStatus(422);
        $this->expense([['Rent', '10']], '10', $on($next->toDateString()))->assertCreated();
        $this->voucher('customer', 'receipt', $this->customer, '5', [], ['voucher_date' => $old])->assertStatus(422)->assertJsonPath('code', 'month_closed');
        $this->send('PUT', "customers/$this->customer/opening-balance", ['amount' => '5', 'advance' => false, 'date' => $old])->assertStatus(422);
        $this->send('POST', 'purchases', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'vendor_id' => $this->vendor, 'with_tax' => true, 'prices_include_tax' => false, 'expected_total' => '5.75',
            'vendor_invoice_number' => 'OLD', 'invoice_date' => $old, 'lines' => [['product_unit_id' => $this->unit, 'quantity' => '1', 'unit_price' => '5', 'discount' => '0']]])->assertStatus(422)->assertJsonPath('code', 'month_closed');
        // An old record can still be cancelled: the correction belongs to today, and the closed month keeps its figures.
        $this->send('POST', "expenses/{$e['id']}/cancel", ['reason' => 'Wrong'])->assertOk();
        $this->assertSame(1, $this->t->run(fn () => DB::table('journal_entries')->where('entry_date', '<', $next->toDateString())->count()));

        $periods('reopen', ['month' => $month, 'reason' => 'Forgot a bill'], $accountant)->assertForbidden();
        $periods('reopen', ['month' => $month])->assertStatus(422);
        $periods('reopen', ['month' => $month, 'reason' => 'Forgot a bill'])->assertOk()->assertJsonPath('closed_until', null);
        $this->expense([['Rent', '10']], '10', $on($old))->assertCreated();
        $this->assertSame(['month_closed', 'month_reopened'], $this->t->run(fn () => DB::table('audit_logs')->whereLike('action', 'month_%')->orderBy('id')->pluck('action')->all()));
        $this->send('GET', "periods/check?company_id=$this->company&month=$month")->assertOk();
        $this->assertBooksAgree();
    }

    public function test_bank_details_are_checked_and_printed_on_invoices(): void
    {
        $company = $this->send('GET', 'companies')->json('data.0');
        $save = fn (array $more) => $this->send('PUT', "companies/$this->company", [...$company, ...$more]);
        $save(['bank_iban' => 'SA03 8000 0000 6080 1016 7518'])->assertStatus(422)->assertJsonValidationErrors('bank_iban');
        $save(['bank_iban' => 'SA0380000000608010167'])->assertStatus(422);
        $save(['bank_name' => 'Test Bank', 'bank_iban' => 'sa03 8000 0000 6080 1016 7519'])->assertOk()->assertJsonPath('bank_iban', 'SA0380000000608010167519');
        $this->buy('10', '57.50');
        $this->send('GET', 'sales/'.$this->invoice('1', '11.50'))->assertOk()->assertJsonPath('company.bank_iban', 'SA0380000000608010167519')->assertJsonPath('company.bank_name', 'Test Bank');
        $this->assertNotContains('closed_until', array_keys($this->send('GET', 'companies', [], $this->staff('Cashier'))->json('data.0')));
    }

    public function test_journal_entries_by_hand(): void
    {
        $post = fn (array $lines, array $more = []) => $this->send('POST', 'journal', ['uuid' => (string) Str::uuid(), 'company_id' => $this->company, 'entry_date' => $this->today, 'description' => 'Opening',
            'lines' => array_map(fn ($l) => ['account_id' => $this->accounts[$l[0]], 'debit' => $l[1], 'credit' => $l[2], 'party_id' => $l[3] ?? null], $lines), ...$more]);
        $post([['Cash on Hand', '10', null], ['Owner Capital', null, '9']])->assertStatus(422)->assertJsonPath('code', 'unbalanced');
        $post([['Cash on Hand', '10', '10'], ['Owner Capital', null, '9']])->assertStatus(422);
        $post([['Merchandise Inventory', '10', null], ['Owner Capital', null, '10']])->assertStatus(422);
        $post([['Accounts Receivable', '10', null], ['Opening Balances', null, '10']])->assertStatus(422)->assertJsonPath('code', 'party_missing');
        $e = $post([['Accounts Receivable', '10', null, $this->customer], ['Cash on Hand', '40', null], ['Opening Balances', null, '50']])->assertCreated()->assertJsonPath('can_reverse', true)->json();
        $this->assertSame('Hotel', $e['lines'][0]['party']);
        $this->report('open-invoices', ['kind' => 'customer'])->assertJsonPath('rows.0.balance', '10.000')->assertJsonPath('rows.0.unused', '-10.000');
        $this->assertBooksAgree();

        $this->send('POST', "journal/{$e['id']}/reverse", ['date' => $this->today, 'reason' => 'Wrong'])->assertCreated()->assertJsonPath('can_reverse', false)->assertJsonPath('reversal_of.number', $e['number']);
        $this->assertSame(0.0, $this->balance('Cash on Hand'));
        // Entries made by documents are corrected through the document.
        $this->expense([['Rent', '5']], '5')->assertCreated();
        $auto = $this->send('GET', "journal?company_id=$this->company")->assertJsonPath('total', 3)->json('data.0');
        $this->send('POST', "journal/{$auto['id']}/reverse", ['date' => $this->today, 'reason' => 'x'])->assertStatus(422)->assertJsonPath('code', 'not_reversible');
        $this->send('GET', "journal?company_id=$this->company&manual=1")->assertJsonPath('total', 2);
    }

    public function test_reports_add_up(): void
    {
        $this->buy('100', '575.00');
        $sale = $this->invoice('10', '115.00'); // net 100, cost 50
        $this->expense([['Rent', '23', 'VAT 15%']], '23')->assertCreated();
        $line = $this->send('GET', "sales/$sale")->json('lines.0.id');
        $this->send('POST', "sales/$sale/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'x', 'method' => 'bank', 'lines' => [['sale_line_id' => $line, 'quantity' => '2', 'restock' => true]]])->assertCreated();

        $this->report('profit-loss')->assertOk()->assertJsonPath('totals', ['income' => '80.000', 'cost' => '40.000', 'expense' => '20.000', 'gross' => '40.000', 'net' => '20.000']);
        $this->report('profit-loss', ['from' => '2025-01-01', 'to' => '2025-12-31'])->assertJsonPath('totals.net', '0.000');
        $this->report('vat')->assertJsonPath('totals', ['output' => '12.000', 'input' => '78.000', 'due' => '-66.000', 'manual' => '0.000']);
        $this->assertSame([12.0, 78.0], [$this->balance('VAT on Sales'), $this->balance('VAT on Purchases')]);
        $equity = array_column($this->report('balance-sheet')->json('equity'), 'amount', 'id');
        $this->assertSame(['0.000', '20.000'], [$equity['earlier'], $equity['current']]);
        // Next year the same profit counts as earlier.
        $next = (substr($this->today, 0, 4) + 1).'-01-01';
        $equity = array_column($this->report('balance-sheet', ['to' => $next])->json('equity'), 'amount', 'id');
        $this->assertSame(['20.000', '0.000'], [$equity['earlier'], $equity['current']]);

        foreach (['day', 'product', 'category', 'customer', 'user', 'branch'] as $by) {
            $r = $this->report('sales', ['by' => $by])->assertOk()->assertJsonCount(1, 'rows')->json('totals');
            $this->assertSame(['80.000', '12.000', '40.000', '40.000'], [$r['net'], $r['tax'], $r['cost'], $r['profit']]);
        }
        $ledger = $this->report('ledger', ['kind' => 'customer', 'id' => $this->customer])->assertOk()->assertJsonPath('closing', '92.000')->assertJsonPath('complete', true)->json('rows');
        $this->assertSame(['115.000', '92.000'], array_column($ledger, 'balance'));
        $this->report('ledger', ['kind' => 'account', 'id' => $this->accounts['Rent']])->assertJsonPath('closing', '20.000');

        // The documents behind the VAT report add up to it
        $out = $this->report('vat-details', ['side' => 'output'])->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('totals', ['net' => '80.000', 'tax' => '12.000', 'total' => '92.000'])->json('rows');
        $this->assertEqualsCanonicalizing(['invoice', 'return'], array_column($out, 'page'));
        $this->report('vat-details', ['side' => 'output', 'type' => 'B2B'])->assertJsonCount(2, 'rows');
        $this->report('vat-details', ['side' => 'output', 'type' => 'B2C'])->assertJsonCount(0, 'rows')->assertJsonPath('totals.tax', '0');
        $in = $this->report('vat-details', ['side' => 'input'])->assertJsonCount(2, 'rows')->assertJsonPath('totals.tax', '78.000')->json('rows');
        $this->assertSame('310000000000003', collect($in)->firstWhere('page', 'purchase')['vat_number']);

        // A cancelled expense is not spent, and its VAT goes back
        $cancelled = $this->expense([['Rent', '11.5', 'VAT 15%'], ['Rent', '5']], '16.5', ['payee' => 'Landlord'])->assertCreated()->json('id');
        foreach (['category' => 1, 'day' => 1, 'payee' => 2, 'branch' => 1, 'each' => 3] as $by => $count) {
            $r = $this->report('expenses', ['by' => $by])->assertOk()->assertJsonCount($count, 'rows')->json('totals');
            $this->assertSame([2, '35.000', '4.500', '39.500'], [$r['expenses'], $r['net'], $r['tax'], $r['total']]);
        }
        $this->send('POST', "expenses/$cancelled/cancel", ['reason' => 'x'])->assertOk();
        $this->report('expenses', ['by' => 'each'])->assertJsonCount(1, 'rows')->assertJsonPath('totals.net', '20.000');
        $this->report('vat-details', ['side' => 'input'])->assertJsonCount(4, 'rows')->assertJsonPath('totals.tax', '78.000');
        $this->report('vat')->assertJsonPath('totals.input', '78.000');

        // Lists: balances are those of the books
        $this->report('lists', ['kind' => 'customer'])->assertOk()->assertJsonPath('totals', ['n' => 1, 'amount' => '92.000'])->assertJsonPath('rows.0.name', 'Hotel');
        $this->report('lists', ['kind' => 'vendor'])->assertJsonPath('totals', ['n' => 1, 'amount' => '575.000']);
        $product = $this->report('lists', ['kind' => 'product'])->assertJsonPath('totals', ['n' => 1, 'amount' => '460.000'])->json('rows.0');
        $this->assertSame(['111', '10.000', 92.0], [$product['barcode'], $product['price'], (float) $product['stock']]);
        $this->report('profit-loss', ['branch_id' => $this->branch])->assertJsonPath('totals.net', '20.000');
        $this->assertBooksAgree();
    }

    public function test_reports_about_goods_agree_with_the_books(): void
    {
        $vat = $this->ids('tax-groups')['VAT 15%'];
        $purchase = $this->buy('100', '586.50', ['charges' => [['name' => 'Freight', 'amount' => '10', 'tax_group_id' => $vat]]]); // 510 for 100 pieces
        $bought = $this->send('GET', "purchases/$purchase")->json('lines.0.id');
        $this->send('POST', "purchases/$purchase/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'x', 'lines' => [['purchase_line_id' => $bought, 'quantity' => '20']]])->assertCreated();
        $sale = $this->invoice('10', '115.00');
        $line = $this->send('GET', "sales/$sale")->json('lines.0.id');
        $this->send('POST', "sales/$sale/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'x', 'method' => 'bank', 'lines' => [['sale_line_id' => $line, 'quantity' => '2', 'restock' => true]]])->assertCreated();
        $water = $this->ids('products')['Water'];
        $adjust = fn (string $type, string $quantity) => $this->send('POST', 'stock-adjustments', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'type' => $type, 'lines' => [['product_id' => $water, 'quantity' => $quantity]]])->assertCreated();
        $adjust('damage', '5');
        $adjust('count', '68');
        $value = number_format($this->balance('Merchandise Inventory'), 3, '.', '');

        // One line for the bill and one for the return; together the sales report and the profit in the books.
        $bills = $this->report('bills')->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('complete', true)->json();
        $this->assertSame(['return', 'invoice'], array_column($this->report('bills', ['order' => 'lowest'])->json('rows'), 'kind'));
        $this->assertSame(['100.000', '51.000', '49.000'], array_values(array_intersect_key(collect($bills['rows'])->firstWhere('kind', 'invoice'), ['net' => 1, 'cost' => 1, 'profit' => 1])));
        $this->assertSame(['net' => '80.000', 'cost' => '40.800', 'profit' => '39.200'], $bills['totals']);
        $this->assertSame($bills['totals'], array_intersect_key($this->report('sales', ['by' => 'day'])->json('totals'), $bills['totals']));

        // 100 at 5 and freight 10, less 20 sent back
        foreach (['day' => 1, 'vendor' => 1, 'branch' => 1, 'product' => 2, 'category' => 2] as $by => $count) {
            $r = $this->report('purchases', ['by' => $by])->assertOk()->assertJsonCount($count, 'rows')->json('totals');
            $this->assertSame([1, 80.0, '410.000', '61.500', '471.500'], [$r['bills'], (float) $r['quantity'], $r['net'], $r['tax'], $r['total']]);
        }
        $this->assertEquals($this->balance('Accounts Payable'), 471.5);

        $moved = $this->report('stock-movement')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('totals.value', $value)->json('rows.0');
        $this->assertSame([0.0, 80.0, -8.0, 0.0, -4.0, 68.0], array_map(fn ($k) => (float) $moved[$k], ['opening', 'bought', 'sold', 'moved', 'adjusted', 'closing']));
        $tomorrow = now('Asia/Riyadh')->addDay()->toDateString();
        $later = $this->report('stock-movement', ['from' => $tomorrow, 'to' => $tomorrow])->assertJsonPath('totals.value', $value)->json('rows.0');
        $this->assertSame([68.0, 0.0, 68.0], [(float) $later['opening'], (float) $later['bought'], (float) $later['closing']]);
        $history = $this->report('stock-movement', ['product_id' => $water])->assertOk()->assertJsonCount(6, 'rows')->json();
        $this->assertSame([0.0, 103.0, 35.0, 68.0, 68.0], [(float) $history['opening'], (float) $history['came'], (float) $history['went'], (float) $history['closing'], (float) last($history['rows'])['balance']]);
        $this->assertNotNull($history['rows'][0]['number']);

        $lost = $this->report('adjustments', ['type' => 'damage'])->assertOk()->assertJsonCount(1, 'rows')->json();
        $this->assertSame([-5.0, $lost['rows'][0]['value']], [(float) $lost['rows'][0]['quantity'], $lost['totals']['value']]);
        $all = $this->report('adjustments')->assertJsonCount(2, 'rows')->json('totals.value');
        // The books also have the freight that was lost with the returned goods.
        $this->assertEqualsWithDelta($this->balance('Stock Losses and Adjustments'), 2 - (float) $all, 0.001);

        $fast = $this->report('speed', ['show' => 'fast', 'from' => $this->today])->assertOk()->assertJsonCount(1, 'rows')->json('rows.0');
        $this->assertSame([8.0, '80.000', 68.0, $value, 8.0, $this->today], [(float) $fast['quantity'], $fast['net'], (float) $fast['stock'], $fast['value'], (float) $fast['days_left'], $fast['last_sold']]);

        $book = $this->report('day-book')->assertOk()->assertJsonPath('complete', true)->json();
        $this->assertSame([$book['debit'], $this->report('trial-balance')->json('totals.debit')], [$book['credit'], $book['debit']]);
        $this->assertSame(['Bank Account', 'Card Payments Clearing', 'Cash on Hand'], collect($this->report('parties', ['kind' => 'cash'])->assertOk()->json('data'))->pluck('name')->sort()->values()->all());
        $this->report('parties', ['kind' => 'product'])->assertOk()->assertJsonPath('data.0.id', $water);
        $this->assertBooksAgree();
    }

    public function test_the_reorder_and_slow_lists(): void
    {
        $product = fn (string $name, ?string $level) => $this->send('POST', 'products', [
            'company_id' => $this->company, 'name' => $name, 'type' => 'stock', 'category_id' => $this->ids('categories')['General'], 'tax_group_id' => $this->ids('tax-groups')['VAT 15%'],
            'price_includes_tax' => false, 'cost_price' => '5', 'reorder_level' => $level, 'units' => [['unit_id' => $this->ids('units')['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '10']],
        ])->assertCreated()->json();
        $juice = $product('Juice', '10');
        $product('Paper', null);
        $second = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'B2', 'name' => 'Second'])->assertCreated()->json('id');
        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $juice['id'], 'quantity' => '9', 'type' => 'opening', 'unit_cost' => '5'])->assertCreated();
        $this->send('POST', 'stock/adjust', ['branch_id' => $second, 'product_id' => $juice['id'], 'quantity' => '11', 'type' => 'opening', 'unit_cost' => '5'])->assertCreated();

        // Only the branch that is low, and only products with a level
        $this->report('reorder')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.name', 'Juice')->assertJsonPath('rows.0.vendor', null);
        $this->report('reorder', ['branch_id' => $second])->assertJsonCount(0, 'rows');
        $figures = fn () => array_map(floatval(...), array_intersect_key($this->report('reorder')->json('rows.0'), ['stock' => 1, 'reorder_level' => 1, 'coming' => 1, 'short' => 1]));
        $this->assertEquals(['stock' => 9, 'reorder_level' => 10, 'coming' => 0, 'short' => 1], $figures());
        $this->t->run(fn () => DB::table('products')->where('id', $juice['id'])->update(['max_stock' => '25']));
        $this->assertEquals(16, $figures()['short']); // fills up to the maximum
        $this->t->run(fn () => DB::table('products')->where('id', $juice['id'])->update(['max_stock' => null]));

        // An order counts once it is approved, and only for what has not arrived
        $order = $this->send('POST', 'purchase-orders', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'vendor_id' => $this->vendor, 'with_tax' => true, 'prices_include_tax' => false, 'expected_total' => '17.25', 'order_date' => $this->today,
            'lines' => [['product_unit_id' => $juice['units'][0]['id'], 'quantity' => '3', 'unit_price' => '5', 'discount' => '0']]])->assertCreated();
        $this->assertEquals(0, $figures()['coming']);
        $this->send('POST', "purchase-orders/{$order->json('id')}/status", ['action' => 'approve'])->assertOk();
        $this->assertEquals(['stock' => 9, 'reorder_level' => 10, 'coming' => 3, 'short' => 0], $figures());
        $this->send('POST', "purchase-orders/{$order->json('id')}/receipts", ['uuid' => (string) Str::uuid(), 'lines' => [['purchase_order_line_id' => $order->json('lines.0.id'), 'quantity' => '1']]])->assertCreated();
        $this->assertEquals(['stock' => 10, 'reorder_level' => 10, 'coming' => 2, 'short' => 0], $figures());
        // What arrived waits for the vendor's invoice
        $this->report('not-invoiced', ['kind' => 'vendor'])->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('totals', ['cost' => '5.000', 'net' => '5.000'])->assertJsonPath('rows.0.days', 0)->assertJsonPath('rows.0.name', 'Pepsi');

        // Nothing was sold, so the juice is a slow item and not a fast one
        $this->report('speed', ['show' => 'fast'])->assertJsonCount(0, 'rows');
        $slow = $this->report('speed', ['show' => 'slow'])->assertJsonCount(1, 'rows')->json('rows.0');
        $this->assertSame([21.0, null, null], [(float) $slow['stock'], $slow['days_left'], $slow['last_sold']]);

        // Somebody who may see the reports of one branch gets nothing of the others
        $manager = $this->staff('Branch Manager');
        foreach (['bills' => [], 'purchases' => ['by' => 'day'], 'stock-movement' => [], 'reorder' => [], 'speed' => ['show' => 'slow'], 'adjustments' => [], 'day-book' => [], 'vat-details' => ['side' => 'output'], 'expenses' => ['by' => 'day'],
            'not-invoiced' => ['kind' => 'vendor'], 'offers' => ['type' => 'order'], 'lists' => ['kind' => 'customer']] as $name => $query) {
            $this->report($name, $query, $manager)->assertForbidden();
            $this->report($name, [...$query, 'branch_id' => $second], $manager)->assertForbidden();
            $this->report($name, [...$query, 'branch_id' => $this->branch], $manager)->assertOk();
        }
        $this->assertEquals(10, (float) $this->report('speed', ['show' => 'slow', 'branch_id' => $this->branch], $manager)->json('rows.0.stock'));
    }

    public function test_who_may_do_what(): void
    {
        $cashier = $this->staff('Cashier');
        $manager = $this->staff('Branch Manager');
        $accountant = $this->staff('Accountant', wholeCompany: true);

        $this->expense([['Rent', '5']], '5', [], $cashier)->assertForbidden();
        $this->expense([['Rent', '5']], '5', [], $manager)->assertCreated();
        $this->voucher('vendor', 'payment', $this->vendor, '5', [], [], $manager)->assertForbidden();
        $this->voucher('account', 'payment', $this->accounts['Rent'], '5', [], [], $manager)->assertForbidden();
        $paid = $this->voucher('vendor', 'payment', $this->vendor, '5', [], [], $accountant)->assertCreated()->json('id');
        $this->send('GET', "vouchers/$paid", [], $manager)->assertForbidden();
        $this->send('POST', "vouchers/$paid/cancel", ['reason' => 'x'], $manager)->assertForbidden();
        $this->send('GET', "journal?company_id=$this->company", [], $manager)->assertForbidden();
        $this->send('GET', "journal?company_id=$this->company", [], $accountant)->assertOk();

        // A branch manager sees the reports of that branch only.
        $this->report('profit-loss', [], $manager)->assertForbidden();
        $this->report('profit-loss', ['branch_id' => $this->branch], $manager)->assertOk();
        $second = $this->t->run(fn () => DB::table('branches')->insertGetId(['company_id' => $this->company, 'code' => 'B2', 'name' => 'Second', 'is_active' => true]));
        $this->report('profit-loss', ['branch_id' => $second], $manager)->assertForbidden();
        $this->report('profit-loss', [], $cashier)->assertForbidden();
        $this->report('profit-loss', [], $accountant)->assertOk();
    }
}
