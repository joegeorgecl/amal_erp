<?php

namespace Tests\Feature;

use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ProductFamilyTest extends TestCase
{
    private string $owner;

    private int $company;

    private int $branch;

    private array $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
        $this->branch = $this->send('GET', 'branches')->json('data.0.id');
        $first = fn (string $path) => $this->send('GET', "$path?company_id=$this->company&all=1")->json('data');
        $this->base = [
            'company_id' => $this->company, 'name' => 'T-shirt', 'name_ar' => 'قميص', 'category_id' => $first('categories')[0]['id'], 'tax_group_id' => $first('tax-groups')[0]['id'],
            'unit_id' => collect($first('units'))->firstWhere('code', 'PCS')['id'], 'price_includes_tax' => true, 'reorder_level' => 2,
        ];
    }

    private function send(string $method, string $path, array $data = []): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $this->owner);
    }

    private function row(array $values, array $more = []): array
    {
        return ['values' => $values, 'selling_price' => '23', 'cost_price' => '10', 'barcode' => null, 'sku' => null, 'is_active' => true, ...$more];
    }

    private function shirt(): array
    {
        return $this->send('POST', 'product-families', [...$this->base, 'options' => [['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Colour', 'values' => ['Red', 'Blue']]], 'variants' => [
            $this->row(['S', 'Red'], ['barcode' => '111']), $this->row(['S', 'Blue'], ['barcode' => '222']), $this->row(['M', 'Red'], ['selling_price' => '25']),
        ]])->assertCreated()->json();
    }

    private function save(array $family, array $more = []): TestResponse
    {
        return $this->send('PUT', "product-families/{$family['id']}", [...$this->base, ...collect($family)->only('options', 'variants')->all(), ...$more]);
    }

    public function test_each_size_is_a_product_with_its_own_stock_and_price(): void
    {
        $f = $this->shirt();
        $this->assertCount(3, $f['variants']);
        $found = fn (string $q) => array_column($this->send('GET', "products?company_id=$this->company&search=".urlencode($q))->json('data'), 'name');
        $this->assertSame(['T-shirt - M / Red', 'T-shirt - S / Red'], $found('shirt red'));
        $this->assertSame(['T-shirt - S / Blue'], $found('222'));

        $this->send('POST', 'stock/adjust', ['branch_id' => $this->branch, 'product_id' => $f['variants'][0]['id'], 'quantity' => 5, 'type' => 'opening'])->assertSuccessful();
        $this->assertEquals([5, 0, 0], array_column($this->send('GET', "product-families/{$f['id']}")->assertOk()->json('variants'), 'stock'));

        // Saved again without a change, everything stays.
        $same = $this->save($f)->assertOk()->json();
        $this->assertSame(array_column($f['variants'], 'values'), array_column($same['variants'], 'values'));
        $this->assertSame(['111', '222', null], array_column($same['variants'], 'barcode'));
        $this->assertSame(array_column($f['variants'], 'sku'), array_column($same['variants'], 'sku'));
    }

    public function test_sizes_can_be_renamed_swapped_added_and_stopped(): void
    {
        $f = $this->shirt();
        [$sr, $sb, $mr] = $f['variants'];
        // S and M change places, and so do two barcodes. Blue is not offered any more.
        $options = [['name' => 'Size', 'values' => ['S', 'M', 'L']], ['name' => 'Colour', 'values' => ['Red']]];
        $now = $this->save($f, ['name' => 'Polo', 'options' => $options, 'variants' => [
            [...$sr, 'values' => ['M', 'Red'], 'barcode' => '222'], [...$sb, 'barcode' => '111', 'is_active' => false], [...$mr, 'values' => ['S', 'Red']], $this->row(['L', 'Red']),
        ]])->assertOk()->json();
        $this->assertSame([['M', 'Red'], ['S', 'Blue'], ['S', 'Red'], ['L', 'Red']], array_column($now['variants'], 'values'));
        $this->assertSame([$sr['id'], $sb['id'], $mr['id']], array_slice(array_column($now['variants'], 'id'), 0, 3));
        $names = array_column($this->send('GET', "products?company_id=$this->company&search=polo")->json('data'), 'is_active', 'name');
        $this->assertEquals(['Polo - L / Red' => true, 'Polo - M / Red' => true, 'Polo - S / Blue' => false, 'Polo - S / Red' => true], $names);

        $bad = fn (array $more, string $field) => $this->save($now, $more)->assertStatus(422)->assertJsonValidationErrors($field);
        $bad(['variants' => array_slice($now['variants'], 1)], 'variants');
        $bad(['options' => [$options[0]]], 'options');
        $bad(['variants' => [...$now['variants'], $this->row(['XL', 'Red'])]], 'variants.4.values');
        $bad(['variants' => [...$now['variants'], $this->row(['L', 'Red'])]], 'variants.4.values');
    }

    public function test_shared_details_change_only_on_the_article_and_codes_stay_unique(): void
    {
        $f = $this->shirt();
        $this->send('POST', 'product-families', [...$this->base, 'name' => 'Cap', 'options' => [['name' => 'Size', 'values' => ['One']]], 'variants' => [$this->row(['One'], ['barcode' => '111'])]])->assertStatus(422)->assertJsonValidationErrors('variants.0.barcode');
        $this->send('POST', 'product-families', [...$this->base, 'options' => [['name' => 'Size', 'values' => ['One']]], 'variants' => [$this->row(['One'])]])->assertStatus(422)->assertJsonValidationErrors('name');

        $p = collect($this->send('GET', "products?company_id=$this->company&search=111")->json('data'))->first();
        $this->send('PUT', "products/{$p['id']}", [...$p, 'name' => 'Other'])->assertStatus(422)->assertJsonValidationErrors('name');
        $p['units'][0]['selling_price'] = '30';
        $this->send('PUT', "products/{$p['id']}", $p)->assertOk();
        $this->assertSame('30.000', $this->send('GET', "product-families/{$f['id']}")->json('variants.0.selling_price'));

        $import = fn (array $row) => $this->send('POST', 'products/import', ['company_id' => $this->company, 'check' => true, 'rows' => [['row' => 2, 'sku' => $p['sku'], ...$row]]])->assertOk()->json('problems');
        $this->assertSame([], $import(['name' => $p['name'], 'category' => $p['category']['name'], 'selling_price' => '31']));
        $this->assertCount(1, $import(['name' => 'Something else']));
        $this->assertCount(1, $import(['category' => 'New one']));
    }

    public function test_the_till_gets_the_sizes(): void
    {
        $f = $this->shirt();
        $this->send('POST', 'pos/shift', ['branch_id' => $this->branch, 'opening_cash' => 0])->assertCreated();
        $c = $this->send('GET', 'pos/catalog')->assertOk()->json();
        $this->assertSame('Size', $c['families'][0]['options'][0]['name']);
        $this->assertSame([['M', 'Red'], ['S', 'Blue'], ['S', 'Red']], array_column(array_filter($c['products'], fn ($p) => $p['family_id'] === $f['id']), 'variant'));
    }
}
