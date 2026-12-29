<?php

namespace App\Services\Inventory;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\StockRequest;
use App\Models\Tenant\StockTransfer;
use App\Models\Tenant\User;
use App\Support\ApiException;
use Illuminate\Support\Facades\DB;

/** Requests for goods between branches. They change no stock: the transfers made from them do. */
class StockRequestService
{
    public function __construct(private DocumentLines $lines) {}

    public function ask(User $user, Branch $branch, Branch $from, array $data): StockRequest
    {
        return DB::transaction(function () use ($user, $branch, $from, $data) {
            $this->lines->once('stock request', $data['uuid']);
            if ($existing = StockRequest::where(['company_id' => $branch->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $lines = $this->lines->fromUnits($branch->company_id, $data['lines']);
            $request = StockRequest::create([...$this->lines->header($user, $branch, $data['uuid'], 'REQ'), 'from_branch_id' => $from->id, 'status' => 'open', 'needed_by' => $data['needed_by'] ?? null, 'note' => $data['note'] ?? null]);
            foreach ($lines as $line) {
                $request->lines()->create($this->lines->row($line));
            }
            AuditLog::record('created', $request, null, $request->only('number'), $branch->company_id, $branch->id);

            return $request;
        });
    }

    /** Ends a request by hand: the other branch rejects it, the asking branch cancels it, or the rest is no longer needed. */
    public function finish(User $user, StockRequest $request, string $action, ?string $reason): StockRequest
    {
        return DB::transaction(function () use ($user, $request, $action, $reason) {
            $request = StockRequest::lockForUpdate()->find($request->id);
            if ($request->status !== ($action === 'close' ? 'partly' : 'open')) {
                throw new ApiException('invalid_status', 'This request was changed in the meantime. Open it again.');
            }
            $request->update(['status' => ['reject' => 'rejected', 'cancel' => 'cancelled', 'close' => 'closed'][$action], 'answer' => $reason, 'finished_by' => $user->id, 'finished_at' => now()]);
            AuditLog::record($request->status, $request, null, $request->only('number', 'answer'), $request->company_id, $request->branch_id);

            return $request;
        });
    }

    /**
     * Locks the request a transfer is made from, and checks that it sends no more than was asked for.
     *
     * @param  list<array>  $lines  from DocumentLines::fromUnits()
     */
    public function claim(int $id, Branch $from, Branch $to, array $lines): StockRequest
    {
        $request = StockRequest::where(['branch_id' => $to->id, 'from_branch_id' => $from->id])->lockForUpdate()->find($id)
            ?? throw new ApiException('invalid_request', 'This request is between other branches.');
        if (! in_array($request->status, StockRequest::LIVE, true)) {
            throw new ApiException('invalid_status', 'This request is already finished.');
        }
        $asked = $request->lines->keyBy(fn ($l) => self::key($l->product_id, $l->unit_id));
        $sent = self::sent($request->id);
        foreach ($lines as $line) {
            $key = self::key($line['product']->id, $line['unit_id']);
            $left = isset($asked[$key]) ? bcsub($asked[$key]->quantity, $sent[$key] ?? '0', 3) : '0';
            if (bccomp($line['quantity'], $left, 3) > 0) {
                throw new ApiException('too_many', "More \"{$line['name']}\" than was asked for. Still to send: ".(float) $left.'.');
            }
        }

        return $request;
    }

    /** Goods were sent, or a transfer was cancelled: is the request finished now? */
    public function refresh(User $user, StockTransfer $transfer): void
    {
        $request = $transfer->stock_request_id ? StockRequest::lockForUpdate()->find($transfer->stock_request_id) : null;
        if (! $request || ! in_array($request->status, [...StockRequest::LIVE, 'done'], true)) {
            return;
        }
        $sent = self::sent($request->id);
        $open = $request->lines->contains(fn ($l) => bccomp($sent[self::key($l->product_id, $l->unit_id)] ?? '0', $l->quantity, 3) < 0);
        $done = ! $open;
        $request->update(['status' => $done ? 'done' : ($sent ? 'partly' : 'open'), 'finished_by' => $done ? $user->id : null, 'finished_at' => $done ? now() : null]);
    }

    /** @return array<string, string> quantity sent of each product and unit */
    public static function sent(int $requestId): array
    {
        return DB::table('stock_transfer_lines as l')->join('stock_transfers as t', 't.id', 'l.stock_transfer_id')->where('t.stock_request_id', $requestId)->where('t.status', '!=', 'cancelled')
            ->groupBy('l.product_id', 'l.unit_id')->selectRaw("l.product_id || '-' || l.unit_id AS key, sum(l.quantity) AS quantity")->pluck('quantity', 'key')->all();
    }

    public static function key(int $productId, int $unitId): string
    {
        return "$productId-$unitId";
    }
}
