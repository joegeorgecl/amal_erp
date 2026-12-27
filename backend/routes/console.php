<?php

use App\Models\Central\SuperAdmin;
use App\Models\Tenant\Company;
use App\Services\Companies\CompanySetup;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Creates a Super Admin without ever putting the password on the command line.
Artisan::command('platform:create-admin {email} {name}', function (string $email, string $name) {
    $password = $this->secret('Password (at least 12 characters)');
    if (strlen((string) $password) < 12) {
        $this->error('The password is too short.');

        return 1;
    }
    SuperAdmin::create(['email' => strtolower($email), 'name' => $name, 'password' => $password]);
    $this->info('Super Admin created.');
})->purpose('Create a platform Super Admin');

// Fills in missing starter data. Run for every customer with: php artisan tenants:run companies:setup
Artisan::command('companies:setup', function (CompanySetup $setup) {
    Company::each(fn ($company) => $setup->run($company));
    $this->info('Companies are set up.');
})->purpose('Add missing starter data to existing companies');
