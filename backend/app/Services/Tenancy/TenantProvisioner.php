<?php

namespace App\Services\Tenancy;

use App\Models\Central\Plan;
use App\Models\Central\ProvisioningLog;
use App\Models\Central\Tenant;
use App\Models\Tenant\Company;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Services\Companies\CompanySetup;
use App\Support\ApiException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Creates a customer. CREATE DATABASE cannot run in a transaction, so every step can safely run again:
 * after a failure, provision() continues from whatever already exists.
 */
class TenantProvisioner
{
    public function register(array $data): Tenant
    {
        return DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($data) {
            $plan = Plan::findOrFail($data['plan_id']);

            $tenant = Tenant::create([
                'tenant_code' => 'T-'.Str::upper(Str::random(6)),
                'name' => $data['name'],
                'status' => 'provisioning',
                'contact_name' => $data['contact_name'],
                'contact_email' => Str::lower($data['contact_email']),
                'contact_phone' => $data['contact_phone'] ?? null,
                'initial_company_name' => $data['company_name'],
                'initial_country' => $data['country'] ?? 'SA',
            ]);

            $onTrial = $plan->trial_days > 0;
            $tenant->subscription()->create([
                'plan_id' => $plan->id,
                'billing_cycle' => $data['billing_cycle'],
                'status' => $onTrial ? 'trial' : 'active',
                'starts_at' => now(),
                'expires_at' => match (true) {
                    $onTrial => now()->addDays($plan->trial_days),
                    $data['billing_cycle'] === 'annual' => now()->addYear(),
                    default => now()->addMonthNoOverflow(),
                },
            ]);

            return $tenant->refresh(); // the database chose the Shop ID
        });
    }

    /** Runs the remaining steps. Returns the owner's activation link, or null if a step failed. */
    public function provision(Tenant $tenant): ?string
    {
        $lock = Cache::lock("provision:{$tenant->id}", 300);
        if (! $lock->get()) {
            throw new ApiException('provisioning_running', 'This tenant is already being set up.', 409);
        }

        try {
            $tenant->update(['status' => 'provisioning']);
            $this->step($tenant, 'create_database', fn () => $this->createDatabase($tenant));
            $this->step($tenant, 'run_migrations', fn () => $this->migrate($tenant));
            $token = $this->step($tenant, 'create_company_and_owner', fn () => $tenant->run(fn () => $this->seed($tenant)));
            $tenant->update(['status' => 'active']);

            return $tenant->activationPath($token);
        } catch (Throwable $e) {
            // The tenancy package does not switch back by itself when a migration throws.
            tenancy()->end();
            report($e);
            $tenant->update(['status' => 'failed']);

            return null;
        } finally {
            $lock->release();
        }
    }

    private function step(Tenant $tenant, string $operation, callable $work): mixed
    {
        try {
            $result = $work();
        } catch (Throwable $e) {
            ProvisioningLog::create(['tenant_id' => $tenant->id, 'operation' => $operation, 'status' => 'failed', 'error_message' => Str::limit($e->getMessage(), 1000)]);
            throw $e;
        }
        ProvisioningLog::create(['tenant_id' => $tenant->id, 'operation' => $operation, 'status' => 'completed']);

        return $result;
    }

    private function createDatabase(Tenant $tenant): void
    {
        $tenant->database()->makeCredentials();
        $manager = $tenant->database()->manager();
        if (! $manager->databaseExists($tenant->database()->getName())) {
            $manager->createDatabase($tenant);
        }
    }

    private function migrate(Tenant $tenant): void
    {
        if (Artisan::call('tenants:migrate', ['--tenants' => [$tenant->id]]) !== 0) {
            throw new RuntimeException('Tenant migrations failed: '.Artisan::output());
        }
    }

    private function seed(Tenant $tenant): string
    {
        return DB::transaction(function () use ($tenant) {
            if (! Company::exists()) {
                // The country decides the tax groups, so it must be right before the setup runs.
                $country = $tenant->initial_country ?? 'SA';
                app(CompanySetup::class)->run(Company::create([
                    'name' => $tenant->initial_company_name, 'country_code' => $country, 'currency' => config("company_defaults.currencies.$country"),
                ]));
            }

            foreach (config('permissions.starter_roles') as $name => $permissions) {
                $role = Role::firstOrCreate(['name' => $name, 'company_id' => null]);
                if ($role->wasRecentlyCreated) {
                    $role->syncPermissions($permissions === ['*'] ? AccessControl::allPermissions() : $permissions);
                }
            }

            $owner = User::where('is_owner', true)->first();
            if (! $owner) {
                $owner = new User([
                    'name' => $tenant->contact_name,
                    'username' => $tenant->contact_email,
                    'email' => $tenant->contact_email,
                    'phone' => $tenant->contact_phone,
                    'employee_code' => 'OWNER',
                ]);
                $owner->is_owner = true;
                $owner->save();
            }

            return $owner->issueActivationToken();
        });
    }
}
