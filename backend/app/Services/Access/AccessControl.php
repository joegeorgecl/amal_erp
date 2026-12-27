<?php

namespace App\Services\Access;

use App\Models\Tenant\Role;
use App\Models\Tenant\RoleAssignment;
use App\Models\Tenant\User;
use App\Support\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Single place that answers "may this user do X here?". */
class AccessControl
{
    public static function allPermissions(): array
    {
        return array_merge(...array_values(config('permissions.catalogue')));
    }

    public function allows(User $user, string $permission, Scope $at): bool
    {
        return $user->is_owner
            || $this->grants($user, $permission)->contains(fn (RoleAssignment $a) => $a->scope()->covers($at));
    }

    public function allowsAnywhere(User $user, string $permission): bool
    {
        return $user->is_owner || $this->grants($user, $permission)->isNotEmpty();
    }

    /** True when the user holds the permission for the company or for any branch in it. */
    public function allowsWithin(User $user, string $permission, int $companyId): bool
    {
        return $user->is_owner
            || $this->grants($user, $permission)->contains(fn (RoleAssignment $a) => $a->company_id === null || $a->company_id === $companyId);
    }

    public function authorize(User $user, string $permission, Scope $at): void
    {
        if (! $this->allows($user, $permission, $at)) {
            $this->deny();
        }
    }

    public function authorizeAnywhere(User $user, string $permission): void
    {
        if (! $this->allowsAnywhere($user, $permission)) {
            $this->deny();
        }
    }

    public function deny(string $message = 'You are not allowed to do this.'): never
    {
        throw new ApiException('forbidden', $message, 403);
    }

    /** Limits a query to the rows the user may see with $permission. */
    public function restrict(Builder $query, User $user, string $permission, string $companyColumn, string $branchColumn): Builder
    {
        $grants = $this->grants($user, $permission);
        if ($user->is_owner || $grants->contains(fn ($a) => $a->company_id === null)) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereIn($companyColumn, $grants->whereNull('branch_id')->pluck('company_id'))
            ->orWhereIn($branchColumn, $grants->whereNotNull('branch_id')->pluck('branch_id')));
    }

    /** A user may hand out a role only where they can assign roles and already hold everything the role contains. */
    public function canGrant(User $actor, Role $role, Scope $at): bool
    {
        if ($role->company_id !== null && $role->company_id !== $at->companyId) {
            return false; // company-specific role used outside its company
        }

        return $this->allows($actor, 'employees.assign_roles', $at)
            && $this->holdsAll($actor, $role->permissions(), $at);
    }

    public function holdsAll(User $actor, array $permissions, Scope $at): bool
    {
        foreach ($permissions as $permission) {
            if (! $this->allows($actor, $permission, $at)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Managing an account (editing it, resetting its password) is as powerful as holding its permissions,
     * so the actor must cover every role the target has.
     */
    public function canManageUser(User $actor, User $target): bool
    {
        if ($actor->is_owner) {
            return true;
        }
        if ($target->is_owner) {
            return false;
        }
        $assignments = $target->assignments()->with('role.permissionRows')->get();

        return $assignments->isNotEmpty() && $assignments->every(
            fn (RoleAssignment $a) => $this->allows($actor, 'employees.manage', $a->scope())
                && $this->holdsAll($actor, $a->role->permissions(), $a->scope())
        );
    }

    /** @return Collection<int, RoleAssignment> */
    private function grants(User $user, string $permission): Collection
    {
        $user->loadMissing('assignments.role.permissionRows');

        return $user->assignments->filter(
            fn (RoleAssignment $a) => $a->role->permissionRows->contains('permission', $permission)
        )->values();
    }
}
