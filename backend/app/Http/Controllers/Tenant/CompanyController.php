<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Company;
use App\Models\Tenant\JournalEntry;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Accounting\PostingService;
use App\Services\Companies\CompanySetup;
use App\Services\Tenancy\PlanLimits;
use App\Support\Iban;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanyController extends Controller
{
    public function __construct(private AccessControl $access, private PlanLimits $limits, private CompanySetup $setup) {}

    /** Everyone sees the companies they work in, because the company selector needs them. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('assignments');
        $query = Company::withCount('branches')->orderBy('name');
        if (! $user->is_owner && ! $user->assignments->contains(fn ($a) => $a->company_id === null)) {
            $query->whereIn('id', $user->assignments->pluck('company_id'));
        }

        return response()->json(['data' => $query->get()->map(fn (Company $c) => [
            // Branch staff get the name only; full registration details need companies.view.
            ...($this->access->allows($user, 'companies.view', Scope::company($c)) ? $c->toArray() : $c->only('id', 'name', 'name_ar', 'currency', 'sales_terms', 'is_active', 'round_to', 'round_mode', ...Company::BANK)),
            // What the user may do across this whole company, for showing and hiding buttons.
            'permissions' => array_values(array_filter(AccessControl::allPermissions(), fn ($p) => $this->access->allows($user, $p, Scope::company($c)))),
            'can_manage' => $this->access->allows($user, 'companies.manage', Scope::company($c)),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->access->authorize($request->user(), 'companies.manage', Scope::tenant());
        $data = $this->validated($request);

        $company = DB::transaction(function () use ($data) {
            if ($data['is_active'] ?? true) {
                $this->limits->assertCanAdd('companies');
            }
            $this->limits->assertCanAdd('branches'); // every company starts with a Main Branch
            $company = Company::create($data);
            $this->setup->run($company);
            AuditLog::record('created', $company, after: $company->toArray(), companyId: $company->id);

            return $company;
        });

        return response()->json($company, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $company = Company::findOrFail($id);
        $this->access->authorize($request->user(), 'companies.manage', Scope::company($company));
        $data = $this->validated($request);
        if ($data['currency'] !== $company->currency && JournalEntry::where('company_id', $company->id)->exists()) {
            throw ValidationException::withMessages(['currency' => 'The currency cannot change after the first posted transaction.']);
        }

        DB::transaction(function () use ($company, $data) {
            if (($data['is_active'] ?? false) && ! $company->is_active) {
                $this->limits->assertCanAdd('companies');
            }
            $company->fill($data);
            $changed = array_keys($company->getDirty());
            $before = array_intersect_key($company->getOriginal(), array_flip($changed));
            $company->save();
            if ($changed) {
                AuditLog::record('updated', $company, $before, $company->only($changed), $company->id);
            }
        });

        return response()->json($company);
    }

    private function validated(Request $request): array
    {
        if (is_string($request->input('bank_iban'))) {
            $request->merge(['bank_iban' => Iban::clean($request->input('bank_iban')) ?: null]);
        }

        return $request->validate([
            'name' => 'required|string|max:150',
            'name_ar' => 'nullable|string|max:150',
            'registration_number' => 'nullable|string|max:50',
            'vat_number' => [
                'nullable', 'string', 'max:50',
                // Saudi VAT numbers are 15 digits that start and end with 3.
                fn ($attribute, $value, $fail) => $request->input('country_code') === 'SA' && ! preg_match('/^3\d{13}3$/', $value)
                    ? $fail('A Saudi VAT number has 15 digits and starts and ends with 3.') : null,
            ],
            'country_code' => 'required|string|size:2|uppercase',
            'currency' => 'required|string|size:3|uppercase',
            'financial_year_start_month' => 'required|integer|between:1,12',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:150',
            'sales_terms' => 'nullable|string|max:2000',
            'bank_name' => 'nullable|string|max:100',
            'bank_account_name' => 'nullable|string|max:150',
            'bank_account_number' => 'nullable|string|max:40',
            'bank_iban' => ['nullable', 'string', fn ($attribute, $value, $fail) => Iban::valid($value) ? null : $fail('This IBAN is not correct. Compare it with the one from your bank.')],
            'bank_swift' => 'nullable|string|max:20|alpha_num:ascii',
            'is_active' => 'boolean',
            'round_to' => [
                'in:0.000,0.005,0.010,0.050,0.100,0.250,0.500,1.000',
                fn ($attribute, $value, $fail) => $value === '0.005' && PostingService::decimals((string) $request->input('currency')) < 3 ? $fail('This currency has no coin that small.') : null,
            ],
            'round_mode' => 'in:nearest,down',
        ]);
    }
}
