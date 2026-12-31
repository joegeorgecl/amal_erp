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

class PurchaseTest extends TestCase
{
    private Tenant $t;

    private string $owner;

    private int $company;

    private int $branch;

    private int $vendor;

    private int $product;

    private int $piece;

    private int $carton;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $company = $this->send('GET', 'companies')->json('data.0');
        $this->company = $company['id'];
        $this->vatNumber('300000000000003');
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
        $this->vendor = $this->vendor('Pepsi', '310000000000003');
        $units = $this->ids('units');
        $p = $this->send('POST', 'products', [
            'company_id' => $this->company, 'name' => 'Water', 'type' => 'stock', 'category_id' => $this->ids('categories')['General'], 'tax_group_id' => $this->ids('tax-groups')['VAT 15%'],
            'price_includes_tax' => true, 'cost_price' => '0.50', 'units' => [
                ['unit_id' => $units['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '1.15', 'barcode' => '111'],
                ['unit_id' => $units['Carton'], 'is_base' => false, 'factor' => 24, 'selling_price' => '23.00', 'barcode' => '222'],
            ],
        ])->assertCreated()->json();
        [$this->product, $this->piece, $this->carton] = [$p['id'], $p['units'][0]['id'], $p['units'][1]['id']];
    }

    private function vatNumber(?string $number): void
    {
        $this->t->run(fn () => DB::table('companies')->update(['vat_number' => $number]));
    }

    private function vendor(string $name, ?string $vat = null): int
    {
        return $this->send('POST', 'vendors', ['company_id' => $this->company, 'name' => $name, 'vat_number' => $vat])->assertCreated()->json('id');
    }

    private function send(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $token ?? $this->owner);
    }

    private function ids(string $path): array
    {
        return array_column($this->send('GET', "$path?company_id=$this->company&all=1")->json('data'), 'id', 'name');
    }

    /** @param  list<array>  $lines  unit, quantity, price, discount */
    private function form(array $lines, string $total, array $more = []): array
    {
        return [
            'uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'vendor_id' => $this->vendor, 'with_tax' => true, 'prices_include_tax' => false, 'expected_total' => $total,
            'lines' => array_map(fn ($l) => ['product_unit_id' => $l[0], 'quantity' => $l[1], 'unit_price' => $l[2], 'discount' => $l[3] ?? '0'], $lines), ...$more,
        ];
    }

    private function buy(array $lines, string $total, array $more = [], ?string $token = null): TestResponse
    {
        static $n = 0;

        return $this->send('POST', 'purchases', $this->form($lines, $total, ['vendor_invoice_number' => 'T-'.++$n, 'invoice_date' => '2026-12-01', ...$more]), $token);
    }

