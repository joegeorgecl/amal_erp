<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\UnitGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class UnitGroupController extends MasterController
{
    protected string $model = UnitGroup::class;

    protected string $viewPermission = 'products.view';

    protected string $managePermission = 'products.manage';

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [...$this->names(), 'name' => ['required', 'string', 'max:150', $this->unique('name', $companyId, $record)]];
    }
}
