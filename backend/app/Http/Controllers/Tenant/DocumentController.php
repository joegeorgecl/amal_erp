<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Branch;
use App\Models\Tenant\BranchDocument;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Shared by purchase and stock documents. Every document belongs to a branch, and access follows the branch. */
abstract class DocumentController extends Controller
{
    protected const AMOUNT = ['numeric', 'min:0', 'max:999999999', 'decimal:0,3'];

    protected const QUANTITY = ['numeric', 'gt:0', 'max:999999999', 'decimal:0,3'];

    public function __construct(protected AccessControl $access) {}

    protected function branch(Request $request, string $permission, string $field = 'branch_id'): Branch
    {
        $id = $request->validate([$field => 'required|integer'])[$field];
        $branch = Branch::with('company')->find($id);
        if (! $branch || ! $this->access->allows($request->user(), $permission, Scope::branch($branch))) {
            $this->access->deny();
        }

        return $branch;
    }

    /**
     * A document the user may work on. Unknown and forbidden ones look the same from outside.
     *
     * @template T of BranchDocument
     *
     * @param  class-string<T>  $model
     * @return T
     */
    protected function document(Request $request, string $model, int $id, string $permission): BranchDocument
    {
        $document = $model::with('branch.company')->find($id);
        if (! $document || ! $this->can($request->user(), $permission, $document->branch)) {
            $this->access->deny();
        }

        return $document;
    }

    protected function can(User $user, string $permission, Branch $branch): bool
    {
        return $this->access->allows($user, $permission, Scope::branch($branch));
    }

    /** The documents of one company that the user may see. */
    protected function visible(Request $request, Builder $query, string $permission): Builder
    {
        $this->access->authorizeAnywhere($request->user(), $permission);
        $table = $query->getModel()->getTable();
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];

        return $query->where("$table.company_id", $companyId)
            ->where(fn (Builder $q) => $this->access->restrict($q->whereRaw('true'), $request->user(), $permission, "$table.company_id", "$table.branch_id"));
    }

    /** One page, newest first. */
    protected function page(Builder $query, callable $present): JsonResponse
    {
        return response()->json($query->orderByDesc('id')->paginate(20)->through($present));
    }

    protected function search(Request $request): string
    {
        return trim((string) $request->query('search'));
    }

    /** Figures go on as decimal strings, however the browser sent them. */
    protected function strings(array $data, array $keys): array
    {
        array_walk_recursive($data, function (&$value, $key) use ($keys) {
            if ($value !== null && in_array($key, $keys, true)) {
                $value = is_float($value) ? number_format($value, 4, '.', '') : (string) $value;
            }
        });

        return $data;
    }
}
