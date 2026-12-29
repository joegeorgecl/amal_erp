<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Tenancy\PlanLimits;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BranchController extends Controller
{
    public function __construct(private AccessControl $access, private PlanLimits $limits) {}

    /** Everyone sees the branches they work in, because the branch selector needs them. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('assignments');
        $query = Branch::with('company:id,name')->orderBy('name')
            ->when($request->integer('company_id'), fn ($q, $id) => $q->where('company_id', $id));
        if (! $user->is_owner && ! $user->assignments->contains(fn ($a) => $a->company_id === null)) {
            $query->where(fn ($q) => $q
                ->whereIn('company_id', $user->assignments->whereNull('branch_id')->pluck('company_id'))
                ->orWhereIn('id', $user->assignments->whereNotNull('branch_id')->pluck('branch_id')));
        }

        return response()->json(['data' => $query->get()->map(fn (Branch $b) => [
            ...$b->toArray(),
            'can_manage' => $this->access->allows($user, 'branches.manage', Scope::branch($b)),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = $request->validate(['company_id' => 'required|integer'])['company_id'];
        // Authorise before looking the company up, so the reply does not reveal which ids exist.
        $this->access->authorize($request->user(), 'branches.manage', Scope::company($companyId));
        $company = Company::findOrFail($companyId);
        $data = $this->validated($request, $company->id);

        $branch = DB::transaction(function () use ($company, $data) {
            if ($data['is_active'] ?? true) {
                $this->limits->assertCanAdd('branches');
            }
            $branch = $company->branches()->create($data);
            AuditLog::record('created', $branch, after: $branch->toArray(), companyId: $company->id, branchId: $branch->id);

            return $branch;
        });

        return response()->json($branch, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $branch = Branch::findOrFail($id);
        $this->access->authorize($request->user(), 'branches.manage', Scope::branch($branch));
        // A branch never moves to another company: its sales and accounts belong to the original one.
        $data = $this->validated($request, $branch->company_id, $branch);

        DB::transaction(function () use ($branch, $data) {
            if (($data['is_active'] ?? false) && ! $branch->is_active) {
                $this->limits->assertCanAdd('branches');
            }
            if ($branch->is_active && ! ($data['is_active'] ?? true)) {
                // The lock stops two people from switching off the last two branches at the same moment.
                Company::whereKey($branch->company_id)->lockForUpdate()->first();
                if (! Branch::where('company_id', $branch->company_id)->where('is_active', true)->whereKeyNot($branch->id)->exists()) {
                    throw new ApiException('last_branch', 'A company needs at least one active branch. Add or activate another branch first.');
                }
            }
            $branch->fill($data);
            $changed = array_keys($branch->getDirty());
            $before = array_intersect_key($branch->getOriginal(), array_flip($changed));
            $branch->save();
            if ($changed) {
                AuditLog::record('updated', $branch, $before, $branch->only($changed), $branch->company_id, $branch->id);
            }
        });

        return response()->json($branch);
    }

    private function validated(Request $request, int $companyId, ?Branch $branch = null): array
    {
        return $request->validate([
            'code' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/', Rule::unique('branches')->where('company_id', $companyId)->ignore($branch)],
            'name' => 'required|string|max:150',
            'name_ar' => 'nullable|string|max:150',
            'address' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'receipt_header' => 'nullable|string|max:255',
            'receipt_footer' => 'nullable|string|max:255',
            'receipt_width' => 'integer|in:58,80,110',
            'document_paper' => 'string|in:a4,a5,dot,dot-half',
            'is_active' => 'boolean',
        ]);
    }
}
