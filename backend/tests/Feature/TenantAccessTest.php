<?php

namespace Tests\Feature;

use App\Models\Central\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\Role;
use App\Models\Tenant\RoleAssignment;
use App\Models\Tenant\User;
use Illuminate\Database\QueryException;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TenantAccessTest extends TestCase
{
    /** One business: company 1 with branches Riyadh and Jeddah, company 2 with branch Dammam, and staff at each level. */
    private function business(array $plan = []): array
    {
        $tenant = $this->tenant('alpha', $plan);

        return $tenant->run(function () {
            $c1 = Company::first();
            $c2 = Company::create(['name' => 'Second Co']);
            $riyadh = $c1->branches()->create(['code' => 'RUH', 'name' => 'Riyadh']);
            $jeddah = $c1->branches()->create(['code' => 'JED', 'name' => 'Jeddah']);
            $dammam = $c2->branches()->create(['code' => 'DMM', 'name' => 'Dammam']);
            $role = fn ($name) => Role::where('name', $name)->first()->id;
            $user = function (string $name, int $roleId, ?int $company, ?int $branch = null) {
                $u = User::create(['name' => $name, 'username' => $name, 'employee_code' => $name, 'password' => self::PASSWORD]);
                $u->assignments()->create(['role_id' => $roleId, 'company_id' => $company, 'branch_id' => $branch]);

                return $u->id;
            };

            // A branch manager who may also run their own team.
            $lead = Role::create(['name' => 'Branch Lead']);
            $lead->syncPermissions(['employees.view', 'employees.manage', 'employees.assign_roles', 'branches.view', 'branches.manage', ...Role::where('name', 'Cashier')->first()->permissions()]);

            return [
                'main' => $c1->branches()->where('code', 'MAIN')->first()->id, 'c1' => $c1->id, 'c2' => $c2->id, 'riyadh' => $riyadh->id, 'jeddah' => $jeddah->id, 'dammam' => $dammam->id,
                'admin_role' => $role('Company Administrator'), 'cashier_role' => $role('Cashier'), 'lead_role' => $lead->id,
                'companyadmin' => $user('companyadmin', $role('Company Administrator'), $c1->id),
                'lead' => $user('lead', $lead->id, $c1->id, $riyadh->id),
                'cashier' => $user('cashier', $role('Cashier'), $c1->id, $riyadh->id),
                'jeddahcashier' => $user('jeddahcashier', $role('Cashier'), $c1->id, $jeddah->id),
            ];
        });
    }

    private function call_(string $method, string $path, array $data, string $token): TestResponse
    {
        return $this->api('alpha', $method, $path, $data, $token);
    }

    private function employee(string $name, array $assignments): array
    {
        return ['name' => $name, 'username' => $name, 'employee_code' => $name, 'assignments' => $assignments];
    }

    public function test_one_tenant_cannot_reach_another(): void
    {
        $this->tenant('alpha');
        $this->tenant('beta');
        $alpha = $this->ownerToken('alpha');
        $this->api('alpha', 'GET', 'companies', [], $alpha)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Alpha Trading');
        // Alpha's token and password are worth nothing with Beta's Shop ID, even though both tokens have the same number.
        $this->ownerToken('beta');
        $this->api('beta', 'GET', 'companies', [], $alpha)->assertUnauthorized();
        $this->api('beta', 'POST', 'login', ['login' => 'owner@alpha.test', 'password' => self::PASSWORD])->assertUnprocessable();
        $this->api('alpha', 'GET', 'companies')->assertUnauthorized();
        foreach (['9999', '', '0', '-1', '1001 OR 1=1', '99999999999999', 'alpha-shop'] as $wrong) {
            $this->api($wrong, 'GET', 'companies', [], $alpha)->assertNotFound()->assertJsonPath('code', 'tenant_not_found');
        }
        $this->api(null, 'GET', 'companies', [], $alpha)->assertNotFound();
        $this->assertSame(1, $this->shops['beta'] - $this->shops['alpha']);
    }

    public function test_owner_manages_companies_branches_and_employees(): void
    {
        $this->tenant('alpha');
        $owner = $this->ownerToken('alpha');
        $company = ['name' => 'ABC', 'name_ar' => 'شركة', 'country_code' => 'SA', 'currency' => 'SAR', 'financial_year_start_month' => 1];
        $this->call_('POST', 'companies', [...$company, 'vat_number' => '123'], $owner)->assertJsonValidationErrorFor('vat_number');
        $id = $this->call_('POST', 'companies', [...$company, 'vat_number' => '300000000000003'], $owner)->assertCreated()->json('id');
        $branch = $this->call_('POST', 'branches', ['company_id' => $id, 'code' => 'RUH', 'name' => 'Riyadh'], $owner)->assertCreated()->json('id');
        $this->call_('POST', 'branches', ['company_id' => $id, 'code' => 'RUH', 'name' => 'Again'], $owner)->assertJsonValidationErrorFor('code');
        $role = $this->call_('POST', 'roles', ['name' => 'Senior Cashier', 'permissions' => ['sales.create', 'sales.return']], $owner)->assertCreated()->json('id');

        $res = $this->call_('POST', 'employees', $this->employee('ali', [['role_id' => $role, 'branch_id' => $branch]]), $owner)->assertCreated();
        $res->assertJsonPath('employee.assignments.0.company_id', $id)->assertJsonPath('employee.activated', false);
        $token = explode('.', $res->json('activation_url'))[1];
        $this->api('alpha', 'POST', 'activate', ['token' => $token, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertOk();
        $this->call_('GET', 'user', [], $this->login('alpha', 'ali'))->assertJsonPath('permissions', ['sales.create', 'sales.return']);
        $this->assertContains('role', array_column($this->call_('GET', 'audit-logs', [], $owner)->json('data'), 'entity_type'));
    }

    public function test_a_company_always_keeps_one_active_branch(): void
    {
        $this->tenant('alpha');
        $owner = $this->ownerToken('alpha');
        $main = $this->call_('GET', 'branches', [], $owner)->assertJsonCount(1, 'data')->json('data.0');
        $off = ['code' => $main['code'], 'name' => $main['name'], 'is_active' => false];
        $this->call_('PUT', "branches/$main[id]", $off, $owner)->assertJsonPath('code', 'last_branch');
        $this->call_('PUT', "branches/$main[id]", [...$off, 'is_active' => true, 'name' => 'Shop'], $owner)->assertOk();

        $second = ['company_id' => $main['company_id'], 'code' => 'TWO', 'name' => 'Second'];
        $id = $this->call_('POST', 'branches', $second, $owner)->assertCreated()->json('id');
        $this->call_('PUT', "branches/$main[id]", $off, $owner)->assertOk();
        $this->call_('PUT', "branches/$id", [...$second, 'is_active' => false], $owner)->assertJsonPath('code', 'last_branch');
    }

    public function test_staff_see_only_their_own_company_and_branch(): void
    {
        $b = $this->business();
        $cashier = $this->login('alpha', 'cashier');
        $this->assertSame([$b['riyadh']], array_column($this->call_('GET', 'branches', [], $cashier)->json('data'), 'id'));
        $company = $this->call_('GET', 'companies', [], $cashier)->assertJsonCount(1, 'data')->json('data.0');
        $this->assertArrayNotHasKey('vat_number', $company);
        $this->call_('GET', 'employees', [], $cashier)->assertForbidden();
        $this->call_('GET', 'audit-logs', [], $cashier)->assertForbidden();
        $this->call_('GET', 'roles', [], $cashier)->assertForbidden();

        $lead = $this->login('alpha', 'lead');
        $this->assertEqualsCanonicalizing(['lead', 'cashier'], array_column($this->call_('GET', 'employees', [], $lead)->json('data'), 'username'));

        $admin = $this->login('alpha', 'companyadmin');
        $this->assertEqualsCanonicalizing([$b['main'], $b['riyadh'], $b['jeddah']], array_column($this->call_('GET', 'branches', [], $admin)->json('data'), 'id'));
        $this->call_('GET', 'companies', [], $admin)->assertJsonCount(1, 'data');
    }

    public function test_changes_outside_the_scope_are_rejected(): void
    {
        $b = $this->business();
        $lead = $this->login('alpha', 'lead');
        $branch = ['code' => 'X', 'name' => 'X'];
        $this->call_('PUT', "branches/{$b['riyadh']}", $branch, $lead)->assertOk();
        $this->call_('PUT', "branches/{$b['jeddah']}", $branch, $lead)->assertForbidden();
        $this->call_('POST', 'branches', [...$branch, 'company_id' => $b['c1']], $lead)->assertForbidden();

        $admin = $this->login('alpha', 'companyadmin');
        $company = ['name' => 'Renamed', 'country_code' => 'SA', 'currency' => 'SAR', 'financial_year_start_month' => 1];
        $this->call_('PUT', "companies/{$b['c1']}", $company, $admin)->assertOk();
        $this->call_('PUT', "companies/{$b['c2']}", $company, $admin)->assertForbidden();
        $this->call_('POST', 'companies', $company, $admin)->assertForbidden();
        $this->call_('PUT', "branches/{$b['dammam']}", $branch, $admin)->assertForbidden();
    }

    public function test_nobody_can_hand_out_more_than_they_have(): void
    {
        $b = $this->business();
        $lead = $this->login('alpha', 'lead');
        $at = fn ($role, $company = null, $branch = null) => [['role_id' => $role, 'company_id' => $company, 'branch_id' => $branch]];

        $this->call_('POST', 'employees', $this->employee('ok', $at($b['cashier_role'], null, $b['riyadh'])), $lead)->assertCreated();
        $this->call_('POST', 'employees', $this->employee('e1', $at($b['admin_role'], null, $b['riyadh'])), $lead)->assertForbidden();
        $this->call_('POST', 'employees', $this->employee('e2', $at($b['cashier_role'], null, $b['jeddah'])), $lead)->assertForbidden();
        $this->call_('POST', 'employees', $this->employee('e3', $at($b['cashier_role'], $b['c1'])), $lead)->assertForbidden();
        $this->call_('POST', 'employees', $this->employee('e4', $at($b['cashier_role'])), $lead)->assertForbidden();
        // A branch cannot be smuggled in under another company.
        $this->call_('POST', 'employees', $this->employee('e5', $at($b['cashier_role'], $b['c1'], $b['dammam'])), $lead)->assertJsonValidationErrorFor('assignments.0');

        $admin = $this->login('alpha', 'companyadmin');
        $this->call_('POST', 'employees', $this->employee('e6', $at($b['admin_role'])), $admin)->assertForbidden();
        $this->call_('POST', 'employees', $this->employee('e7', $at($b['admin_role'], $b['c2'])), $admin)->assertForbidden();
        $this->call_('POST', 'employees', [...$this->employee('e8', $at($b['cashier_role'], $b['c1'])), 'is_owner' => true], $admin)->assertCreated()->assertJsonPath('employee.is_owner', false);
    }

    public function test_accounts_with_more_access_cannot_be_taken_over(): void
    {
        $b = $this->business();
        $lead = $this->login('alpha', 'lead');
        $this->call_('POST', "employees/{$b['cashier']}/activation-link", [], $lead)->assertOk();
        foreach (['companyadmin', 'jeddahcashier'] as $target) {
            $this->call_('POST', "employees/{$b[$target]}/activation-link", [], $lead)->assertForbidden();
        }
        $owner = $this->call_('GET', 'user', [], $this->ownerToken('alpha'))->json('id');
        $admin = $this->login('alpha', 'companyadmin');
        $this->call_('POST', "employees/$owner/activation-link", [], $admin)->assertForbidden();

        // Nobody changes their own roles, not even to equal ones.
        $self = $this->employee('lead', [['role_id' => $b['cashier_role'], 'branch_id' => $b['riyadh']]]);
        $this->call_('PUT', "employees/{$b['lead']}", $self, $lead)->assertForbidden();
    }

    public function test_roles_can_only_contain_permissions_the_editor_holds(): void
    {
        $b = $this->business();
        $admin = $this->login('alpha', 'companyadmin');
        $this->call_('POST', 'roles', ['name' => 'Mine', 'company_id' => $b['c1'], 'permissions' => ['sales.create']], $admin)->assertCreated();
        $this->call_('POST', 'roles', ['name' => 'Theirs', 'company_id' => $b['c2'], 'permissions' => ['sales.create']], $admin)->assertForbidden();
        // Shared roles affect every company, so a single company's administrator cannot change them.
        $this->call_('PUT', "roles/{$b['cashier_role']}", ['name' => 'Cashier', 'permissions' => ['companies.manage']], $admin)->assertForbidden();
        $this->call_('PUT', "roles/{$b['cashier_role']}", ['name' => 'Cashier', 'permissions' => ['platform.everything']], $this->ownerToken('alpha'))->assertJsonValidationErrorFor('permissions.0');
        $this->call_('DELETE', "roles/{$b['cashier_role']}", [], $this->ownerToken('alpha'))->assertStatus(409);
    }

    public function test_deactivating_an_employee_ends_their_sessions(): void
    {
        $b = $this->business();
        $cashier = $this->login('alpha', 'cashier');
        $data = [...$this->employee('cashier', [['role_id' => $b['cashier_role'], 'branch_id' => $b['riyadh']]]), 'is_active' => false];
        $this->call_('PUT', "employees/{$b['cashier']}", $data, $this->login('alpha', 'lead'))->assertOk();
        $this->call_('GET', 'user', [], $cashier)->assertUnauthorized();
        $this->api('alpha', 'POST', 'login', ['login' => 'cashier', 'password' => self::PASSWORD])->assertUnprocessable();
    }

    public function test_plan_limits_and_expiry_are_enforced(): void
    {
        $tenant = $this->tenant('alpha', ['max_companies' => 1, 'max_branches' => 2, 'max_users' => 1]);
        $owner = $this->ownerToken('alpha');
        $company = $this->call_('GET', 'companies', [], $owner)->json('data.0.id');
        $this->call_('POST', 'companies', ['name' => 'B', 'country_code' => 'SA', 'currency' => 'SAR', 'financial_year_start_month' => 1], $owner)->assertJsonPath('code', 'plan_limit');
        $first = $this->call_('POST', 'branches', ['company_id' => $company, 'code' => 'A', 'name' => 'A'], $owner)->assertCreated()->json('id');
        $this->call_('POST', 'branches', ['company_id' => $company, 'code' => 'B', 'name' => 'B'], $owner)->assertJsonPath('code', 'plan_limit');

        // Deactivate, add another, then reactivating the first must not exceed the limit.
        $this->call_('PUT', "branches/$first", ['code' => 'A', 'name' => 'A', 'is_active' => false], $owner)->assertOk();
        $this->call_('POST', 'branches', ['company_id' => $company, 'code' => 'B', 'name' => 'B'], $owner)->assertCreated();
        $this->call_('PUT', "branches/$first", ['code' => 'A', 'name' => 'A', 'is_active' => true], $owner)->assertJsonPath('code', 'plan_limit');

        $tenant->subscription->update(['expires_at' => now()->subDays(4)]); // after the extra days
        $this->call_('GET', 'branches', [], $owner)->assertOk();
        $this->call_('PUT', "branches/$first", ['code' => 'A', 'name' => 'Z'], $owner)->assertStatus(402);
    }

    public function test_database_refuses_an_assignment_whose_branch_is_in_another_company(): void
    {
        $b = $this->business();
        $this->expectException(QueryException::class);
        Tenant::first()->run(fn () => RoleAssignment::create([
            'user_id' => $b['cashier'], 'role_id' => $b['cashier_role'], 'company_id' => $b['c2'], 'branch_id' => $b['riyadh'],
        ]));
    }
}
