<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Models\Tenant\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CustomerController extends PartyController
{
    protected string $model = Customer::class;

    protected string $viewPermission = 'customers.view';

    protected string $managePermission = 'customers.manage';

    protected bool $branchStaffMayManage = true; // customers are registered at the counter

    protected string $codePrefix = 'C';

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            ...parent::rules($request, $companyId, $record),
            'type' => 'required|in:B2B,B2C',
            'price_level' => 'required|in:retail,wholesale',
            'credit_limit' => 'nullable|numeric|min:0|max:999999999|decimal:0,3',
        ];
    }

    protected function check(array $data, int $companyId, ?Model $record): void
    {
        if ($record?->is_walk_in && (! ($data['is_active'] ?? true) || $data['type'] !== 'B2C')) {
            throw ValidationException::withMessages(['name' => 'The walk-in customer is needed for cash sales and must stay active and B2C.']);
        }
    }
}
