<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Company;
use App\Models\Tenant\Role;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    public function __construct(private AccessControl $access) {}

    public function permissions(): JsonResponse
    {
        return response()->json(['data' => config('permissions.catalogue')]);
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! $this->access->allowsAnywhere($actor, 'roles.view') && ! $this->access->allowsAnywhere($actor, 'employees.assign_roles')) {
            $this->access->deny();
        }
        $actor->loadMissing('assignments');
        $query = Role::with(['permissionRows', 'company:id,name'])->withCount('assignments')->orderBy('name');
        if (! $actor->is_owner && ! $actor->assignments->contains(fn ($a) => $a->company_id === null)) {
            $query->where(fn ($q) => $q->whereNull('company_id')->orWhereIn('company_id', $actor->assignments->pluck('company_id')));
        }

        return response()->json(['data' => $query->get()->map(fn (Role $r) => $this->present($r, $actor))]);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $companyId = $request->validate(['company_id' => 'nullable|integer'])['company_id'] ?? null;
        $scope = new Scope($companyId);
        $this->access->authorize($actor, 'roles.manage', $scope);
        if ($companyId) {
            Company::findOrFail($companyId);
        }
        $data = $this->validated($request, $companyId);
        $this->assertHolds($actor, $data['permissions'], $scope);

        $role = DB::transaction(function () use ($data, $companyId) {
            $role = Role::create([...$data, 'company_id' => $companyId]);
            $role->syncPermissions($data['permissions']);
            AuditLog::record('created', $role, null, ['name' => $role->name, 'permissions' => $role->permissions()], $companyId);

            return $role;
        });

        return response()->json($this->present($role, $actor), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $role = $this->manageable($actor, $id);
        $data = $this->validated($request, $role->company_id, $role);
        $before = ['name' => $role->name, 'permissions' => $role->permissions()];
        // Also covers removals: you cannot strip a permission you do not hold yourself.
        $this->assertHolds($actor, array_merge($before['permissions'], $data['permissions']), new Scope($role->company_id));

        DB::transaction(function () use ($role, $data, $before) {
            $role->update(['name' => $data['name'], 'description' => $data['description'] ?? null]);
            $role->syncPermissions($data['permissions']);
            AuditLog::record('updated', $role, $before, ['name' => $role->name, 'permissions' => $role->permissions()], $role->company_id);
        });

        return response()->json($this->present($role, $actor));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $role = $this->manageable($actor, $id);
        $this->assertHolds($actor, $role->permissions(), new Scope($role->company_id));
        if ($role->assignments()->exists()) {
            throw new ApiException('role_in_use', 'Employees still have this role. Give them another role first.', 409);
        }
        DB::transaction(function () use ($role) {
            AuditLog::record('deleted', $role, ['name' => $role->name, 'permissions' => $role->permissions()], null, $role->company_id);
            $role->delete();
        });

        return response()->json(status: 204);
    }

    private function manageable(User $actor, int $id): Role
    {
        $this->access->authorizeAnywhere($actor, 'roles.manage');
        $role = Role::findOrFail($id);
        $this->access->authorize($actor, 'roles.manage', new Scope($role->company_id));

        return $role;
    }

    private function assertHolds(User $actor, array $permissions, Scope $at): void
    {
        if (! $this->access->holdsAll($actor, $permissions, $at)) {
            $this->access->deny('A role can only contain permissions that you have yourself.');
        }
    }

    private function validated(Request $request, ?int $companyId, ?Role $role = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', function ($attribute, $value, $fail) use ($companyId, $role) {
                $taken = Role::whereRaw('lower(name) = lower(?)', [$value])->where('company_id', $companyId)
                    ->when($role, fn ($q) => $q->whereKeyNot($role->id))->exists();
                if ($taken) {
                    $fail('There is already a role with this name.');
                }
            }],
            'description' => 'nullable|string|max:255',
            'permissions' => 'required|array|min:1',
            'permissions.*' => ['string', Rule::in(AccessControl::allPermissions())],
        ]);
    }

    private function present(Role $role, User $actor): array
    {
        $scope = new Scope($role->company_id);

        return [
            ...$role->only('id', 'name', 'description', 'company_id'),
            'company' => $role->company?->name,
            'permissions' => $role->permissions(),
            'employee_count' => $role->assignments_count ?? $role->assignments()->count(),
            'can_manage' => $this->access->allows($actor, 'roles.manage', $scope) && $this->access->holdsAll($actor, $role->permissions(), $scope),
        ];
    }
}
