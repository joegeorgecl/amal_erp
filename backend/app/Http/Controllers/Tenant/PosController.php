<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Category;
use App\Models\Tenant\Customer;
use App\Models\Tenant\HeldBill;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductFamily;
use App\Models\Tenant\Shift;
use App\Models\Tenant\SpecialPrice;
use App\Models\Tenant\User;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Companies\Sequence;
use App\Services\Inventory\BatchService;
use App\Services\Sales\SaleService;
use App\Support\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Everything the billing screen needs around a sale: the shift, the goods and held bills. */
class PosController extends Controller
{
    private const CUSTOMER = ['id', 'code', 'price_level', 'credit_limit', ...SaleController::RECEIPT['customer']];

    public function __construct(private AccessControl $access, private SaleService $sales) {}

    public function current(Request $request): JsonResponse
    {
        $user = $request->user();
        $shift = $this->open($user);

        return response()->json([
            'shift' => $shift ? $this->present($shift) : null,
            'branches' => $shift ? [] : Branch::with('company:id,name,is_active,currency')->where('is_active', true)->orderBy('name')->get()
                ->filter(fn (Branch $b) => $b->company->is_active && $this->canSell($user, $b))
                ->map(fn (Branch $b) => ['id' => $b->id, 'name' => $b->name, 'company_id' => $b->company_id, 'company' => $b->company->name, 'currency' => $b->company->currency])->values(),
        ]);
    }

    public function openShift(Request $request): JsonResponse
    {
        $data = $request->validate(['branch_id' => 'required|integer', 'opening_cash' => 'required|numeric|min:0|max:999999999|decimal:0,3']);
        $user = $request->user();
        $branch = Branch::with('company')->find($data['branch_id']);
        if (! $branch || ! $this->canSell($user, $branch)) {
            $this->access->deny();
        }
        if (! $branch->is_active || ! $branch->company->is_active) {
            throw new ApiException('branch_inactive', 'This branch is no longer active.');
        }
        $shift = DB::transaction(function () use ($user, $branch, $data) {
            User::lockForUpdate()->find($user->id);
            if ($this->open($user)) {
                throw new ApiException('shift_open', 'You already have an open shift.');
            }
            $shift = Shift::create(['company_id' => $branch->company_id, 'branch_id' => $branch->id, 'user_id' => $user->id, 'opening_cash' => $data['opening_cash'], 'opened_at' => now()]);
            AuditLog::record('opened', $shift, null, ['opening_cash' => $data['opening_cash']], $branch->company_id, $branch->id);

            return $shift;
        });

        return response()->json($this->present($shift), 201);
    }

    /** Cashiers close their own shift. A manager may close one that was left open. */
    public function closeShift(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['counted_cash' => 'required|numeric|min:0|max:999999999|decimal:0,3', 'note' => 'nullable|string|max:255']);
        $shift = Shift::with('branch')->findOrFail($id);
        if ($shift->user_id !== $request->user()->id && ! $this->manages($request->user(), $shift)) {
            $this->access->deny();
        }
        $shift = $this->sales->closeShift($request->user(), $id, (string) $data['counted_cash'], $data['note'] ?? null);

