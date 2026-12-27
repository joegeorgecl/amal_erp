<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Services\Companies\Sequence;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** How the documents of a branch are numbered. */
class DocumentSeriesController extends DocumentController
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($this->branch($request, 'branches.manage'))]);
    }

    public function update(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'branches.manage');
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(Sequence::KINDS))],
            // It must not end in a digit: A-1 followed by 2 would look like A- followed by 12.
            'prefix' => ['required', 'string', 'max:25', 'regex:/^([A-Z0-9\/-]|\{YYYY\}|\{YY\})*[A-Z\/-]$/'],
            'digits' => 'required|integer|between:1,10',
            'next' => 'required|integer|between:1,999999999',
        ], ['prefix.regex' => 'Use capital letters, digits, / and -, and end with a letter, / or -.']);

        DB::transaction(function () use ($branch, $data) {
            $before = Sequence::series($branch, $data['kind']);
            DB::table('document_series')->updateOrInsert(['branch_id' => $branch->id, 'kind' => $data['kind']], ['prefix' => $data['prefix'], 'digits' => $data['digits']]);
            $key = "{$data['kind']}:".Sequence::fill($branch, $data['prefix']);
            DB::table('document_sequences')->insertOrIgnore(['company_id' => $branch->company_id, 'key' => $key, 'last_value' => 0]);
            $counter = DB::table('document_sequences')->where(['company_id' => $branch->company_id, 'key' => $key]);
            $last = (clone $counter)->lockForUpdate()->value('last_value');
            if ($data['next'] <= $last) {
                throw new ApiException('number_used', 'This number is already used. The next number must be '.($last + 1).' or higher.');
            }
            $counter->update(['last_value' => $data['next'] - 1]);
            AuditLog::record('numbering', $branch, ['kind' => $data['kind'], 'prefix' => $before['prefix'], 'digits' => $before['digits'], 'next' => $last + 1],
                ['kind' => $data['kind'], 'prefix' => $data['prefix'], 'digits' => $data['digits'], 'next' => $data['next']], $branch->company_id, $branch->id);
        });

        return response()->json(['data' => $this->present($branch)]);
    }

    private function present(Branch $branch): array
    {
        $last = DB::table('document_sequences')->where('company_id', $branch->company_id)->pluck('last_value', 'key');

        return array_map(function (string $kind, string $name) use ($branch, $last) {
            $series = Sequence::series($branch, $kind);
            $next = ($last["$kind:{$series['text']}"] ?? 0) + 1;

            return ['kind' => $kind, 'name' => $name, 'prefix' => $series['prefix'], 'digits' => $series['digits'], 'next' => $next, 'example' => Sequence::format($series, $next)];
        }, array_keys(Sequence::KINDS), Sequence::KINDS);
    }
}
