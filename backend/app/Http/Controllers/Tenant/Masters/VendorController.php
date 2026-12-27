<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Models\Tenant\Vendor;

class VendorController extends PartyController
{
    protected string $model = Vendor::class;

    protected string $viewPermission = 'suppliers.view';

    protected string $managePermission = 'suppliers.manage';

    protected string $codePrefix = 'V';
}
