<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\Role;
use App\Models\Tenant\RoleAssignment;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Tenancy\PlanLimits;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    public function __construct(private AccessControl $access, private PlanLimits $limits) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->access->authorizeAnywhere($actor, 'employees.view');
        $search = trim((string) $request->query('search'));

        $query = User::with(['assignments.role.permissionRows', 'assignments.company:id,name', 'assignments.branch:id,name'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereLike('name', "%$search%")->orWhereLike('username', "%$search%")->orWhereLike('employee_code', "%$search%")))
            ->orderBy('name');
        if (! $this->access->allows($actor, 'employees.view', Scope::tenant())) {
            $query->whereHas('assignments', fn ($q) => $this->access->restrict($q, $actor, 'employees.view', 'company_id', 'branch_id'));
        }

        return response()->json($query->paginate(20)->through(fn (User $u) => $this->present($u, $actor)));
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->access->authorizeAnywhere($actor, 'employees.manage');
        $data = $this->validated($request);
        $wanted = $this->resolveAssignments($data['assignments']);
        foreach ($wanted as $a) {
            $this->access->authorize($actor, 'employees.manage', $a->scope());
            $this->assertCanGrant($actor, $a);
        }

        [$user, $token] = DB::transaction(function () use ($data, $wanted) {
            $this->limits->assertCanAdd('users');
            $user = User::create([...$data, 'is_active' => true]);
            $user->assignments()->saveMany($wanted);
            $this->audit('created', $user, null, ['name' => $user->name, 'assignments' => $this->describe($wanted)], $wanted);

            return [$user, $user->issueActivationToken()];
        });

        return response()->json(['employee' => $this->present($this->reload($user), $actor), 'activation_url' => tenant()->frontendUrl("/activate#$token")], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $user = $this->manageable($actor, $id);
        $data = $this->validated($request, $user);
        $active = $data['is_active'] ?? $user->is_active;
        if ($user->is($actor) && ! $active) {
            throw ValidationException::withMessages(['is_active' => 'You cannot deactivate your own account.']);
        }

        DB::transaction(function () use ($actor, $user, $data, $active) {
            if ($active && ! $user->is_active) {
                $this->limits->assertCanAdd('users');
            }
            $user->fill([...$data, 'is_active' => $active]);
            $changed = array_keys($user->getDirty());
            $before = array_intersect_key($user->getOriginal(), array_flip($changed));
            $user->save();
            if (! $active) {
                $user->tokens()->delete();
                DB::table('user_activations')->where('user_id', $user->id)->delete();
            }
            $current = $user->assignments()->with('role.permissionRows')->get();
            if ($changed) {
                $this->audit('updated', $user, $before, $user->only($changed), $current);
            }
            if (! $user->is_owner) {
                $this->syncAssignments($actor, $user, $current, $this->resolveAssignments($data['assignments']));
            }
        });

        return response()->json(['employee' => $this->present($this->reload($user), $actor)]);
    }

    /** A new single-use link to set a password; used for first activation and for resets. */
    public function activationLink(Request $request, int $id): JsonResponse
    {
        $user = $this->manageable($request->user(), $id);
        if (! $user->is_active) {
            throw new ApiException('account_inactive', 'Activate this employee first.');
        }
        $token = DB::transaction(function () use ($user) {
            $this->audit('activation_link_issued', $user, null, null, $user->assignments()->get());

            return $user->issueActivationToken();
        });

        return response()->json(['activation_url' => tenant()->frontendUrl("/activate#$token")]);
    }

    private function manageable(User $actor, int $id): User
    {
        $this->access->authorizeAnywhere($actor, 'employees.manage');
        $user = User::findOrFail($id);
        if (! $this->access->canManageUser($actor, $user)) {
            $this->access->deny('You are not allowed to manage this employee.');
        }

        return $user;
    }

    /** @param Collection<int, RoleAssignment> $current */
    private function syncAssignments(User $actor, User $user, Collection $current, Collection $wanted): void
    {
        $key = fn (RoleAssignment $a) => "$a->role_id:$a->company_id:$a->branch_id";
        $currentByKey = $current->keyBy($key);
        $wantedByKey = $wanted->keyBy($key);
        $removed = $currentByKey->diffKeys($wantedByKey);
        $added = $wantedByKey->diffKeys($currentByKey);
        if ($removed->isEmpty() && $added->isEmpty()) {
            return;
        }
        if ($user->is($actor)) {
            $this->access->deny('You cannot change your own roles.');
        }
        foreach ($removed->concat($added) as $a) {
            $this->access->authorize($actor, 'employees.manage', $a->scope());
            $this->assertCanGrant($actor, $a);
        }

        RoleAssignment::whereIn('id', $removed->pluck('id'))->delete();
        $user->assignments()->saveMany($added);
        $this->audit('roles_changed', $user, ['assignments' => $this->describe($current)], ['assignments' => $this->describe($wanted)], $current->concat($wanted));
    }

    private function assertCanGrant(User $actor, RoleAssignment $a): void
    {
        if (! $this->access->canGrant($actor, $a->role, $a->scope())) {
            $this->access->deny("You are not allowed to assign the role \"{$a->role->name}\" here.");
        }
    }

    /** Turns request data into unsaved assignments. The company always comes from the branch record. */
    private function resolveAssignments(array $rows): Collection
    {
        $roles = Role::with('permissionRows')->findMany(array_column($rows, 'role_id'))->keyBy('id');
        $branches = Branch::findMany(array_filter(array_column($rows, 'branch_id')))->keyBy('id');
        $companies = Company::findMany(array_filter(array_column($rows, 'company_id')))->keyBy('id');

        return collect($rows)->map(function (array $row, int $i) use ($roles, $branches, $companies) {
            $role = $roles[$row['role_id']] ?? null;
            $branchId = $row['branch_id'] ?? null;
            $companyId = $row['company_id'] ?? null;
            $branch = $branchId ? ($branches[$branchId] ?? null) : null;
            $invalid = ! $role
                || ($branchId && (! $branch || ($companyId && $branch->company_id !== $companyId)))
                || ($companyId && ! isset($companies[$companyId]));
            if ($invalid) {
                throw ValidationException::withMessages(["assignments.$i" => 'Choose a valid role, company and branch.']);
            }
            $a = new RoleAssignment(['role_id' => $role->id, 'company_id' => $branch?->company_id ?? $companyId, 'branch_id' => $branch?->id]);

            return $a->setRelation('role', $role);
        })->unique(fn ($a) => "$a->role_id:$a->company_id:$a->branch_id")->values();
    }

    private function validated(Request $request, ?User $user = null): array
    {
        $request->merge(array_filter([
            'username' => strtolower(trim((string) $request->input('username'))),
            'email' => strtolower(trim((string) $request->input('email'))),
        ]));

        return $request->validate([
            'name' => 'required|string|max:150',
            'username' => ['required', 'string', 'max:150', 'regex:/^[a-z0-9._@+-]+$/', Rule::unique('users')->ignore($user), $this->notAnothers('email', $user)],
            'email' => ['nullable', 'email', 'max:150', Rule::unique('users')->ignore($user), $this->notAnothers('username', $user)],
            'phone' => 'nullable|string|max:30',
            'employee_code' => ['required', 'string', 'max:30', Rule::unique('users')->ignore($user)],
            'is_active' => 'boolean',
            'assignments' => [$user?->is_owner ? 'nullable' : 'required', 'array', 'max:50'],
            'assignments.*.role_id' => 'required|integer',
            'assignments.*.company_id' => 'nullable|integer',
            'assignments.*.branch_id' => 'nullable|integer',
        ]);
    }

    /** Both usernames and emails work for login, so neither may equal another person's other identifier. */
    private function notAnothers(string $column, ?User $user): \Closure
    {
        return function ($attribute, $value, $fail) use ($column, $user) {
            if ($value && User::where($column, $value)->when($user, fn ($q) => $q->whereKeyNot($user->id))->exists()) {
                $fail("This $attribute is already in use.");
            }
        };
    }

    private function describe(Collection $assignments): array
    {
        return $assignments->map(fn ($a) => ['role' => $a->role->name, 'company_id' => $a->company_id, 'branch_id' => $a->branch_id])->values()->all();
    }

    /** Files the entry under the one company or branch involved; changes across several stay tenant-wide. */
    private function audit(string $action, User $user, ?array $before, ?array $after, Collection $assignments): void
    {
        $companies = $assignments->pluck('company_id')->unique();
        $branches = $assignments->pluck('branch_id')->unique();
        $companyId = $companies->count() === 1 ? $companies->first() : null;
        AuditLog::record($action, $user, $before, $after, $companyId, $companyId && $branches->count() === 1 ? $branches->first() : null);
    }

    private function reload(User $user): User
    {
        return User::with(['assignments.role.permissionRows', 'assignments.company:id,name', 'assignments.branch:id,name'])->find($user->id);
    }

    private function present(User $user, User $actor): array
    {
        // Show only the roles held where the viewer may see employees.
        $visible = $user->assignments->filter(fn ($a) => $user->is($actor) || $this->access->allows($actor, 'employees.view', $a->scope()));

        return [
            ...$user->only('id', 'name', 'username', 'email', 'phone', 'employee_code', 'is_owner', 'is_active', 'last_login_at'),
            'activated' => $user->password !== null,
            'can_manage' => $this->access->canManageUser($actor, $user),
            'assignments' => $visible->map(fn ($a) => [
                'role_id' => $a->role_id, 'role' => $a->role->name,
                'company_id' => $a->company_id, 'company' => $a->company?->name,
                'branch_id' => $a->branch_id, 'branch' => $a->branch?->name,
            ])->values(),
        ];
    }
}
