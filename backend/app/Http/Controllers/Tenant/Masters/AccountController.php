<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\Account;
use App\Models\Tenant\JournalLine;
use App\Services\Access\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountController extends MasterController
{
    protected string $model = Account::class;

    protected string $viewPermission = 'accounting.view';

    protected string $managePermission = 'accounting.manage';

    protected array $search = ['name', 'name_ar', 'code'];

    protected string $orderBy = 'code';

    protected function query(): Builder
    {
        return Account::query()->select('accounts.*')
            ->selectSub(JournalLine::selectRaw('COALESCE(sum(debit - credit), 0)')->whereColumn('account_id', 'accounts.id'), 'net_debit');
    }

    /** Balances cover the whole company, so branch-level access is not enough. */
    protected function authorizeView(Request $request, int $companyId): void
    {
        $this->access->authorize($request->user(), $this->viewPermission, Scope::company($companyId));
    }

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            ...$this->names(),
            'code' => ['required', 'string', 'max:20', 'regex:/^[0-9A-Za-z.-]+$/', $this->unique('code', $companyId, $record)],
            'type' => ['required', Rule::in(Account::TYPES)],
            'parent_id' => ['nullable', 'integer', $this->ref('accounts', $companyId)],
            'is_group' => 'boolean',
        ];
    }

    protected function check(array $data, int $companyId, ?Model $record): void
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        $parent = isset($data['parent_id']) ? Account::find($data['parent_id']) : null;
        if ($parent && (! $parent->is_group || $parent->type !== $data['type'])) {
            $fail('parent_id', 'The parent must be a group of the same type.');
        }
        $this->assertNoLoop($parent?->id, $record);
        if (! $record) {
            return;
        }

        $typeChanged = $data['type'] !== $record->type || ($data['is_group'] ?? $record->is_group) !== $record->is_group;
        $children = Account::where('parent_id', $record->id);
        if ($typeChanged && ($record->system_key || $children->exists() || JournalLine::where('account_id', $record->id)->exists())) {
            $fail('type', 'This account is in use, so its type cannot change.');
        }
        if (! ($data['is_active'] ?? true)) {
            if ($record->system_key) {
                $fail('is_active', 'The system posts to this account automatically, so it must stay active.');
            }
            if ($children->clone()->where('is_active', true)->exists()) {
                $fail('is_active', 'Deactivate the accounts inside this group first.');
            }
        }
    }

    protected function present(Model $record, Request $request): array
    {
        $out = $record->toArray();
        // Shown the way accountants expect: liabilities, equity and income are positive when in credit.
        $credit = in_array($record->type, ['liability', 'equity', 'income'], true);
        $out['balance'] = bcmul((string) ($record->net_debit ?? '0'), $credit ? '-1' : '1', 3);
        unset($out['net_debit']);

        return $out;
    }
}