    private function order(array $lines, string $total, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'purchase-orders', $this->form($lines, $total, ['order_date' => '2026-12-01', ...$more]), $token);
    }

    private function sendBack(int $purchase, int $line, string $quantity): TestResponse
    {
        return $this->send('POST', "purchases/$purchase/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Faulty', 'lines' => [['purchase_line_id' => $line, 'quantity' => $quantity]]]);
    }

    private function pay(int $purchase, string $amount, bool $refund = false, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', "purchases/$purchase/payments", ['uuid' => (string) Str::uuid(), 'method' => 'bank', 'amount' => $amount, 'refund' => $refund, 'paid_on' => '2026-12-02', ...$more], $token);
    }

    private function assertBalances(array $expected): void
    {
        $all = array_column($this->send('GET', "accounts?company_id=$this->company&all=1")->json('data'), 'balance', 'name');
        foreach ($expected as $name => $amount) {
            $this->assertEquals((float) $amount, (float) $all[$name], $name);
        }
        // The shelves and the books always agree, and so do vendor balances and open invoices.
        $this->t->run(function () use ($all) {
            $this->assertEquals((float) DB::table('stock_balances')->sum('value'), (float) $all['Merchandise Inventory'], 'stock value');
            $this->assertEquals((float) DB::table('inventory_movements')->sum('quantity'), (float) DB::table('stock_balances')->sum('quantity'), 'stock history');
            $due = DB::table('purchases')->sum('total') - DB::table('purchase_returns')->sum('total') - DB::table('purchase_payments')->sum('amount');
            $this->assertEqualsWithDelta($due, (float) $all['Accounts Payable'], 0.0001, 'owed to vendors');
            $this->assertEquals((float) DB::table('journal_lines')->sum('debit'), (float) DB::table('journal_lines')->sum('credit'));
        });
    }

    private function quantity(?int $branch = null): float
    {
        return $this->send('GET', 'stock?branch_id='.($branch ?? $this->branch))->json('data.0.quantity');
    }

    private function staff(string $name, string $role, ?int $branch = null): string
    {
        $this->t->run(function () use ($name, $role, $branch) {
            $u = User::create(['name' => $name, 'username' => $name, 'employee_code' => $name, 'password' => self::PASSWORD]);
            $u->assignments()->create(['role_id' => Role::where('name', $role)->first()->id, 'company_id' => $this->company, 'branch_id' => $branch ?? $this->branch]);
        });

        return $this->login('alpha', $name);
    }

    public function test_a_purchase_adds_stock_claims_vat_and_records_what_is_owed(): void
    {
        // 2 cartons at 12.00 and 2 pieces at 0.50, less 1.00: net 24.00, VAT 3.60; the paper says 27.61
        $p = $this->buy([[$this->carton, '2', '12.00'], [$this->piece, '2', '0.50']], '27.60', ['discount' => '1.00', 'rounding' => '0.01', 'payment' => ['method' => 'cash', 'amount' => '7.61']])
            ->assertCreated()->assertJsonPath('total', '27.610')->assertJsonPath('due', '20.000')->assertJsonPath('number', 'MAIN-PINV-000001');
        $this->assertSame(50.0, $this->quantity());
        $this->assertBalances(['Merchandise Inventory' => 24, 'VAT on Purchases' => 3.6, 'Rounding Differences' => 0.01, 'Accounts Payable' => 20, 'Cash on Hand' => -7.61]);
        $this->assertEquals('0.4800', $this->send('GET', "products?company_id=$this->company&search=Water")->json('data.0.cost_price'));

        // The entry carries the date of the invoice, for the VAT return.
        $this->t->run(fn () => $this->assertSame('2026-12-01', substr((string) JournalEntry::where('source_type', 'purchase')->first()->getRawOriginal('entry_date'), 0, 10)));

        $this->pay($p->json('id'), '20.01')->assertStatus(422)->assertJsonPath('code', 'overpaid');
        $this->pay($p->json('id'), '20.00')->assertCreated()->assertJsonPath('due', '0.000');
        $this->pay($p->json('id'), '1.00', refund: true)->assertStatus(422);
        $this->assertBalances(['Accounts Payable' => 0, 'Bank Account' => -20]);
    }

    public function test_sending_twice_and_entering_an_invoice_twice_are_caught(): void
    {
        $same = ['uuid' => (string) Str::uuid(), 'vendor_invoice_number' => 'A-77'];
        $first = $this->buy([[$this->piece, '10', '1']], '11.50', $same)->assertCreated();
        $this->buy([[$this->piece, '10', '1']], '11.50', $same)->assertCreated()->assertJsonPath('id', $first->json('id'));
        $this->assertSame(10.0, $this->quantity());
        $this->buy([[$this->piece, '10', '1']], '11.50', ['vendor_invoice_number' => ' a-77 '])->assertStatus(422)->assertJsonPath('code', 'duplicate_invoice');

        // Entered wrongly: after sending everything back, the same number can be entered again.
        $this->sendBack($first->json('id'), $first->json('lines.0.id'), '10')->assertCreated();
        $this->buy([[$this->piece, '5', '1']], '5.75', ['vendor_invoice_number' => 'A-77'])->assertCreated();

        $payment = ['uuid' => (string) Str::uuid()];
        $id = $this->buy([[$this->piece, '10', '1']], '11.50')->json('id');
        $this->pay($id, '5', more: $payment)->assertJsonPath('due', '6.500');
        $this->pay($id, '5', more: $payment)->assertJsonPath('due', '6.500');
        $this->assertBalances([]);
    }

    public function test_an_order_is_approved_received_in_parts_and_invoiced_at_another_price(): void
    {
        $order = $this->order([[$this->carton, '3', '10.00']], '34.50')->assertCreated()->assertJsonPath('status', 'draft');
        [$id, $line] = [$order->json('id'), $order->json('lines.0.id')];
        $receive = fn (string $q) => $this->send('POST', "purchase-orders/$id/receipts", ['uuid' => (string) Str::uuid(), 'lines' => [['purchase_order_line_id' => $line, 'quantity' => $q]]]);
        $receive('1')->assertStatus(422)->assertJsonPath('code', 'not_approved');
        $this->send('PUT', "purchase-orders/$id", $this->form([[$this->carton, '3', '12.00']], '41.40', ['order_date' => '2026-12-01']))->assertOk()->assertJsonCount(1, 'lines');
        $line = $this->send('GET', "purchase-orders/$id")->json('lines.0.id');
        $receive = fn (string $q) => $this->send('POST', "purchase-orders/$id/receipts", ['uuid' => (string) Str::uuid(), 'lines' => [['purchase_order_line_id' => $line, 'quantity' => $q]]]);
        $this->send('POST', "purchase-orders/$id/status", ['action' => 'approve'])->assertOk()->assertJsonPath('can.receive', true);
        $this->send('PUT', "purchase-orders/$id", $this->form([[$this->carton, '1', '12.00']], '13.80', ['order_date' => '2026-12-01']))->assertStatus(422);
        $this->assertBalances(['Merchandise Inventory' => 0]);

        $this->send('GET', "purchase-orders?company_id=$this->company&receivable=1")->assertOk()->assertJsonCount(1, 'data');
        $receipt = $receive('2')->assertCreated()->json('id');
        $this->send('GET', "purchase-orders?company_id=$this->company&receivable=1")->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(48.0, $this->quantity());
        $this->assertBalances(['Merchandise Inventory' => 24, 'Goods Received Not Invoiced' => 24, 'VAT on Purchases' => 0]);
        $receive('2')->assertStatus(422)->assertJsonPath('code', 'too_many');
        $receive('0.5')->assertStatus(422);
        $this->send('POST', "purchase-orders/$id/status", ['action' => 'cancel'])->assertStatus(422);

        // Half is sold before the invoice arrives, which is 4.80 higher than ordered.
        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $this->product, 'quantity' => '24', 'type' => 'count'])->assertCreated();
        $grnLine = $this->send('GET', "goods-receipts/$receipt")->assertJsonPath('lines.0.unit_price', '12.000')->json('lines.0.id');
        $invoice = fn () => $this->send('POST', 'purchases', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'goods_receipt_id' => $receipt, 'vendor_invoice_number' => 'X'.Str::random(5), 'invoice_date' => '2026-12-03',
            'with_tax' => true, 'prices_include_tax' => false, 'expected_total' => '33.12', 'lines' => [['goods_receipt_line_id' => $grnLine, 'unit_price' => '14.40']]]);
        $invoice()->assertCreated()->assertJsonPath('total', '33.120');
        $this->assertSame(24.0, $this->quantity()); // not received a second time
        $this->assertBalances(['Goods Received Not Invoiced' => 0, 'Merchandise Inventory' => 14.4, 'Cost of Goods Sold' => 2.4, 'Stock Losses and Adjustments' => 12, 'Accounts Payable' => 33.12, 'VAT on Purchases' => 4.32]);
        $invoice()->assertStatus(422)->assertJsonPath('code', 'invalid_receipt');
        $this->send('POST', "goods-receipts/$receipt/cancel")->assertStatus(422);

        // The last carton was received by mistake; then the order is closed short.
        $second = $receive('1')->assertCreated()->json('id');
        $this->send('GET', "purchase-orders?company_id=$this->company&receivable=1")->assertOk()->assertJsonCount(0, 'data');
        $this->send('POST', "goods-receipts/$second/cancel")->assertOk();
        $this->assertSame(24.0, $this->quantity());
        $this->assertBalances(['Goods Received Not Invoiced' => 0]);
        $this->send('POST', "purchase-orders/$id/status", ['action' => 'close'])->assertOk()->assertJsonPath('status', 'closed')->assertJsonPath('can.receive', false);
        $receive('1')->assertStatus(422);
    }

    public function test_a_lower_invoice_never_makes_stock_negative(): void
    {
        $order = $this->order([[$this->piece, '10', '10.00']], '115');
        $id = $order->json('id');
        $this->send('POST', "purchase-orders/$id/status", ['action' => 'approve']);
        $receipt = $this->send('POST', "purchase-orders/$id/receipts", ['uuid' => (string) Str::uuid(), 'lines' => [['purchase_order_line_id' => $order->json('lines.0.id'), 'quantity' => '10']]])->json('id');
        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $this->product, 'quantity' => '0', 'type' => 'count'])->assertCreated();
        $line = $this->send('GET', "goods-receipts/$receipt")->json('lines.0.id');
        $this->send('POST', 'purchases', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'goods_receipt_id' => $receipt, 'vendor_invoice_number' => 'L1', 'invoice_date' => '2026-12-03',
            'with_tax' => true, 'prices_include_tax' => false, 'expected_total' => '11.50', 'lines' => [['goods_receipt_line_id' => $line, 'unit_price' => '1']]])->assertCreated();
        $this->assertBalances(['Merchandise Inventory' => 0, 'Cost of Goods Sold' => -90, 'Goods Received Not Invoiced' => 0]);
    }

    public function test_returns_reduce_the_debt_and_a_paid_vendor_gives_money_back(): void
    {
        $this->buy([[$this->piece, '10', '1.00']], '11.50')->assertCreated();
        $p = $this->buy([[$this->piece, '10', '2.00']], '23.00', ['payment' => ['method' => 'bank', 'amount' => '23.00'], 'rounding' => '0'])->assertCreated();
        [$id, $line] = [$p->json('id'), $p->json('lines.0.id')];
        $this->sendBack($id, $line, '11')->assertStatus(422)->assertJsonPath('code', 'too_many');
        $this->sendBack($id, $line, '4')->assertCreated()->assertJsonPath('total', '9.200');
        $this->assertSame(16.0, $this->quantity());
        // Average cost is 1.50, so 6.00 leaves stock; the vendor credits 8.00 and the VAT.
        $this->assertBalances(['Merchandise Inventory' => 24, 'Stock Losses and Adjustments' => -2, 'VAT on Purchases' => 3.3, 'Accounts Payable' => 2.3]);
        $this->send('GET', "purchases/$id")->assertJsonPath('due', '-9.200');
        $this->send('GET', "purchases?company_id=$this->company&returnable=1")->assertOk()->assertJsonCount(2, 'data');
        $all = $this->send('GET', "purchases?company_id=$this->company")->json('total');
        $totals = "purchases/totals?company_id=$this->company";
        $this->send('GET', $totals)->assertOk()->assertJsonPath('count', $all);
        $this->assertSame($all, $this->send('GET', "$totals&status=open")->json('count') + $this->send('GET', "$totals&status=paid")->json('count'));
        $this->send('GET', "$totals&period=month")->assertJsonPath('count', $all);
        $this->assertSame($this->send('GET', "purchases?company_id=$this->company&status=open")->json('total'), $this->send('GET', "$totals&status=open")->json('count'));
        $this->pay($id, '9.30', refund: true)->assertStatus(422);
        $this->pay($id, '1.00')->assertStatus(422);
        $this->pay($id, '9.20', refund: true)->assertCreated()->assertJsonPath('due', '0.000');
        $this->assertBalances(['Bank Account' => -13.8, 'Accounts Payable' => 11.5]);

        $this->sendBack($id, $line, '6')->assertCreated();
        $this->send('GET', "purchases?company_id=$this->company&returnable=1")->assertOk()->assertJsonCount(1, 'data');
        $p = $this->buy([[$this->piece, '10', '2.00']], '23.00')->assertCreated();
        [$id, $line] = [$p->json('id'), $p->json('lines.0.id')];

        // Goods that were already sold cannot go back.
        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $this->product, 'quantity' => '1', 'type' => 'count'])->assertCreated();
        $this->sendBack($id, $line, '2')->assertStatus(422)->assertJsonPath('code', 'out_of_stock');
    }

    public function test_extra_charges_become_part_of_the_cost(): void
    {
        $vat = $this->ids('tax-groups')['VAT 15%'];
        $this->send('PUT', "vendors/$this->vendor", ['name' => 'Pepsi', 'vat_number' => '310000000000003', 'credit_days' => 30])->assertOk();
        // 24 pieces at 1 and 3 cartons at 24: freight 10 + VAT, customs 6 without VAT
        $charges = [['name' => 'Freight', 'amount' => '10', 'tax_group_id' => $vat], ['name' => 'Customs', 'amount' => '6']];
        $this->buy([[$this->piece, '24', '1'], [$this->carton, '3', '24']], '110.40', ['charges' => $charges])->assertStatus(409);
        $p = $this->buy([[$this->piece, '24', '1'], [$this->carton, '3', '24']], '127.90', ['charges' => $charges])->assertCreated()
            ->assertJsonPath('net', '112.000')->assertJsonPath('tax', '15.900')->assertJsonPath('total', '127.900')->assertJsonPath('due_date', '2026-12-31')->assertJsonPath('charges.0.total', '11.500')->assertJsonCount(2, 'charges');
        $this->assertBalances(['Merchandise Inventory' => 112, 'VAT on Purchases' => 15.9, 'Accounts Payable' => 127.9]);
        $this->t->run(function () {
            $this->assertSame(['28.000', '84.000'], DB::table('purchase_lines')->orderBy('id')->pluck('cost')->all());
            $this->assertSame('1.0000', DB::table('products')->where('name', 'Water')->value('cost_price')); // the vendor's own price
        });
        $report = $this->send('GET', "reports/vat?company_id=$this->company&from=2026-01-01&to=2026-12-31")->assertOk()->json('totals');
        $this->assertSame('15.900', $report['input']);

        // Goods sent back are credited at the vendor's price; the freight is lost
        $this->sendBack($p->json('id'), $p->json('lines.0.id'), '24')->assertCreated()->assertJsonPath('total', '27.600');
        $this->assertBalances(['Accounts Payable' => 100.3, 'Merchandise Inventory' => 84, 'Stock Losses and Adjustments' => 4]);
        // Without VAT on the invoice a charge has none either
        $this->buy([[$this->piece, '1', '1']], '11', ['with_tax' => false, 'charges' => [$charges[0]]])->assertCreated()->assertJsonPath('tax', '0.000');
    }

    public function test_a_debit_note_makes_the_goods_cheaper(): void
    {
        $p = $this->buy([[$this->piece, '100', '1']], '115')->assertCreated()->json();
        [$id, $line] = [$p['id'], $p['lines'][0]['id']];
        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $this->product, 'quantity' => '60', 'type' => 'damage'])->assertCreated();
        $note = fn (string $amount, ?string $token = null) => $this->send('POST', "purchases/$id/debit-notes", ['uuid' => (string) Str::uuid(), 'reason' => 'Wrong price', 'lines' => [['purchase_line_id' => $line, 'amount' => $amount]]], $token);
        $note('115.01')->assertStatus(422);
        $note('1', $this->staff('books', 'Accountant'))->assertForbidden();
        // 10 off before VAT: 60 of the 100 pieces are still here, so stock takes 6 and the cost of goods 4
        $made = $note('11.50')->assertCreated()->json('id');
        $this->assertBalances(['Accounts Payable' => 103.5, 'VAT on Purchases' => 13.5, 'Merchandise Inventory' => 54, 'Cost of Goods Sold' => -4]);
        $this->send('GET', "purchase-returns/$made")->assertOk()->assertJsonPath('kind', 'note')->assertJsonPath('net', '10.000')->assertJsonPath('lines.0.name', 'Water');
        $this->send('GET', "purchase-returns?company_id=$this->company&kind=return")->assertJsonCount(0, 'data');
        $this->send('GET', "purchases/$id")->assertJsonPath('due', '103.500')->assertJsonPath('lines.0.credited', '11.500');
        // Sending half back is credited at the new price
        $this->sendBack($id, $line, '50')->assertCreated()->assertJsonPath('total', '51.750');
        $this->assertBalances(['Accounts Payable' => 51.75, 'Merchandise Inventory' => 9]);
    }

    public function test_vat_is_only_claimed_back_when_allowed(): void
    {
        $plain = $this->vendor('Corner shop');
        $this->buy([[$this->piece, '10', '1']], '11.50', ['vendor_id' => $plain])->assertStatus(422)->assertJsonPath('code', 'vendor_vat_missing');
        $this->buy([[$this->piece, '10', '1']], '10.00', ['vendor_id' => $plain, 'with_tax' => false])->assertCreated();
        $this->assertBalances(['VAT on Purchases' => 0, 'Merchandise Inventory' => 10]);

        // A shop that is not registered pays the VAT itself, so it is part of the cost.
        $this->vatNumber(null);
        $p = $this->buy([[$this->piece, '10', '1']], '11.50')->assertCreated();
        $this->assertBalances(['VAT on Purchases' => 0, 'Merchandise Inventory' => 21.5, 'Accounts Payable' => 21.5]);
        $this->sendBack($p->json('id'), $p->json('lines.0.id'), '10')->assertCreated();
        $this->assertBalances(['VAT on Purchases' => 0, 'Accounts Payable' => 10]);
    }

    public function test_goods_move_between_branches_and_missing_ones_become_a_loss(): void
    {
        $second = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'B2', 'name' => 'Second'])->assertCreated()->json('id');
        $this->buy([[$this->piece, '48', '1']], '55.20')->assertCreated();
        $here = $this->staff('mainstock', 'Inventory Manager');
        $there = $this->staff('secondstock', 'Inventory Manager', $second);
        $body = ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'to_branch_id' => $second, 'lines' => [['product_unit_id' => $this->carton, 'quantity' => '1'], ['product_unit_id' => $this->piece, 'quantity' => '10']]];
        $this->send('POST', 'stock-transfers', $body, $there)->assertForbidden(); // cannot take from another branch
        $this->send('POST', 'stock-transfers', [...$body, 'to_branch_id' => $this->branch], $here)->assertStatus(422);
        $t = $this->send('POST', 'stock-transfers', $body, $here)->assertCreated()->assertJsonPath('can_receive', false)->assertJsonPath('can_cancel', true);
        $this->send('POST', 'stock-transfers', $body, $here)->assertCreated()->assertJsonPath('id', $t->json('id'));
        $id = $t->json('id');
        $this->assertSame([14.0, 0.0], [$this->quantity(), $this->quantity($second)]);
        $this->assertBalances(['Goods in Transit' => 34, 'Merchandise Inventory' => 14]);

        $arrived = fn (string $carton, string $piece) => ['lines' => [['id' => $t->json('lines.0.id'), 'quantity' => $carton], ['id' => $t->json('lines.1.id'), 'quantity' => $piece]]];
        $this->send('POST', "stock-transfers/$id/receive", $arrived('1', '10'), $here)->assertForbidden();
        $this->send('POST', "stock-transfers/$id/receive", $arrived('2', '10'), $there)->assertStatus(422);
        $this->send('POST', "stock-transfers/$id/receive", $arrived('1', '7'), $there)->assertOk()->assertJsonPath('status', 'received');
        $this->send('POST', "stock-transfers/$id/receive", $arrived('1', '7'), $there)->assertStatus(422);
        $this->send('POST', "stock-transfers/$id/cancel", [], $here)->assertStatus(422);
        $this->assertSame([14.0, 31.0], [$this->quantity(), $this->quantity($second)]);
        $this->assertBalances(['Goods in Transit' => 0, 'Merchandise Inventory' => 45, 'Stock Losses and Adjustments' => 3]);

        $back = $this->send('POST', 'stock-transfers', [...$body, 'uuid' => (string) Str::uuid(), 'lines' => [['product_unit_id' => $this->piece, 'quantity' => '14']]], $here)->assertCreated()->json('id');
        $this->send('POST', "stock-transfers/$back/cancel", [], $there)->assertForbidden();
        $this->send('POST', "stock-transfers/$back/cancel", [], $here)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(14.0, $this->quantity());
        $this->assertBalances(['Goods in Transit' => 0]);

        // Each branch sees the transfer; the owner sees both branches added together.
        $this->send('GET', "stock-transfers?company_id=$this->company", [], $there)->assertOk()->assertJsonCount(2, 'data');
        $this->send('GET', "stock?company_id=$this->company")->assertJsonPath('data.0.quantity', 45);
        $this->send('GET', "stock?company_id=$this->company", [], $there)->assertJsonPath('data.0.quantity', 31);
        $this->send('GET', "stock/$this->product/movements?branch_id=$this->branch", [], $there)->assertForbidden();
        $this->send('GET', "stock/$this->product/movements?branch_id=$this->branch", [], $here)->assertOk()
            ->assertJsonPath('data.0.type', 'transfer_cancelled')->assertJsonPath('data.0.balance', 14)->assertJsonPath('data.0.number', 'MAIN-TRF-000002')
            ->assertJsonPath('data.0.created_at', fn (string $time) => str_ends_with($time, 'Z'));
    }

    public function test_counts_and_damage_for_many_products(): void
    {
        $adjust = fn (string $type, string $quantity, ?string $cost = null) => $this->send('POST', 'stock-adjustments', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'type' => $type,
            'lines' => [['product_id' => $this->product, 'quantity' => $quantity, 'unit_cost' => $cost]]]);
        $adjust('opening', '100', '0.50')->assertCreated()->assertJsonPath('number', 'MAIN-ADJ-000001');
        $adjust('damage', '10')->assertCreated()->assertJsonPath('value', '-5.000');
        $adjust('damage', '91')->assertStatus(422)->assertJsonPath('code', 'out_of_stock');
        $adjust('count', '90')->assertStatus(422)->assertJsonPath('code', 'no_change');
        $adjust('count', '92')->assertCreated()->assertJsonPath('value', '1.000');
        $this->assertSame(92.0, $this->quantity());
        $this->assertBalances(['Opening Balances' => 50, 'Merchandise Inventory' => 46, 'Stock Losses and Adjustments' => 4]);
        $this->send('GET', "stock-adjustments?company_id=$this->company")->assertJsonCount(3, 'data');
    }

    public function test_staff_ask_somebody_approves_and_the_buyer_orders_in_parts(): void
    {
        [$manager, $buyer] = [$this->staff('manager', 'Branch Manager'), $this->staff('buyer', 'Inventory Manager')];
        $ask = fn (array $lines, ?string $token = null) => $this->send('POST', 'purchase-requests', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'note' => 'For the weekend',
            'lines' => array_map(fn ($l) => ['product_unit_id' => $l[0], 'quantity' => $l[1]], $lines)], $token);
        $decide = fn (int $id, string $action, ?string $token = null, ?string $reason = null) => $this->send('POST', "purchase-requests/$id/decide", ['action' => $action, 'reason' => $reason], $token);
        $waiting = fn (?string $token = null) => count($this->send('GET', "purchase-requests?company_id=$this->company&waiting=1", [], $token)->assertOk()->json('data'));
        $status = fn (int $id) => $this->send('GET', "purchase-requests/$id")->json('status');

        $ask([[$this->piece, '5'], [$this->carton, '1']], $manager)->assertStatus(422)->assertJsonPath('code', 'duplicate_product');
        $id = $ask([[$this->carton, '2']], $manager)->assertCreated()->assertJsonPath('number', 'MAIN-PR-000001')->json('id');
        $this->assertSame([1, 0, 0], [$waiting(), $waiting($manager), $waiting($buyer)]);
        $this->order([[$this->carton, '2', '12']], '27.60', ['purchase_request_id' => $id], $buyer)->assertStatus(422)->assertJsonPath('code', 'invalid_status');

        // Only who may approve orders approves requests
        $decide($id, 'approve', $manager)->assertForbidden();
        $decide($id, 'approve', $buyer)->assertForbidden();
        $decide($id, 'approve')->assertOk()->assertJsonPath('status', 'approved');
        $this->assertSame([0, 1], [$waiting($manager), $waiting($buyer)]);
        $this->send('GET', "purchase-requests/$id/form", [], $manager)->assertForbidden();
        $this->send('GET', "purchase-requests/$id/form", [], $buyer)->assertOk()->assertJsonPath('lines.0.quantity', '2.000')->assertJsonPath('lines.0.unit', $this->carton);

        // 30 of 48 pieces are ordered in another unit. One more carton covers the rest.
        $this->order([[$this->piece, '30', '0.50']], '17.25', ['purchase_request_id' => $id], $buyer)->assertCreated()->assertJsonPath('request_number', 'MAIN-PR-000001');
        $this->send('GET', "purchase-requests/$id", [], $manager)->assertOk()->assertJsonPath('status', 'partly')->assertJsonPath('lines.0.ordered', '1.250')->assertJsonPath('orders', [])
            ->assertJsonPath('can', ['approve' => false, 'reject' => false, 'cancel' => false, 'close' => false, 'order' => false]);
        $this->send('GET', "purchase-requests/$id/form", [], $buyer)->assertJsonPath('lines.0.quantity', '1');
        $second = $this->order([[$this->carton, '1', '12']], '13.80', ['purchase_request_id' => $id], $buyer)->assertCreated()->json('id');
        $this->assertSame('done', $status($id));
        $this->order([[$this->carton, '1', '12']], '13.80', ['purchase_request_id' => $id], $buyer)->assertStatus(422);

        // A cancelled order opens the request again, and the rest can be given up
        $this->send('POST', "purchase-orders/$second/status", ['action' => 'cancel'], $buyer)->assertOk();
        $this->assertSame('partly', $status($id));
        $this->send('GET', "purchase-requests/$id", [], $buyer)->assertJsonCount(2, 'orders');
        $decide($id, 'cancel', $manager)->assertStatus(422);
        $decide($id, 'close', $buyer)->assertOk()->assertJsonPath('status', 'closed');

        $other = $ask([[$this->piece, '3']], $manager)->json('id');
        $decide($other, 'reject')->assertStatus(422); // why?
        $decide($other, 'reject', null, 'Enough in stock')->assertOk();
        $this->send('GET', "purchase-requests/$other", [], $manager)->assertJsonPath('answer', 'Enough in stock')->assertJsonPath('status', 'rejected');
        $third = $ask([[$this->piece, '3']], $manager)->json('id');
        $decide($third, 'cancel', $manager)->assertOk();
        $this->send('GET', "purchase-requests?company_id=$this->company&status=cancelled")->assertJsonCount(1, 'data');

        // Another branch and a cashier have nothing to do with it. Who may only ask does not see the cost.
        $far = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'B2', 'name' => 'Second'])->assertCreated()->json('id');
        $stranger = $this->staff('stranger', 'Branch Manager', $far);
        $this->send('GET', "purchase-requests/$id", [], $stranger)->assertForbidden();
        $this->send('GET', "purchase-requests?company_id=$this->company", [], $stranger)->assertJsonCount(0, 'data');
        $this->send('GET', "purchase-requests?company_id=$this->company", [], $this->staff('till', 'Cashier'))->assertForbidden();
        $this->t->run(fn () => DB::table('role_permissions')->insert(['role_id' => Role::where('name', 'Cashier')->first()->id, 'permission' => 'purchases.request']));
        $asker = $this->staff('asker', 'Cashier');
        $this->assertArrayNotHasKey('cost_price', $this->send('GET', "stock/products?branch_id=$this->branch&search=Water", [], $asker)->assertOk()->json('data.0'));
        $ask([[$this->piece, '3']], $asker)->assertCreated();
        $this->assertArrayHasKey('cost_price', $this->send('GET', "stock/products?branch_id=$this->branch&search=Water", [], $buyer)->json('data.0'));
    }

    public function test_each_role_can_do_only_its_part(): void
    {
        $cashier = $this->staff('till', 'Cashier');
        $keeper = $this->staff('keeper', 'Inventory Manager');
        $accountant = $this->staff('books', 'Accountant');
        foreach (['purchases', 'purchase-orders', 'goods-receipts', 'purchase-returns', 'stock-transfers', 'stock-adjustments'] as $path) {
            $this->send('GET', "$path?company_id=$this->company", [], $cashier)->assertForbidden();
            $this->send('GET', "$path?company_id=$this->company")->assertOk();
        }
        $this->send('GET', "stock/products?branch_id=$this->branch", [], $cashier)->assertForbidden();
        $order = $this->order([[$this->piece, '1', '1']], '1.15', [], $keeper)->assertCreated()->assertJsonPath('can.approve', false)->json('id');
        $this->send('POST', "purchase-orders/$order/status", ['action' => 'approve'], $keeper)->assertForbidden();
        $this->buy([[$this->piece, '1', '1']], '1.15', ['payment' => ['method' => 'cash', 'amount' => '1']], $keeper)->assertForbidden();
        $id = $this->buy([[$this->piece, '1', '1']], '1.15', [], $keeper)->assertCreated()->json('id');
        $this->pay($id, '1.15', token: $keeper)->assertForbidden();
        $this->pay($id, '1.15', token: $accountant)->assertCreated();
        $this->buy([[$this->piece, '1', '1']], '1.15', [], $accountant)->assertForbidden();
        $this->send('GET', "purchase-vendors?company_id=$this->company", [], $keeper)->assertOk()->assertJsonCount(1, 'data');

        // Another business never sees any of it, and finished records cannot be changed.
        $this->tenant('beta');
        $this->api('beta', 'GET', "purchases/$id", [], $this->ownerToken('beta'))->assertForbidden();
        $this->t->run(function () {
            $this->expectException(QueryException::class);
            DB::table('purchases')->update(['total' => 0]);
        });
    }

    public function test_reports_of_transfers_awaited_orders_months_and_money(): void
    {
        $today = $this->t->run(fn () => Company::first()->today());
        $url = fn (string $path) => "reports/$path&company_id=$this->company";
        $period = 'from=2026-01-01&to='.max($today, '2026-12-31');
        $second = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'B2', 'name' => 'Second'])->assertCreated()->json('id');
        $purchase = $this->buy([[$this->piece, '48', '1']], '55.20', ['invoice_date' => '2026-11-15'])->assertCreated()->json('id');

        // Transfers: three pieces got lost on the way, and one transfer was cancelled.
        $move = fn (string $quantity) => $this->send('POST', 'stock-transfers', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'to_branch_id' => $second, 'lines' => [['product_unit_id' => $this->piece, 'quantity' => $quantity]]])->assertCreated();
        $sent = $move('10');
        $this->send('POST', "stock-transfers/{$sent->json('id')}/receive", ['lines' => [['id' => $sent->json('lines.0.id'), 'quantity' => '7']]])->assertOk();
        $this->send('POST', "stock-transfers/{$move('5')->json('id')}/cancel")->assertOk();
        $move('4');
        $this->send('GET', $url("transfers?$period"))->assertOk()->assertJsonCount(2, 'rows')->assertJsonPath('totals.value', '14.000')
            ->assertJsonPath('rows.0.status', 'sent')->assertJsonPath('rows.0.missing', null)->assertJsonPath('rows.1.received', '7.000')->assertJsonPath('rows.1.missing', '3.000');
        $this->send('GET', $url("transfers?$period&status=cancelled"))->assertJsonCount(1, 'rows')->assertJsonPath('totals.value', '5.000');
        $this->send('GET', $url("transfers?$period&branch_id=$second"))->assertJsonCount(2, 'rows');
        $this->send('GET', $url('transfers?from=2026-01-01&to=2026-01-31'))->assertJsonCount(0, 'rows')->assertJsonPath('totals.value', '0');

        // Orders: only what an approved order still misses.
        $order = $this->order([[$this->carton, '3', '12.00']], '41.40', ['expected_date' => '2026-12-05'])->assertCreated();
        $id = $order->json('id');
        $this->send('GET', $url('awaited?'))->assertOk()->assertJsonCount(0, 'rows');
        $this->send('POST', "purchase-orders/$id/status", ['action' => 'approve'])->assertOk();
        $receive = fn (string $q) => $this->send('POST', "purchase-orders/$id/receipts", ['uuid' => (string) Str::uuid(), 'lines' => [['purchase_order_line_id' => $order->json('lines.0.id'), 'quantity' => $q]]])->assertCreated()->json('id');
        $receive('1');
        $late = max(0, (int) Carbon::parse('2026-12-05')->diffInDays(Carbon::parse($today), false));
        $this->send('GET', $url('awaited?'))->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.missing', '2.000')->assertJsonPath('rows.0.days_late', $late ?: null)->assertJsonPath('totals.value', '24.000');
        $this->send('GET', $url("awaited?branch_id=$second"))->assertJsonCount(0, 'rows');
        $rest = $receive('2');
        $this->send('GET', $url('awaited?'))->assertJsonCount(0, 'rows');
        $this->send('POST', "goods-receipts/$rest/cancel")->assertOk();
        $this->send('GET', $url('awaited?'))->assertJsonCount(1, 'rows');

        // Months: the same totals as the reports of sales and purchases.
        $shift = $this->send('POST', 'pos/shift', ['branch_id' => $this->branch, 'opening_cash' => '0'])->assertCreated()->json('id');
        $this->send('POST', 'sales', ['uuid' => (string) Str::uuid(), 'shift_id' => $shift, 'expected_total' => '11.50', 'payments' => [['method' => 'cash', 'amount' => '11.50']], 'lines' => [['product_unit_id' => $this->piece, 'quantity' => '10', 'discount' => '0']]])->assertCreated();
        $months = $this->send('GET', $url("months?$period"))->assertOk()->json();
        $this->assertSame(['2026-11', substr($today, 0, 7)], array_column($months['rows'], 'month'));
        $this->assertEquals([48.0, 10.0, -38.0], [(float) $months['rows'][0]['purchases'], (float) $months['rows'][1]['sales'], (float) $months['totals']['difference']]);
        foreach (['sales' => 'sales', 'purchases' => 'purchases'] as $column => $path) {
            $this->assertEquals((float) $this->send('GET', $url("$path?$period&by=day"))->json('totals.net'), (float) $months['totals'][$column]);
        }

        // Money: what is left is the balance in the books. Moving money to the bank is not income.
        $this->pay($purchase, '20')->assertCreated();
        $accounts = $this->ids('accounts');
        $this->send('POST', 'journal', ['uuid' => (string) Str::uuid(), 'company_id' => $this->company, 'branch_id' => $this->branch, 'entry_date' => $today, 'description' => 'To the bank', 'lines' => [
            ['account_id' => $accounts['Bank'] ?? $accounts['Bank Account'], 'debit' => '5'], ['account_id' => $accounts['Cash on Hand'], 'credit' => '5']]])->assertCreated();
        $money = $this->send('GET', $url("money?$period&by=account"))->assertOk()->json();
        $balances = array_column($this->send('GET', "accounts?company_id=$this->company&all=1")->json('data'), 'balance', 'name');
        foreach ($money['rows'] as $row) {
            $this->assertEquals((float) $balances[$row['name']], (float) $row['closing'], $row['name']);
        }
        $this->assertEquals([16.5, 25.0, -8.5], [(float) $money['totals']['came'], (float) $money['totals']['went'], (float) $money['totals']['closing']]);
        $reasons = $this->send('GET', $url("money?$period&by=reason"))->assertOk()->json();
        $this->assertSame(['purchase_payment', 'sale'], array_column($reasons['rows'], 'reason'));
        $this->assertEquals([11.5, 20.0, -8.5], array_map('floatval', array_values($reasons['totals'])));

        $manager = $this->staff('bm', 'Branch Manager');
        $clerk = $this->staff('stock', 'Inventory Manager');
        foreach (["transfers?$period", 'awaited?', "months?$period", "money?$period&by=account"] as $path) {
            $this->send('GET', $url($path), [], $manager)->assertForbidden();
            $this->send('GET', $url("$path&branch_id=$second"), [], $manager)->assertForbidden();
            $this->send('GET', $url("$path&branch_id=$this->branch"), [], $manager)->assertOk();
            $this->send('GET', $url("$path&branch_id=$this->branch"), [], $clerk)->assertForbidden();
        }
    }

    public function test_wrong_input_is_refused(): void
    {
        $this->buy([[$this->piece, '1', '1']], '1.16')->assertStatus(409);
        $this->buy([[$this->piece, '1', '1', '2']], '0')->assertStatus(422);
        $this->buy([[$this->piece, '1.5', '1']], '1.73')->assertStatus(422)->assertJsonPath('code', 'invalid_quantity');
        $this->buy([[$this->piece, '1', '1']], '1.15', ['invoice_date' => '2099-01-01'])->assertStatus(422);
        $this->buy([[$this->piece, '1', '1']], '1.15', ['payment' => ['method' => 'cash', 'amount' => '2']])->assertStatus(422);
        $this->buy([[$this->piece, '1', '1']], '1.15', ['rounding' => '1.5'])->assertStatus(422);
        $this->assertBalances(['Merchandise Inventory' => 0]);
        // Free goods are allowed: stock goes up, its value does not.
        $this->buy([[$this->piece, '1', '0']], '0')->assertCreated();
        $this->assertSame(1.0, $this->quantity());
        $this->assertBalances(['Merchandise Inventory' => 0]);
    }
}
