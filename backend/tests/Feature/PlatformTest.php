<?php

namespace Tests\Feature;

use App\Models\Central\SuperAdmin;
use App\Models\Central\Tenant;
use App\Models\Tenant\Company;
use App\Models\Tenant\Product;
use App\Models\Tenant\TaxGroup;
use App\Models\Tenant\User;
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

    public function test_a_payment_extends_the_subscription_once_and_can_be_cancelled(): void
    {
        $this->travelTo('2027-01-10 08:00:00');
        $tenant = $this->tenant('alpha', ['trial_days' => 14, 'currency' => 'OMR']);
        $bigger = $this->plan(['name' => 'Bigger', 'max_companies' => 3]);
        $token = $this->adminToken();
        $owner = $this->ownerToken('alpha');
        $pay = ['plan_id' => $bigger->id, 'billing_cycle' => 'monthly', 'amount' => '12.500', 'currency' => 'OMR', 'method' => 'bank', 'reference' => 'TRX-9', 'paid_on' => '2027-01-10', 'current_end' => '2027-01-24', 'paid_until' => '2027-02-24'];
        $path = "platform/tenants/$tenant->id/payments";

        $this->api(self::ADMIN, 'POST', $path, [...$pay, 'amount' => '0'], $token)->assertJsonValidationErrorFor('amount');
        $this->api(self::ADMIN, 'POST', $path, [...$pay, 'paid_until' => '2027-01-24'], $token)->assertJsonPath('code', 'invalid_period');
        $first = $this->api(self::ADMIN, 'POST', $path, $pay, $token)->assertCreated()
            ->assertJsonPath('number', 'PAY-000001')->assertJsonPath('period_from', '2027-01-25')->assertJsonPath('period_to', '2027-02-24')->json('id');
        $this->api(self::ADMIN, 'POST', $path, $pay, $token)->assertStatus(409)->assertJsonPath('code', 'subscription_changed'); // the same again
        $this->api('alpha', 'GET', 'user', [], $owner)->assertJsonPath('subscription.state', 'active')->assertJsonPath('subscription.plan', 'Bigger')->assertJsonPath('subscription.ends_on', '2027-02-24')->assertJsonPath('subscription.remind', false);

        $this->api(self::ADMIN, 'POST', $path, [...$pay, 'amount' => '120', 'billing_cycle' => 'annual', 'current_end' => '2027-02-24', 'paid_until' => '2028-02-24'], $token)->assertCreated();
        $this->api(self::ADMIN, 'GET', 'platform/payments?search='.$this->shops['alpha'], [], $token)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('totals.OMR', '132.500');
        $this->api(self::ADMIN, 'GET', 'platform/payments?search=PAY-000001', [], $token)->assertJsonCount(1, 'data')->assertJsonPath('data.0.customer', 'Alpha');
        $this->api(self::ADMIN, 'GET', 'platform/dashboard', [], $token)->assertJsonPath('received_this_month.OMR', '132.500');

        // Cancelling the last payment goes back. Cancelling an older one leaves the dates for the user to decide.
        $this->api(self::ADMIN, 'POST', "platform/payments/$first/cancel", [], $token)->assertJsonValidationErrorFor('reason');
        $this->api(self::ADMIN, 'POST', "platform/payments/$first/cancel", ['reason' => 'Cheque bounced'], $token)->assertOk()->assertJsonPath('subscription_restored', false);
        $this->assertSame('2028-02-24', $tenant->subscription->fresh()->expires_at->toDateString());
        $this->api(self::ADMIN, 'POST', 'platform/payments/'.($first + 1).'/cancel', ['reason' => 'Mistake'], $token)->assertOk()->assertJsonPath('subscription_restored', true);
        $this->api(self::ADMIN, 'POST', 'platform/payments/'.($first + 1).'/cancel', ['reason' => 'Mistake'], $token)->assertStatus(409);
        $sub = $tenant->subscription->fresh();
        $this->assertSame(['2027-02-24', 'monthly', 'active'], [$sub->expires_at->toDateString(), $sub->billing_cycle, $sub->status]);
        $this->api(self::ADMIN, 'GET', 'platform/payments', [], $token)->assertJsonCount(2, 'data')->assertJsonPath('totals', []);
    }

    public function test_customers_are_reminded_and_get_a_few_days_more(): void
    {
        $this->travelTo('2027-01-10 08:00:00');
        $tenant = $this->tenant('alpha');
        $token = $this->adminToken();
        $settings = ['business_name' => 'My Software', 'payment_instructions' => "Bank Muscat\nIBAN 123", 'grace_days' => 5];
        $this->api(self::ADMIN, 'PUT', 'platform/settings', $settings, $token)->assertOk()->assertJsonPath('grace_days', 5);
        $edit = fn (string $end, string $status = 'active') => $this->api(self::ADMIN, 'PUT', "platform/tenants/$tenant->id/subscription", ['plan_id' => $tenant->subscription->plan_id, 'billing_cycle' => 'monthly', 'status' => $status, 'expires_at' => $end], $token)->assertOk();
        $owner = $this->ownerToken('alpha');
        $write = fn () => $this->api('alpha', 'PUT', 'companies/999', [], $owner)->status();

        $edit('2027-01-20')->assertJsonPath('subscription.remind', false);
        $this->api(self::ADMIN, 'GET', 'platform/renewals', [], $token)->assertOk()->assertJsonCount(0, 'data');
        $edit('2027-01-15')->assertJsonPath('subscription.remind', true)->assertJsonPath('subscription.days_left', 5);
        $this->api(self::ADMIN, 'GET', 'platform/renewals', [], $token)->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Alpha');
        $edit('2027-01-10')->assertJsonPath('subscription.state', 'active'); // the last day counts
        $edit('2027-01-06')->assertJsonPath('subscription.state', 'grace')->assertJsonPath('subscription.works_until', '2027-01-11')->assertJsonPath('subscription.days_left', -4);
        $this->assertNotSame(402, $write());
        $edit('2027-01-04')->assertJsonPath('subscription.state', 'expired');
        $this->assertSame(402, $write());
        $edit('2027-01-09', 'trial')->assertJsonPath('subscription.state', 'expired'); // a trial ends on its day
        $this->assertSame(402, $write());

        // Bills made without internet while it was paid are still taken, later ones are not.
        $now = now()->getTimestampMs();
        $this->assertNotSame(402, $this->api('alpha', 'POST', 'offline-bills', ['sold_at' => $now - 2 * 86_400_000, 'sent_at' => $now], $owner)->status());
        $this->assertSame(402, $this->api('alpha', 'POST', 'offline-bills', ['sold_at' => $now - 3_600_000, 'sent_at' => $now], $owner)->status());

        // Paying after the end starts today. The owner sees it all, also while nothing can be changed.
        $this->api('alpha', 'GET', 'subscription', [], $owner)->assertOk()->assertJsonPath('state', 'expired')->assertJsonPath('seller.business_name', 'My Software')->assertJsonPath('usage.branches', 1)->assertJsonMissingPath('seller.grace_days');
        $this->api(self::ADMIN, 'POST', "platform/tenants/$tenant->id/payments", ['plan_id' => $tenant->subscription->plan_id, 'billing_cycle' => 'monthly', 'amount' => '100', 'currency' => 'SAR', 'method' => 'cash', 'note' => 'Private', 'paid_on' => '2027-01-10', 'current_end' => '2027-01-09', 'paid_until' => '2027-02-10'], $token)
            ->assertCreated()->assertJsonPath('period_from', '2027-01-10');
        $this->assertNotSame(402, $write());
        $this->api('alpha', 'GET', 'subscription', [], $owner)->assertJsonPath('state', 'active')->assertJsonCount(1, 'payments')->assertJsonMissingPath('payments.0.note');

        $tenant->run(fn () => User::create(['name' => 'Ali', 'username' => 'ali', 'employee_code' => 'E1', 'password' => self::PASSWORD]));
        $this->api('alpha', 'GET', 'subscription', [], $this->login('alpha', 'ali'))->assertForbidden();
        $this->api('alpha', 'GET', 'platform/payments', [], $owner)->assertUnauthorized();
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
