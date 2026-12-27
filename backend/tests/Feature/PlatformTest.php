<?php

namespace Tests\Feature;

use App\Models\Central\SuperAdmin;
use App\Models\Central\Tenant;
use App\Services\Tenancy\TenantProvisioner;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PlatformTest extends TestCase
{
    private const ADMIN = 'admin.localhost';

    private function payload(array $override = []): array
    {
        return [
            'name' => 'Green Mart', 'company_name' => 'Green Mart LLC', 'slug' => 'greenmart', 'contact_name' => 'Sara',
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

        [, $token] = explode('#', $res->json('activation_url'));
        $activate = ['token' => $token, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->api('greenmart.localhost', 'POST', 'activate', $activate)->assertOk();
        $this->api('greenmart.localhost', 'POST', 'activate', $activate)->assertJsonPath('code', 'invalid_link'); // single use

        $owner = $this->login('greenmart', 'sara@greenmart.test');
        $this->api('greenmart.localhost', 'GET', 'companies', [], $owner)->assertOk()->assertJsonPath('data.0.name', 'Green Mart LLC');

        // Once the owner is active, platform staff can no longer obtain a link into the account.
        $id = $res->json('tenant.id');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$id/activation-link", [], $this->adminToken())->assertJsonPath('code', 'owner_already_active');
    }

    public function test_failed_provisioning_is_recorded_and_can_be_retried(): void
    {
        $provisioner = app(TenantProvisioner::class);
        $tenant = $provisioner->register($this->payload());
        $real = config('tenancy.migration_parameters');
        config(['tenancy.migration_parameters' => [...$real, '--path' => [base_path('tests/fixtures/broken-migrations')]]]);
        $this->assertNull($provisioner->provision($tenant));
        $this->assertSame('failed', $tenant->fresh()->status);
        $this->assertDatabaseHas('tenant_provisioning_logs', ['tenant_id' => $tenant->id, 'operation' => 'run_migrations', 'status' => 'failed']);
        $this->api('greenmart.localhost', 'POST', 'login', ['login' => 'x', 'password' => 'x'])->assertStatus(503);

        config(['tenancy.migration_parameters' => $real]);
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/retry", [], $this->adminToken())
            ->assertOk()->assertJsonPath('tenant.status', 'active')->assertJsonPath('tenant.usage.companies', 1);
    }

    public function test_suspending_blocks_the_business_and_reactivating_restores_it(): void
    {
        $tenant = $this->tenant('alpha');
        $owner = $this->ownerToken('alpha');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/status", ['status' => 'suspended'], $this->adminToken())->assertOk();
        $this->api('alpha.localhost', 'GET', 'companies', [], $owner)->assertForbidden()->assertJsonPath('code', 'tenant_suspended');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/status", ['status' => 'active'], $this->adminToken())->assertOk();
        $this->api('alpha.localhost', 'GET', 'companies', [], $owner)->assertOk();
        $this->assertDatabaseHas('platform_activity_logs', ['action' => 'tenant.status_changed', 'tenant_id' => $tenant->id]);
    }

    public function test_addresses_are_unique_and_reserved_names_are_refused(): void
    {
        $this->tenant('alpha');
        foreach (['alpha', 'admin', 'Bad_Name', '-x'] as $slug) {
            $this->api(self::ADMIN, 'POST', 'platform/tenants', $this->payload(['slug' => $slug, 'plan_id' => 1]), $this->adminToken())->assertJsonValidationErrorFor('slug');
        }
    }

    public function test_a_custom_domain_works_only_after_verification(): void
    {
        $tenant = $this->tenant('alpha');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/domains", ['domain' => 'pos.alpha-shop.com'], $this->adminToken())->assertCreated();
        $this->api('pos.alpha-shop.com', 'POST', 'login', ['login' => 'x', 'password' => 'x'])->assertNotFound();
        $tenant->domains()->where('domain', 'pos.alpha-shop.com')->update(['verification_status' => 'verified']);
        $this->api('pos.alpha-shop.com', 'POST', 'login', ['login' => 'owner@alpha.test', 'password' => self::PASSWORD])->assertOk();
    }

    public function test_certificates_are_only_allowed_for_our_addresses(): void
    {
        $this->tenant('alpha');
        foreach (['admin.localhost' => 200, 'alpha.localhost' => 200, 'ALPHA.localhost' => 200, 'other.localhost' => 404, '' => 404] as $domain => $status) {
            $this->get("http://127.0.0.1/tls-check?domain=$domain")->assertStatus($status);
        }
    }

    public function test_platform_api_needs_an_active_super_admin_on_the_central_domain(): void
    {
        $this->tenant('alpha');
        $this->api(self::ADMIN, 'GET', 'platform/tenants')->assertUnauthorized();
        $this->api('alpha.localhost', 'GET', 'platform/tenants', [], $this->adminToken())->assertNotFound();
        $this->api(self::ADMIN, 'GET', 'platform/tenants', [], $this->ownerToken('alpha'))->assertUnauthorized();
        $this->api(self::ADMIN, 'GET', 'platform/dashboard', [], $this->adminToken())->assertOk()->assertJsonPath('monthly_revenue.SAR', '100.00');

        $token = $this->adminToken();
        SuperAdmin::first()->update(['is_active' => false]);
        $this->api(self::ADMIN, 'GET', 'platform/tenants', [], $token)->assertUnauthorized();
    }

    public function test_login_attempts_are_limited(): void
    {
        $this->tenant('alpha');
        for ($i = 0; $i < 5; $i++) {
            $this->api('alpha.localhost', 'POST', 'login', ['login' => 'owner@alpha.test', 'password' => 'wrong'])->assertUnprocessable();
        }
        $this->api('alpha.localhost', 'POST', 'login', ['login' => 'owner@alpha.test', 'password' => self::PASSWORD])->assertTooManyRequests();
    }
}
