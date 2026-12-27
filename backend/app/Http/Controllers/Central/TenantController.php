<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Models\Central\ActivityLog;
use App\Models\Central\Domain;
use App\Models\Central\Tenant;
use App\Models\Tenant\User;
use App\Services\Tenancy\PlanLimits;
use App\Services\Tenancy\TenantProvisioner;
use App\Support\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantController extends Controller
{
    public function __construct(private TenantProvisioner $provisioner) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search'));
        $page = Tenant::with(['domains', 'subscription.plan'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('name', "%$search%")->orWhereLike('contact_email', "%$search%")))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest()->paginate(20);

        return response()->json($page->through(fn (Tenant $t) => $this->present($t)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'company_name' => 'required|string|max:150',
            'slug' => [
                'required', 'string', 'max:40', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', Rule::unique('tenants'),
                function ($attribute, $value, $fail) {
                    $domain = $value.'.'.config('platform.base_domain');
                    if (in_array($domain, config('tenancy.central_domains'), true) || in_array($value, ['www', 'api', 'mail'], true) || Domain::where('domain', $domain)->exists()) {
                        $fail('This address is not available.');
                    }
                },
            ],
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

        return response()->json(['activation_url' => $tenant->frontendUrl("/activate#$token")]);
    }

    public function updateSubscription(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $data = $request->validate([
            'plan_id' => 'required|integer|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,annual',
            'status' => 'required|in:trial,active,cancelled',
            'expires_at' => 'required|date',
            'custom_max_companies' => 'nullable|integer|min:1',
            'custom_max_branches' => 'nullable|integer|min:1',
            'custom_max_users' => 'nullable|integer|min:1',
        ]);
        $before = $tenant->subscription->only(array_keys($data));
        $tenant->subscription->update($data);
        ActivityLog::record('subscription.updated', $tenant->id, ['before' => $before, 'after' => $data]);

        return response()->json($this->present($tenant->fresh(), detail: true));
    }

    public function addDomain(Request $request, string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $request->merge(['domain' => Str::lower(trim((string) $request->input('domain')))]);
        $base = '.'.config('platform.base_domain');
        $data = $request->validate([
            'domain' => [
                'required', 'string', 'max:190', 'regex:/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', 'unique:domains,domain',
                function ($attribute, $value, $fail) use ($base) {
                    if (in_array($value, config('tenancy.central_domains'), true) || str_ends_with($value, $base)) {
                        $fail('Enter a domain that the customer owns.');
                    }
                },
            ],
        ]);
        $tenant->domains()->create(['domain' => $data['domain'], 'verification_token' => Str::random(40)]);
        ActivityLog::record('domain.added', $tenant->id, $data);

        return response()->json($this->present($tenant->fresh(), detail: true), 201);
    }

    public function verifyDomain(string $id, int $domainId): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);
        $domain = $tenant->domains()->findOrFail($domainId);
        $records = @dns_get_record('_pos-verify.'.$domain->domain, DNS_TXT) ?: [];
        if (! in_array($domain->verification_token, array_column($records, 'txt'), true)) {
            throw new ApiException('domain_not_verified', 'The DNS TXT record was not found yet. DNS changes can take some time.');
        }
        $domain->update(['verification_status' => 'verified']);
        ActivityLog::record('domain.verified', $tenant->id, ['domain' => $domain->domain]);

        return response()->json($this->present($tenant->fresh(), detail: true));
    }

    private function present(Tenant $tenant, bool $detail = false): array
    {
        $tenant->loadMissing(['domains', 'subscription.plan']);
        $sub = $tenant->subscription;
        $out = [
            ...$tenant->only('id', 'tenant_code', 'name', 'slug', 'status', 'contact_name', 'contact_email', 'contact_phone', 'created_at'),
            'url' => $tenant->frontendUrl(),
            'domains' => $tenant->domains->map(fn ($d) => [
                ...$d->only('id', 'domain', 'is_primary', 'verification_status'),
                'verification_record' => $d->verification_status === 'pending' ? ['name' => '_pos-verify.'.$d->domain, 'value' => $d->verification_token] : null,
            ]),
            'subscription' => $sub ? [...$sub->only('plan_id', 'billing_cycle', 'status', 'starts_at', 'expires_at', 'custom_max_companies', 'custom_max_branches', 'custom_max_users'), 'plan' => $sub->plan->name, 'usable' => $sub->isUsable()] : null,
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
