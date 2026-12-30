<?php

namespace App\Services\Purchases;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\PurchaseRequest;
use App\Models\Tenant\User;
use App\Services\Inventory\DocumentLines;
use App\Support\ApiException;
use Illuminate\Support\Facades\DB;

/** Requests to buy goods. Somebody approves them, and purchase orders are made from them. */
class PurchaseRequestService
{
    /** What can be done with a request, and in which states. */
    public const ACTIONS = ['approve' => ['open'], 'reject' => ['open'], 'cancel' => ['open', 'approved'], 'close' => ['partly']];

    private const RESULTS = ['approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled', 'close' => 'closed'];

    public function __construct(private DocumentLines $lines) {}

    public function ask(User $user, Branch $branch, array $data): PurchaseRequest
    {
        return DB::transaction(function () use ($user, $branch, $data) {
            $this->lines->once('purchase request', $data['uuid']);
            if ($existing = PurchaseRequest::where(['company_id' => $branch->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $lines = $this->lines->fromUnits($branch->company_id, $data['lines']);
            $seen = [];
            foreach ($lines as $line) {
                if (isset($seen[$line['product']->id])) {
                    throw new ApiException('duplicate_product', "\"{$line['name']}\" is on the list twice. Use one line for each product.");
                }
                $seen[$line['product']->id] = true;
            }
            $request = PurchaseRequest::create([...$this->lines->header($user, $branch, $data['uuid'], 'PR'), 'status' => 'open', 'needed_by' => $data['needed_by'] ?? null, 'note' => $data['note'] ?? null]);
            foreach ($lines as $line) {
                $request->lines()->create($this->lines->row($line));
            }
            AuditLog::record('created', $request, null, $request->only('number'), $branch->company_id, $branch->id);

            return $request;
        });
    }

    public function decide(User $user, PurchaseRequest $request, string $action, ?string $reason): PurchaseRequest
    {
        return DB::transaction(function () use ($user, $request, $action, $reason) {
            $request = PurchaseRequest::lockForUpdate()->find($request->id);
            if (! in_array($request->status, self::ACTIONS[$action], true)) {
                throw new ApiException('invalid_status', 'This request was changed in the meantime. Open it again.');
            }
            $decision = in_array($action, ['approve', 'reject'], true) ? ['answer' => $reason, 'decided_by' => $user->id, 'decided_at' => now()] : [];
            $request->update(['status' => self::RESULTS[$action], ...$decision]);
            AuditLog::record($request->status, $request, null, $request->only('number', 'answer'), $request->company_id, $request->branch_id);

            return $request;
        });
    }

    /** Locks the request a new order is made from. The order may differ, because vendors sell in their own quantities. */
    public function claim(int $id, Branch $branch): PurchaseRequest
    {
        $request = PurchaseRequest::where('branch_id', $branch->id)->lockForUpdate()->find($id) ?? throw new ApiException('invalid_request', 'This request belongs to another branch.');
        if (! in_array($request->status, PurchaseRequest::LIVE, true)) {
            throw new ApiException('invalid_status', $request->status === 'open' ? 'This request is not approved yet.' : 'This request is already finished.');
        }

        return $request;
    }

    /** An order was made, changed or cancelled: is everything ordered now? */
    public function refresh(?int $id): void
    {
        $request = $id ? PurchaseRequest::lockForUpdate()->find($id) : null;
        if (! $request || ! in_array($request->status, [...PurchaseRequest::LIVE, 'done'], true)) {
            return;
        }
        $ordered = self::ordered($request->id);
        $some = $request->lines->contains(fn ($l) => isset($ordered[$l->product_id]));
        $all = $request->lines->every(fn ($l) => bccomp($ordered[$l->product_id] ?? '0', bcmul($l->quantity, $l->factor, 6), 6) >= 0);
        $request->update(['status' => $all ? 'done' : ($some ? 'partly' : 'approved')]);
    }

    /** @return array<int, string> ordered quantity of each product, in its basic unit */
    public static function ordered(int $requestId): array
    {
        return DB::table('purchase_order_lines as l')->join('purchase_orders as o', 'o.id', 'l.purchase_order_id')->where('o.purchase_request_id', $requestId)->where('o.status', '!=', 'cancelled')
            ->groupBy('l.product_id')->selectRaw('l.product_id, sum(l.quantity * l.factor) AS quantity')->pluck('quantity', 'product_id')->all();
    }
}
