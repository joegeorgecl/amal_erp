<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Customer;
use App\Models\Tenant\OfflineBill;
use App\Models\Tenant\ProductUnit;
use App\Models\Tenant\Shift;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Sales\OfflineBillService;
use App\Support\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tills send what they sold without internet. Managers look after the bills that could not be recorded. */
class OfflineBillController extends DocumentController
{
    public function __construct(AccessControl $access, private OfflineBillService $bills)
    {
        parent::__construct($access);
    }

    /** Anyone who may sell in the branch can send it, because the next cashier may be the first one with internet again. */
    public function store(Request $request): JsonResponse
    {
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'shift_id' => 'required|integer', 'number' => 'required|string|max:60', 'sold_at' => 'required|integer|min:0', 'sent_at' => 'required|integer|gte:sold_at',
            'customer_id' => 'nullable|integer', 'discount' => ['nullable', ...self::AMOUNT], 'expected_total' => ['required', ...self::AMOUNT],
            'lines' => 'required|array|min:1|max:300', 'lines.*.product_unit_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY],
            'lines.*.price' => ['required', ...self::AMOUNT], 'lines.*.discount' => ['nullable', ...self::AMOUNT],
            // Whether a customer may buy on credit can only be decided here, so a till without internet does not offer it.
            'payments' => 'present|array|max:10', 'payments.*.method' => 'required|in:cash,card,bank', 'payments.*.amount' => ['required', ...self::AMOUNT],
        ]), ['discount', 'expected_total', 'quantity', 'price', 'amount']);
        $user = $request->user();
        $shift = Shift::with(['branch.company', 'user'])->find($data['shift_id']);
        if (! $shift || ! $this->access->holdsAll($user, ['sales.create', 'sales.payment.create', 'registers.operate'], Scope::branch($shift->branch))) {
            $this->access->deny();
        }
        if (! str_contains($data['number'], "-OFF-$shift->id-")) {
            throw new ApiException('invalid_number', 'This bill number does not belong to the shift.');
        }
        // Only the time between the sale and now is taken from the till, because its clock can be wrong.
        $soldAt = CarbonImmutable::now()->subMilliseconds($data['sent_at'] - $data['sold_at']);
        $soldAt = $soldAt->lt($shift->opened_at) ? $shift->opened_at : $soldAt;
        unset($data['sent_at'], $data['sold_at']);
        $bill = $this->bills->receive($user, $shift, $data, $soldAt);

        return response()->json([...$bill->only('id', 'status', 'problem', 'sale_id')], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => 'nullable|in:waiting,done,discarded'])['status'] ?? null;
        $search = $this->search($request);
        $query = $this->visible($request, OfflineBill::query(), 'sales.view')->with(['branch:id,name', 'user:id,name'])
            ->when($status, fn ($q) => $q->where('status', $status))->when($search !== '', fn ($q) => $q->whereLike('number', "%$search%"));

        return $this->page($query, fn (OfflineBill $b) => [...$b->only('id', 'number', 'sold_at', 'created_at', 'total', 'status', 'problem', 'remark', 'sale_id'), 'branch' => $b->branch->name, 'user' => $b->user->name]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $bill = $this->document($request, OfflineBill::class, $id, 'sales.view');
        $data = $bill->payload;
        $units = ProductUnit::with(['product:id,name', 'unit:id,name'])->where('company_id', $bill->company_id)->whereIn('id', array_column($data['lines'], 'product_unit_id'))->get()->keyBy('id');

        return response()->json([
            ...$bill->only('id', 'number', 'sold_at', 'created_at', 'total', 'status', 'problem', 'remark', 'reason', 'decided_at', 'sale_id'),
            'branch' => $bill->branch->name, 'user' => $bill->user->name, 'decided_by' => $bill->decider?->name, 'sale_number' => $bill->sale?->number,
            'customer' => isset($data['customer_id']) ? Customer::where('company_id', $bill->company_id)->find($data['customer_id'])?->name : null, 'discount' => $data['discount'] ?? '0',
            'lines' => array_map(fn ($l, $i) => ['id' => $i, 'name' => $units[$l['product_unit_id']]->product->name ?? '–', 'unit_name' => $units[$l['product_unit_id']]->unit->name ?? '', 'quantity' => $l['quantity'], 'price' => $l['price'], 'discount' => $l['discount'] ?? '0'], $data['lines'], array_keys($data['lines'])),
            'payments' => $data['payments'],
            'can' => ['retry' => $bill->status === 'waiting' && $this->manages($request->user(), $bill), 'discard' => $bill->status === 'waiting' && $this->mayDiscard($request->user(), $bill)],
        ]);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $bill = $this->document($request, OfflineBill::class, $id, 'sales.view');
        if (! $this->manages($request->user(), $bill)) {
            $this->access->deny();
        }
        $this->bills->assertWaiting($bill);

        return response()->json($this->bills->record($bill, $request->user())->only('id', 'status', 'problem', 'sale_id'));
    }

    public function discard(Request $request, int $id): JsonResponse
    {
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $bill = $this->document($request, OfflineBill::class, $id, 'sales.view');
        if (! $this->mayDiscard($request->user(), $bill)) {
            $this->access->deny('Somebody else must decide about your own bill.');
        }

        return response()->json($this->bills->discard($request->user(), $bill, $reason)->only('id', 'status'));
    }

    private function manages(User $user, OfflineBill $bill): bool
    {
        return $this->access->holdsAll($user, ['sales.view', 'registers.operate'], Scope::branch($bill->branch));
    }

    /** The money for a discarded bill is missing in the books, so nobody but the owner discards what they sold themselves. */
    private function mayDiscard(User $user, OfflineBill $bill): bool
    {
        return $this->manages($user, $bill) && ($user->is_owner || $bill->user_id !== $user->id);
    }
}
