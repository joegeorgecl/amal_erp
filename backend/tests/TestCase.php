<?php

namespace Tests;

use App\Models\Central\Plan;
use App\Models\Central\SuperAdmin;
use App\Models\Central\Tenant;
use App\Models\Tenant\User;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/** Uses real PostgreSQL databases, because database-per-tenant isolation cannot be proven with fakes. */
abstract class TestCase extends BaseTestCase
{
    protected const PASSWORD = 'Test-password-1';

    /** Shop IDs by the short names that the tests use. */
    protected array $shops = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! str_ends_with(config('database.connections.central.database'), '_test')) {
            throw new RuntimeException('Refusing to run tests outside the test database.');
        }
        $this->dropTenantDatabases();
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        tenancy()->end();
        $this->dropTenantDatabases();
        parent::tearDown();
    }

    private function dropTenantDatabases(): void
    {
        DB::purge('tenant');
        // Test runs side by side have a prefix each, so none drops the databases of another.
        $prefix = config('tenancy.database.prefix');
        if (! str_starts_with($prefix, 'pos_test')) {
            throw new RuntimeException('Refusing to drop databases that are not for tests.');
        }
        foreach (DB::connection('central')->select('SELECT datname FROM pg_database WHERE starts_with(datname, ?)', [$prefix]) as $row) {
            DB::connection('central')->statement("DROP DATABASE \"$row->datname\" WITH (FORCE)");
        }
    }

    protected function plan(array $attributes = []): Plan
    {
        return Plan::create(['name' => 'Plan '.Str::random(5), 'monthly_price' => 100, 'annual_price' => 1000, ...$attributes]);
    }

    protected function tenant(string $slug, array $plan = []): Tenant
    {
        $provisioner = app(TenantProvisioner::class);
        $tenant = $provisioner->register([
            'name' => ucfirst($slug), 'company_name' => ucfirst($slug).' Trading',
            'contact_name' => 'Owner', 'contact_email' => "owner@$slug.test",
            'plan_id' => $this->plan($plan)->id, 'billing_cycle' => 'monthly',
        ]);
        $this->shops[$slug] = $tenant->shop_id;
        $this->assertNotNull($provisioner->provision($tenant));
        $tenant->run(fn () => User::where('is_owner', true)->first()->update(['password' => self::PASSWORD]));

        return $tenant->fresh();
    }

    protected function adminToken(): string
    {
        $admin = SuperAdmin::firstOrCreate(['email' => 'admin@platform.test'], ['name' => 'Admin', 'password' => self::PASSWORD]);

        return $admin->createToken('test')->plainTextToken;
    }

    /** Calls the API the way the app does: with the Shop ID (none for Super Admin), a token and nothing remembered between calls. */
    protected function api(?string $shop, string $method, string $path, array $data = [], ?string $token = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->json($method, "/api/v1/$path", $data, [
            ...($shop !== null ? ['X-Shop-Id' => (string) ($this->shops[$shop] ?? $shop)] : []),
            ...($token ? ['Authorization' => "Bearer $token"] : []),
        ]);
    }

    protected function login(string $slug, string $login): string
    {
        return $this->api($slug, 'POST', 'login', ['login' => $login, 'password' => self::PASSWORD])->assertOk()->json('token');
    }

    protected function ownerToken(string $slug): string
    {
        return $this->login($slug, "owner@$slug.test");
    }
}
