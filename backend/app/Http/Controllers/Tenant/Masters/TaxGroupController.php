<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\TaxGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class TaxGroupController extends MasterController
{
    protected string $model = TaxGroup::class;

    protected string $viewPermission = 'products.view';

    protected string $managePermission = 'settings.manage';

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            ...$this->names(),
            'name' => ['required', 'string', 'max:150', $this->unique('name', $companyId, $record)],
            'category' => 'required|in:S,Z,E,O',
            'rate' => ['required', 'numeric', 'between:0,100', 'decimal:0,3', fn ($a, $v, $fail) => ($request->input('category') === 'S') !== ((float) $v > 0)
                ? $fail('Only the standard category has a rate above 0.') : null],
            'exemption_reason' => 'nullable|string|max:255',
        ];
    }
}
