<?php

namespace Database\Seeders;

use App\Models\Central\Plan;
use App\Models\Central\SuperAdmin;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Local development data. Production uses "php artisan platform:create-admin" instead. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('This seeder is for local development only.');
        }

        // Placeholder prices and limits: set the real ones on the Plans page.
        Plan::firstOrCreate(['name' => 'Basic'], ['monthly_price' => 99, 'annual_price' => 990, 'trial_days' => 14, 'max_companies' => 1, 'max_branches' => 2, 'max_users' => 5]);
        Plan::firstOrCreate(['name' => 'Professional'], ['monthly_price' => 249, 'annual_price' => 2490, 'trial_days' => 14, 'max_companies' => 3, 'max_branches' => 10, 'max_users' => 50]);
        Plan::firstOrCreate(['name' => 'Enterprise'], ['monthly_price' => 599, 'annual_price' => 5990, 'trial_days' => 14]);

        SuperAdmin::firstOrCreate(
            ['email' => env('DEV_ADMIN_EMAIL')],
            ['name' => 'Super Admin', 'password' => env('DEV_ADMIN_PASSWORD')],
        );
    }
}