        return response()->json($this->presentClosed($shift));
    }

    public function shifts(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->access->authorizeAnywhere($user, 'sales.view');
        $query = $this->access->restrict(Shift::with(['branch:id,name,company_id', 'user:id,name']), $user, 'sales.view', 'company_id', 'branch_id')
            ->where('company_id', $request->integer('company_id'))->orderByDesc('id');

        return response()->json($query->paginate(20)->through(fn (Shift $s) => [
            ...$this->presentClosed($s), 'user' => $s->user->name, 'branch' => $s->branch->name,
            'expected_cash' => $s->expected_cash ?? $this->sales->expectedCash($s), 'can_close' => ! $s->closed_at && ($s->user_id === $user->id || $this->manages($user, $s)),
        ]));
    }

    /** All goods at once, so scanning and searching never wait for the network. */
    public function catalog(Request $request): JsonResponse
    {
        $shift = $this->requireShift($request);
        $stock = DB::table('stock_balances')->where('branch_id', $shift->branch_id)->pluck('quantity', 'product_id');
        $expired = app(BatchService::class)->expired(Branch::with('company')->find($shift->branch_id));
        $special = SpecialPrice::today($shift->branch);

        return response()->json([
            'company' => $shift->branch->company->only(SaleController::RECEIPT['company']),
            'branch' => $shift->branch->only(SaleController::RECEIPT['branch']), 'cashier' => $request->user()->name,
            'categories' => Category::where(['company_id' => $shift->company_id, 'is_active' => true])->orderBy('name')->get(['id', 'parent_id', 'name', 'name_ar']),
            'walk_in' => Customer::where(['company_id' => $shift->company_id, 'is_walk_in' => true])->first(self::CUSTOMER),
            'families' => ProductFamily::where('company_id', $shift->company_id)->get(['id', 'name', 'name_ar', 'options']),
            'products' => Product::with(['units.unit:id,name,name_ar,allows_decimals', 'taxGroup:id,rate,exemption_reason'])->where(['company_id' => $shift->company_id, 'is_active' => true])
                // The delivery charge can be sold at the till once it has a price of its own.
                ->where(fn ($q) => $q->whereNull('system_key')->orWhereHas('units', fn ($u) => $u->where('selling_price', '>', 0)))->orderBy('name')->get()
                ->map(fn (Product $p) => [
                    'id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'name_ar' => $p->name_ar, 'category_id' => $p->category_id, 'family_id' => $p->family_id, 'variant' => $p->variant, 'photo' => $p->photo, 'includes_tax' => $p->price_includes_tax, 'tracks_serials' => $p->tracks_serials,
                    'tax_rate' => (string) $p->taxGroup->getRawOriginal('rate'), 'exemption_reason' => $p->taxGroup->exemption_reason, 'stock' => $p->type === 'stock' ? (float) bcsub($stock[$p->id] ?? '0', $expired[$p->id] ?? '0', 6) : null,
                    'units' => $p->units->map(fn ($u) => [
                        'id' => $u->id, 'name' => $u->unit->name, 'name_ar' => $u->unit->name_ar, 'factor' => $u->factor, 'decimals' => $u->unit->allows_decimals,
                        'price' => $u->selling_price, 'wholesale_price' => $u->wholesale_price, 'min_price' => $u->min_price, 'special_price' => $special[$u->id] ?? null, 'barcode' => $u->barcode,
                    ]),
                ]),
        ]);
    }

    /** `all=1`: everybody, to be kept on the till for when there is no internet. */
    public function customers(Request $request): JsonResponse
    {
        $shift = $this->requireShift($request);
        $this->access->authorize($request->user(), 'customers.view', Scope::branch($shift->branch));
        $search = '%'.trim((string) $request->query('search')).'%';

        return response()->json(['data' => Customer::where(['company_id' => $shift->company_id, 'is_active' => true])
            ->where(fn ($q) => $q->whereLike('name', $search)->orWhereLike('name_ar', $search)->orWhereLike('mobile', $search)->orWhereLike('code', $search)->orWhere(fn ($q) => $this->sameMobile($q, $search)))
            ->orderByDesc('is_walk_in')->orderBy('name')->limit($request->boolean('all') ? 5000 : 20)->get(self::CUSTOMER)]);
    }

    /** Somebody new at the counter. Only a name and mobile: prices, credit and tax details are for the customer page and its own permission. */
    public function addCustomer(Request $request): JsonResponse
    {
        $shift = $this->requireShift($request);
        $this->access->authorize($request->user(), 'customers.view', Scope::branch($shift->branch));
        $data = $request->validate(['name' => 'required|string|max:150', 'mobile' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s()-]+$/', fn ($a, $v, $fail) => strlen(preg_replace('/\D/', '', $v)) < 7 ? $fail('This mobile number is too short.') : null]],
            ['mobile.regex' => 'Use only digits for the mobile number.']);
        $customer = DB::transaction(function () use ($shift, $data) {
            // Taking the code first makes two tills wait for each other, so the same number is never saved twice.
            $code = Sequence::code(Customer::class, $shift->company_id, 'C');
            if ($known = $this->sameMobile(Customer::where(['company_id' => $shift->company_id, 'is_active' => true]), $data['mobile'])->first()) {
                throw new ApiException('mobile_taken', "This mobile number already belongs to $known->name.");
            }
            $customer = Customer::create([...$data, 'company_id' => $shift->company_id, 'code' => $code, 'type' => 'B2C', 'price_level' => 'retail']);
            AuditLog::record('created', $customer, null, $customer->only('code', 'name', 'mobile'), $shift->company_id, $shift->branch_id);

            return $customer;
        });

        return response()->json(Customer::whereKey($customer->id)->first(self::CUSTOMER), 201);
    }

    /** The same number however it was typed: with spaces, or with and without the country code. */
    private function sameMobile(Builder $query, string $typed): Builder
    {
        $digits = ltrim(preg_replace('/\D/', '', $typed), '0');
        $saved = "ltrim(regexp_replace(mobile, '\\D', '', 'g'), '0')";

        return strlen($digits) < 7 ? $query->whereRaw('false') : $query->whereRaw("length($saved) >= 7 AND (right($saved, length(?)) = ? OR right(?, length($saved)) = $saved)", [$digits, $digits, $digits]);
    }

    public function held(Request $request): JsonResponse
    {
        $shift = $this->requireShift($request, 'sales.hold');

        return response()->json(['data' => HeldBill::with('user:id,name')->where('branch_id', $shift->branch_id)->orderByDesc('id')->limit(100)->get()
            ->map(fn (HeldBill $h) => ['id' => $h->id, 'label' => $h->label, 'user' => $h->user->name, 'created_at' => $h->created_at, 'items' => count($h->cart['lines'])])]);
    }

    public function hold(Request $request): JsonResponse
    {
        $shift = $this->requireShift($request, 'sales.hold');
        $data = $request->validate([
            'label' => 'nullable|string|max:100', 'cart.customer' => 'nullable|array', 'cart.discount' => 'nullable|string|max:20', 'cart.lines' => 'required|array|min:1|max:300',
            'cart.lines.*.product_unit_id' => 'required|integer', 'cart.lines.*.quantity' => 'required|string|max:20', 'cart.lines.*.discount' => 'nullable|string|max:20', 'cart.lines.*.serials' => 'nullable|array|max:1000', 'cart.lines.*.serials.*' => 'required|string|max:60',
        ]);
        $bill = HeldBill::create(['company_id' => $shift->company_id, 'branch_id' => $shift->branch_id, 'user_id' => $request->user()->id, 'label' => $data['label'] ?? null, 'cart' => $data['cart']]);

        return response()->json(['id' => $bill->id], 201);
    }

    /** Hands the bill back to one till and removes it, so that two cashiers cannot both charge for it. */
    public function resume(Request $request, int $id): JsonResponse
    {
        $shift = $this->requireShift($request, 'sales.hold');

        return DB::transaction(function () use ($shift, $id) {
            $bill = HeldBill::where('branch_id', $shift->branch_id)->lockForUpdate()->find($id) ?? throw new ApiException('not_found', 'Someone else has already resumed this bill.', 404);
            $bill->delete();

            return response()->json($bill->cart);
        });
    }

    private function open(User $user): ?Shift
    {
        return Shift::with('branch.company')->where('user_id', $user->id)->whereNull('closed_at')->first();
    }

    private function requireShift(Request $request, string $permission = 'sales.create'): Shift
    {
        $shift = $this->open($request->user()) ?? throw new ApiException('no_shift', 'Open a shift first.');
        $this->access->authorize($request->user(), $permission, Scope::branch($shift->branch));

        return $shift;
    }

    private function canSell(User $user, Branch $branch): bool
    {
        return $this->access->holdsAll($user, ['sales.create', 'sales.payment.create', 'registers.operate'], Scope::branch($branch));
    }

    private function manages(User $user, Shift $shift): bool
    {
        return $this->access->holdsAll($user, ['sales.view', 'registers.operate'], Scope::branch($shift->branch));
    }

    private function present(Shift $shift): array
    {
        $branch = $shift->branch;
        $can = fn (string $p) => $this->access->allows(request()->user(), $p, Scope::branch($branch));

        return [
            'id' => $shift->id, 'opened_at' => $shift->opened_at, 'opening_cash' => $shift->opening_cash,
            'branch' => $branch->only('id', 'code', 'name', 'name_ar'), 'company' => $branch->company->only('id', 'name', 'currency'),
            'can' => ['discount' => $can('sales.discount.override'), 'hold' => $can('sales.hold'), 'print' => $can('receipts.print'), 'customers' => $can('customers.view'), 'below_minimum' => request()->user()->is_owner],
        ];
    }

    private function presentClosed(Shift $shift): array
    {
        return $shift->only('id', 'opened_at', 'closed_at', 'opening_cash', 'expected_cash', 'counted_cash', 'note');
    }
}
