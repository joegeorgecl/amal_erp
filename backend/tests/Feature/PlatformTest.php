<?php

namespace Tests\Feature;

use App\Models\Central\SuperAdmin;
use App\Models\Central\Tenant;
use App\Models\Tenant\Company;
use App\Models\Tenant\Product;
use App\Models\Tenant\TaxGroup;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformTest extends TestCase
{
    private const ADMIN = null;

    private function payload(array $override = []): array
    {
        return [
            'name' => 'Green Mart', 'company_name' => 'Green Mart LLC', 'country' => 'SA', 'contact_name' => 'Sara',
            'contact_email' => 'sara@greenmart.test', 'plan_id' => $this->plan(['trial_days' => 14])->id, 'billing_cycle' => 'monthly', ...$override,
        ];
    }

    public function test_super_admin_creates_a_tenant_and_the_owner_activates_and_signs_in(): void
    {
        $res = $this->api(self::ADMIN, 'POST', 'platform/tenants', $this->payload(), $this->adminToken())->assertCreated();
        $res->assertJsonPath('tenant.status', 'active')->assertJsonPath('tenant.subscription.status', 'trial')
            ->assertJsonPath('tenant.usage', ['companies' => 1, 'branches' => 1, 'users' => 1]);
        $database = Tenant::first()->database()->getName();
        $this->assertNotEmpty(DB::connection('central')->select('SELECT 1 FROM pg_database WHERE datname = ?', [$database]));

        $shop = $res->assertJsonPath('tenant.shop_id', 1001)->json('tenant.shop_id');
        $this->assertStringStartsWith("/activate#$shop.", $res->json('activation_url'));
        $this->shops['greenmart'] = $shop;
        $token = explode('.', $res->json('activation_url'))[1];
        $activate = ['token' => $token, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->api('greenmart', 'POST', 'activate', $activate)->assertOk();
        $this->api('greenmart', 'POST', 'activate', $activate)->assertJsonPath('code', 'invalid_link'); // single use

        $owner = $this->login('greenmart', 'sara@greenmart.test');
        $this->api('greenmart', 'GET', 'companies', [], $owner)->assertOk()->assertJsonPath('data.0.name', 'Green Mart LLC');

        // Once the owner is active, platform staff can no longer obtain a link into the account.
        $id = $res->json('tenant.id');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$id/activation-link", [], $this->adminToken())->assertJsonPath('code', 'owner_already_active');
    }

    public function test_the_country_sets_the_currency_and_vat_of_the_first_company(): void
    {
        $token = $this->adminToken();
        foreach ([null, 'IN', 'XX'] as $wrong) {
            $this->api(self::ADMIN, 'POST', 'platform/tenants', $this->payload(['country' => $wrong]), $token)->assertJsonValidationErrorFor('country');
        }
        foreach (['SA' => ['SAR', 15], 'AE' => ['AED', 5], 'OM' => ['OMR', 5], 'BH' => ['BHD', 10], 'KW' => ['KWD', 0], 'QA' => ['QAR', 0]] as $country => [$currency, $rate]) {
            $id = $this->api(self::ADMIN, 'POST', 'platform/tenants', $this->payload(['country' => $country]), $token)->assertCreated()->json('tenant.id');
            Tenant::find($id)->run(function () use ($country, $currency, $rate) {
                $company = Company::sole();
                $this->assertSame([$country, $currency], [$company->country_code, $company->currency]);
                $this->assertEquals($rate, TaxGroup::max('rate'));
                $this->assertEquals($rate, Product::where('system_key', 'delivery')->sole()->taxGroup->rate);
            });
        }
    }

    public function test_failed_provisioning_is_recorded_and_can_be_retried(): void
    {
        $provisioner = app(TenantProvisioner::class);
        $tenant = $provisioner->register($this->payload());
        $this->shops['greenmart'] = $tenant->shop_id;
        $real = config('tenancy.migration_parameters');
        config(['tenancy.migration_parameters' => [...$real, '--path' => [base_path('tests/fixtures/broken-migrations')]]]);
        $this->assertNull($provisioner->provision($tenant));
        $this->assertSame('failed', $tenant->fresh()->status);
        $this->assertDatabaseHas('tenant_provisioning_logs', ['tenant_id' => $tenant->id, 'operation' => 'run_migrations', 'status' => 'failed']);
        $this->api('greenmart', 'POST', 'login', ['login' => 'x', 'password' => 'x'])->assertStatus(503);

        config(['tenancy.migration_parameters' => $real]);
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/retry", [], $this->adminToken())
            ->assertOk()->assertJsonPath('tenant.status', 'active')->assertJsonPath('tenant.usage.companies', 1);
    }

    public function test_suspending_blocks_the_business_and_reactivating_restores_it(): void
    {
        $tenant = $this->tenant('alpha');
        $owner = $this->ownerToken('alpha');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/status", ['status' => 'suspended'], $this->adminToken())->assertOk();
        $this->api('alpha', 'GET', 'companies', [], $owner)->assertForbidden()->assertJsonPath('code', 'tenant_suspended');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/status", ['status' => 'active'], $this->adminToken())->assertOk();
        $this->api('alpha', 'GET', 'companies', [], $owner)->assertOk();
        $this->assertDatabaseHas('platform_activity_logs', ['action' => 'tenant.status_changed', 'tenant_id' => $tenant->id]);
    }

    public function test_platform_api_needs_an_active_super_admin(): void
    {
        $this->tenant('alpha');
        $this->api(self::ADMIN, 'GET', 'platform/tenants')->assertUnauthorized();
        $owner = $this->ownerToken('alpha');
        $this->api(self::ADMIN, 'GET', 'platform/tenants', [], $owner)->assertUnauthorized();
        $this->api('alpha', 'GET', 'platform/tenants', [], $owner)->assertUnauthorized();
        $this->api('alpha', 'GET', 'companies', [], $this->adminToken())->assertUnauthorized();
        $this->api(self::ADMIN, 'GET', 'platform/tenants?search='.$this->shops['alpha'], [], $this->adminToken())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.shop_id', $this->shops['alpha']);
        $this->api(self::ADMIN, 'GET', 'platform/dashboard', [], $this->adminToken())->assertOk()->assertJsonPath('monthly_revenue.SAR', '100.00');

        $token = $this->adminToken();
        SuperAdmin::first()->update(['is_active' => false]);
        $this->api(self::ADMIN, 'GET', 'platform/tenants', [], $token)->assertUnauthorized();
    }

    public function test_login_attempts_are_limited(): void
    {
        $this->tenant('alpha');
        for ($i = 0; $i < 5; $i++) {
            $this->api('alpha', 'POST', 'login', ['login' => 'owner@alpha.test', 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->api('alpha', 'POST', 'login', ['login' => 'owner@alpha.test', 'password' => self::PASSWORD])->assertTooManyRequests();
    }
}
