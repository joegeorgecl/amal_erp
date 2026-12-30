<?php

namespace Tests\Feature;

use App\Models\Central\Subscription;
use App\Models\Central\Tenant;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Quotations, sales orders, deliveries, unfinished invoices, document numbers, credit notes and barcodes. */
class SalesDocumentTest extends TestCase
{
    private Tenant $t;

    private string $owner;

    private int $company;

    private int $branch;

    private int $piece;

    private int $carton;

    private int $product;

    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
        $units = $this->ids('units');
        $p = $this->send('POST', 'products', [
            'company_id' => $this->company, 'name' => 'Water', 'type' => 'stock', 'category_id' => $this->ids('categories')['General'], 'tax_group_id' => $this->ids('tax-groups')['VAT 15%'],
            'price_includes_tax' => true, 'cost_price' => '0.50', 'units' => [
                ['unit_id' => $units['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '1.15', 'wholesale_price' => '1.00', 'barcode' => '111'],
                ['unit_id' => $units['Carton'], 'is_base' => false, 'factor' => 24, 'selling_price' => '23.00'],
            ],
        ])->assertCreated()->json();
        [$this->product, $this->piece, $this->carton] = [$p['id'], $p['units'][0]['id'], $p['units'][1]['id']];
        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $this->product, 'quantity' => '100', 'type' => 'opening', 'unit_cost' => '0.50'])->assertCreated();
        $this->customer = $this->customer('Hotel');
    }

    private function send(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $token ?? $this->owner);
    }

    private function ids(string $path): array
    {
        return array_column($this->send('GET', "$path?company_id=$this->company&all=1")->json('data'), 'id', 'name');
    }

    private function customer(string $name): int
    {
        return $this->send('POST', 'customers', ['company_id' => $this->company, 'name' => $name, 'type' => 'B2C', 'price_level' => 'retail', 'credit_limit' => '1000'])->assertCreated()->json('id');
    }

    private function body(array $lines, string $total, array $more = []): array
    {
        return [
            'uuid' => (string) Str::uuid(), 'branch_id' => $this->branch, 'customer_id' => $this->customer, 'document_date' => now()->toDateString(), 'expected_total' => $total,
            'lines' => array_map(fn ($l) => ['product_unit_id' => $l[0], 'quantity' => $l[1], 'unit_price' => $l[2], 'discount' => $l[3] ?? '0'], $lines), ...$more,
        ];
    }

    private function write(string $type, array $lines, string $total, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'sales-documents', $this->body($lines, $total, ['type' => $type, ...$more]), $token);
    }

    private function invoice(array $lines, string $total, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'sales-invoices', $this->body($lines, $total, $more), $token);
    }

    /** What the form would send back when nothing in it is changed. */
    private function fromForm(string $path): array
    {
        $f = $this->send('GET', "$path/form")->assertOk()->json();

        return ['customer_id' => $f['customer']['id'], 'discount' => $f['discount'],
            'lines' => array_map(fn ($l) => ['product_unit_id' => $l['unit'], 'quantity' => $l['quantity'], 'unit_price' => $l['price'], 'discount' => $l['discount']], $f['lines'])];
    }

    private function deliver(int $order, array $lines, ?string $token = null, ?string $uuid = null): TestResponse
    {
        return $this->send('POST', "sales-documents/$order/deliveries", ['uuid' => $uuid ?? (string) Str::uuid(), 'lines' => array_map(fn ($l) => ['line_id' => $l[0], 'quantity' => $l[1]], $lines)], $token);
    }

    private function assertBalances(array $expected): void
    {
        $all = array_column($this->send('GET', "accounts?company_id=$this->company&all=1")->json('data'), 'balance', 'name');
        foreach ($expected as $name => $amount) {
            $this->assertEquals((float) $amount, (float) $all[$name], $name);
        }
        $this->assertEquals($this->t->run(fn () => (float) DB::table('stock_balances')->sum('value')), (float) $all['Merchandise Inventory'], 'stock value');
    }

    private function quantity(): float
    {
        return $this->send('GET', "stock?branch_id=$this->branch&search=Water")->json('data.0.quantity');
    }

    private function staff(string $name, string $role): string
    {
        $this->t->run(function () use ($name, $role) {
            $u = User::create(['name' => $name, 'username' => $name, 'employee_code' => $name, 'password' => self::PASSWORD]);
            $u->assignments()->create(['role_id' => Role::where('name', $role)->first()->id, 'company_id' => $this->company, 'branch_id' => $this->branch]);
        });

        return $this->login('alpha', $name);
    }

    public function test_a_quotation_becomes_an_order_that_is_delivered_in_parts_and_invoiced(): void
    {
        // 3 cartons with 3.00 off the line and 6.00 off the whole quotation: 69 - 3 - 6 = 60
        $quote = $this->write('quotation', [[$this->carton, '3', '23', '3']], '60', ['discount' => '6', 'target_date' => now()->addDays(7)->toDateString()])->assertCreated();
        $this->assertSame('MAIN-QT-000001', $quote->json('number'));
        $order = $this->write('order', [], '60', ['source_id' => $quote->json('id'), 'target_date' => null, ...$this->fromForm("sales-documents/{$quote->json('id')}")])->assertCreated()->json('id');
        $this->send('GET', "sales-documents/{$quote->json('id')}")->assertJsonPath('status', 'accepted')->assertJsonPath('can.order', false);
        $this->assertSame(100.0, (float) $this->quantity());
        $this->assertBalances(['Sales' => 0, 'Accounts Receivable' => 0]);

        // One carton leaves. Its cost waits in its own account until the invoice.
        $line = $this->send('GET', "sales-documents/$order")->assertJsonPath('source_number', 'MAIN-QT-000001')->json('lines.0.id');
        $uuid = (string) Str::uuid();
        $first = $this->deliver($order, [[$line, '1']], null, $uuid)->assertCreated()->json('id');
        $this->assertSame($first, $this->deliver($order, [[$line, '1']], null, $uuid)->json('id'));
        $this->assertSame(76.0, (float) $this->quantity());
        $this->assertBalances(['Goods Delivered Not Invoiced' => 12, 'Cost of Goods Sold' => 0]);
        $this->send('GET', "sales-documents/$order")->assertJsonPath('status', 'partly')->assertJsonPath('can.edit', false)->assertJsonPath('can.close', true)->assertJsonPath('can.cancel', false);
        $this->deliver($order, [[$line, '3']])->assertStatus(422);
        $this->deliver($order, [[$line, '0.5']])->assertStatus(422);

        // Entered by mistake and cancelled: the goods come back at the same cost.
        $wrong = $this->deliver($order, [[$line, '2']])->assertCreated()->json('id');
        $this->send('POST', "deliveries/$wrong/cancel")->assertOk();
        $this->send('POST', "deliveries/$wrong/cancel")->assertStatus(422);
        $this->assertSame(76.0, (float) $this->quantity());
        $this->assertBalances(['Goods Delivered Not Invoiced' => 12]);

        // The invoice of the delivery gets a third of the discounts and does not move stock again.
        $form = $this->fromForm("deliveries/$first");
        $this->assertSame(['1.00', '2.00'], [$form['lines'][0]['discount'], $form['discount']]);
        $this->invoice([[$this->carton, '2', '23']], '46', ['delivery_id' => $first])->assertStatus(422);
        $this->invoice([], '20', ['delivery_id' => $first, ...$form, 'customer_id' => $this->customer('Other')])->assertStatus(422);
        $sale = $this->invoice([], '20', ['delivery_id' => $first, ...$form])->assertCreated()->json('id');
        $this->invoice([], '20', ['delivery_id' => $first, ...$form])->assertStatus(422);
        $this->send('POST', "deliveries/$first/cancel")->assertStatus(422);
        $this->assertSame(76.0, (float) $this->quantity());
        $this->assertBalances(['Goods Delivered Not Invoiced' => 0, 'Cost of Goods Sold' => 12, 'Accounts Receivable' => 20]);
        $this->send('GET', "sales/$sale")->assertJsonPath('delivery_number', 'MAIN-DN-000001')->assertJsonPath('document_number', 'MAIN-SO-000001');
        $this->send('GET', "deliveries/$first")->assertJsonPath('status', 'invoiced')->assertJsonPath('can.invoice', false);

        // The other two cartons are invoiced straight from the order, and not one more.
        $this->invoice([[$this->carton, '3', '23']], '69', ['document_id' => $order])->assertStatus(422);
        $rest = $this->fromForm("sales-documents/$order");
        $this->assertSame(['2.000', '2.00', '4.00'], [$rest['lines'][0]['quantity'], $rest['lines'][0]['discount'], $rest['discount']]);
        $this->invoice([], '40', ['document_id' => $order, ...$rest])->assertCreated();
        $this->assertSame(28.0, (float) $this->quantity());
        $this->assertBalances(['Accounts Receivable' => 60, 'Cost of Goods Sold' => 36]);
        $this->send('GET', "sales-documents/$order")->assertJsonPath('status', 'done')->assertJsonPath('can.invoice', false)->assertJsonCount(2, 'sales');
        $this->deliver($order, [[$line, '1']])->assertStatus(422);

        // Goods that were delivered come back through the invoice, at the cost they left with.
        $saleLine = $this->send('GET', "sales/$sale")->json('lines.0.id');
        $returnable = fn () => collect($this->send('GET', "sales?company_id=$this->company&returnable=1")->assertOk()->json('data'))->where('is_invoice', true)->pluck('id');
        $this->assertTrue($returnable()->contains($sale));
        $return = $this->send('POST', "sales/$sale/returns", ['uuid' => (string) Str::uuid(), 'reason' => 'Damaged box', 'method' => 'bank', 'lines' => [['sale_line_id' => $saleLine, 'quantity' => '1', 'restock' => true]]])->assertCreated()->json('id');
        $this->assertSame(52.0, (float) $this->quantity());
        $this->assertBalances(['Cost of Goods Sold' => 24, 'Accounts Receivable' => 40]);
        $this->send('GET', "sale-returns/$return")->assertOk()->assertJsonPath('sale.number', 'MAIN-INV-000001')->assertJsonPath('lines.0.name', 'Water')->assertJsonPath('total', '20.000')
            ->assertJsonPath('reason', 'Damaged box')->assertJsonPath('refunds.0', ['method' => 'credit', 'amount' => '20.000']);
    }

    public function test_reports_show_what_waits_for_an_invoice_and_what_became_of_offers(): void
    {
        $report = fn (string $path) => $this->send('GET', "reports/$path&company_id=$this->company&from=2026-01-01&to=".now()->toDateString())->assertOk();
        $quote = $this->write('quotation', [[$this->carton, '3', '23', '3']], '60', ['discount' => '6'])->assertCreated()->json('id');
        $lost = $this->write('quotation', [[$this->piece, '10', '1.15']], '11.50')->json('id');
        $this->send('POST', "sales-documents/$lost/status", ['action' => 'cancel'])->assertOk();
        $order = $this->write('order', [], '60', ['source_id' => $quote, ...$this->fromForm("sales-documents/$quote")])->assertCreated()->json('id');
        $results = fn (string $type) => array_column($report("offers?type=$type")->json('rows'), 'result', 'id');
        $this->assertSame([$lost => 'lost', $quote => 'open'], $results('quotation'));

        // One of three cartons left: a third of 60.00 with tax
        $line = $this->send('GET', "sales-documents/$order")->json('lines.0.id');
        $delivery = $this->deliver($order, [[$line, '1']])->assertCreated()->json('id');
        $wrong = $this->deliver($order, [[$line, '1']])->assertCreated()->json('id');
        $report('not-invoiced?kind=customer')->assertJsonCount(2, 'rows');
        $this->send('POST', "deliveries/$wrong/cancel")->assertOk();
        $waiting = $report('not-invoiced?kind=customer')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $delivery)->json('totals');
        $this->assertSame([12.0, 17.39], [(float) $waiting['cost'], (float) $waiting['net']]);

        // How it travels is often known later. It is not part of the books, so it can still be written down.
        $transport = ['driver' => 'Salim', 'driver_phone' => '+96890000000', 'vehicle_number' => '1234 A', 'carrier' => null, 'waybill' => 'WB-7', 'ship_to' => 'Gate 3'];
        $this->send('PUT', "deliveries/$delivery/transport", $transport)->assertOk();
        $this->send('GET', "deliveries/$delivery")->assertJsonPath('vehicle_number', '1234 A')->assertJsonPath('ship_to', 'Gate 3')->assertJsonPath('can.transport', true);
        $this->send('PUT', "deliveries/$delivery/transport", $transport, $this->staff('till', 'Cashier'))->assertForbidden();
        $this->send('PUT', "deliveries/$wrong/transport", $transport)->assertStatus(422);

        // The invoice for the order counts for the quotation too
        $this->invoice([], '20', ['delivery_id' => $delivery, ...$this->fromForm("deliveries/$delivery")])->assertCreated();
        $report('not-invoiced?kind=customer')->assertJsonCount(0, 'rows');
        $this->assertSame([$lost => 'lost', $quote => 'sold'], $results('quotation'));
        $this->assertSame([$order => 'sold'], $results('order'));
        $report('offers?type=quotation')->assertJsonPath('totals', ['documents' => 2, 'sold' => 1, 'total' => '71.500', 'invoiced' => '20.000']);
    }

    public function test_orders_can_be_changed_cancelled_and_closed_only_when_it_makes_sense(): void
    {
        $order = $this->write('order', [[$this->piece, '10', '1.15']], '11.50')->assertCreated()->json('id');
        $this->send('PUT', "sales-documents/$order", $this->body([[$this->piece, '20', '1.15']], '23'))->assertOk()->assertJsonPath('total', '23.000');
        $this->send('POST', "sales-documents/$order/status", ['action' => 'close'])->assertStatus(422); // nothing was sent yet
        $line = $this->send('GET', "sales-documents/$order")->assertJsonPath('lines.0.quantity', '20.000')->json('lines.0.id');
        $this->deliver($order, [[$line, '5']])->assertCreated();
        $this->send('PUT', "sales-documents/$order", $this->body([[$this->piece, '1', '1.15']], '1.15'))->assertStatus(422);
        $this->send('POST', "sales-documents/$order/status", ['action' => 'cancel'])->assertStatus(422);
        $this->send('POST', "sales-documents/$order/status", ['action' => 'close'])->assertOk()->assertJsonPath('status', 'closed');
        $this->deliver($order, [[$line, '5']])->assertStatus(422);
        $delivery = $this->send('GET', "deliveries?company_id=$this->company&open=1")->assertJsonCount(1, 'data')->json('data.0.id');
        $this->invoice([], '5.75', ['delivery_id' => $delivery, ...$this->fromForm("deliveries/$delivery")])->assertCreated(); // what was sent is still invoiced

        $other = $this->write('order', [[$this->piece, '10', '1.15']], '11.50')->json('id');
        $this->send('POST', "sales-documents/$other/status", ['action' => 'cancel'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->invoice([[$this->piece, '10', '1.15']], '11.50', ['document_id' => $other])->assertStatus(422);
        $this->write('order', [[$this->piece, '200', '1.15']], '230')->assertCreated(); // more than in stock may be ordered
        $big = $this->send('GET', "sales-documents?company_id=$this->company&type=order&open=1")->assertJsonCount(1, 'data')->json('data.0.id');
        $this->deliver($big, [[$this->send('GET', "sales-documents/$big")->json('lines.0.id'), '200']])->assertStatus(422); // but not sent
        $this->write('order', [[$this->piece, '1', '1.15']], '1.15', ['customer_id' => $this->ids('customers')['Walk-in Customer']])->assertStatus(422);
        $this->write('quotation', [[$this->piece, '1', '1.15']], '1.15', ['customer_id' => $this->ids('customers')['Walk-in Customer']])->assertCreated();
    }

    public function test_an_unfinished_invoice_is_kept_and_disappears_when_it_is_invoiced(): void
    {
        $draft = $this->write('draft', [[$this->piece, '10', '1']], '10', ['customer_id' => null])->assertCreated()->assertJsonPath('number', null)->json('id');
        $this->send('GET', "sales?company_id=$this->company&kind=invoice")->assertJsonCount(0, 'data');
        $this->send('GET', "sales-documents/$draft/form")->assertJsonPath('customer', null)->assertJsonPath('lines.0.price', '1.000');
        $this->send('PUT', "sales-documents/$draft", $this->body([[$this->piece, '5', '1']], '5'))->assertOk();
        $body = ['document_id' => $draft, 'uuid' => (string) Str::uuid()];
        $sale = $this->invoice([[$this->piece, '5', '1']], '5', $body)->assertCreated()->json('id');
        $this->assertSame($sale, $this->invoice([[$this->piece, '5', '1']], '5', $body)->assertCreated()->json('id')); // the reply was lost
        $this->invoice([[$this->piece, '5', '1']], '5', ['document_id' => $draft])->assertStatus(422);
        $this->send('GET', "sales-documents?company_id=$this->company&type=draft")->assertJsonCount(0, 'data');

        $other = $this->write('draft', [[$this->piece, '1', '1']], '1')->json('id');
        $this->send('DELETE', "sales-documents/$other")->assertNoContent();
        $quote = $this->write('quotation', [[$this->piece, '1', '1']], '1')->json('id');
        $this->send('DELETE', "sales-documents/$quote")->assertNotFound();
    }

    public function test_expired_quotations_and_promised_prices(): void
    {
        $sales = $this->staff('rep', 'Sales Executive');
        $this->write('quotation', [[$this->piece, '10', '1']], '10', [], $sales)->assertForbidden();
        $quote = $this->write('quotation', [[$this->piece, '10', '1', '2']], '7', ['discount' => '1', 'target_date' => now()->addDay()->toDateString()])->assertCreated()->json('id');

        // The salesperson may use the prices the manager promised, but not for others and not lower.
        $this->invoice([[$this->piece, '10', '0.99', '2']], '6.90', ['discount' => '1', 'document_id' => $quote], $sales)->assertForbidden();
        $this->invoice([[$this->piece, '10', '1', '2.50']], '6.50', ['discount' => '1', 'document_id' => $quote], $sales)->assertForbidden();
        $this->invoice([[$this->piece, '10', '1', '2']], '6', ['discount' => '2', 'document_id' => $quote], $sales)->assertForbidden();
        $this->invoice([[$this->piece, '10', '1', '2']], '7', ['discount' => '1', 'document_id' => $quote, 'customer_id' => $this->customer('Friend')], $sales)->assertForbidden();

        $this->travel(5)->days();
        $this->send('GET', "sales-documents/$quote", [], $this->ownerToken('alpha'))->assertJsonPath('status', 'expired')->assertJsonPath('can.invoice', false);
        $sales = $this->login('alpha', 'rep');
        $this->invoice([[$this->piece, '10', '1', '2']], '7', ['discount' => '1', 'document_id' => $quote], $sales)->assertStatus(422);
        $again = $this->body([[$this->piece, '10', '1', '2']], '7', ['discount' => '1', 'target_date' => now()->addDay()->toDateString()]);
        $this->send('PUT', "sales-documents/$quote", $again, $sales)->assertOk();
        $this->invoice([[$this->piece, '10', '1', '2']], '7', ['discount' => '1', 'document_id' => $quote], $sales)->assertCreated();
        $this->invoice([[$this->piece, '10', '1', '2']], '7', ['discount' => '1', 'document_id' => $quote], $sales)->assertStatus(422); // only once
    }

    public function test_a_proforma_goes_between_the_quotation_and_the_sale(): void
    {
        $lines = [[$this->piece, '10', '1.15']];
        $before = $this->quantity();
        $quote = $this->write('quotation', $lines, '11.50')->json('id');
        $this->send('GET', "sales-documents/$quote")->assertJsonPath('can.proforma', true);
        $proforma = $this->write('proforma', $lines, '11.50', ['source_id' => $quote])->assertCreated()->assertJsonPath('number', 'MAIN-PF-000001')->json('id');
        $this->send('GET', "sales-documents/$quote")->assertJsonPath('status', 'accepted');
        $this->send('GET', "sales-documents/$proforma")->assertJsonPath('source_type', 'quotation')->assertJsonPath('can.order', true)->assertJsonPath('can.proforma', false)->assertJsonPath('can.deliver', false);
        $this->write('proforma', $lines, '11.50', ['source_id' => $proforma])->assertStatus(422);
        $this->send('GET', "sales-documents?company_id=$this->company&type=proforma")->assertJsonCount(1, 'data');

        $order = $this->write('order', $lines, '11.50', ['source_id' => $proforma])->assertCreated()->json('id');
        $this->send('GET', "sales-documents/$proforma")->assertJsonPath('status', 'accepted');
        $this->write('proforma', $lines, '11.50', ['source_id' => $order])->assertStatus(422);

        // Neither stock nor money moved until the invoice.
        $this->assertSame($before, $this->quantity());
        $this->assertBalances(['Sales' => 0]);
        $other = $this->write('proforma', $lines, '11.50', ['target_date' => now()->addDay()->toDateString()])->json('id');
        $this->invoice($lines, '11.50', ['document_id' => $other])->assertCreated();
        $this->send('GET', "sales-documents/$other")->assertJsonPath('status', 'accepted')->assertJsonCount(1, 'sales');
        $this->invoice($lines, '11.50', ['document_id' => $other])->assertStatus(422);
        $this->assertSame($before - 10, $this->quantity());

        $late = $this->write('proforma', $lines, '11.50', ['target_date' => now()->addDay()->toDateString()])->json('id');
        $this->travel(5)->days();
        $this->owner = $this->ownerToken('alpha');
        $this->send('GET', "sales-documents/$late")->assertJsonPath('status', 'expired');
        $this->invoice($lines, '11.50', ['document_id' => $late])->assertStatus(422)->assertJsonPath('code', 'expired');
    }

    public function test_each_role_does_its_part(): void
    {
        $order = $this->write('order', [[$this->piece, '10', '1.15']], '11.50')->json('id');
        $draft = $this->write('draft', [[$this->piece, '10', '1.15']], '11.50')->json('id');
        $line = $this->send('GET', "sales-documents/$order")->json('lines.0.id');

        $cashier = $this->staff('till', 'Cashier');
        foreach (["sales-documents/$order", "sales-documents?company_id=$this->company&type=order", "deliveries?company_id=$this->company", "document-series?branch_id=$this->branch"] as $path) {
            $this->send('GET', $path, [], $cashier)->assertForbidden();
        }
        $sales = $this->staff('rep', 'Sales Executive');
        $this->deliver($order, [[$line, '1']], $sales)->assertForbidden();
        $this->write('order', [[$this->piece, '1', '1.15']], '1.15', [], $sales)->assertCreated();

        $store = $this->staff('store', 'Inventory Manager');
        $this->write('order', [[$this->piece, '1', '1.15']], '1.15', [], $store)->assertForbidden();
        $this->send('GET', "sales-documents?company_id=$this->company&type=order", [], $store)->assertJsonCount(2, 'data');
        $this->send('GET', "sales-documents/$draft", [], $store)->assertForbidden();
        $id = $this->deliver($order, [[$line, '1']], $store)->assertCreated()->json('id');
        $this->send('GET', "deliveries/$id/form", [], $store)->assertForbidden();
        $this->send('POST', "deliveries/$id/cancel", [], $store)->assertOk();

        // Another shop sees nothing of this
        $this->tenant('beta');
        $this->api('beta', 'GET', "sales-documents/$order", [], $this->ownerToken('beta'))->assertForbidden();
    }

    public function test_each_branch_can_choose_its_document_numbers(): void
    {
        $put = fn (array $data) => $this->send('PUT', 'document-series', ['branch_id' => $this->branch, 'kind' => 'INV', 'prefix' => 'INV-', 'digits' => 4, 'next' => 501, ...$data]);
        $sell = fn () => $this->invoice([[$this->piece, '1', '1.15']], '1.15')->assertCreated()->json('number');
        $this->assertSame('MAIN-INV-000001', $sell());
        $this->send('GET', "document-series?branch_id=$this->branch")->assertJsonPath('data.0.example', 'MAIN-INV-000002');

        foreach ([['prefix' => 'A1'], ['prefix' => 'inv-'], ['prefix' => ''], ['kind' => 'XX'], ['digits' => 0], ['next' => 0], ['prefix' => '{YEAR}-']] as $wrong) {
            $put($wrong)->assertStatus(422);
        }
        $put([])->assertOk()->assertJsonPath('data.0.example', 'INV-0501');
        $this->assertSame(['INV-0501', 'INV-0502'], [$sell(), $sell()]);
        $put(['next' => 502])->assertStatus(422); // used already
        $put(['next' => 503])->assertOk();

        // Back to the old prefix: the numbers go on where they stopped.
        $put(['prefix' => 'MAIN-INV-', 'digits' => 6, 'next' => 1])->assertStatus(422);
        $put(['prefix' => 'MAIN-INV-', 'digits' => 6, 'next' => 2])->assertOk();
        $this->assertSame('MAIN-INV-000002', $sell());

        // With the year in it, the series starts again in January. Two branches may share one series.
        $put(['prefix' => 'S{YY}/', 'digits' => 3, 'next' => 1])->assertOk();
        $year = now()->format('y');
        $this->assertSame("S$year/001", $sell());
        $second = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'TWO', 'name' => 'Second', 'receipt_width' => 110, 'document_paper' => 'a5'])->assertCreated()->assertJsonPath('receipt_width', 110)->assertJsonPath('document_paper', 'a5')->json('id');
        $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'BAD', 'name' => 'Bad', 'receipt_width' => 70, 'document_paper' => 'a3'])->assertStatus(422)->assertJsonValidationErrors(['receipt_width', 'document_paper']);
        $put(['branch_id' => $second, 'prefix' => 'S{YY}/', 'digits' => 3, 'next' => 2])->assertOk()->assertJsonPath('data.0.example', "S$year/002");
        $this->assertSame("S$year/002", $sell());
        Subscription::query()->update(['expires_at' => now()->addYears(2)]);
        $this->travelTo(now()->addYear()->startOfYear()->addDays(3));
        $this->owner = $this->ownerToken('alpha');
        $this->assertSame('S'.now()->format('y').'/001', $sell());
    }

    public function test_products_without_a_barcode_get_one(): void
    {
        $send = fn (?string $token = null) => $this->send('POST', 'products/barcodes', ['company_id' => $this->company, 'unit_ids' => [$this->piece, $this->carton]], $token);
        $send($this->staff('till', 'Cashier'))->assertForbidden();
        $made = $send()->assertOk()->json('data');
        $this->assertSame([$this->carton => '2900000000018'], $made); // the piece keeps the code it had
        $this->send('GET', "sales-invoices/products?branch_id=$this->branch&search=2900000000018")->assertJsonPath('data.0.id', $this->product);
        $this->assertSame([], $send()->json('data'));
    }
}
