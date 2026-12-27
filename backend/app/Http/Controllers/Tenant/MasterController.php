<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Company;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

/**
 * List, add and edit for one kind of company record. Branch staff can see their own company's records;
 * changing them needs the permission for the whole company, unless $branchStaffMayManage is set.
 */
abstract class MasterController extends Controller
{
    /** @var class-string<Model> */
    protected string $model;

    protected string $viewPermission;

    protected string $managePermission;

    protected bool $branchStaffMayManage = false;

    protected array $search = ['name', 'name_ar'];

    protected string $orderBy = 'name';

    public function __construct(protected AccessControl $access) {}

    abstract protected function rules(Request $request, int $companyId, ?Model $record): array;

    public function index(Request $request): JsonResponse
    {
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
        $this->authorizeView($request, $companyId);
        $search = trim((string) $request->query('search'));

        $query = $this->query()->where('company_id', $companyId)->orderBy($this->orderBy)->orderBy('id')
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $this->applySearch($q, $search)));

        // Short lists are loaded whole for use in drop-downs.
        $page = $query->paginate($request->boolean('all') ? 2000 : 20);

        return response()->json($page->through(fn (Model $m) => $this->present($m, $request)));
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];
        $this->authorizeManage($request, $companyId);
        Company::findOrFail($companyId);
        $data = $request->validate($this->rules($request, $companyId, null));
        $this->check($data, $companyId, null);

        $record = DB::transaction(function () use ($data, $companyId) {
            $record = $this->save(new $this->model, [...$data, 'company_id' => $companyId]);
            AuditLog::record('created', $record, null, $this->snapshot($record), $companyId);

            return $record;
        });

        return response()->json($this->present($this->query()->find($record->id), $request), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $record = $this->model::findOrFail($id);
        $this->authorizeManage($request, $record->company_id);
        $data = $request->validate($this->rules($request, $record->company_id, $record));
        $this->check($data, $record->company_id, $record);

        DB::transaction(function () use ($record, $data) {
            $before = $this->snapshot($record);
            $this->save($record, $data);
            $after = $this->snapshot($record->refresh());
            $changed = array_filter(array_keys($after), fn ($k) => $k !== 'updated_at' && $after[$k] !== ($before[$k] ?? null));
            if ($changed) {
                $keys = array_flip($changed);
                AuditLog::record('updated', $record, array_intersect_key($before, $keys), array_intersect_key($after, $keys), $record->company_id);
            }
        });

        return response()->json($this->present($this->query()->find($record->id), $request));
    }

    protected function query(): Builder
    {
        return $this->model::query();
    }

    protected function applySearch(Builder $q, string $search): void
    {
        foreach ($this->search as $column) {
            $q->orWhereLike($column, "%$search%");
        }
    }

    protected function present(Model $record, Request $request): array
    {
        return $record->toArray();
    }

    protected function snapshot(Model $record): array
    {
        return $record->attributesToArray();
    }

    protected function save(Model $record, array $data): Model
    {
        $record->fill($data)->save();

        return $record;
    }

    /** Extra checks that compare the new values with other records. */
    protected function check(array $data, int $companyId, ?Model $record): void {}

    protected function authorizeView(Request $request, int $companyId): void
    {
        if (! $this->access->allowsWithin($request->user(), $this->viewPermission, $companyId)) {
            $this->access->deny();
        }
    }

    protected function authorizeManage(Request $request, int $companyId): void
    {
        $allowed = $this->branchStaffMayManage
            ? $this->access->allowsWithin($request->user(), $this->managePermission, $companyId)
            : $this->access->allows($request->user(), $this->managePermission, Scope::company($companyId));
        if (! $allowed) {
            $this->access->deny();
        }
    }

    protected function names(): array
    {
        return ['name' => 'required|string|max:150', 'name_ar' => 'nullable|string|max:150', 'is_active' => 'boolean'];
    }

    /** The value must be unused by other records of the same company, ignoring upper and lower case. */
    protected function unique(string $column, int $companyId, ?Model $record): \Closure
    {
        return function ($attribute, $value, $fail) use ($column, $companyId, $record) {
            $taken = $this->model::where('company_id', $companyId)->whereRaw("lower($column) = lower(?)", [$value])
                ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists();
            if ($taken) {
                $fail('This is already in use.');
            }
        };
    }

    /** A reference to another record, which must belong to the same company. */
    protected function ref(string $table, int $companyId): Exists
    {
        return Rule::exists($table, 'id')->where('company_id', $companyId);
    }

    /** Stops a record from becoming its own ancestor. */
    protected function assertNoLoop(?int $parentId, ?Model $record): void
    {
        for ($id = $parentId; $record && $id; $id = $this->model::whereKey($id)->value('parent_id')) {
            if ($id === $record->getKey()) {
                throw ValidationException::withMessages(['parent_id' => 'This would place the record inside itself.']);
            }
        }
    }
}
