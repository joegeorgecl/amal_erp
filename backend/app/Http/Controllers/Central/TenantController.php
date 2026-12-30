<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\ActivityLog;
use App\Models\Central\Tenant;
use App\Models\Tenant\User;
use App\Services\Tenancy\PlanLimits;
use App\Services\Tenancy\TenantProvisioner;
use App\Support\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TenantController extends Controller
{
    public function __construct(private TenantProvisioner $provisioner) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search'));
        $page = Tenant::with('subscription.plan')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('name', "%$search%")->orWhereLike('contact_email', "%$search%")->orWhereRaw('CAST(shop_id AS text) = ?', [$search])))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest()->paginate(20);

        return response()->json($page->through(fn (Tenant $t) => $this->present($t)));
    }

    /** Whom to call: subscriptions that end soon or have ended. Cancelled customers are left alone. */
    public function renewals(): JsonResponse
    {
        $due = Tenant::with('subscription.plan')->join('subscriptions', 'subscriptions.tenant_id', '=', 'tenants.id')->select('tenants.*')
            ->whereIn('tenants.status', ['active', 'suspended'])->where('subscriptions.status', '!=', 'cancelled')
            ->whereRaw("subscriptions.expires_at <= ?::timestamp + (CASE WHEN subscriptions.status = 'active' AND subscriptions.billing_cycle = 'annual' THEN 30 ELSE 7 END) * interval '1 day'", [now()->endOfDay()])
            ->orderBy('subscriptions.expires_at')->limit(100)->get();

        return response()->json(['data' => $due->map(fn (Tenant $t) => $this->present($t))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'company_name' => 'required|string|max:150',
            'country' => ['required', Rule::in(array_keys(config('company_defaults.currencies')))],
            'contact_name' => 'required|string|max:150',
            'contact_email' => 'required|email|max:150',
            'contact_phone' => 'nullable|string|max:30',
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')->where('is_active', true)],
            'billing_cycle' => 'required|in:monthly,annual',
        ]);

        $tenant = $this->provisioner->register($data);
        ActivityLog::record('tenant.created', $tenant->id, ['name' => $tenant->name]);
        $link = $this->provisioner->provision($tenant);

        return response()->json(['tenant' => $this->present($tenant->fresh(), detail: true), 'activation_url' => $link], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json($this->present(Tenant::findOrFail($id), detail: true));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $tenant->update($request->validate([
            'name' => 'required|string|max:150',
            'contact_name' => 'required|string|max:150',
            'contact_email' => 'required|email|max:150',
            'contact_phone' => 'nullable|string|max:30',
        ]));
        ActivityLog::record('tenant.updated', $tenant->id);

        return response()->json($this->present($tenant, detail: true));
    }

    public function setStatus(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate(['status' => 'required|in:active,suspended,deactivated', 'reason' => 'nullable|string|max:500']);
        if (in_array($tenant->status, ['provisioning', 'failed'], true)) {
            throw new ApiException('tenant_not_ready', 'Finish setting up this tenant first.', 409);
        }
        $previous = $tenant->status;
        $tenant->update(['status' => $data['status']]);
        ActivityLog::record('tenant.status_changed', $tenant->id, ['from' => $previous, 'to' => $data['status'], 'reason' => $data['reason'] ?? null]);

        return response()->json($this->present($tenant, detail: true));
    }

    public function retry(string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        if (! in_array($tenant->status, ['provisioning', 'failed'], true)) {
            throw new ApiException('already_provisioned', 'This tenant is already set up.', 409);
        }
        ActivityLog::record('tenant.provisioning_retried', $tenant->id);
        $link = $this->provisioner->provision($tenant);

        return response()->json(['tenant' => $this->present($tenant->fresh(), detail: true), 'activation_url' => $link]);
    }

    /** Only while the owner has never signed in: afterwards this would let platform staff take over the account. */
    public function activationLink(string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        if ($tenant->status !== 'active') {
            throw new ApiException('tenant_not_ready', 'The tenant must be active.', 409);
        }
        $token = $tenant->run(function () {
            $owner = User::where('is_owner', true)->whereNull('password')->first();

            return $owner?->issueActivationToken();
        });
        if (! $token) {
            throw new ApiException('owner_already_active', 'The owner has already activated their account.', 409);
        }
        ActivityLog::record('tenant.activation_link_issued', $tenant->id);

        return response()->json(['activation_url' => $tenant->activationPath($token)]);
    }

    public function updateSubscription(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate([
            'plan_id' => 'required|integer|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,annual',
            'status' => 'required|in:trial,active,cancelled',
            'expires_at' => 'required|date_format:Y-m-d',
            'custom_max_companies' => 'nullable|integer|min:1',
            'custom_max_branches' => 'nullable|integer|min:1',
            'custom_max_users' => 'nullable|integer|min:1',
        ]);
        $data['expires_at'] = CarbonImmutable::parse($data['expires_at'])->endOfDay(); // the last day counts
        $before = $tenant->subscription->only(array_keys($data));
        $tenant->subscription->update($data);
        ActivityLog::record('subscription.updated', $tenant->id, ['before' => $before, 'after' => $data]);

        return response()->json($this->present($tenant->fresh(), detail: true));
    }

    private function present(Tenant $tenant, bool $detail = false): array
    {
        $tenant->loadMissing('subscription.plan');
        $sub = $tenant->subscription;
        $out = [
            ...$tenant->only('id', 'tenant_code', 'name', 'shop_id', 'status', 'contact_name', 'contact_email', 'contact_phone', 'created_at'),
            'subscription' => $sub ? [...$sub->only('plan_id', 'billing_cycle', 'status', 'starts_at', 'expires_at', 'custom_max_companies', 'custom_max_branches', 'custom_max_users'), 'plan' => $sub->plan->name, ...$sub->standing()] : null,
        ];
        if ($detail) {
            $out['provisioning_logs'] = $tenant->provisioningLogs()->get(['operation', 'status', 'error_message', 'created_at']);
            $ready = ! in_array($tenant->status, ['provisioning', 'failed'], true);
            // Counts only: platform staff do not see the customer's business records.
            $out['usage'] = $ready ? $tenant->run(fn () => app(PlanLimits::class)->usage()) : null;
            $out['owner_activated'] = $ready && $tenant->run(fn () => User::where('is_owner', true)->whereNotNull('password')->exists());
            $out['limits'] = $sub?->limits();
        }

        return $out;
    }
}
