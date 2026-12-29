<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Company;
use App\Models\Tenant\Delivery;
use App\Models\Tenant\GoodsReceipt;
use App\Models\Tenant\JournalEntry;
use App\Models\Tenant\Shift;
use App\Models\Tenant\StockTransfer;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Support\ApiException;
use Carbon\CarbonImmutable as Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Month closing. All days up to `closed_until` of a company are closed; PostingService refuses entries on them. */
class PeriodController extends Controller
{
    public function __construct(private AccessControl $access) {}

    /** The finished months since the first entry, newest first. */
    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request, 'accounting.view');
        $entries = JournalEntry::where('company_id', $company->id)->groupByRaw('1')->selectRaw("to_char(entry_date, 'YYYY-MM') AS month, count(*) AS entries")->pluck('entries', 'month');
        $first = $entries->keys()->min();
        $months = [];
        for ($m = $this->lastFinished($company); $first && $m->format('Y-m') >= $first && count($months) < 60; $m = $m->subMonthNoOverflow()) {
            $months[] = ['month' => $m->format('Y-m'), 'entries' => $entries[$m->format('Y-m')] ?? 0, 'closed' => $company->closed_until !== null && $m->endOfMonth()->toDateString() <= $company->closed_until->toDateString()];
        }

        return response()->json([
            'closed_until' => $company->closed_until?->toDateString(), 'months' => $months,
            'can_close' => $this->access->allows($request->user(), 'accounting.manage', Scope::company($company)),
            'can_reopen' => $this->access->allows($request->user(), 'companies.manage', Scope::company($company)),
        ]);
    }

    /** What is still unfinished in the month. It does not stop the closing, but is better finished first. */
    public function check(Request $request): JsonResponse
    {
        $company = $this->company($request, 'accounting.manage');
        $end = Carbon::parse($this->month($request)->addMonthNoOverflow()->format('Y-m-01'), $company->timezone())->utc();
        $before = fn ($query, string $column = 'created_at') => $query->where('company_id', $company->id)->where($column, '<', $end)->count();

        return response()->json(array_filter([
            'shifts' => $before(Shift::whereNull('closed_at'), 'opened_at'),
            'transfers' => $before(StockTransfer::where('status', 'sent')),
            'deliveries' => $before(Delivery::whereNull('cancelled_at')->doesntHave('sale')),
            'receipts' => $before(GoodsReceipt::whereNull('cancelled_at')->doesntHave('purchase')),
        ]) ?: (object) []);
    }

    public function close(Request $request): JsonResponse
    {
        $company = $this->company($request, 'accounting.manage');
        $month = $this->month($request);
        $this->change($company, 'month_closed', function (Company $c) use ($month) {
            $until = $month->endOfMonth()->toDateString();
            if ($c->closed_until && $until <= $c->closed_until->toDateString()) {
                return $c->closed_until->toDateString(); // the same button pressed twice
            }
            if ($month->gt($this->lastFinished($c))) {
                throw new ApiException('month_not_finished', 'Only a month that is over can be closed.');
            }

            return $until;
        });

        return $this->index($request);
    }

    /** Opens the month and the months after it. Whoever closes the books cannot quietly open them: this needs the right to manage the company. */
    public function reopen(Request $request): JsonResponse
    {
        $company = $this->company($request, 'companies.manage');
        $month = $this->month($request);
        $reason = $request->validate(['reason' => 'required|string|max:200'])['reason'];
        $this->change($company, 'month_reopened', function (Company $c) use ($month) {
            if (! $c->closed_until || $month->toDateString() > $c->closed_until->toDateString()) {
                return $c->closed_until?->toDateString();
            }
            $older = JournalEntry::where('company_id', $c->id)->where('entry_date', '<', $month->toDateString())->exists();

            return $older ? $month->subDay()->toDateString() : null;
        }, $reason);

        return $this->index($request);
    }

    private function change(Company $company, string $action, callable $until, ?string $reason = null): void
    {
        DB::transaction(function () use ($company, $action, $until, $reason) {
            // Waits for entries being posted right now, which hold the same row.
            $c = Company::lockForUpdate()->findOrFail($company->id);
            $before = $c->closed_until?->toDateString();
            $after = $until($c);
            if ($before === $after) {
                return;
            }
            $c->forceFill(['closed_until' => $after])->save();
            AuditLog::record($action, $c, ['closed_until' => $before], ['closed_until' => $after, ...($reason ? ['reason' => $reason] : [])], $c->id);
        });
    }

    private function company(Request $request, string $permission): Company
    {
        $company = Company::findOrFail($request->validate(['company_id' => 'required|integer'])['company_id']);
        $this->access->authorize($request->user(), $permission, Scope::company($company));

        return $company;
    }

    private function month(Request $request): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $request->validate(['month' => 'required|date_format:Y-m|after:2000-01'])['month'])->startOfMonth();
    }

    private function lastFinished(Company $company): Carbon
    {
        return Carbon::parse($company->today())->startOfMonth()->subMonthNoOverflow();
    }
}
