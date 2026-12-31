<?php

namespace Tests\Feature;

use App\Models\Central\Tenant;
use App\Models\Tenant\Company;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SalesTest extends TestCase
{
    private Tenant $t;

    private string $owner;

    private int $company;

    private int $branch;

    private array $units;

    private array $accounts;

    private int $product;

    private int $piece;

    private int $carton;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
        $this->units = $this->ids('units');
        $p = $this->product('Water', [
            ['unit_id' => $this->units['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '1.15', 'wholesale_price' => '1.00', 'barcode' => '111'],
            ['unit_id' => $this->units['Carton'], 'is_base' => false, 'factor' => 24, 'selling_price' => '23.00', 'barcode' => '222'],
        ]);
        [$this->product, $this->piece, $this->carton] = [$p['id'], $p['units'][0]['id'], $p['units'][1]['id']];
    }

    private function send(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $token ?? $this->owner);
    }

    private function ids(string $path): array
    {
        return array_column($this->send('GET', "$path?company_id=$this->company&all=1")->json('data'), 'id', 'name');
    }

    private function product(string $name, array $units, array $more = []): array
    {
        return $this->send('POST', 'products', [
            'company_id' => $this->company, 'name' => $name, 'type' => 'stock', 'category_id' => $this->ids('categories')['General'], 'tax_group_id' => $this->ids('tax-groups')['VAT 15%'],
            'price_includes_tax' => true, 'cost_price' => '0.50', 'units' => $units, ...$more,
        ])->assertCreated()->json();
    }

    private function stock(string $quantity, ?string $cost = null, string $type = 'opening', ?int $product = null): TestResponse
    {
        return $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $product ?? $this->product, 'quantity' => $quantity, 'type' => $type, 'unit_cost' => $cost]);
    }

    private function shift(?string $token = null, string $cash = '100'): int
    {
        return $this->send('POST', 'pos/shift', ['branch_id' => $this->branch, 'opening_cash' => $cash], $token)->assertCreated()->json('id');
    }

    private function sell(int $shift, array $lines, string $total, array $payments, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'sales', [
            'uuid' => (string) Str::uuid(), 'shift_id' => $shift, 'expected_total' => $total, 'payments' => array_map(fn ($m, $a) => ['method' => $m, 'amount' => $a], array_keys($payments), $payments),
            'lines' => array_map(fn ($l) => ['product_unit_id' => $l[0], 'quantity' => $l[1], 'discount' => $l[2] ?? '0'], $lines), ...$more,
        ], $token);
    }

    private function giveBack(int $sale, array $lines, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', "sales/$sale/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Faulty', 'method' => 'cash',
            'lines' => array_map(fn ($l) => ['sale_line_id' => $l[0], 'quantity' => $l[1], 'restock' => $l[2] ?? true], $lines), ...$more], $token);
    }

    private function balance(string $name): string
    {
        return array_column($this->send('GET', "accounts?company_id=$this->company&all=1")->json('data'), 'balance', 'name')[$name];
    }

    private function assertBalances(array $expected): void
    {
        $all = array_column($this->send('GET', "accounts?company_id=$this->company&all=1")->json('data'), 'balance', 'name');
        foreach ($expected as $name => $amount) {
            $this->assertEquals((float) $amount, (float) $all[$name], $name);
        }
        // Stock on the shelves and stock in the books are always the same amount.
        $value = $this->t->run(fn () => (float) DB::table('stock_balances')->sum('value'));
        $this->assertEquals($value, (float) $all['Merchandise Inventory'], 'stock value');
    }

    private function quantity(): float
    {
        return $this->send('GET', "stock?branch_id=$this->branch&search=Water")->json('data.0.quantity');
    }

    private function staff(string $name, string $role, ?int $branch = null): string
    {
        $this->t->run(function () use ($name, $role, $branch) {
            $u = User::create(['name' => $name, 'username' => $name, 'employee_code' => $name, 'password' => self::PASSWORD]);
            $u->assignments()->create(['role_id' => Role::where('name', $role)->first()->id, 'company_id' => $this->company, 'branch_id' => $branch ?? $this->branch]);
        });

        return $this->login('alpha', $name);
    }

    public function test_a_sale_records_money_stock_and_accounting(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $this->assertBalances(['Merchandise Inventory' => 50, 'Opening Balances' => 50]);
        $shift = $this->shift();

        // 1 carton and 2 pieces, paid partly by card, with change from cash
        $sale = $this->sell($shift, [[$this->carton, '1'], [$this->piece, '2']], '25.30', ['card' => '10', 'cash' => '20'])->assertCreated()
            ->assertJsonPath('number', 'MAIN-INV-000001')->assertJsonPath('change', '4.700')->assertJsonPath('net', '22.000')->assertJsonPath('tax', '3.300');
        $this->assertArrayNotHasKey('cost', $sale->json('lines.0'));
        $this->assertSame(74.0, (float) $this->quantity());
        $this->assertBalances(['Cash on Hand' => 15.3, 'Card Payments Clearing' => 10, 'Sales' => 22, 'VAT on Sales' => 3.3, 'Cost of Goods Sold' => 13, 'Merchandise Inventory' => 37]);
        $this->send('GET', "sales/summary?company_id=$this->company")->assertJsonPath('count', 1)->assertJsonPath('sales', '25.300');
    }

    public function test_sending_a_sale_twice_records_it_once(): void
    {
        $this->stock('10');
        $shift = $this->shift();
        $uuid = ['uuid' => (string) Str::uuid()];
        $first = $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1.15'], $uuid)->assertCreated()->json('id');
        $this->send('POST', "shifts/$shift/close", ['counted_cash' => '101.15'])->assertOk();
        $this->assertSame($first, $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1.15'], $uuid)->assertCreated()->json('id'));
        $this->assertSame(9.0, (float) $this->quantity());
        $this->assertBalances(['Sales' => 1]);
    }

    public function test_refused_sales_leave_no_trace(): void
    {
        $this->stock('5');
        $shift = $this->shift();
        $this->sell($shift, [[$this->piece, '6']], '6.90', ['cash' => '6.90'])->assertJsonPath('code', 'out_of_stock');
        $this->sell($shift, [[$this->piece, '3'], [$this->piece, '3']], '6.90', ['cash' => '6.90'])->assertJsonPath('code', 'out_of_stock');
        $this->sell($shift, [[$this->piece, '1']], '1.00', ['cash' => '1'])->assertStatus(409)->assertJsonPath('code', 'price_changed');
        $this->sell($shift, [[$this->piece, '1.5']], '1.73', ['cash' => '2'])->assertJsonPath('code', 'invalid_quantity');
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1'])->assertJsonPath('code', 'underpaid');
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['card' => '2'])->assertJsonPath('code', 'overpaid');
        $this->sell($shift, [[$this->piece, '1', '5']], '0', ['cash' => '0'])->assertJsonPath('code', 'invalid_discount');
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['credit' => '1.15'])->assertJsonPath('code', 'no_credit');
        $this->assertSame(5.0, (float) $this->quantity());
        $this->assertBalances(['Sales' => 0, 'Cash on Hand' => 0]);
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '2'])->assertJsonPath('number', 'MAIN-INV-000001'); // no gap in the numbers
    }

    public function test_discounts_spread_over_lines_and_need_permission(): void
    {
        $this->stock('100', '0.50');
        $shift = $this->shift();
        // 23.00 + 1.15 - 4.15 = 20.00 including VAT
        $this->sell($shift, [[$this->carton, '1'], [$this->piece, '1']], '20.00', ['cash' => '20'], ['discount' => '4.15'])->assertCreated()->assertJsonPath('discount', '4.150')->assertJsonPath('total', '20.000');
        $this->assertBalances(['Sales' => 21, 'Cash on Hand' => 20]);
        $this->assertEqualsWithDelta(21 - (20 - (float) $this->balance('VAT on Sales')), -(float) $this->balance('Sales Discounts'), 0.0001);

        $cashier = $this->staff('cash', 'Cashier');
        $mine = $this->shift($cashier);
        $this->sell($mine, [[$this->piece, '1']], '1.00', ['cash' => '1'], ['discount' => '0.15'], $cashier)->assertForbidden();
        $this->sell($mine, [[$this->piece, '1']], '1.15', ['cash' => '2'], [], $cashier)->assertCreated();
    }

    public function test_credit_sales_respect_the_limit_and_wholesale_prices(): void
    {
        $this->stock('100', '0.50');
        $shift = $this->shift();
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Shop', 'type' => 'B2B', 'price_level' => 'wholesale', 'credit_limit' => '15'])->json('id');
        $sale = $this->sell($shift, [[$this->piece, '10']], '10.00', ['credit' => '10'], ['customer_id' => $customer])->assertCreated();
        $this->sell($shift, [[$this->piece, '10']], '10.00', ['credit' => '10'], ['customer_id' => $customer])->assertJsonPath('code', 'credit_limit');
        $this->assertBalances(['Accounts Receivable' => 10]);

        // Goods that were never paid for lower the debt. No cash leaves the drawer.
        $this->giveBack($sale->json('id'), [[$sale->json('lines.0.id'), '4']])->assertCreated();
        $this->assertBalances(['Accounts Receivable' => 6, 'Cash on Hand' => 0]);
    }

    public function test_returns_in_parts_add_up_exactly(): void
    {
        $this->stock('100', '0.50');
        $shift = $this->shift();
        $sale = $this->sell($shift, [[$this->piece, '3']], '3.00', ['cash' => '3'], ['discount' => '0.45'])->assertCreated();
        [$id, $line] = [$sale->json('id'), $sale->json('lines.0.id')];
        foreach ([1, 2] as $_) {
            $this->giveBack($id, [[$line, '1']])->assertCreated();
        }
        $this->giveBack($id, [[$line, '2']])->assertJsonPath('code', 'too_many');
        $this->giveBack($id, [[$line, '0.5']])->assertJsonPath('code', 'invalid_quantity');
        $this->giveBack($id, [[$line, '1', false]])->assertCreated(); // damaged: money back, but not back on the shelf
        $this->assertSame(99.0, (float) $this->quantity());
        $this->assertBalances(['Cash on Hand' => 0, 'VAT on Sales' => 0, 'Cost of Goods Sold' => 0.5]);
        $this->assertEqualsWithDelta(0, (float) $this->balance('Sales') + (float) $this->balance('Sales Returns') + (float) $this->balance('Sales Discounts'), 0.0001);
        $this->send('GET', "sale-returns?company_id=$this->company")->assertJsonPath('total', 3);

        $uuid = ['uuid' => (string) Str::uuid()];
        $other = $this->sell($shift, [[$this->piece, '2']], '2.30', ['card' => '2.30'])->json();
        $a = $this->giveBack($other['id'], [[$other['lines'][0]['id'], '1']], $uuid)->json('id');
        $this->assertSame($a, $this->giveBack($other['id'], [[$other['lines'][0]['id'], '1']], $uuid)->json('id'));
        $this->giveBack($other['id'], [[$line, '1']])->assertJsonPath('code', 'invalid_line');
    }

    public function test_shifts_count_the_drawer(): void
    {
        $this->stock('100');
        $cashier = $this->staff('cash', 'Cashier');
        $shift = $this->shift($cashier, '50');
        $this->send('POST', 'pos/shift', ['branch_id' => $this->branch, 'opening_cash' => '1'], $cashier)->assertJsonPath('code', 'shift_open');
        $this->sell($shift, [[$this->carton, '1']], '23.00', ['cash' => '50'], [], $cashier)->assertCreated();
        $this->sell($shift, [[$this->carton, '1']], '23.00', ['card' => '23'], [], $cashier)->assertCreated();
        $other = $this->staff('cash2', 'Cashier');
        $this->send('POST', "shifts/$shift/close", ['counted_cash' => '1'], $other)->assertForbidden();
        $this->send('POST', "shifts/$shift/close", ['counted_cash' => '72'], $cashier)->assertOk()->assertJsonPath('expected_cash', '73.000');
        $this->assertBalances(['Cash on Hand' => 22, 'Cash Over or Short' => 1]);
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '2'], [], $cashier)->assertJsonPath('code', 'no_shift');
    }

    public function test_staff_see_and_do_only_what_their_role_allows(): void
    {
        $this->stock('100');
        $cashier = $this->staff('cash', 'Cashier');
        $colleague = $this->staff('cash2', 'Cashier');
        $manager = $this->staff('mgr', 'Branch Manager');
        $accountant = $this->staff('acc', 'Accountant');
        $second = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'TWO', 'name' => 'Two'])->json('id');
        $elsewhere = $this->staff('mgr2', 'Branch Manager', $second);

        $sale = $this->sell($this->shift($cashier), [[$this->piece, '1']], '1.15', ['cash' => '2'], [], $cashier)->json();
        $seen = fn (string $token) => $this->send('GET', "sales?company_id=$this->company", [], $token)->assertOk()->json('total');
        $this->assertSame([1, 0, 1, 0, 1], [$seen($cashier), $seen($colleague), $seen($manager), $seen($elsewhere), $seen($this->owner)]);
        $this->send('GET', "sales/{$sale['id']}", [], $colleague)->assertNotFound();
        $this->send('GET', 'sales/summary?company_id='.$this->company, [], $colleague)->assertJsonPath('count', 0);

        $back = [[$sale['lines'][0]['id'], '1']];
        $this->giveBack($sale['id'], $back, [], $cashier)->assertForbidden();
        $this->giveBack($sale['id'], $back, [], $elsewhere)->assertForbidden();
        $this->giveBack($sale['id'], $back, [], $manager)->assertJsonPath('code', 'no_shift');
        $this->shift($manager);
        $this->giveBack($sale['id'], $back, [], $manager)->assertCreated();

        $this->send('POST', 'pos/shift', ['branch_id' => $second, 'opening_cash' => '0'], $colleague)->assertForbidden();
        $this->send('POST', 'pos/shift', ['branch_id' => $this->branch, 'opening_cash' => '0'], $accountant)->assertForbidden();
        $this->send('GET', "stock?branch_id=$this->branch", [], $cashier)->assertForbidden();
        $this->send('GET', "shifts?company_id=$this->company", [], $cashier)->assertForbidden();
        $this->send('GET', "stock?branch_id=$this->branch", [], $manager)->assertOk()->assertJsonPath('can_adjust', false);
        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $this->product, 'quantity' => 1, 'type' => 'count'], $manager)->assertForbidden();
    }

    /** As a till sends it, `$ago` minutes after the sale. */
    private function offline(int $shift, string $n, array $lines, string $total, array $payments, array $more = [], ?string $token = null, int $ago = 10): TestResponse
    {
        return $this->send('POST', 'offline-bills', [
            'uuid' => (string) Str::uuid(), 'shift_id' => $shift, 'number' => "MAIN-OFF-$shift-K7$n", 'sold_at' => 5_000_000, 'sent_at' => 5_000_000 + $ago * 60_000, 'expected_total' => $total,
            'payments' => array_map(fn ($m, $a) => ['method' => $m, 'amount' => $a], array_keys($payments), $payments),
            'lines' => array_map(fn ($l) => ['product_unit_id' => $l[0], 'quantity' => $l[1], 'price' => $l[2], 'discount' => $l[3] ?? '0'], $lines), ...$more,
        ], $token);
    }

    public function test_bills_made_without_internet_are_recorded_once_and_never_lost(): void
    {
        $this->stock('100');
        $cashier = $this->staff('cash', 'Cashier');
        $shift = $this->shift($cashier);
        $this->travel(2)->hours();

        // The printed number and the time of the sale are kept. Sending it again changes nothing.
        $uuid = (string) Str::uuid();
        $first = $this->offline($shift, '001', [[$this->carton, '1', '23.00']], '23.00', ['cash' => '50'], ['uuid' => $uuid], $cashier)->assertCreated()->assertJsonPath('status', 'done')->json('sale_id');
        $this->offline($shift, '001', [[$this->carton, '1', '23.00']], '23.00', ['cash' => '50'], ['uuid' => $uuid], $cashier)->assertCreated()->assertJsonPath('sale_id', $first);
        $sale = $this->send('GET', "sales/$first")->assertJsonPath('number', "MAIN-OFF-$shift-K7001")->assertJsonPath('change', '27.000')->assertJsonPath('offline_number', null)->json();
        $this->assertEqualsWithDelta(600, Carbon::parse($sale['sold_at'])->diffInSeconds(now()), 5);
        $this->assertBalances(['Cash on Hand' => 23]);

        // The server recorded a sale, but the till lost the answer and printed its own number
        $uuid = (string) Str::uuid();
        $known = $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1.15'], ['uuid' => $uuid], $cashier)->assertCreated()->json('id');
        $this->offline($shift, '002', [[$this->piece, '1', '1.15']], '1.15', ['cash' => '1.15'], ['uuid' => $uuid], $cashier)->assertJsonPath('sale_id', $known);
        $this->send('GET', "sales/$known")->assertJsonPath('offline_number', "MAIN-OFF-$shift-K7002");
        $this->send('GET', "sales?company_id=$this->company&search=K7002")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $known);

        // An old price was paid already, so it counts, and the manager can see it
        $this->offline($shift, '003', [[$this->piece, '2', '1.00']], '2.00', ['card' => '2'], [], $cashier)->assertJsonPath('status', 'done');
        $this->send('GET', "offline-bills?company_id=$this->company&search=K7003")->assertJsonPath('data.0.remark', '"Water" was sold for 1. The price is now 1.15.');

        // Nothing on credit, no numbers of other shifts, and nobody without the right to sell
        $this->offline($shift, '004', [[$this->piece, '1', '1.15']], '1.15', ['credit' => '1.15'], [], $cashier)->assertStatus(422);
        $this->offline($shift, '004', [[$this->piece, '1', '1.15']], '1.15', ['cash' => '2'], ['number' => 'MAIN-INV-000001'], $cashier)->assertJsonPath('code', 'invalid_number');
        $this->offline($shift, '004', [[$this->piece, '1', '1.15']], '1.15', ['cash' => '2'], [], $this->staff('books', 'Accountant'))->assertForbidden();
        // The next cashier may send what the first one sold. It stays a sale of the first one.
        $second = $this->staff('cash2', 'Cashier');
        $sent = $this->offline($shift, '004', [[$this->piece, '1', '1.15']], '1.15', ['cash' => '2'], [], $second)->assertJsonPath('status', 'done')->json('sale_id');
        $this->send('GET', "sales/$sent")->assertJsonPath('cashier', 'cash');
        $this->assertEquals(100 - 24 - 1 - 2 - 1, $this->quantity());
        $this->send('GET', 'pos/catalog', [], $cashier)->assertOk()->assertJsonPath('cashier', 'cash')->assertJsonPath('walk_in.is_walk_in', true)->assertJsonStructure(['company' => ['vat_number'], 'branch' => ['receipt_width']]);
    }

    public function test_offline_bills_that_cannot_be_recorded_wait_for_a_manager(): void
    {
        $this->stock('5');
        [$cashier, $manager] = [$this->staff('cash', 'Cashier'), $this->staff('boss', 'Branch Manager')];
        $shift = $this->shift($cashier, '50');
        $this->t->run(fn () => DB::table('shifts')->update(['opened_at' => now()->subDay()]));

        $bill = $this->offline($shift, '001', [[$this->piece, '8', '1.15']], '9.20', ['cash' => '10'], [], $cashier, 60 * 20)->assertCreated()->assertJsonPath('status', 'waiting')->assertJsonPath('sale_id', null)->json('id');
        $discounted = $this->offline($shift, '002', [[$this->piece, '1', '1.15', '0.15']], '1.00', ['cash' => '1'], [], $cashier)->assertJsonPath('status', 'waiting')->json('id');
        $this->send('GET', "offline-bills?company_id=$this->company", [], $cashier)->assertForbidden();
        $this->send('GET', "offline-bills?company_id=$this->company&status=waiting", [], $manager)->assertJsonCount(2, 'data');
        $this->send('GET', "offline-bills/$bill", [], $manager)->assertJsonPath('lines.0.name', 'Water')->assertJsonPath('can', ['retry' => true, 'discard' => true])->assertJsonPath('problem', 'Not enough stock of "Water". Available: 5.');

        // The cashier counted all the cash, so without these bills there is too much in the drawer
        $this->send('POST', "shifts/$shift/close", ['counted_cash' => '60.20'], $cashier)->assertOk()->assertJsonPath('expected_cash', '50.000');
        $this->assertBalances(['Cash on Hand' => 10.2, 'Cash Over or Short' => -10.2]);
        $this->send('POST', "offline-bills/$bill/retry", [], $manager)->assertOk()->assertJsonPath('status', 'waiting');
        $this->stock('20', null, 'count');
        $sale = $this->send('POST', "offline-bills/$bill/retry", [], $manager)->assertOk()->assertJsonPath('status', 'done')->json('sale_id');
        $this->send('POST', "offline-bills/$discounted/retry", [], $manager)->assertJsonPath('status', 'done'); // the manager may give discounts
        $this->send('POST', "offline-bills/$bill/retry", [], $manager)->assertStatus(422);
        $this->assertBalances(['Cash on Hand' => 10.2, 'Cash Over or Short' => 0]);
        $this->send('GET', "shifts?company_id=$this->company", [], $manager)->assertJsonPath('data.0.expected_cash', '60.200');

        // The books show it on the day it was sold
        $sold = Carbon::parse($this->send('GET', "sales/$sale")->json('sold_at'))->setTimezone('Asia/Riyadh')->toDateString();
        $this->t->run(fn () => $this->assertSame($sold, JournalEntry::where(['source_type' => 'sale', 'source_id' => (string) $sale])->first()->entry_date->toDateString()));

        // A bill can be given up, with a reason, but not by the one who made it
        $shift = $this->shift($manager);
        $own = $this->offline($shift, '001', [[$this->piece, '500', '1.15']], '575', ['cash' => '575'], [], $manager)->json('id');
        $this->send('POST', "offline-bills/$own/discard", ['reason' => 'Test'], $manager)->assertForbidden();
        $this->send('POST', "offline-bills/$own/discard", [])->assertStatus(422);
        $this->send('POST', "offline-bills/$own/discard", ['reason' => 'Test'])->assertOk()->assertJsonPath('status', 'discarded');
        $this->send('POST', "offline-bills/$own/retry", [], $manager)->assertStatus(422);
    }

    public function test_held_bills_and_the_catalog(): void
    {
        $this->stock('7');
        $a = $this->staff('a', 'Cashier');
        $b = $this->staff('b', 'Cashier');
        $this->send('GET', 'pos/catalog', [], $a)->assertJsonPath('code', 'no_shift');
        $this->shift($a);
        $this->shift($b);
        $catalog = $this->send('GET', 'pos/catalog', [], $a)->assertOk()->assertJsonPath('products.0.units.1.barcode', '222');
        $this->assertEquals(7, $catalog->json('products.0.stock'));
        $this->assertStringNotContainsString('cost', $catalog->content());

        $id = $this->send('POST', 'pos/held-bills', ['label' => 'Blue shirt', 'cart' => ['lines' => [['product_unit_id' => $this->piece, 'quantity' => '2', 'discount' => '']]]], $a)->assertCreated()->json('id');
        $this->send('GET', 'pos/held-bills', [], $b)->assertJsonPath('data.0.items', 1);
        $this->send('POST', "pos/held-bills/$id/resume", [], $b)->assertOk()->assertJsonPath('lines.0.quantity', '2');
        $this->send('POST', "pos/held-bills/$id/resume", [], $a)->assertNotFound();
    }

    public function test_stock_is_valued_at_average_cost_and_empties_to_zero(): void
    {
        $this->stock('3', '1')->assertCreated();
        $this->stock('6', '2', 'count')->assertCreated(); // three more at 2: nine in total for six
        $this->assertBalances(['Merchandise Inventory' => 9]);
        $this->stock('5', null, 'damage')->assertCreated();
        $this->assertBalances(['Merchandise Inventory' => 7.5, 'Stock Losses and Adjustments' => -4.5]);
        $this->stock('6', null, 'damage')->assertJsonPath('code', 'invalid_quantity');
        $this->stock('0', null, 'count')->assertCreated();
        $this->assertBalances(['Merchandise Inventory' => 0]);

        $units = fn (string $unit) => ['company_id' => $this->company, 'name' => 'Water', 'type' => 'stock', 'category_id' => $this->ids('categories')['General'], 'tax_group_id' => $this->ids('tax-groups')['VAT 15%'],
            'price_includes_tax' => true, 'units' => [['unit_id' => $this->units[$unit], 'is_base' => true, 'factor' => 1, 'selling_price' => '1.15']]];
        $this->send('PUT', "products/$this->product", $units('Box'))->assertJsonValidationErrorFor('units');
        $this->send('PUT', "products/$this->product", $units('Piece'))->assertOk();
    }

    public function test_finished_records_cannot_be_changed_in_the_database(): void
    {
        $this->stock('5');
        $this->sell($this->shift(), [[$this->piece, '1']], '1.15', ['cash' => '2'])->assertCreated();
        $this->t->run(function () {
            foreach (['sales' => 'total', 'sale_lines' => 'total', 'sale_payments' => 'amount', 'inventory_movements' => 'value'] as $table => $column) {
                foreach ([fn () => DB::table($table)->update([$column => 99]), fn () => DB::table($table)->delete()] as $work) {
                    try {
                        $work();
                        $this->fail("$table could be changed");
                    } catch (QueryException $e) {
                        $this->assertStringContainsString('cannot be changed', $e->getMessage());
                    }
                }
            }
            $this->assertSame(2, JournalEntry::count()); // opening stock and the sale
        });
    }

    private function invoice(int $customer, array $lines, string $total, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'sales-invoices', [
            'uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'customer_id' => $customer, 'expected_total' => $total,
            'lines' => array_map(fn ($l) => ['product_unit_id' => $l[0], 'quantity' => $l[1], 'unit_price' => $l[2], 'discount' => $l[3] ?? '0'], $lines), ...$more,
        ], $token);
    }

    public function test_an_office_invoice_is_sold_on_credit_and_paid_later(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '100'])->assertCreated()->json('id');
        $due = now()->addDays(30)->toDateString();

        // 2 cartons at a special price; no shift is open
        $uuid = (string) Str::uuid();
        $body = ['uuid' => $uuid, 'due_date' => $due, 'reference' => 'PO-9', 'payment' => ['method' => 'bank', 'amount' => '6']];
        $id = $this->invoice($customer, [[$this->carton, '2', '23.00']], '46', $body)->assertCreated()->json('id');
        $this->assertSame($id, $this->invoice($customer, [[$this->carton, '2', '23.00']], '46', $body)->assertCreated()->json('id'));
        $this->assertSame(52.0, (float) $this->quantity());
        $this->assertBalances(['Sales' => 40, 'VAT on Sales' => 6, 'Accounts Receivable' => 40, 'Cost of Goods Sold' => 24]);
        $this->send('GET', "sales/$id")->assertOk()->assertJsonPath('due', '40.000')->assertJsonPath('is_invoice', true)->assertJsonPath('can_receive', true)->assertJsonPath('reference', 'PO-9');

        // It is in the list of invoices, not in the list of till sales
        $this->send('GET', "sales?company_id=$this->company&kind=invoice&unpaid=1")->assertJsonCount(1, 'data')->assertJsonPath('data.0.overdue', false);
        $this->send('GET', "sales?company_id=$this->company&kind=till")->assertJsonCount(0, 'data');
        $totals = "sales/totals?company_id=$this->company&kind=invoice";
        $this->send('GET', $totals)->assertOk()->assertExactJson(['count' => 1, 'total' => '46.000', 'due' => '40.000', 'overdue' => '0.000']);
        $this->send('GET', "$totals&status=open&period=today")->assertJsonPath('count', 1);
        $this->send('GET', "$totals&status=paid")->assertJsonPath('count', 0);
        $this->send('GET', "$totals&status=overdue")->assertJsonPath('count', 0);
        $this->send('GET', "$totals&search=nobody")->assertJsonPath('count', 0)->assertJsonPath('total', '0.000');
        $this->send('GET', "sales?company_id=$this->company&kind=invoice&status=late")->assertStatus(422);
        $this->send('GET', "sales-invoices/customers?branch_id=$this->branch&search=Hotel")->assertJsonPath('data.0.owed', '40.000');
        $this->send('GET', "sales-invoices/products?branch_id=$this->branch&search=222")->assertJsonPath('data.0.units.1.selling_price', '23.000');

        // Paid in two parts, the first one sent twice
        $pay = ['uuid' => (string) Str::uuid(), 'method' => 'bank', 'amount' => '15', 'paid_on' => now()->toDateString()];
        $this->send('POST', "sales/$id/payments", $pay)->assertCreated();
        $this->send('POST', "sales/$id/payments", $pay)->assertCreated();
        $this->send('POST', "sales/$id/payments", ['uuid' => (string) Str::uuid(), 'amount' => '25.01'] + $pay)->assertStatus(422)->assertJsonPath('message', 'Only 25.00 is still to be paid.');
        $this->assertBalances(['Accounts Receivable' => 25]);

        // A return first lowers what is still owed, then gives money back
        $line = $this->send('GET', "sales/$id")->json('lines.0.id');
        $this->giveBack($id, [[$line, '1']], ['method' => 'bank'])->assertCreated();
        $this->assertBalances(['Accounts Receivable' => 2]);
        $this->send('POST', "sales/$id/payments", ['uuid' => (string) Str::uuid(), 'amount' => '2', 'method' => 'cash'] + $pay)->assertCreated();
        $this->assertBalances(['Accounts Receivable' => 0, 'Cash on Hand' => 2]);
        $this->send('GET', "sales/$id")->assertJsonPath('due', '0.000')->assertJsonPath('can_receive', false)->assertJsonCount(3, 'received');
        $this->send('GET', "sales?company_id=$this->company&kind=invoice&status=paid")->assertJsonCount(1, 'data');
        $this->send('GET', "sales/totals?company_id=$this->company&kind=invoice")->assertJsonPath('due', '0.000');
        $this->send('POST', "sales/$id/payments", ['uuid' => (string) Str::uuid(), 'amount' => '1'] + $pay)->assertStatus(422);
    }

    public function test_a_product_has_a_photo(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $path = "products/$this->product";
        $form = $this->send('GET', "products?company_id=$this->company&search=Water")->json('data.0');
        $form['units'] = array_map(fn ($u) => collect($u)->only('unit_id', 'is_base', 'factor', 'selling_price', 'wholesale_price', 'min_price', 'barcode')->all(), $form['units']);
        $this->assertNull($form['photo']);
        $key = $this->send('PUT', $path, [...$form, 'photo' => $png])->assertOk()->json('photo');
        $this->assertMatchesRegularExpression('/^[a-z0-9]{32}$/', $key);

        // Shown without a sign-in and without headers, as a browser asks for it. Only in the shop it belongs to.
        $shop = $this->t->shop_id;
        $photo = $this->get("/api/v1/photos/$shop/$key")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame(base64_decode(substr($png, 22)), $photo->getContent());
        $this->assertStringContainsString('immutable', $photo->headers->get('Cache-Control'));
        $this->get("/api/v1/photos/$shop/".str_repeat('a', 32))->assertNotFound();
        $other = $this->tenant('beta')->shop_id;
        $this->get("/api/v1/photos/$other/$key")->assertNotFound();

        $this->shift();
        $this->assertSame($key, collect($this->send('GET', 'pos/catalog')->json('products'))->firstWhere('id', $this->product)['photo']);

        // Saving the form again keeps the picture, another one gets another address, and only real pictures are taken.
        $this->send('PUT', $path, [...$form, 'photo' => $key])->assertOk()->assertJsonPath('photo', $key);
        $this->send('PUT', $path, collect($form)->except('photo')->all())->assertOk()->assertJsonPath('photo', $key);
        foreach (['data:image/png;base64,'.base64_encode('<svg onload="x"/>'), 'data:text/html;base64,'.base64_encode('<b>'), 'data:image/png;base64,'] as $bad) {
            $this->send('PUT', $path, [...$form, 'photo' => $bad])->assertStatus(422)->assertJsonValidationErrors('photo');
        }
        $this->assertNotSame($key, $new = $this->send('PUT', $path, [...$form, 'photo' => $png])->json('photo'));
        $this->get("/api/v1/photos/$shop/$key")->assertNotFound();
        $this->send('PUT', $path, [...$form, 'photo' => null])->assertOk()->assertJsonPath('photo', null);
        $this->get("/api/v1/photos/$shop/$new")->assertNotFound();

        $this->send('PUT', $path, [...$form, 'photo' => $png], $this->staff('till', 'Cashier'))->assertForbidden();
    }

    public function test_a_cashier_adds_a_customer_during_a_sale(): void
    {
        $this->stock('10', '0.50')->assertCreated();
        $till = $this->staff('till', 'Cashier');
        $add = fn (string $name, string $mobile, ?string $token = null) => $this->send('POST', 'pos/customers', ['name' => $name, 'mobile' => $mobile, 'credit_limit' => '999', 'price_level' => 'wholesale', 'type' => 'B2B'], $token ?? $till);
        $add('Sara', '91234567')->assertStatus(422)->assertJsonPath('code', 'no_shift');
        $shift = $this->shift($till);

        // Credit and wholesale prices are not for the counter, whatever is sent.
        $new = $add('Sara', '9123 4567')->assertCreated()->assertJsonPath('name', 'Sara')->assertJsonPath('credit_limit', null)->assertJsonPath('price_level', 'retail')->assertJsonPath('type', 'B2C');
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1.15'], ['customer_id' => $new->json('id')], $till)->assertCreated()->assertJsonPath('customer.name', 'Sara');
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['credit' => '1.15'], ['customer_id' => $new->json('id')], $till)->assertStatus(422);

        // One person, one entry: the same number in another spelling is found and not saved again.
        foreach (['91234567', '+968 9123-4567', '0096891234567'] as $same) {
            $add('Sarah', $same)->assertStatus(422)->assertJsonPath('code', 'mobile_taken');
            $this->send('GET', 'pos/customers?search='.urlencode($same), [], $till)->assertJsonPath('data.0.name', 'Sara')->assertJsonCount(1, 'data');
        }
        $second = $add('Omar', '+968 9999 8888')->assertCreated();
        $add('Omar', '99998888')->assertStatus(422);
        $this->assertNotSame($new->json('code'), $second->json('code'));
        foreach ([['', '91110000'], ['Ali', ''], ['Ali', '123'], ['Ali', 'call me']] as [$name, $mobile]) {
            $add($name, $mobile)->assertStatus(422)->assertJsonStructure(['errors']);
        }

        // The customer page itself stays closed to the cashier.
        $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'X', 'type' => 'B2C', 'price_level' => 'retail'], $till)->assertForbidden();
        $this->send('PUT', "customers/{$new->json('id')}", ['name' => 'X', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '500'], $till)->assertForbidden();
        $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'By hand', 'type' => 'B2C', 'price_level' => 'retail'])->assertCreated()->assertJsonPath('code', fn (string $c) => $c > $second->json('code'));
    }

    public function test_the_dashboard_shows_the_figures_of_the_reports(): void
    {
        $this->travelTo(now('Asia/Riyadh')->setTime(12, 0)->utc());
        $this->stock('100', '0.50')->assertCreated();
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '100', 'credit_days' => 0])->assertCreated()->json('id');
        $url = "reports/dashboard?company_id=$this->company";

        // Eight days ago: too old for the week, but still owed and late.
        $this->travel(-8)->days();
        $this->invoice($customer, [[$this->piece, '10', '1.15']], '11.50')->assertCreated();
        $this->travel(7)->days();
        $old = $this->invoice($customer, [[$this->piece, '4', '1.15']], '4.60')->assertCreated()->json('id');
        $this->travel(1)->days();
        $shift = $this->shift();
        $this->sell($shift, [[$this->piece, '6']], '6.90', ['cash' => '6.90'])->assertCreated();
        $line = $this->send('GET', "sales/$old")->json('lines.0.id');
        $this->giveBack($old, [[$line, '1']], ['method' => 'bank'])->assertCreated();

        $d = $this->send('GET', $url)->assertOk()->assertJsonCount(7, 'days')->json();
        $today = $this->t->run(fn () => Company::first()->today());
        $this->assertSame($today, $d['days'][6]['day']);
        $this->assertEquals([4.60, 5.75], [(float) $d['days'][5]['total'], (float) $d['days'][6]['total']]);
        $this->assertEquals([1, 1], [$d['days'][5]['bills'], $d['days'][6]['bills']]);
        foreach ($d['days'] as $day) {
            $report = $this->send('GET', "reports/sales?company_id=$this->company&from={$day['day']}&to={$day['day']}&by=day")->json('totals');
            $this->assertEquals([(float) $report['total'], (float) $report['profit']], [(float) $day['total'], (float) $day['profit']]);
        }
        $this->assertCount(1, $d['best']);
        $this->assertEquals(9, (float) $d['best'][0]['quantity']);
        $this->assertEquals(14.95, (float) $d['customers']['balance']);
        $this->assertSame(1, $d['customers']['late']);
        $this->assertSame($this->send('GET', "reports/open-invoices?company_id=$this->company&kind=customer")->json('totals.balance'), $d['customers']['balance']);
        $this->assertEquals(6.90, (float) $d['money']);

        // One branch does not show the money of the company. A cashier sees nothing of this.
        $manager = $this->staff('bm', 'Branch Manager', $this->branch);
        $this->send('GET', $url, [], $manager)->assertForbidden();
        $this->send('GET', "$url&branch_id=$this->branch", [], $manager)->assertOk()->assertJsonPath('money', null)->assertJsonPath('customers.late', 1);
        $this->send('GET', "$url&branch_id=$this->branch", [], $this->staff('till', 'Cashier', $this->branch))->assertForbidden();
    }

    public function test_salesperson_terms_delivery_charge_and_credit_days(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '100', 'credit_days' => 15])->assertCreated()->assertJsonPath('credit_days', 15)->json('id');
        $rep = $this->staff('rep', 'Sales Executive');
        $options = $this->send('GET', "sales-invoices/options?branch_id=$this->branch", [], $rep)->assertOk();
        $seller = array_column($options->json('sellers'), 'id', 'name')['rep'];
        $delivery = $options->json('delivery.units.0.id');
        $this->assertNotNull($delivery);

        $id = $this->invoice($customer, [[$this->piece, '10', '1.15'], [$delivery, '1', '23']], '34.50', ['salesperson_id' => $seller, 'terms' => 'No returns after 7 days'])->assertCreated()->json('id');
        $today = now('Asia/Riyadh');
        $sale = $this->send('GET', "sales/$id")->assertJsonPath('salesperson', 'rep')->assertJsonPath('terms', 'No returns after 7 days')->assertJsonPath('due_date', $today->copy()->addDays(15)->toDateString())->assertJsonPath('tax', '4.500');
        $this->assertBalances(['Sales' => 30, 'VAT on Sales' => 4.5, 'Accounts Receivable' => 34.5, 'Cost of Goods Sold' => 5]);
        $report = $this->send('GET', "reports/sales?company_id=$this->company&by=user&from=2026-01-01&to=".$today->toDateString())->assertOk();
        $this->assertSame(['rep'], array_column($report->json('rows'), 'name'));

        // The charge can be given back like any product, without touching stock
        $this->giveBack($id, [[$sale->json('lines.1.id'), '1']], ['method' => 'bank'])->assertCreated()->assertJsonPath('total', '23.000');
        $this->assertBalances(['Accounts Receivable' => 11.5]);

        $this->invoice($customer, [[$this->piece, '1', '1.15']], '1.15', ['salesperson_id' => 999999])->assertStatus(422);
        // Without a price of its own the delivery charge is not on the till
        $this->shift();
        $this->assertNotContains('Delivery charge', array_column($this->send('GET', 'pos/catalog')->json('products'), 'name'));

        // An order remembers both, and the invoice for its delivery note may add the delivery charge but nothing else
        $order = $this->send('POST', 'sales-documents', ['type' => 'order', 'uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'customer_id' => $customer, 'document_date' => $today->toDateString(), 'terms' => 'Ex works', 'salesperson_id' => $seller,
            'expected_total' => '11.50', 'lines' => [['product_unit_id' => $this->piece, 'quantity' => '10', 'unit_price' => '1.15']]])->assertCreated()->json('id');
        $line = $this->send('GET', "sales-documents/$order")->assertJsonPath('salesperson', 'rep')->json('lines.0.id');
        $this->send('GET', "sales-documents/$order/form")->assertJsonPath('terms', 'Ex works')->assertJsonPath('salesperson_id', $seller);
        $note = $this->send('POST', "sales-documents/$order/deliveries", ['uuid' => (string) Str::uuid(), 'lines' => [['line_id' => $line, 'quantity' => '10']]])->assertCreated()->json('id');
        $this->invoice($customer, [[$this->piece, '10', '1.15'], [$this->carton, '1', '23']], '34.50', ['delivery_id' => $note])->assertStatus(422);
        $this->invoice($customer, [[$this->piece, '10', '1.15'], [$delivery, '1', '23']], '34.50', ['delivery_id' => $note])->assertCreated();
        $this->assertSame(80.0, (float) $this->quantity());
    }

    public function test_a_credit_note_lowers_the_price_and_later_returns_follow_it(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '100'])->assertCreated()->json('id');
        $id = $this->invoice($customer, [[$this->piece, '10', '1.15']], '11.50')->assertCreated()->json('id');
        $line = $this->send('GET', "sales/$id")->json('lines.0.id');
        $note = fn (string $amount, ?string $token = null, ?string $uuid = null) => $this->send('POST', "sales/$id/credit-notes", ['uuid' => $uuid ?? (string) Str::uuid(), 'reason' => 'Late delivery', 'method' => 'bank', 'lines' => [['sale_line_id' => $line, 'amount' => $amount]]], $token);

        $note('2.30', $this->staff('rep', 'Sales Executive'))->assertForbidden();
        $note('11.51')->assertStatus(422);
        $uuid = (string) Str::uuid();
        $first = $note('2.30', null, $uuid)->assertCreated()->assertJsonPath('total', '2.300')->json('id');
        $this->assertSame($first, $note('2.30', null, $uuid)->assertCreated()->json('id'));
        // The goods stay with the customer: stock and cost do not move
        $this->assertBalances(['Sales Discounts' => -2, 'Sales Returns' => 0, 'VAT on Sales' => 1.2, 'Accounts Receivable' => 9.2, 'Cost of Goods Sold' => 5]);
        $this->assertSame(90.0, (float) $this->quantity());
        $this->send('GET', "sale-returns/$first")->assertJsonPath('kind', 'note')->assertJsonPath('sale.lines.0.credited', '2.300')->assertJsonPath('sale.lines.0.returned', '0.000');
        $this->send('GET', "sale-returns?company_id=$this->company&kind=note")->assertJsonCount(1, 'data');
        $this->send('GET', "sale-returns?company_id=$this->company&kind=return")->assertJsonCount(0, 'data');

        // 3 of 10 come back at the lowered price, another 0.44 off, then the rest: together exactly the bill
        $this->giveBack($id, [[$line, '3']], ['method' => 'bank'])->assertCreated()->assertJsonPath('total', '2.760');
        $note('6.45')->assertStatus(422);
        $note('0.44')->assertCreated();
        $this->giveBack($id, [[$line, '7']], ['method' => 'bank'])->assertCreated()->assertJsonPath('total', '6.000');
        $this->assertBalances(['Accounts Receivable' => 0, 'VAT on Sales' => 0, 'Cost of Goods Sold' => 0]);
        $vat = $this->send('GET', "reports/vat?company_id=$this->company&from=2026-01-01&to=".now('Asia/Riyadh')->toDateString())->json('totals');
        $this->assertSame('0.000', $vat['output']);
    }

    public function test_office_invoice_rules(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $walkIn = $this->ids('customers')['Walk-in Customer'];
        $cash = fn (string $amount) => ['payment' => ['method' => 'cash', 'amount' => $amount]];
        $this->invoice($walkIn, [[$this->piece, '10', '1.15']], '11.50')->assertStatus(422); // a stranger gets no credit
        $this->invoice($walkIn, [[$this->piece, '10', '1.15']], '11.50', $cash('12'))->assertStatus(422);
        $this->invoice($walkIn, [[$this->piece, '10', '1.15']], '11.00', $cash('11'))->assertStatus(409);
        $this->invoice($walkIn, [[$this->piece, '101', '1.15']], '116.15', $cash('116.15'))->assertStatus(422);

        // A cashier cannot write invoices, because that cash would not be counted in the drawer.
        $cashier = $this->staff('till', 'Cashier');
        $this->invoice($walkIn, [[$this->piece, '10', '1.15']], '11.50', $cash('11.50'), $cashier)->assertForbidden();
        $this->send('GET', "sales-invoices/products?branch_id=$this->branch", [], $cashier)->assertForbidden();

        // A salesperson can, but neither below the usual price nor taking money.
        $sales = $this->staff('rep', 'Sales Executive');
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '100'])->json('id');
        $this->invoice($customer, [[$this->piece, '10', '1.00']], '10', [], $sales)->assertForbidden();
        $this->invoice($customer, [[$this->piece, '10', '1.15', '1']], '10.50', [], $sales)->assertForbidden();
        $this->invoice($customer, [[$this->piece, '10', '1.15']], '10.50', ['discount' => '1'], $sales)->assertForbidden();
        $this->invoice($customer, [[$this->piece, '10', '1.15']], '11.50', $cash('1'), $sales)->assertForbidden();
        $id = $this->invoice($customer, [[$this->piece, '10', '1.15']], '11.50', [], $sales)->assertCreated()->json('id');
        $this->send('POST', "sales/$id/payments", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => '1', 'paid_on' => now()->toDateString()], $sales)->assertForbidden();
        $this->invoice($walkIn, [[$this->piece, '2', '1.00']], '2', $cash('2'))->assertCreated(); // the owner may change the price
    }

    public function test_only_the_owner_sells_below_the_lowest_price(): void
    {
        $units = fn (string $min) => [
            ['unit_id' => $this->units['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '10', 'wholesale_price' => '7', 'min_price' => $min, 'barcode' => null],
        ];
        $body = ['company_id' => $this->company, 'name' => 'Lamp', 'type' => 'stock', 'category_id' => $this->ids('categories')['General'], 'tax_group_id' => $this->ids('tax-groups')['VAT 15%'], 'price_includes_tax' => true, 'reorder_level' => '20', 'max_stock' => '40'];
        $this->send('POST', 'products', [...$body, 'units' => $units('11')])->assertStatus(422)->assertJsonValidationErrors('units.0.min_price');
        $this->send('POST', 'products', [...$body, 'max_stock' => '19', 'units' => $units('8')])->assertStatus(422)->assertJsonValidationErrors('max_stock');
        $lamp = $this->send('POST', 'products', [...$body, 'units' => $units('8')])->assertCreated()->json();
        $unit = $lamp['units'][0]['id'];
        $this->stock('50', '1', product: $lamp['id'])->assertCreated();

        // Too much of it: the maximum is for one branch
        $over = fn (string $at) => count($this->send('GET', "stock?$at&over=1&search=Lamp")->assertOk()->json('data'));
        $this->assertSame(1, $over("branch_id=$this->branch"));
        $this->stock('40', null, 'count', $lamp['id'])->assertCreated();
        $this->assertSame(0, $over("branch_id=$this->branch"));

        // At the till, with a discount on the line, on the bill, and both together
        $this->t->run(fn () => DB::table('role_permissions')->insertOrIgnore(['role_id' => Role::where('name', 'Cashier')->value('id'), 'permission' => 'sales.discount.override']));
        $cashier = $this->staff('till', 'Cashier');
        $shift = $this->shift($cashier);
        $sell = fn (string $q, string $line, string $bill, string $total, int $shift, ?string $token) => $this->sell($shift, [[$unit, $q, $line]], $total, ['cash' => $total], ['discount' => $bill], $token);
        $sell('3', '6', '0', '24', $shift, $cashier)->assertCreated();
        $sell('3', '6.01', '0', '23.99', $shift, $cashier)->assertStatus(422)->assertJsonPath('code', 'below_minimum');
        $sell('1', '0', '3', '7', $shift, $cashier)->assertStatus(422);
        $sell('1', '1', '1.5', '7.5', $shift, $cashier)->assertStatus(422);
        $sell('1', '0', '3', '7', $this->shift(), null)->assertCreated();

        // A wholesale customer still gets the lower wholesale price, but no more off
        $shop = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Shop', 'type' => 'B2C', 'price_level' => 'wholesale', 'credit_limit' => '1000'])->assertCreated()->json('id');
        $manager = $this->staff('boss', 'Branch Manager');
        $this->invoice($shop, [[$unit, '2', '7']], '14', [], $manager)->assertCreated();
        $this->invoice($shop, [[$unit, '2', '6.99']], '13.98', [], $manager)->assertStatus(422)->assertJsonPath('code', 'below_minimum');

        // What the owner promised in a quotation may be invoiced by others, also in smaller parts
        $quote = $this->send('POST', 'sales-documents', ['uuid' => (string) Str::uuid(), 'type' => 'order', 'branch_id' => $this->branch, 'customer_id' => $shop, 'document_date' => now()->toDateString(), 'expected_total' => '14', 'discount' => '1',
            'lines' => [['product_unit_id' => $unit, 'quantity' => '3', 'unit_price' => '5', 'discount' => '0']]])->assertCreated()->json('id');
        $this->invoice($shop, [[$unit, '1', '4']], '4', ['document_id' => $quote], $manager)->assertStatus(422);
        $this->invoice($shop, [[$unit, '1', '5']], '4.67', ['document_id' => $quote, 'discount' => '0.33'], $manager)->assertCreated();

        // A screen that does not know the lowest price leaves it alone
        $this->send('PUT', "products/{$lamp['id']}", [...$body, 'units' => [collect($units('8')[0])->except('min_price')->all()]])->assertOk()->assertJsonPath('units.0.min_price', '8.000');
        $this->send('PUT', "products/{$lamp['id']}", [...$body, 'units' => [[...$units('8')[0], 'min_price' => null]]])->assertOk()->assertJsonPath('units.0.min_price', null);
    }

    /** Sets the smallest coin of the company, as the owner does under Company Profile. */
    private function roundTo(string $step, string $mode = 'nearest', string $currency = 'SAR'): TestResponse
    {
        $company = $this->send('GET', 'companies')->json('data.0');

        return $this->send('PUT', "companies/$this->company", [...$company, 'currency' => $currency, 'round_to' => $step, 'round_mode' => $mode]);
    }

    public function test_bill_totals_are_rounded_and_the_tax_is_not(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $shift = $this->shift();
        $this->roundTo('0.005')->assertUnprocessable(); // riyals have no such coin
        $this->roundTo('0.500')->assertOk();
        $this->send('GET', 'pos/catalog')->assertJsonPath('company.round_to', '0.500');

        // 3 pieces cost 3.45. An old total is refused, 3.50 is right.
        $this->sell($shift, [[$this->piece, '3']], '3.45', ['cash' => '3.45'])->assertConflict();
        $sale = $this->sell($shift, [[$this->piece, '3']], '3.50', ['cash' => '5'])->assertCreated()->json();
        $this->assertEquals([3.00, 0.45, 0.05, 3.50, 1.50], [(float) $sale['net'], (float) $sale['tax'], (float) $sale['rounding'], (float) $sale['total'], (float) $sale['change']]);
        $this->assertBalances(['Cash on Hand' => 3.50, 'Rounding Differences' => -0.05]);

        // Given back one by one, the refunds are round too and add up to what was paid.
        $refunds = [];
        for ($i = 0; $i < 3; $i++) {
            $refunds[] = (float) $this->giveBack($sale['id'], [[$sale['lines'][0]['id'], '1']])->assertCreated()->json('total');
        }
        $this->assertEquals([1.0, 1.5, 1.0], $refunds); // 1.15, 2.30 and 3.45 in all
        $this->assertBalances(['Cash on Hand' => 0, 'Rounding Differences' => 0]);

        // Always down, and a bill smaller than half a coin is not free.
        $this->roundTo('0.500', 'down')->assertOk();
        $this->assertEquals(-0.45, (float) $this->sell($shift, [[$this->piece, '3']], '3.00', ['cash' => '3'])->assertCreated()->json('rounding'));
        $this->roundTo('1.000', 'down')->assertOk();
        $this->sell($shift, [[$this->piece, '1', '0.65']], '0.50', ['cash' => '0.50'])->assertCreated()->assertJsonPath('rounding', '0.000');

        // The reports count the rounding once, apart from the products.
        $today = $this->t->run(fn () => Company::first()->today());
        $report = $this->send('GET', "reports/sales?company_id=$this->company&from=$today&to=$today&by=product")->assertOk()->json();
        $this->assertEquals(3.50, (float) $report['totals']['total']);
        $this->assertEquals(3, $report['totals']['bills']);
        $rounding = collect($report['rows'])->firstWhere('id', null);
        $this->assertEquals(-0.45, (float) $rounding['total']);
    }

    public function test_rounded_invoices_on_credit_can_be_credited_and_returned_completely(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $this->roundTo('1.000')->assertOk();
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '100'])->assertCreated()->json('id');
        $id = $this->invoice($customer, [[$this->piece, '3', '1.15']], '3.00')->assertCreated()->json('id');
        $line = $this->send('GET', "sales/$id")->assertJsonPath('due', '3.000')->json('lines.0.id');

        // A quotation shows the same total as the invoice made from it.
        $this->send('POST', 'sales-documents', ['uuid' => (string) Str::uuid(), 'type' => 'quotation', 'branch_id' => $this->branch, 'customer_id' => $customer, 'document_date' => now()->toDateString(), 'expected_total' => '3.00',
            'lines' => [['product_unit_id' => $this->piece, 'quantity' => '3', 'unit_price' => '1.15']]])->assertCreated()->assertJsonPath('total', '3.000');

        // A credit note takes off exactly what was typed in. The last return clears the bill, also when the coin has changed since.
        $this->send('POST', "sales/$id/credit-notes", ['uuid' => (string) Str::uuid(), 'reason' => 'Late', 'method' => 'bank', 'lines' => [['sale_line_id' => $line, 'amount' => '0.30']]])->assertCreated()->assertJsonPath('total', '0.300');
        $this->roundTo('0.000')->assertOk();
        $last = $this->giveBack($id, [[$line, '3']], ['method' => 'bank'])->assertCreated()->json();
        $this->assertEquals(2.70, (float) $last['total']);
        $this->send('GET', "sales/$id")->assertJsonPath('due', '0.000');
        $this->assertBalances(['Accounts Receivable' => 0, 'Rounding Differences' => 0]);
        $this->assertEquals(-0.45, (float) $this->send('GET', "sale-returns/{$last['id']}")->json('rounding'));
    }

    /** Special prices from $from until $to days from today. */
    private function offer(array $prices, int $from = 0, int $to = 5, array $more = [], ?int $id = null, ?string $token = null): TestResponse
    {
        $day = fn (int $n) => Carbon::parse($this->t->run(fn () => Company::first()->today()))->addDays($n)->toDateString();

        return $this->send($id ? 'PUT' : 'POST', 'special-prices'.($id ? "/$id" : ''), [
            'company_id' => $this->company, 'name' => 'Offer', 'starts_on' => $day($from), 'ends_on' => $day($to), 'is_active' => true,
            'lines' => array_map(fn ($unit, $price) => ['product_unit_id' => $unit, 'price' => $price], array_keys($prices), $prices), ...$more,
        ], $token);
    }

    public function test_special_prices_start_and_end_by_themselves(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $shift = $this->shift();
        $price = fn () => collect($this->send('GET', 'pos/catalog')->json('products'))->firstWhere('id', $this->product)['units'][0]['special_price'];

        // It has to be a lower price for a unit of this company
        $this->offer([$this->piece => '1.15'])->assertStatus(422)->assertJsonValidationErrors('lines.0.price');
        $this->offer([999999 => '1'])->assertStatus(422);
        $this->offer([$this->piece => '0.90'], 3, 1)->assertStatus(422)->assertJsonValidationErrors('ends_on');

        // Not yet: it starts in two days
        $id = $this->offer([$this->piece => '0.92'], 2, 4)->assertCreated()->json('id');
        $this->send('GET', "special-prices?company_id=$this->company&status=upcoming")->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'upcoming');
        $this->assertNull($price());
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1.15'])->assertCreated();

        // Running: the till gets it without anybody typing a price, and the old total is refused
        $this->offer([$this->piece => '0.92'], 0, 4, [], $id)->assertOk();
        $this->assertSame('0.920', $price());
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1.15'])->assertConflict();
        $this->sell($shift, [[$this->piece, '2'], [$this->carton, '1']], '24.84', ['cash' => '24.84'])->assertCreated()->assertJsonPath('lines.0.unit_price', '0.920')->assertJsonPath('lines.1.unit_price', '23.000');

        // Two at once: the lower one counts. A wholesale price that is lower still stays.
        $second = $this->offer([$this->piece => '1.05'])->assertCreated()->json('id');
        $this->assertSame('0.920', $price());
        $shop = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Shop', 'type' => 'B2C', 'price_level' => 'wholesale', 'credit_limit' => '100'])->assertCreated()->json('id');
        $this->offer([$this->piece => '0.92'], 0, 4, ['is_active' => false], $id)->assertOk();
        $this->sell($shift, [[$this->piece, '1']], '1.00', ['cash' => '1'], ['customer_id' => $shop])->assertCreated();
        $this->sell($shift, [[$this->piece, '1']], '1.05', ['cash' => '1.05'])->assertCreated();
        $this->send('GET', "special-prices/$id")->assertOk()->assertJsonPath('status', 'stopped')->assertJsonPath('lines.0.usual', '1.150');

        // Over after its last day
        $this->travel(6)->days();
        $this->owner = $this->ownerToken('alpha');
        $this->assertNull($price());
        $this->send('GET', "special-prices?company_id=$this->company&status=ended&search=water")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->sell($shift, [[$this->piece, '1']], '1.15', ['cash' => '1.15'])->assertCreated();
    }

    public function test_special_prices_follow_the_branch_the_lowest_price_and_the_role(): void
    {
        $this->stock('100', '0.50')->assertCreated();
        $other = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'B2', 'name' => 'Second'])->assertCreated()->json('id');
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '100'])->assertCreated()->json('id');
        $this->t->run(fn () => DB::table('product_units')->where('id', $this->piece)->update(['min_price' => '1.10']));
        $seller = $this->staff('seller', 'Sales Executive');

        // Only in the other branch, so not here
        $id = $this->offer([$this->piece => '0.92'], 0, 5, ['branch_id' => $other])->assertCreated()->json('id');
        $this->send('GET', "sales-invoices/products?branch_id=$this->branch&search=Water")->assertJsonPath('data.0.units.0.special_price', null);
        $this->send('GET', "sales-invoices/products?branch_id=$other&search=Water")->assertJsonPath('data.0.units.0.special_price', '0.920');
        $this->invoice($customer, [[$this->piece, '1', '0.92']], '0.92', [], $seller)->assertForbidden();

        // In every branch: staff may use it although it is below the lowest price, but give no more off
        $this->offer([$this->piece => '0.92'], 0, 5, [], $id)->assertOk();
        $this->invoice($customer, [[$this->piece, '1', '0.92']], '0.92', [], $seller)->assertCreated();
        $this->invoice($customer, [[$this->piece, '1', '0.91']], '0.91', [], $seller)->assertForbidden();

        // Staff can look, but only who manages products decides. A whole category can be put on a list, without the delivery charge.
        $this->send('GET', "special-prices/$id", [], $seller)->assertOk()->assertJsonPath('can_manage', false);
        $this->offer([$this->piece => '0.80'], 0, 5, [], $id, $seller)->assertForbidden();
        $this->offer([$this->piece => '0.80'], 0, 5, [], null, $seller)->assertForbidden();
        $category = $this->ids('categories')['General'];
        $this->send('GET', "special-prices/products?company_id=$this->company&category_id=$category")->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(2, 'data.0.units');

        // A unit taken off the product goes from the list too
        $this->t->run(fn () => DB::table('product_units')->where('id', $this->piece)->delete());
        $this->send('GET', "special-prices/$id")->assertOk()->assertJsonCount(0, 'lines');
    }
}
