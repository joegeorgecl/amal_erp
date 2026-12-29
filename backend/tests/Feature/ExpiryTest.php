<?php

namespace Tests\Feature;

use App\Models\Central\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Batches and expiry dates: what is sold first, what may not be sold, and that goods come back to the batch they left. */
class ExpiryTest extends TestCase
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
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
        $this->vendor = $this->send('POST', 'vendors', ['company_id' => $this->company, 'name' => 'Dairy'])->assertCreated()->json('id');
        $p = $this->send('POST', 'products', $this->milk())->assertCreated()->assertJsonPath('tracks_expiry', true)->json();
        [$this->product, $this->piece, $this->carton] = [$p['id'], $p['units'][0]['id'], $p['units'][1]['id']];
    }

    private function milk(array $more = []): array
    {
        $ids = fn (string $path) => array_column($this->send('GET', "$path?company_id=$this->company&all=1")->json('data'), 'id', 'name');
        $units = $ids('units');

        return ['company_id' => $this->company, 'name' => 'Milk', 'type' => 'stock', 'category_id' => $ids('categories')['General'], 'tax_group_id' => $ids('tax-groups')['VAT 15%'], 'price_includes_tax' => true,
            'cost_price' => '1', 'tracks_expiry' => true, 'units' => [
                ['unit_id' => $units['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '2'], ['unit_id' => $units['Carton'], 'is_base' => false, 'factor' => 12, 'selling_price' => '20'],
            ], ...$more];
    }

    private function send(string $method, string $path, array $data = []): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $this->owner);
    }

    private static function day(int $days): string
    {
        return now('Asia/Riyadh')->addDays($days)->toDateString();
    }

    /** @param  list<array>  $batches  day, number, quantity */
    private function batches(array $batches): array
    {
        return array_map(fn ($b) => ['expiry_date' => self::day($b[0]), 'number' => $b[1] ?? null, 'quantity' => $b[2] ?? null], $batches);
    }

    private function document(int $unit, string $quantity, array $more = []): array
    {
        return ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'vendor_id' => $this->vendor, 'with_tax' => false, 'prices_include_tax' => false, 'expected_total' => $quantity,
            'lines' => [['product_unit_id' => $unit, 'quantity' => $quantity, 'unit_price' => '1', 'discount' => '0', ...$more]]];
    }

    private function buy(string $quantity, array $batches, ?int $unit = null): TestResponse
    {
        return $this->send('POST', 'purchases', [...$this->document($unit ?? $this->piece, $quantity, ['batches' => $this->batches($batches)]), 'vendor_invoice_number' => Str::random(8), 'invoice_date' => self::day(0)]);
    }

    private function sell(string $quantity): TestResponse
    {
        static $shifts = [];
        $shift = $shifts[$this->owner] ??= $this->send('POST', 'pos/shift', ['branch_id' => $this->branch, 'opening_cash' => '0'])->assertCreated()->json('id');
        $total = bcmul($quantity, '2', 2);

        return $this->send('POST', 'sales', ['uuid' => (string) Str::uuid(), 'shift_id' => $shift, 'expected_total' => $total, 'payments' => [['method' => 'cash', 'amount' => $total]],
            'lines' => [['product_unit_id' => $this->piece, 'quantity' => $quantity, 'discount' => '0']]]);
    }

    /** Opening stock, which may be expired already. */
    private function opening(string $quantity, array $batches, string $type = 'opening'): TestResponse
    {
        return $this->send('POST', 'stock-adjustments', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'type' => $type,
            'lines' => [['product_id' => $this->product, 'quantity' => $quantity, 'unit_cost' => '1', 'batches' => $this->batches($batches)]]]);
    }

    /** Asserts what is held, as quantity by days until expiry; '' is stock without a date. */
    private function assertHeld(array $expected, ?int $branch = null): void
    {
        $rows = [];
        foreach (['dated', 'undated'] as $show) {
            foreach ($this->send('GET', 'stock/expiry?show='.$show.'&branch_id='.($branch ?? $this->branch))->assertOk()->json('data') as $r) {
                $rows[$r['days'] ?? ''] = $r['quantity'];
            }
        }
        $this->assertEquals($expected, $rows);
        $this->t->run(fn () => $this->assertSame(0, DB::table('batch_balances as b')->whereRaw('(SELECT sum(quantity) FROM batch_balances x WHERE x.product_id = b.product_id AND x.branch_id = b.branch_id) > (SELECT quantity FROM stock_balances s WHERE s.product_id = b.product_id AND s.branch_id = b.branch_id)')->count()));
    }

    public function test_the_first_to_expire_is_sold_first_and_comes_back_to_its_batch(): void
    {
        $this->buy('10', [])->assertStatus(422)->assertJsonPath('code', 'expiry_required');
        $this->buy('10', [[-1]])->assertStatus(422)->assertJsonPath('code', 'already_expired');
        $this->buy('10', [[60, 'B', '4'], [20, 'A', '5']])->assertStatus(422)->assertJsonPath('code', 'batch_quantity');
        $this->buy('10', [[60, 'B', '4'], [20, 'A']])->assertStatus(422)->assertJsonPath('code', 'batch_quantity');
        $this->buy('10', [[60, 'B', '4'], [20, 'A', '6']])->assertCreated()->assertJsonPath('lines.0.batches.0.number', 'A')->assertJsonPath('lines.0.batches.1.quantity', 4);
        $this->buy('1', [[90]], $this->carton)->assertCreated();
        $this->assertHeld([20 => 6, 60 => 4, 90 => 12]);

        $sale = $this->sell('8')->assertCreated()->json();
        $this->assertHeld([60 => 2, 90 => 12]);
        $line = $this->t->run(fn () => DB::table('sale_lines')->where('sale_id', $sale['id'])->value('id'));
        $back = fn (string $q, bool $restock = true) => $this->send('POST', "sales/{$sale['id']}/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Changed', 'method' => 'cash', 'lines' => [['sale_line_id' => $line, 'quantity' => $q, 'restock' => $restock]]])->assertCreated();
        $back('5');
        $this->assertHeld([20 => 5, 60 => 2, 90 => 12]);
        $back('3');
        $this->assertHeld([20 => 6, 60 => 4, 90 => 12]);
        $this->send('GET', "stock/$this->product/movements?branch_id=$this->branch")->assertJsonPath('data.2.type', 'sale')->assertJsonPath('data.2.batches.0.quantity', 6)->assertJsonPath('data.2.batches.1.quantity', 2);
    }

    public function test_expired_goods_cannot_be_sold_and_are_taken_out(): void
    {
        $this->opening('10', [[-2, 'OLD', '3'], [0, 'TODAY', '2'], [10, 'NEW', '5']])->assertCreated();
        $s = $this->send('GET', "stock/expiry?branch_id=$this->branch&show=expired")->assertJsonCount(1, 'data')->json();
        $this->assertEquals([1, 3, 2, 7, 0], [$s['summary']['expired']['count'], $s['summary']['expired']['value'], $s['summary']['soon']['count'], $s['summary']['soon']['value'], $s['summary']['undated']['count']]);
        $this->assertCount(1, $this->send('GET', "stock/expiry?company_id=$this->company&show=soon&days=5")->json('data'));

        $this->sell('8')->assertStatus(422)->assertJsonPath('code', 'expired_stock');
        $this->sell('7')->assertCreated();
        $this->assertHeld([-2 => 3]);
        $this->assertEquals(0, collect($this->send('GET', 'pos/catalog')->assertOk()->json('products'))->firstWhere('name', 'Milk')['stock']);

        // Only as much as that batch has, then all of it.
        $batch = $s['data'][0]['batch_id'];
        $damage = fn (string $q) => $this->send('POST', 'stock-adjustments', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'type' => 'damage', 'lines' => [['product_id' => $this->product, 'quantity' => $q, 'batch_id' => $batch]]]);
        $this->buy('5', [[30]])->assertCreated();
        $damage('4')->assertStatus(422);
        $damage('3')->assertCreated();
        $this->assertHeld([30 => 5]);
        // Without a batch, a lower count takes from what is there.
        $this->opening('4', [], 'count')->assertCreated();
        $this->assertHeld([30 => 4]);
    }

    public function test_transfers_deliveries_and_receipts_keep_their_batches(): void
    {
        $there = $this->send('POST', 'branches', ['company_id' => $this->company, 'name' => 'Second', 'code' => 'B2'])->assertCreated()->json('id');
        $this->opening('10', [[5, 'A', '4'], [50, 'B', '6']])->assertCreated();
        $send = fn (string $q) => $this->send('POST', 'stock-transfers', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'to_branch_id' => $there, 'lines' => [['product_unit_id' => $this->piece, 'quantity' => $q]]])->assertCreated()->json();
        $t = $send('6');
        $this->assertHeld([50 => 4]);
        $this->send('POST', "stock-transfers/{$t['id']}/receive", ['lines' => [['id' => $t['lines'][0]['id'], 'quantity' => '5']]])->assertOk();
        $this->assertHeld([5 => 4, 50 => 1], $there);
        $t = $send('4');
        $this->assertHeld([]);
        $this->send('POST', "stock-transfers/{$t['id']}/cancel")->assertOk();
        $this->assertHeld([50 => 4]);

        // A purchase return and a cancelled receipt take the goods that came with them, not the oldest.
        $purchase = $this->buy('3', [[80]])->assertCreated()->json();
        $this->send('POST', "purchases/{$purchase['id']}/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Faulty', 'lines' => [['purchase_line_id' => $purchase['lines'][0]['id'], 'quantity' => '2']]])->assertCreated();
        $this->assertHeld([50 => 4, 80 => 1]);

        $order = $this->send('POST', 'purchase-orders', [...$this->document($this->carton, '2'), 'order_date' => self::day(0)])->assertCreated()->assertJsonPath('lines.0.tracks_expiry', true)->json();
        $this->send('POST', "purchase-orders/{$order['id']}/status", ['action' => 'approve'])->assertOk();
        $receive = fn (array $b) => $this->send('POST', "purchase-orders/{$order['id']}/receipts", ['uuid' => (string) Str::uuid(), 'lines' => [['purchase_order_line_id' => $order['lines'][0]['id'], 'quantity' => '2', 'batches' => $this->batches($b)]]]);
        $receive([])->assertStatus(422)->assertJsonPath('code', 'expiry_required');
        $r = $receive([[70, 'X', '1'], [100, 'Y', '1']])->assertCreated()->json('id');
        $this->assertHeld([50 => 4, 70 => 12, 80 => 1, 100 => 12]);
        $this->send('GET', "goods-receipts/$r")->assertJsonPath('lines.0.batches.1.number', 'Y');
        $this->send('POST', "goods-receipts/$r/cancel")->assertOk();
        $this->assertHeld([50 => 4, 80 => 1]);

        // Delivered to a customer, invoiced, and returned from the invoice.
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Hotel', 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '1000'])->assertCreated()->json('id');
        $doc = $this->send('POST', 'sales-documents', ['uuid' => (string) Str::uuid(), 'type' => 'order', 'branch_id' => $this->branch, 'customer_id' => $customer, 'document_date' => self::day(0), 'expected_total' => '10', 'discount' => '0',
            'lines' => [['product_unit_id' => $this->piece, 'quantity' => '5', 'unit_price' => '2', 'discount' => '0']]])->assertCreated()->json('id');
        $doc = $this->send('GET', "sales-documents/$doc")->assertOk()->json();
        $deliver = fn () => $this->send('POST', "sales-documents/{$doc['id']}/deliveries", ['uuid' => (string) Str::uuid(), 'lines' => [['line_id' => $doc['lines'][0]['id'], 'quantity' => '5']]])->assertCreated()->json('id');
        $d = $deliver();
        $this->assertHeld([]);
        $this->send('POST', "deliveries/$d/cancel")->assertOk();
        $this->assertHeld([50 => 4, 80 => 1]);
        $d = $deliver();
        $sale = $this->send('POST', 'sales-invoices', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'customer_id' => $customer, 'delivery_id' => $d, 'expected_total' => '10',
            'lines' => [['product_unit_id' => $this->piece, 'quantity' => '5', 'unit_price' => '2', 'discount' => '0']]])->assertCreated()->json('id');
        $line = $this->t->run(fn () => DB::table('sale_lines')->where('sale_id', $sale)->value('id'));
        $this->send('POST', "sales/$sale/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Changed', 'method' => 'bank', 'lines' => [['sale_line_id' => $line, 'quantity' => '5', 'restock' => true]]])->assertCreated();
        $this->assertHeld([50 => 4, 80 => 1]);
    }

    public function test_dates_can_be_added_later_and_corrected(): void
    {
        $product = $this->milk();
        $this->send('PUT', "products/$this->product", [...$product, 'tracks_expiry' => false])->assertOk();
        $this->opening('10', [[5]])->assertCreated(); // the date is ignored
        $this->send('PUT', "products/$this->product", $product)->assertOk();
        $this->assertHeld(['' => 10]);

        $set = fn (array $d) => $this->send('POST', 'stock/expiry', ['branch_id' => $this->branch, 'product_id' => $this->product, ...$d]);
        $set(['quantity' => '11', 'expiry_date' => self::day(40)])->assertStatus(422);
        $set(['quantity' => '7', 'expiry_date' => self::day(40), 'number' => 'A'])->assertOk();
        $this->assertHeld(['' => 3, 40 => 7]);
        $batch = $this->send('GET', "stock/expiry?branch_id=$this->branch")->json('data.0.batch_id');
        $set(['quantity' => '8', 'batch_id' => $batch, 'expiry_date' => self::day(4)])->assertStatus(422);
        $set(['quantity' => '7', 'batch_id' => $batch, 'expiry_date' => self::day(4)])->assertOk();
        $this->assertHeld(['' => 3, 4 => 7]);

        // Goods without a date are the oldest.
        $this->sell('4')->assertCreated();
        $this->assertHeld([4 => 6]);
        $this->send('PUT', "products/$this->product", collect($product)->except('tracks_expiry')->all())->assertOk();
        $this->assertHeld([4 => 6]);
        $this->send('PUT', "products/$this->product", [...$product, 'tracks_expiry' => false])->assertOk();
        $this->sell('6')->assertCreated();
        $this->assertHeld([]);
    }
}
