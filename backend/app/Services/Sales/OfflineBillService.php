<?php

namespace App\Services\Sales;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\OfflineBill;
use App\Models\Tenant\Shift;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Support\ApiException;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Takes in the bills of a till that had no internet. First each bill is kept safe, then it is recorded as a sale. */
class OfflineBillService
{
    public function __construct(private SaleService $sales, private AccessControl $access) {}

    /** A till that got no answer sends the same bill again and gets the result of the first time. */
    public function receive(User $sender, Shift $shift, array $data, CarbonInterface $soldAt): OfflineBill
    {
        $bill = DB::transaction(function () use ($sender, $shift, $data, $soldAt) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["offline bill:{$data['uuid']}"]);

            return OfflineBill::firstOrCreate(['company_id' => $shift->company_id, 'client_uuid' => $data['uuid']], [
                'branch_id' => $shift->branch_id, 'shift_id' => $shift->id, 'user_id' => $shift->user_id, 'sent_by' => $sender->id, 'number' => $data['number'],
                'sold_at' => $soldAt, 'total' => $data['expected_total'], 'payload' => $data, 'status' => 'waiting', 'created_at' => now(),
            ]);
        });

        return $bill->status === 'waiting' ? $this->record($bill, $shift->user) : $bill;
    }

    /** Tries to make a sale of it. Whatever stands in the way is written on the bill. */
    public function record(OfflineBill $bill, User $approver): OfflineBill
    {
        try {
            return DB::transaction(function () use ($bill, $approver) {
                $bill = OfflineBill::lockForUpdate()->find($bill->id);
                if ($bill->status !== 'waiting') {
                    return $bill;
                }
                $data = $bill->payload;
                $discounted = bccomp($data['discount'] ?? '0', '0', 3) > 0 || collect($data['lines'])->contains(fn ($l) => bccomp($l['discount'] ?? '0', '0', 3) > 0);
                if ($discounted && ! $this->access->allows($approver, 'sales.discount.override', Scope::branch($bill->branch))) {
                    throw new ApiException('forbidden', 'The cashier is not allowed to give a discount.');
                }
                $offline = new OfflineSale($bill->number, $bill->sold_at, $approver);
                $sale = $this->sales->sell($bill->user, $bill->shift_id, $data, $offline);
                $bill->update(['status' => 'done', 'sale_id' => $sale->id, 'problem' => null, 'remark' => $offline->remarks ? mb_substr(implode(' ', $offline->remarks), 0, 500) : null]);

                return $bill;
            });
        } catch (ApiException $e) {
            $problem = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $problem = 'Something went wrong. Please try again.';
        }
        $bill->update(['problem' => mb_substr($problem, 0, 500)]);

        return $bill;
    }

    /** For a bill that should never become a sale. It stays on the list with the reason. */
    public function discard(User $user, OfflineBill $bill, string $reason): OfflineBill
    {
        return DB::transaction(function () use ($user, $bill, $reason) {
            $bill = OfflineBill::lockForUpdate()->find($bill->id);
            $this->assertWaiting($bill);
            $bill->update(['status' => 'discarded', 'reason' => $reason, 'decided_by' => $user->id, 'decided_at' => now()]);
            AuditLog::record('discarded', $bill, null, $bill->only('number', 'total', 'reason'), $bill->company_id, $bill->branch_id);

            return $bill;
        });
    }

    public function assertWaiting(OfflineBill $bill): void
    {
        if ($bill->status !== 'waiting') {
            throw new ApiException('invalid_status', 'This bill was handled in the meantime. Open it again.');
        }
    }
}
