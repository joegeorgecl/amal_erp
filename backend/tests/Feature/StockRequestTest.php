<?php

namespace Tests\Feature;

use App\Models\Central\Tenant;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** One branch asks another for goods, which are sent in one or more transfers. */
class StockRequestTest extends TestCase
{
    private Tenant $t;

    private string $owner;

    private int $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->company = $this->send('GET', 'companies')->json('data.0.id');
    }

    private function send(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $token ?? $this->owner);
    }

    private function staff(string $name, int $branch): string
    {
        $this->t->run(function () use ($name, $branch) {
            $u = User::create(['name' => $name, 'username' => $name, 'employee_code' => $name, 'password' => self::PASSWORD]);
            $u->assignments()->create(['role_id' => Role::where('name', 'Inventory Manager')->first()->id, 'company_id' => $this->company, 'branch_id' => $branch]);
        });

        return $this->login('alpha', $name);
    }

    public function test_a_branch_asks_and_the_other_sends_in_parts(): void
    {
        $main = $this->send('GET', 'branches')->json('data.0.id');
        $second = $this->send('POST', 'branches', ['company_id' => $this->company, 'code' => 'B2', 'name' => 'Second'])->assertCreated()->json('id');
        $ids = fn (string $path) => array_column($this->send('GET', "$path?company_id=$this->company&all=1")->json('data'), 'id', 'name');
        $p = $this->send('POST', 'products', ['company_id' => $this->company, 'name' => 'Water', 'type' => 'stock', 'category_id' => $ids('categories')['General'], 'tax_group_id' => $ids('tax-groups')['VAT 15%'], 'price_includes_tax' => true,
            'units' => [['unit_id' => $ids('units')['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '2']]])->assertCreated()->json();
        $this->send('POST', 'stock/adjust', ['branch_id' => $main, 'product_id' => $p['id'], 'quantity' => '50', 'unit_cost' => '1', 'type' => 'opening'])->assertCreated();
        $piece = $p['units'][0]['id'];
        $here = $this->staff('mainstock', $main);
        $there = $this->staff('secondstock', $second);

        $body = fn (string $quantity) => ['uuid' => (string) Str::uuid(), 'branch_id' => $second, 'from_branch_id' => $main, 'note' => 'For the weekend', 'lines' => [['product_unit_id' => $piece, 'quantity' => $quantity]]];
        $this->send('POST', 'stock-requests', $body('10'), $here)->assertForbidden(); // cannot ask for another branch
        $this->send('POST', 'stock-requests', [...$body('10'), 'from_branch_id' => $second], $there)->assertStatus(422);
        $id = $this->send('POST', 'stock-requests', $body('10'), $there)->assertCreated()->assertJsonPath('number', 'B2-REQ-000001')->json('id');
        $this->send('GET', "stock-requests/$id", [], $there)->assertOk()->assertJsonPath('can', ['send' => false, 'reject' => false, 'cancel' => true, 'close' => false]);
        $this->send('GET', "stock-requests/$id", [], $here)->assertOk()->assertJsonPath('can', ['send' => true, 'reject' => true, 'cancel' => false, 'close' => false]);
        $waiting = fn (string $token) => count($this->send('GET', "stock-requests?company_id=$this->company&waiting=1", [], $token)->assertOk()->json('data'));
        $this->assertSame([1, 0], [$waiting($here), $waiting($there)]);

        // The stock of the other branch is not for the one that asks.
        $this->send('GET', "stock-requests/$id/form", [], $there)->assertForbidden();
        $this->send('GET', "stock-requests/$id/form", [], $here)->assertOk()->assertJsonPath('lines.0.unit', $piece)->assertJsonPath('lines.0.quantity', '10.000')->assertJsonPath('lines.0.product.stock', 50);
        $deliver = fn (string $quantity, array $more = []) => $this->send('POST', 'stock-transfers', ['uuid' => (string) Str::uuid(), 'branch_id' => $main, 'to_branch_id' => $second, 'stock_request_id' => $id, 'lines' => [['product_unit_id' => $piece, 'quantity' => $quantity]], ...$more], $here);
        $status = fn () => $this->send('GET', "stock-requests/$id")->json('status');
        $deliver('11')->assertStatus(422)->assertJsonPath('code', 'too_many');
        $deliver('4')->assertCreated()->assertJsonPath('request_number', 'B2-REQ-000001');
        $this->assertSame('partly', $status());
        $this->send('POST', "stock-requests/$id/finish", ['action' => 'cancel'], $there)->assertStatus(422);
        $this->send('GET', "stock-requests/$id/form", [], $here)->assertJsonPath('lines.0.quantity', '6.000');
        $deliver('7')->assertStatus(422);
        $last = $deliver('6')->assertCreated()->json('id');
        $this->assertSame('done', $status());
        $this->assertSame(0, $waiting($here));
        $deliver('1')->assertStatus(422)->assertJsonPath('code', 'invalid_status');

        // A cancelled transfer opens the request again; the rest can be given up.
        $this->send('POST', "stock-transfers/$last/cancel", [], $here)->assertOk();
        $this->assertSame('partly', $status());
        $this->send('GET', "stock-requests/$id")->assertJsonPath('lines.0.sent', '4.000')->assertJsonCount(2, 'transfers');
        $this->send('POST', "stock-requests/$id/finish", ['action' => 'close'], $there)->assertOk()->assertJsonPath('status', 'closed');
        $deliver('1')->assertStatus(422);

        $other = $this->send('POST', 'stock-requests', $body('3'), $there)->assertCreated()->json('id');
        $this->send('POST', "stock-requests/$other/finish", ['action' => 'reject'], $here)->assertStatus(422); // why?
        $this->send('POST', "stock-requests/$other/finish", ['action' => 'reject', 'reason' => 'We need it here'], $there)->assertForbidden();
        $this->send('POST', "stock-requests/$other/finish", ['action' => 'reject', 'reason' => 'We need it here'], $here)->assertOk()->assertJsonPath('status', 'rejected');
        $this->send('GET', "stock-requests/$other", [], $there)->assertJsonPath('answer', 'We need it here');
        $third = $this->send('POST', 'stock-requests', $body('3'), $there)->assertCreated()->json('id');
        $this->send('POST', "stock-requests/$third/finish", ['action' => 'cancel'], $there)->assertOk()->assertJsonPath('status', 'cancelled');
        $deliver('1', ['stock_request_id' => $third])->assertStatus(422);
    }
}
