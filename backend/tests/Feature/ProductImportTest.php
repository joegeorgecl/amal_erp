<?php

namespace Tests\Feature;

use App\Models\Central\Tenant;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    private Tenant $t;

    private string $owner;

    private int $company;

    private int $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
    }

    private function send(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $token ?? $this->owner);
    }

    /** @param  list<array>  $rows  the first one is row 2, below the headings */
    private function import(bool $check, array $rows, array $more = [], ?string $token = null): TestResponse
    {
        return $this->send('POST', 'products/import', ['company_id' => $this->company, 'branch_id' => $this->branch, 'check' => $check, 'rows' => array_map(fn ($r, $i) => ['row' => $i + 2, ...$r], $rows, array_keys($rows)), ...$more], $token);
    }

    private function products(): array
    {
        return array_column($this->send('GET', "products?company_id=$this->company&all=1")->json('data'), null, 'name');
    }

    private function problem(array $rows, array $more = []): string
    {
        $before = count($this->products());
        $r = $this->import(true, $rows, $more)->assertOk()->json();
        $this->assertNotEmpty($r['problems'], json_encode($rows));
        $this->import(false, $rows, $more)->assertStatus(422);
        $this->assertCount($before, $this->products());

        return implode(' | ', array_map(fn ($p) => "{$p['row']}: {$p['message']}", $r['problems']));
    }

    public function test_a_file_makes_products_with_packs_categories_and_opening_stock(): void
    {
        $rows = [
            ['name' => 'Water', 'name_ar' => 'ماء', 'sku' => 'W1', 'category' => 'Drinks > Cold', 'brand' => 'Aqua', 'tax_group' => '15%', 'unit' => 'pcs', 'selling_price' => '1.15', 'barcode' => '6281007012345', 'cost_price' => '0.5', 'opening_stock' => '48'],
            ['name' => 'Water', 'unit' => 'Carton', 'factor' => '24', 'selling_price' => '1,023.00', 'wholesale_price' => '20', 'barcode' => '6281007012352'],
            ['name' => 'Delivery fee', 'type' => 'Service', 'category' => 'drinks', 'tax_group' => '0.15', 'price_includes_tax' => 'No', 'selling_price' => '١٠'],
            ['name' => 'Juice', 'category' => 'Drinks>cold', 'brand' => 'aqua', 'selling_price' => 0.1 + 0.2, 'cost_price' => '3.33333333', 'reorder_level' => '5'],
        ];
        $check = $this->import(true, $rows)->assertOk()->assertJsonCount(0, 'problems')->assertJsonPath('new_brands', ['Aqua'])->json();
        $this->assertEqualsCanonicalizing(['Drinks > Cold', 'Drinks'], $check['new_categories']);
        $this->assertSame([[2, 3], [4], [5]], array_column($check['products'], 'rows'));
        $this->assertArrayNotHasKey('Water', $this->products());

        $this->import(false, $rows)->assertOk()->assertExactJson(['created' => 3, 'updated' => 0, 'opening' => 1]);
        $all = $this->products();
        $water = $all['Water'];
        $this->assertSame(['W1', 'ماء', 'stock', 'Cold', 'Aqua', true, '0.5000'], [$water['sku'], $water['name_ar'], $water['type'], $water['category']['name'], $water['brand']['name'], $water['price_includes_tax'], $water['cost_price']]);
        $this->assertSame([['Piece', true, 1, '1.150', null, '6281007012345'], ['Carton', false, 24, '1023.000', '20.000', '6281007012352']],
            array_map(fn ($u) => [$u['unit']['name'], $u['is_base'], $u['factor'], $u['selling_price'], $u['wholesale_price'], $u['barcode']], $water['units']));
        $this->assertSame(['service', 'Drinks', false, '10.000'], [$all['Delivery fee']['type'], $all['Delivery fee']['category']['name'], $all['Delivery fee']['price_includes_tax'], $all['Delivery fee']['units'][0]['selling_price']]);
        $this->assertSame(['0.300', '3.3333', $water['category_id']], [$all['Juice']['units'][0]['selling_price'], $all['Juice']['cost_price'], $all['Juice']['category_id']]);
        $this->assertNotEmpty($all['Juice']['sku']);
        $this->assertSame(1, count(array_filter($this->send('GET', "categories?company_id=$this->company&all=1")->json('data'), fn ($c) => $c['name'] === 'Drinks')));

        // The stock is on the shelf and in the books
        $this->send('GET', "stock?branch_id=$this->branch&search=Water")->assertJsonPath('data.0.quantity', 48);
        $balances = array_column($this->send('GET', "accounts?company_id=$this->company&all=1")->json('data'), 'balance', 'name');
        $this->assertEquals([24, 24], [abs((float) $balances['Merchandise Inventory']), abs((float) $balances['Opening Balances'])]);
        $this->assertStringContainsString('2: This product already has stock in this branch', $this->problem([$rows[0]]));
    }

    public function test_a_second_file_changes_only_what_is_filled_in(): void
    {
        $this->import(false, [
            ['name' => 'Water', 'sku' => 'W1', 'selling_price' => '1', 'barcode' => '111', 'cost_price' => '0.5', 'reorder_level' => '9'], ['name' => 'Water', 'sku' => 'W1', 'unit' => 'Carton', 'factor' => '24', 'selling_price' => '20', 'barcode' => '222'],
            ['name' => 'Soap', 'selling_price' => '3', 'barcode' => '333'],
        ])->assertOk();
        $before = $this->products();
        // By SKU, by barcode, and by name
        $rows = [['sku' => 'w1', 'selling_price' => '1.5'], ['name' => 'Blue soap', 'barcode' => '333'], ['name' => 'Tea', 'selling_price' => '2']];
        $this->assertSame([false, false, true], array_column($this->import(true, $rows)->json('products'), 'new'));
        $this->import(false, $rows)->assertOk()->assertJsonPath('created', 1)->assertJsonPath('updated', 2);
        $after = $this->products();
        $this->assertSame(['1.500', '20.000'], array_column($after['Water']['units'], 'selling_price'));
        $this->assertSame(['111', '222'], array_column($after['Water']['units'], 'barcode'));
        $this->assertSame([$before['Water']['id'], '0.5000', $before['Water']['reorder_level']], [$after['Water']['id'], $after['Water']['cost_price'], $after['Water']['reorder_level']]);
        $this->assertSame([$before['Soap']['id'], '3.000'], [$after['Blue soap']['id'], $after['Blue soap']['units'][0]['selling_price']]);
        // Sending the same file again makes nothing twice, and writes nothing in the audit log
        $audits = fn () => $this->t->run(fn () => DB::table('audit_logs')->count());
        $n = $audits();
        $this->import(false, $rows)->assertOk()->assertJsonPath('created', 0)->assertJsonPath('updated', 3);
        $this->assertSame($n, $audits());
        // The two barcodes of one product can be swapped
        $this->import(false, [['sku' => 'W1', 'barcode' => '222'], ['sku' => 'W1', 'unit' => 'Carton', 'barcode' => '111']])->assertOk();
        $this->assertSame(['222', '111'], array_column($this->products()['Water']['units'], 'barcode'));
    }

    public function test_mistakes_are_found_and_nothing_is_saved(): void
    {
        $this->import(false, [['name' => 'Water', 'sku' => 'W1', 'selling_price' => '1', 'barcode' => '111'], ['name' => 'Twin', 'sku' => 'T1', 'selling_price' => '1'], ['name' => 'Twin', 'sku' => 'T2', 'selling_price' => '1']])->assertOk();
        $ok = ['name' => 'New', 'selling_price' => '1'];
        foreach ([
            '2: The name is missing.' => [['selling_price' => '1']],
            '2: The selling price is missing.' => [['name' => 'New']],
            '"Selling price" must be a number, not "abc"' => [[...$ok, 'selling_price' => 'abc']],
            '"Cost price" must be a number, not "-1"' => [[...$ok, 'cost_price' => '-1']],
            'The unit "Bag" does not exist. Use one of: Piece' => [[...$ok, 'unit' => 'Bag']],
            'The tax group "7%" is not clear' => [[...$ok, 'tax_group' => '7%']],
            '"Type" must be Stock or Service' => [[...$ok, 'type' => 'thing']],
            '"Active" must be Yes or No' => [[...$ok, 'is_active' => 'maybe']],
            '3: The barcode 5 is also in row 2.' => [[...$ok, 'barcode' => '5'], [...$ok, 'name' => 'Other', 'barcode' => '5']],
            'The barcode 111 belongs to another product.' => [[...$ok, 'sku' => 'N1', 'barcode' => '111']],
            'Excel shortened the barcode' => [[...$ok, 'barcode' => '6.28101E+12']],
            '3: This product already has this unit in row 2.' => [$ok, $ok],
            '3: Write in "Contains" how many Piece are in one Carton.' => [$ok, [...$ok, 'unit' => 'Carton']],
            '2: Add a row for the basic unit' => [[...$ok, 'unit' => 'Carton', 'factor' => '24']],
            'You have several products with this name' => [['name' => 'Twin', 'selling_price' => '2']],
            'Write the cost price too' => [[...$ok, 'opening_stock' => '5']],
            'must be a whole number of Piece' => [[...$ok, 'cost_price' => '1', 'opening_stock' => '5.5']],
            'A service has no opening stock' => [[...$ok, 'type' => 'service', 'cost_price' => '1', 'opening_stock' => '5']],
            'The barcode 111 is used for two units' => [['sku' => 'W1', 'unit' => 'Carton', 'factor' => '24', 'selling_price' => '9', 'barcode' => '111']],
            'is too long' => [[...$ok, 'name' => str_repeat('x', 151)]],
        ] as $message => $rows) {
            $this->assertStringContainsString($message, $this->problem($rows));
        }
        $this->assertStringContainsString('Choose the branch', $this->problem([[...$ok, 'cost_price' => '1', 'opening_stock' => '5']], ['branch_id' => null]));
        // Good products are listed, so they can be imported without the bad ones
        $this->import(true, [$ok, ['name' => 'Bad']])->assertJsonPath('bad_products', 1)->assertJsonPath('products', [['rows' => [2], 'new' => true]]);

        $this->import(true, [])->assertStatus(422);
        $this->send('POST', 'products/import', ['company_id' => $this->company, 'check' => true, 'rows' => ['text']])->assertStatus(422);
        $this->import(true, [['name' => ['an' => 'array'], 'selling_price' => '1']])->assertOk()->assertJsonPath('bad_products', 1);
        $this->t->run(fn () => User::create(['name' => 'c', 'username' => 'till', 'employee_code' => 'c', 'password' => self::PASSWORD])->assignments()->create(['role_id' => Role::where('name', 'Cashier')->first()->id, 'company_id' => $this->company, 'branch_id' => $this->branch]));
        $this->import(true, [$ok], [], $this->login('alpha', 'till'))->assertForbidden();
        $this->import(true, [$ok], ['branch_id' => 999999])->assertForbidden();
    }

    public function test_a_large_file_is_checked_quickly(): void
    {
        $rows = array_map(fn ($i) => ['name' => "Item $i", 'sku' => "S$i", 'category' => 'C'.$i % 50, 'selling_price' => '1.5', 'barcode' => (string) (1000000 + $i)], range(1, 5000));
        $start = microtime(true);
        $this->import(true, $rows)->assertOk()->assertJsonCount(5000, 'products')->assertJsonCount(50, 'new_categories');
        $this->assertLessThan(15, microtime(true) - $start);
        $start = microtime(true);
        $this->import(false, array_slice($rows, 0, 100))->assertOk()->assertJsonPath('created', 100);
        $this->assertLessThan(15, microtime(true) - $start);
    }
}
