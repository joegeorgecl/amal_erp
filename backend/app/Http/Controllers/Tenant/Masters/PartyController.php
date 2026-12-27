<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\Company;
use App\Services\Access\Scope;
use App\Services\Accounting\OpeningBalances;
use App\Services\Companies\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What customers and vendors have in common. */
abstract class PartyController extends MasterController
{
    protected array $search = ['name', 'name_ar', 'code', 'mobile', 'vat_number'];

    protected string $codePrefix;

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        $country = $request->input('country_code') ?: Company::whereKey($companyId)->value('country_code');

        return [
            ...$this->names(),
            'code' => ['nullable', 'string', 'max:30', $this->unique('code', $companyId, $record)],
            'vat_number' => ['nullable', 'string', 'max:50', fn ($a, $v, $fail) => $country === 'SA' && ! preg_match('/^3\d{13}3$/', $v)
                ? $fail('A Saudi VAT number has 15 digits and starts and ends with 3.') : null],
            'registration_number' => 'nullable|string|max:50',
            'mobile' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'building_number' => 'nullable|string|max:20',
            'street' => 'nullable|string|max:150',
            'district' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country_code' => 'nullable|string|size:2|uppercase',
            'credit_days' => 'nullable|integer|between:0,365',
        ];
    }

    public function openingBalance(Request $request, int $id, OpeningBalances $balances): JsonResponse
    {
        return response()->json($balances->current($this->bookkept($request, $id)));
    }

    public function setOpeningBalance(Request $request, int $id, OpeningBalances $balances): JsonResponse
    {
        $party = $this->bookkept($request, $id);
        $data = $request->validate([
            'amount' => 'required|numeric|min:0|max:999999999|decimal:0,3', 'advance' => 'required|boolean',
            'date' => 'required|date_format:Y-m-d|after:2000-01-01|before_or_equal:'.Company::findOrFail($party->company_id)->today(),
        ]);
        $balances->set($party, is_float($data['amount']) ? number_format($data['amount'], 3, '.', '') : (string) $data['amount'], (bool) $data['advance'], $data['date']);

        return response()->json($balances->current($party));
    }

    /** Opening balances go into the books, so they need the bookkeeper's permission and not only that for the customer list. */
    private function bookkept(Request $request, int $id): Model
    {
        $party = $this->model::find($id);
        if (! $party || ! $this->access->allows($request->user(), 'accounting.journal.post', Scope::company($party->company_id))) {
            $this->access->deny();
        }

        return $party;
    }

    protected function save(Model $record, array $data): Model
    {
        if (empty($data['code'])) {
            unset($data['code']);
            while (! $record->code) {
                $code = $this->codePrefix.str_pad((string) Sequence::next($data['company_id'], $record->getTable()), 5, '0', STR_PAD_LEFT);
                // Skip numbers that somebody already typed in by hand.
                if (! $this->model::where('company_id', $data['company_id'])->where('code', $code)->exists()) {
                    $record->code = $code;
                }
            }
        }

        return parent::save($record, $data);
    }
}
