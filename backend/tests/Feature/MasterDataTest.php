<?php

namespace Tests\Feature;

use App\Models\Central\Tenant;
use App\Models\Tenant\Account;
use App\Models\Tenant\Company;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use App\Services\Accounting\PostingService;
use App\Support\ApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    private Tenant $t;

    private string $owner;

    private int $c1;

    private int $c2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = $this->tenant('alpha');
        $this->owner = $this->ownerToken('alpha');
        $this->c1 = $this->send('GET', 'companies')->json('data.0.id');
    }

    private function send(string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->api('alpha.localhost', $method, $path, $data, $token ?? $this->owner);
    }

    private function secondCompany(): int
    {
        return $this->c2 = $this->send('POST', 'companies', ['name' => 'Second', 'country_code' => 'KW', 'currency' => 'KWD', 'financial_year_start_month' => 1])->assertCreated()->json('id');
    }

    private function ids(string $path, int $company): array
    {
        return array_column($this->send('GET', "$path?company_id=$company&all=1")->assertOk()->json('data'), 'id', 'name');
    }

    private function product(int $company, array $override = []): array
    {
        $units = $this->ids('units', $company);

        return [
            'company_id' => $company, 'name' => 'Water', 'type' => 'stock', 'category_id' => $this->ids('categories', $company)['General'],
            'tax_group_id' => array_values($this->ids('tax-groups', $company))[0], 'price_includes_tax' => true, 'cost_price' => '0.5',
            'units' => [
                ['unit_id' => $units['Piece'], 'is_base' => true, 'factor' => 1, 'selling_price' => '1.00', 'barcode' => '111'],
                ['unit_id' => $units['Carton'], 'is_base' => false, 'factor' => 24, 'selling_price' => '20.00', 'barcode' => '222'],
            ], ...$override,
        ];
    }

    private function staff(string $name, string $role, int $company, ?int $branch = null): string
    {
        $this->t->run(function () use ($name, $role, $company, $branch) {
            $u = User::create(['name' => $name, 'username' => $name, 'employee_code' => $name, 'password' => self::PASSWORD]);
            $u->assignments()->create(['role_id' => Role::where('name', $role)->first()->id, 'company_id' => $company, 'branch_id' => $branch]);
        });

        return $this->login('alpha', $name);
    }

    public function test_a_new_company_is_ready_to_use(): void
    {
        $this->secondCompany();
        $this->assertSame(['MAIN'], array_column($this->send('GET', "branches?company_id=$this->c2")->json('data'), 'code'));
        $this->assertSame(['No Tax'], array_keys($this->ids('tax-groups', $this->c2)));
        $this->assertCount(3, $this->ids('tax-groups', $this->c1));
        $this->assertArrayHasKey('Walk-in Customer', $this->ids('customers', $this->c2));
        $this->assertArrayHasKey('Cost of Goods Sold', $this->ids('accounts', $this->c2));
    }

    public function test_products_with_packs_and_barcodes(): void
    {
        $res = $this->send('POST', 'products', $this->product($this->c1))->assertCreated()->assertJsonPath('sku', '1001')->assertJsonPath('units.0.is_base', true);
        $id = $res->json('id');
        $this->send('GET', "products?company_id=$this->c1&search=222")->assertJsonPath('total', 1);
        $this->send('POST', 'products', $this->product($this->c1, ['name' => 'Copy']))->assertJsonValidationErrorFor('units.0.barcode');

        $p = $this->product($this->c1);
        [$p['units'][0]['barcode'], $p['units'][1]['barcode']] = ['222', '111'];
        $this->send('PUT', "products/$id", $p)->assertOk()->assertJsonPath('units.0.barcode', '222');
        $p['units'][1]['is_base'] = true;
        $this->send('PUT', "products/$id", $p)->assertJsonValidationErrorFor('units');
        $p['units'] = [[...$this->product($this->c1)['units'][0], 'factor' => 2]];
        $this->send('PUT', "products/$id", $p)->assertJsonValidationErrorFor('units');

        // The audit log records what the prices were and became.
        $this->assertContains('product', array_column($this->send('GET', 'audit-logs')->json('data'), 'entity_type'));
    }

    public function test_records_of_two_companies_never_mix(): void
    {
        $this->secondCompany();
        $foreign = $this->ids('categories', $this->c2)['General'];
        $this->send('POST', 'products', $this->product($this->c1, ['category_id' => $foreign]))->assertJsonValidationErrorFor('category_id');
        $this->send('POST', 'products', $this->product($this->c2))->assertCreated(); // the same barcode is fine in another company

        $admin = $this->staff('admin1', 'Company Administrator', $this->c1);
        $this->send('GET', "products?company_id=$this->c1", [], $admin)->assertOk();
        foreach (['products', 'customers', 'accounts', 'tax-groups'] as $path) {
            $this->send('GET', "$path?company_id=$this->c2", [], $admin)->assertForbidden();
        }
        $theirs = $this->ids('customers', $this->c2)['Walk-in Customer'];
        $this->send('PUT', "customers/$theirs", ['name' => 'x', 'type' => 'B2C', 'price_level' => 'retail'], $admin)->assertForbidden();
        $this->assertDatabaseRefuses(fn () => DB::table('categories')->where('company_id', $this->c1)->update(['parent_id' => $foreign]));
    }

    public function test_staff_permissions_on_master_data(): void
    {
        $this->send('POST', 'products', $this->product($this->c1))->assertCreated();
        $branch = $this->send('GET', 'branches')->json('data.0.id');
        $cashier = $this->staff('cash', 'Cashier', $this->c1, $branch);
        $row = $this->send('GET', "products?company_id=$this->c1", [], $cashier)->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('cost_price', $row);
        $this->send('POST', 'products', $this->product($this->c1, ['name' => 'No']), $cashier)->assertForbidden();
        $this->send('GET', "accounts?company_id=$this->c1", [], $cashier)->assertForbidden();
        $customer = ['company_id' => $this->c1, 'name' => 'Huda', 'type' => 'B2C', 'price_level' => 'retail'];
        $this->send('POST', 'customers', $customer, $cashier)->assertForbidden();
        $manager = $this->staff('mgr', 'Branch Manager', $this->c1, $branch);
        $this->send('POST', 'customers', $customer, $manager)->assertCreated()->assertJsonPath('code', 'C00001');
        $this->send('POST', 'products', $this->product($this->c1, ['name' => 'No']), $manager)->assertForbidden();
    }

    public function test_validation_of_tax_customers_categories_and_accounts(): void
    {
        $c = ['company_id' => $this->c1];
        $this->send('POST', 'tax-groups', [...$c, 'name' => 'Odd', 'category' => 'Z', 'rate' => 5])->assertJsonValidationErrorFor('rate');
        $this->send('POST', 'tax-groups', [...$c, 'name' => 'vat 15%', 'category' => 'S', 'rate' => 15])->assertJsonValidationErrorFor('name');
        $this->send('POST', 'customers', [...$c, 'name' => 'Shop', 'type' => 'B2B', 'price_level' => 'retail', 'vat_number' => '12'])->assertJsonValidationErrorFor('vat_number');
        $walkIn = $this->ids('customers', $this->c1)['Walk-in Customer'];
        $this->send('PUT', "customers/$walkIn", ['name' => 'x', 'type' => 'B2C', 'price_level' => 'retail', 'is_active' => false])->assertUnprocessable();

        $general = $this->ids('categories', $this->c1)['General'];
        $child = $this->send('POST', 'categories', [...$c, 'name' => 'Drinks', 'parent_id' => $general])->assertCreated()->json('id');
        $this->send('PUT', "categories/$general", ['name' => 'General', 'parent_id' => $child])->assertJsonValidationErrorFor('parent_id');

        $accounts = $this->ids('accounts', $this->c1);
        $this->send('POST', 'accounts', [...$c, 'code' => '6150', 'name' => 'Storage', 'type' => 'expense', 'parent_id' => $accounts['Expenses']])->assertCreated();
        $this->send('POST', 'accounts', [...$c, 'code' => '6151', 'name' => 'Bad', 'type' => 'expense', 'parent_id' => $accounts['Assets']])->assertJsonValidationErrorFor('parent_id');
        $sales = ['code' => '4100', 'name' => 'Sales', 'type' => 'income', 'parent_id' => $accounts['Income']];
        $this->send('PUT', "accounts/{$accounts['Sales']}", [...$sales, 'is_active' => false])->assertJsonValidationErrorFor('is_active');
        $this->send('PUT', "accounts/{$accounts['Sales']}", [...$sales, 'type' => 'expense', 'parent_id' => $accounts['Expenses']])->assertJsonValidationErrorFor('type');
    }

    public function test_posting_is_balanced_repeatable_and_reversible(): void
    {
        $sale = [['account' => 'cash', 'debit' => '115.00'], ['account' => 'sales', 'credit' => '100.00'], ['account' => 'vat_output', 'credit' => '15.00']];
        $this->t->run(function () use ($sale) {
            $post = app(PostingService::class);
            $company = Company::find($this->c1);
            $entry = $post->post($company, '2026-12-16', 'Sale 1', 'sale', 1, $sale);
            $this->assertSame('JV-000001', $entry->number);
            $this->assertSame($entry->id, $post->post($company, '2026-12-16', 'Sale 1', 'sale', 1, $sale)->id); // a retry changes nothing
            $this->assertSame(1, JournalEntry::count());
        });
        $balances = fn () => array_column($this->send('GET', "accounts?company_id=$this->c1&all=1")->json('data'), 'balance', 'name');
        $this->assertSame(['115.000', '100.000', '15.000'], [$balances()['Cash on Hand'], $balances()['Sales'], $balances()['VAT on Sales']]);

        $this->t->run(function () {
            $post = app(PostingService::class);
            $entry = JournalEntry::first();
            $reversal = $post->reverse($entry, '2026-12-17', 'Mistake');
            $this->assertSame($reversal->id, $post->reverse($entry, '2026-12-17', 'Mistake')->id);
            $this->assertSame(2, JournalEntry::count());
        });
        $this->assertEquals(0, $balances()['Cash on Hand']);
        $this->send('PUT', "companies/$this->c1", ['name' => 'A', 'country_code' => 'SA', 'currency' => 'AED', 'financial_year_start_month' => 1])->assertJsonValidationErrorFor('currency');
    }

    public function test_posting_rejects_bad_entries(): void
    {
        $this->t->run(function () {
            $post = fn (array $lines) => app(PostingService::class)->post(Company::find($this->c1), '2026-12-16', 'x', 'test', uniqid(), $lines);
            $expect = function (string $class, callable $work) {
                try {
                    $work();
                } catch (\Throwable $e) {
                    $this->assertInstanceOf($class, $e, $e->getMessage());

                    return;
                }
                $this->fail("Expected $class");
            };
            $group = Account::where('code', '1000')->first()->id;
            $expect(ApiException::class, fn () => $post([['account' => 'cash', 'debit' => '10'], ['account' => 'sales', 'credit' => '9.99']]));
            $expect(ApiException::class, fn () => $post([['account' => $group, 'debit' => '10'], ['account' => 'sales', 'credit' => '10']]));
            $expect(ApiException::class, fn () => $post([['account' => 'nothing', 'debit' => '10'], ['account' => 'sales', 'credit' => '10']]));
            $expect(InvalidArgumentException::class, fn () => $post([['account' => 'cash', 'debit' => '10.005'], ['account' => 'sales', 'credit' => '10.005']])); // SAR has two decimals
            $expect(InvalidArgumentException::class, fn () => $post([['account' => 'cash', 'debit' => '-10'], ['account' => 'sales', 'credit' => '-10']]));
            $this->assertSame(0, JournalEntry::count());
        });
    }

    public function test_the_database_itself_protects_the_journal(): void
    {
        $this->t->run(fn () => app(PostingService::class)->post(Company::find($this->c1), '2026-12-16', 'x', 'test', 1, [['account' => 'cash', 'debit' => '10'], ['account' => 'sales', 'credit' => '10']]));
        $this->assertDatabaseRefuses(fn () => DB::table('journal_lines')->update(['debit' => 5]));
        $this->assertDatabaseRefuses(fn () => DB::table('journal_lines')->delete());
        $this->assertDatabaseRefuses(fn () => DB::table('journal_entries')->update(['entry_date' => '2020-01-01']));
        // Skipping the posting service does not allow an unbalanced entry either.
        $this->assertDatabaseRefuses(fn () => DB::transaction(function () {
            $id = DB::table('journal_entries')->insertGetId(['company_id' => $this->c1, 'number' => 'X', 'entry_date' => '2026-12-16', 'description' => 'x', 'source_type' => 'x', 'source_id' => '1']);
            DB::table('journal_lines')->insert(['company_id' => $this->c1, 'journal_entry_id' => $id, 'account_id' => Account::where('system_key', 'cash')->where('company_id', $this->c1)->first()->id, 'debit' => 1, 'credit' => 0]);
        }));
        $this->t->run(fn () => $this->assertSame(1, JournalEntry::count()));
    }

    public function test_custom_limits_override_the_plan_for_one_customer(): void
    {
        $sub = $this->t->subscription;
        $sub->plan->update(['max_companies' => 1]);
        $company = ['name' => 'New', 'country_code' => 'SA', 'currency' => 'SAR', 'financial_year_start_month' => 1];
        $this->send('POST', 'companies', $company)->assertJsonPath('code', 'plan_limit');
        $this->send('GET', 'user')->assertJsonPath('subscription.limits.companies', 1);

        $data = ['plan_id' => $sub->plan_id, 'billing_cycle' => 'monthly', 'status' => 'active', 'expires_at' => '2030-01-01', 'custom_max_companies' => 2];
        $this->api('admin.localhost', 'PUT', "platform/tenants/{$this->t->id}/subscription", $data, $this->adminToken())->assertOk()->assertJsonPath('limits.companies', 2);
        $this->send('POST', 'companies', $company)->assertCreated();
        $this->send('POST', 'companies', [...$company, 'name' => 'Third'])->assertJsonPath('code', 'plan_limit');
    }

    private function assertDatabaseRefuses(callable $work): void
    {
        $refused = $this->t->run(function () use ($work) {
            try {
                $work();
            } catch (QueryException|\PDOException) {
                return true;
            }

            return false;
        });
        $this->assertTrue($refused, 'The database accepted a change it should refuse.');
    }
}
