<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\Unit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class UnitController extends MasterController
{
    protected string $model = Unit::class;

    protected string $viewPermission = 'products.view';

    protected string $managePermission = 'products.manage';

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            ...$this->names(),
            'name' => ['required', 'string', 'max:150', $this->unique('name', $companyId, $record)],
            'code' => ['required', 'string', 'max:10', $this->unique('code', $companyId, $record)],
            'unit_group_id' => ['required', 'integer', $this->ref('unit_groups', $companyId)],
            'factor' => 'nullable|numeric|gt:0|max:999999999|decimal:0,6',
            'allows_decimals' => 'boolean',
        ];
    }
}
