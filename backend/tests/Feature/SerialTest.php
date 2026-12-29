<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Serial numbers: every piece is known from the day it arrives, can be sold only once, and its whole story can be read. */
class SerialTest extends TestCase
{
    private string $owner;

    private int $company;

    private int $branch;

    private int $vendor;

    private int $product;

    private int $piece;

    private int $box;

    private ?int $shift = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
        $this->vendor = $this->send('POST', 'vendors', ['company_id' => $this->company, 'name' => 'Phone House'])->assertCreated()->json('id');
        $p = $this->send('POST', 'products', $this->phone())->assertCreated()->assertJsonPath('tracks_serials', true)->json();
        [$this->product, $this->piece, $this->box] = [$p['id'], $p['units'][0]['id'], $p['units'][1]['id']];
    }

    private function phone(array $more = []): array
    {
        $ids = fn (string $path) => array_column($this->send('GET', "$path?company_id=$this->company&all=1")->json('data'), 'id', 'name');
        $units = $ids('units');

        return ['company_id' => $this->company, 'name' => 'Phone', 'type' => 'stock', 'category_id' => $ids('categories')['General'], 'tax_group_id' => $ids('tax-groups')['VAT 15%'], 'price_includes_tax' => true,
            'cost_price' => '1', 'tracks_serials' => true, 'warranty_months' => 12, 'units' => [
                ['unit_id' => $units['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '2'], ['unit_id' => $units['Carton'], 'is_base' => false, 'factor' => 3, 'selling_price' => '6'],
            ], ...$more];
    }

    private function send(string $method, string $path, array $data = []): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $this->owner);
    }

    private function buy(string $quantity, ?array $serials, ?int $unit = null): TestResponse
    {
        return $this->send('POST', 'purchases', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'vendor_id' => $this->vendor, 'with_tax' => false, 'prices_include_tax' => false, 'expected_total' => $quantity,
            'vendor_invoice_number' => Str::random(8), 'invoice_date' => now('Asia/Riyadh')->toDateString(), 'lines' => [['product_unit_id' => $unit ?? $this->piece, 'quantity' => $quantity, 'unit_price' => '1', 'discount' => '0', 'serials' => $serials]]]);
    }

    private function sell(string $quantity, ?array $serials): TestResponse
    {
        $this->shift ??= $this->send('POST', 'pos/shift', ['branch_id' => $this->branch, 'opening_cash' => '0'])->assertCreated()->json('id');
        $total = bcmul($quantity, '2', 2);

        return $this->send('POST', 'sales', ['uuid' => (string) Str::uuid(), 'shift_id' => $this->shift, 'expected_total' => $total, 'payments' => [['method' => 'cash', 'amount' => $total]],
            'lines' => [['product_unit_id' => $this->piece, 'quantity' => $quantity, 'discount' => '0', 'serials' => $serials]]]);
    }

    private function giveBack(array $sale, string $quantity, ?array $serials, bool $restock = true): TestResponse
    {
        return $this->send('POST', "sales/{$sale['id']}/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Broken', 'method' => 'cash',
            'lines' => [['sale_line_id' => $sale['lines'][0]['id'], 'quantity' => $quantity, 'restock' => $restock, 'serials' => $serials]]]);
    }

    private function adjust(string $type, string $quantity, ?array $serials): TestResponse
    {
        return $this->send('POST', 'stock-adjustments', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'type' => $type, 'lines' => [['product_id' => $this->product, 'quantity' => $quantity, 'serials' => $serials]]]);
    }

    /** Asserts where every known piece is, as status by number. */
    private function assertPieces(array $expected): void
    {
        $rows = array_column($this->send('GET', "serials?company_id=$this->company")->assertOk()->json('data'), 'status', 'number');
        ksort($rows);
        $this->assertSame($expected, $rows);
    }

    public function test_a_phone_is_bought_sold_and_brought_back_under_its_number(): void
    {
        $this->buy('2', null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $this->buy('2', ['A1'])->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $this->buy('2', ['A1', 'a 1'])->assertStatus(422)->assertJsonPath('code', 'serial_twice');
        $purchase = $this->buy('3', ['A1', 'a 2', 'A3'])->assertCreated()->assertJsonPath('lines.0.serials', ['A1', 'A2', 'A3'])->json();
        $this->buy('1', ['A1'])->assertStatus(422)->assertJsonPath('code', 'serial_exists');
        $this->buy('1', ['C1', 'C2', 'C3'], $this->box)->assertCreated();

        $this->sell('1', null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $this->sell('1', ['ZZ'])->assertStatus(422)->assertJsonPath('code', 'serial_unavailable');
        $sale = $this->sell('2', ['A1', 'A2'])->assertCreated()->assertJsonPath('lines.0.serials', ['A1', 'A2'])->json();
        $this->sell('1', ['A1'])->assertStatus(422)->assertJsonPath('code', 'serial_unavailable');
        $this->assertPieces(['A1' => 'sold', 'A2' => 'sold', 'A3' => 'in_stock', 'C1' => 'in_stock', 'C2' => 'in_stock', 'C3' => 'in_stock']);

        // One of two comes back, so the shop has to say which. The rest needs no choice, and a broken phone is not sold again.
        $this->giveBack($sale, '1', null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $this->giveBack($sale, '1', ['A3'])->assertStatus(422)->assertJsonPath('code', 'serial_unavailable');
        $return = $this->giveBack($sale, '1', ['A2'])->assertCreated()->json('id');
        $this->send('GET', "sale-returns/$return")->assertOk()->assertJsonPath('lines.0.serials', ['A2']);
        $this->send('GET', "sales/{$sale['id']}")->assertJsonPath('lines.0.serials', ['A1', 'A2'])->assertJsonPath('lines.0.serials_out', ['A1']);
        $this->giveBack($sale, '1', null, restock: false)->assertCreated();
        $this->assertPieces(['A1' => 'lost', 'A2' => 'in_stock', 'A3' => 'in_stock', 'C1' => 'in_stock', 'C2' => 'in_stock', 'C3' => 'in_stock']);
        $this->sell('1', ['A2'])->assertCreated();

        // The story of one phone, with the end of its warranty.
        $id = $this->send('GET', "serials?company_id=$this->company&search=a2")->assertJsonCount(1, 'data')->json('data.0.id');
        $story = $this->send('GET', "serials/$id")->assertOk()->assertJsonPath('party', 'Walk-in Customer')->assertJsonPath('warranty_until', now('Asia/Riyadh')->addMonthsNoOverflow(12)->toDateString())->json('history');
        $this->assertSame(['sale', 'return', 'sale', 'purchase'], array_column($story, 'type'));
        $this->assertSame('Phone House', $story[3]['party']);
        $this->send('GET', "serials/available?branch_id=$this->branch&number=a3")->assertJsonPath('data', [['product_id' => $this->product, 'number' => 'A3']]);

        $back = fn (?array $serials) => $this->send('POST', "purchases/{$purchase['id']}/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Faulty', 'lines' => [['purchase_line_id' => $purchase['lines'][0]['id'], 'quantity' => '1', 'serials' => $serials]]]);
        $back(null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $back(['A3'])->assertCreated();
        $this->assertPieces(['A1' => 'lost', 'A2' => 'sold', 'A3' => 'vendor', 'C1' => 'in_stock', 'C2' => 'in_stock', 'C3' => 'in_stock']);
    }

    public function test_stock_from_before_tracking_can_still_be_sold(): void
    {
        $off = $this->phone(['tracks_serials' => false]);
        $this->send('PUT', "products/$this->product", $off)->assertOk();
        $this->buy('3', null)->assertCreated();
        $before = $this->sell('1', null)->assertCreated()->json();
        $this->send('PUT', "products/$this->product", [...$off, 'tracks_serials' => true, 'tracks_expiry' => true])->assertStatus(422);
        $this->send('PUT', "products/$this->product", [...$off, 'tracks_serials' => true])->assertOk();

        $this->giveBack($before, '1', null)->assertCreated(); // sold without a number, so it comes back without one
        $this->sell('1', null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $this->sell('1', ['OLD1'])->assertCreated();
        $this->adjust('damage', '1', null)->assertCreated();
        $this->sell('2', ['OLD2', 'OLD3'])->assertStatus(422);
        $this->sell('1', ['OLD2'])->assertCreated();
        $this->assertPieces(['OLD1' => 'sold', 'OLD2' => 'sold']);

        // A count may bring numbers along; taking a known piece away needs its number.
        $this->adjust('count', '2', ['N1', 'N2'])->assertCreated();
        $this->adjust('damage', '1', null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $this->adjust('damage', '1', ['N1'])->assertCreated();
        $this->assertPieces(['N1' => 'lost', 'N2' => 'in_stock', 'OLD1' => 'sold', 'OLD2' => 'sold']);
    }

    public function test_numbers_follow_transfers_and_goods_receipts(): void
    {
        $other = $this->send('POST', 'branches', ['company_id' => $this->company, 'name' => 'Second', 'code' => 'B2'])->assertCreated()->json('id');
        $order = $this->send('POST', 'purchase-orders', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'vendor_id' => $this->vendor, 'order_date' => now('Asia/Riyadh')->toDateString(), 'with_tax' => false, 'prices_include_tax' => false,
            'expected_total' => '4', 'lines' => [['product_unit_id' => $this->piece, 'quantity' => '4', 'unit_price' => '1']]])->assertCreated()->assertJsonPath('lines.0.tracks_serials', true)->json();
        $this->send('POST', "purchase-orders/{$order['id']}/status", ['action' => 'approve'])->assertOk();
        $receive = fn (array $serials) => $this->send('POST', "purchase-orders/{$order['id']}/receipts", ['uuid' => (string) Str::uuid(), 'lines' => [['purchase_order_line_id' => $order['lines'][0]['id'], 'quantity' => '4', 'serials' => $serials]]]);
        $first = $receive(['X1'])->assertStatus(422);
        $first = $receive(['X1', 'X2', 'X3', 'X4'])->assertCreated()->json('id');
        $this->send('POST', "goods-receipts/$first/cancel")->assertOk();
        $this->assertPieces(['X1' => 'vendor', 'X2' => 'vendor', 'X3' => 'vendor', 'X4' => 'vendor']);
        $receipt = $receive(['T1', 'T2', 'T3', 'T4'])->assertCreated()->json('id');

        $send = fn (array $lines) => $this->send('POST', 'stock-transfers', ['uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'to_branch_id' => $other, 'lines' => $lines]);
        $both = [['product_unit_id' => $this->box, 'quantity' => '1', 'serials' => ['T1', 'T2', 'T3']], ['product_unit_id' => $this->piece, 'quantity' => '1', 'serials' => ['T4']]];
        $transfer = $send($both)->assertCreated()->json();
        $this->assertPieces(['T1' => 'transit', 'T2' => 'transit', 'T3' => 'transit', 'T4' => 'transit', 'X1' => 'vendor', 'X2' => 'vendor', 'X3' => 'vendor', 'X4' => 'vendor']);
        $this->send('POST', "stock-transfers/{$transfer['id']}/cancel")->assertOk();
        $this->send('POST', "goods-receipts/$receipt/cancel")->assertStatus(422)->assertJsonPath('code', 'serial_gone');

        $transfer = $send($both)->assertCreated()->json();
        $this->send('POST', "stock-transfers/{$transfer['id']}/receive", ['lines' => array_map(fn ($l) => ['id' => $l['id'], 'quantity' => $l['quantity']], $transfer['lines'])])->assertOk();
        $this->sell('1', ['T1'])->assertStatus(422);
        $this->send('GET', "serials?company_id=$this->company&branch_id=$other&status=in_stock")->assertJsonCount(4, 'data');

        // Two leave, one arrives: the other is lost, and the shop says which.
        $this->buy('2', ['S1', 'S2'])->assertCreated();
        $transfer = $send([['product_unit_id' => $this->piece, 'quantity' => '2', 'serials' => ['S1', 'S2']]])->assertCreated()->json();
        $arrive = fn (?array $serials) => $this->send('POST', "stock-transfers/{$transfer['id']}/receive", ['lines' => [['id' => $transfer['lines'][0]['id'], 'quantity' => '1', 'serials' => $serials]]]);
        $arrive(null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $arrive(['S2'])->assertOk();
        $this->send('GET', "serials?company_id=$this->company&search=S1")->assertJsonPath('data.0.status', 'lost');
        $this->send('GET', "serials?company_id=$this->company&search=S2")->assertJsonPath('data.0.status', 'in_stock')->assertJsonPath('data.0.branch', 'Second');
    }

    public function test_delivered_phones_come_back_from_the_invoice(): void
    {
        $this->buy('3', ['D1', 'D2', 'D3'])->assertCreated();
        $customer = $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => 'Office', 'type' => 'B2B', 'price_level' => 'retail', 'credit_limit' => '100'])->assertCreated()->json('id');
        $base = ['branch_id' => $this->branch, 'customer_id' => $customer, 'expected_total' => '4', 'lines' => [['product_unit_id' => $this->piece, 'quantity' => '2', 'unit_price' => '2']]];
        $id = $this->send('POST', 'sales-documents', [...$base, 'uuid' => (string) Str::uuid(), 'type' => 'order', 'document_date' => now('Asia/Riyadh')->toDateString()])->assertCreated()->json('id');
        $line = $this->send('GET', "sales-documents/$id")->assertJsonPath('lines.0.tracks_serials', true)->json('lines.0.id');
        $deliver = fn (?array $serials) => $this->send('POST', "sales-documents/$id/deliveries", ['uuid' => (string) Str::uuid(), 'lines' => [['line_id' => $line, 'quantity' => '2', 'serials' => $serials]]]);
        $deliver(null)->assertStatus(422)->assertJsonPath('code', 'serial_required');
        $cancelled = $deliver(['D1', 'D2'])->assertCreated()->json('id');
        $this->send('POST', "deliveries/$cancelled/cancel")->assertOk();
        $this->assertPieces(['D1' => 'in_stock', 'D2' => 'in_stock', 'D3' => 'in_stock']);

        $delivery = $deliver(['D1', 'D3'])->assertCreated()->json('id');
        $this->send('GET', "deliveries/$delivery")->assertJsonPath('lines.0.serials', ['D1', 'D3']);
        $invoice = $this->send('POST', 'sales-invoices', [...$base, 'uuid' => (string) Str::uuid(), 'delivery_id' => $delivery])->assertCreated()->json('id');
        $sale = $this->send('GET', "sales/$invoice")->assertJsonPath('lines.0.serials', ['D1', 'D3'])->json();
        $this->giveBack($sale, '1', ['D3'])->assertCreated();
        $this->assertPieces(['D1' => 'sold', 'D2' => 'in_stock', 'D3' => 'in_stock']);

        // Straight from the shelf, without a delivery note.
        $direct = $this->send('POST', 'sales-invoices', [...$base, 'uuid' => (string) Str::uuid(), 'lines' => [[...$base['lines'][0], 'serials' => ['D2', 'D3']]]]);
        $direct->assertCreated();
        $this->assertPieces(['D1' => 'sold', 'D2' => 'sold', 'D3' => 'sold']);
    }
}
