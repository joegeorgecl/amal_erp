<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\ActivityLog;
use App\Models\Central\PlatformSetting;
use App\Models\Central\SubscriptionPayment;
use App\Models\Central\Tenant;
use App\Services\Tenancy\SubscriptionBilling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What customers paid for the software, and who sells it. */
class PaymentController extends Controller
{
    public function __construct(private SubscriptionBilling $billing) {}

    public function index(Request $request): JsonResponse
    {
        $filter = $request->validate(['search' => 'nullable|string|max:100', 'tenant_id' => 'nullable|string|max:100', 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $search = trim($filter['search'] ?? '');
        $query = SubscriptionPayment::query()
            ->when($filter['tenant_id'] ?? null, fn ($q, $id) => $q->where('tenant_id', $id))
            ->when($filter['from'] ?? null, fn ($q, $date) => $q->where('paid_on', '>=', $date))
            ->when($filter['to'] ?? null, fn ($q, $date) => $q->where('paid_on', '<=', $date))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereHas('tenant', fn ($t) => $t->whereLike('name', "%$search%")->orWhereRaw('CAST(shop_id AS text) = ?', [$search]))
                ->orWhereLike('reference', "%$search%")
                ->when(preg_match('/^(?:PAY-)?0*(\d{1,9})$/i', $search, $m), fn ($q) => $q->orWhere('id', (int) $m[1]))));
        $totals = (clone $query)->toBase()->whereNull('voided_at')->selectRaw('currency, sum(amount) AS total')->groupBy('currency')->orderBy('currency')->pluck('total', 'currency');
        $page = $query->with(['tenant', 'admin:id,name'])->latest('paid_on')->latest('id')->paginate(20);

        return response()->json([...$page->through(fn ($p) => $this->present($p))->toArray(), 'totals' => (object) $totals->all()]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate([
            'plan_id' => 'required|integer|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,annual',
            'amount' => ['required', 'decimal:0,3', 'gt:0', 'max:9999999'],
            'currency' => 'required|string|size:3|uppercase',
            'method' => 'required|in:cash,bank,card,other',
            // Tomorrow, because it can already be tomorrow where the user is.
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:tomorrow',
            'paid_until' => 'required|date_format:Y-m-d',
            'current_end' => 'required|date_format:Y-m-d',
            'reference' => 'nullable|string|max:100',
            'note' => 'nullable|string|max:1000',
        ]);

        return response()->json($this->present($this->billing->pay($tenant, $data, $request->user())), 201);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $payment = SubscriptionPayment::findOrFail($id);
        $reason = $request->validate(['reason' => 'required|string|max:255'])['reason'];
        $restored = $this->billing->cancel($payment, $reason, $request->user());

        return response()->json([...$this->present($payment->fresh()), 'subscription_restored' => $restored]);
    }

    public function settings(): JsonResponse
    {
        return response()->json($this->shown());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        PlatformSetting::current()->update($request->validate([
            'business_name' => 'required|string|max:150', 'address' => 'nullable|string|max:250', 'phone' => 'nullable|string|max:30', 'email' => 'nullable|email|max:150',
            'vat_number' => 'nullable|string|max:30', 'payment_instructions' => 'nullable|string|max:2000', 'grace_days' => 'required|integer|min:0|max:60',
        ]));
        ActivityLog::record('settings.updated');

        return response()->json($this->shown());
    }

    private function shown(): array
    {
        $settings = PlatformSetting::current();

        return [...$settings->seller(), 'grace_days' => $settings->grace_days];
    }

    private function present(SubscriptionPayment $payment): array
    {
        $payment->loadMissing(['tenant', 'admin:id,name']);

        return [...$payment->receipt(), 'note' => $payment->note, 'void_reason' => $payment->void_reason, 'tenant_id' => $payment->tenant_id, 'customer' => $payment->tenant->name, 'shop_id' => $payment->tenant->shop_id, 'recorded_by' => $payment->admin?->name];
    }
}
