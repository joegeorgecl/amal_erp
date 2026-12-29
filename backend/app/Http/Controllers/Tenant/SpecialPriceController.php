<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Category;
use App\Models\Tenant\Company;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductUnit;
use App\Models\Tenant\SpecialPrice;
use App\Services\Access\Scope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Offers: lower prices between two dates. They start and end by themselves. */
class SpecialPriceController extends DocumentController
{
    private const MAX_LINES = 2000;

    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request, 'products.view');
        $status = $request->validate(['status' => 'nullable|in:running,upcoming,ended,stopped'])['status'] ?? null;
        $today = $company->today();
        $search = $this->search($request);
        $query = SpecialPrice::with(['branch:id,name', 'user:id,name'])->withCount('lines')->where('company_id', $company->id)
            ->when($status, fn ($q) => $q->where('is_active', $status !== 'stopped'))
            ->when($status === 'running', fn ($q) => $q->where('starts_on', '<=', $today)->where('ends_on', '>=', $today))
            ->when($status === 'upcoming', fn ($q) => $q->where('starts_on', '>', $today))
            ->when($status === 'ended', fn ($q) => $q->where('ends_on', '<', $today))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('name', "%$search%")->orWhereHas('lines.unit.product', fn ($p) => $p->whereLike('name', "%$search%")->orWhereLike('sku', "%$search%"))));

        return $this->page($query, fn (SpecialPrice $s) => [...$s->only('id', 'name', 'starts_on', 'ends_on', 'lines_count'), 'branch' => $s->branch?->name, 'user' => $s->user->name, 'status' => $s->status($today)]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $offer = SpecialPrice::with('lines')->find($id) ?? $this->access->deny();
        $company = Company::findOrFail($offer->company_id);
        $this->access->allowsWithin($request->user(), 'products.view', $company->id) || $this->access->deny();
        $prices = $offer->lines->pluck('price', 'product_unit_id');
        $units = ProductUnit::with(['unit', 'product'])->whereIn('id', $prices->keys())->get()->sortBy(fn ($u) => [$u->product->name, $u->product_id, $u->factor])->values();

        return response()->json([
            ...$offer->only('id', 'name', 'branch_id', 'starts_on', 'ends_on', 'is_active'), 'status' => $offer->status($company->today()),
            'can_manage' => $this->access->allows($request->user(), 'products.manage', Scope::company($company)),
            'lines' => $units->map(fn (ProductUnit $u) => [...self::unit($u), 'price' => $prices[$u->id]]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, $this->company($request, 'products.manage'), new SpecialPrice);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $offer = SpecialPrice::find($id) ?? $this->access->deny();
        $company = Company::findOrFail($offer->company_id);
        $this->access->authorize($request->user(), 'products.manage', Scope::company($company));

        return $this->save($request, $company, $offer);
    }

    /** What can be put on an offer: products found by name or barcode, or everything in a category and the categories below it. */
    public function products(Request $request): JsonResponse
    {
        $company = $this->company($request, 'products.manage');
        $data = $request->validate(['category_id' => 'nullable|integer']);
        $query = Product::where(['company_id' => $company->id, 'is_active' => true])->whereNull('system_key')->orderBy('name')->orderBy('id');
        if (isset($data['category_id'])) {
            $parents = Category::where('company_id', $company->id)->pluck('parent_id', 'id');
            $inside = [$data['category_id']];
            do {
                $count = count($inside);
                $inside = [...$inside, ...$parents->filter(fn ($p, $id) => in_array($p, $inside, true) && ! in_array($id, $inside, true))->keys()];
            } while (count($inside) > $count);
            $query->whereIn('category_id', $inside)->limit(self::MAX_LINES);
        } else {
            $query->search($this->search($request))->limit(20);
        }
        $products = $query->with('units.unit')->get();

        return response()->json(['data' => $products->map(fn (Product $p) => [
            ...$p->only('id', 'sku', 'name', 'name_ar'), 'units' => $p->units->sortBy('factor')->values()->map(fn (ProductUnit $u) => self::unit($u->setRelation('product', $p))),
        ])]);
    }

    private function save(Request $request, Company $company, SpecialPrice $offer): JsonResponse
    {
        $data = $this->strings($request->validate([
            'name' => 'required|string|max:100', 'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'branch_id' => ['nullable', 'integer', Rule::exists(Branch::class, 'id')->where('company_id', $company->id)], 'is_active' => 'required|boolean',
            'lines' => 'required|array|min:1|max:'.self::MAX_LINES, 'lines.*.product_unit_id' => 'required|integer|distinct', 'lines.*.price' => ['required', ...self::QUANTITY],
        ]), ['price']);
        $units = ProductUnit::with(['product', 'unit'])->where('company_id', $company->id)->whereIn('id', array_column($data['lines'], 'product_unit_id'))->get()->keyBy('id');
        $counts = $data['is_active'] && $data['ends_on'] >= $company->today(); // an offer that is over can be kept as it was
        foreach ($data['lines'] as $i => $line) {
            $unit = $units[$line['product_unit_id']] ?? throw ValidationException::withMessages(["lines.$i.product_unit_id" => 'A product on this list no longer exists.']);
            if ($counts && bccomp($line['price'], $unit->selling_price, 3) >= 0) {
                throw ValidationException::withMessages(["lines.$i.price" => "The special price of \"{$unit->product->name}\" ({$unit->unit->name}) must be lower than its usual price."]);
            }
        }

        DB::transaction(function () use ($request, $company, $offer, $data) {
            $keep = ['name', 'branch_id', 'starts_on', 'ends_on', 'is_active'];
            $shape = fn () => [...$offer->only($keep), 'prices' => $offer->lines()->pluck('price', 'product_unit_id')->all()];
            $before = $offer->exists ? $shape() : null;
            $offer->fill([...array_intersect_key($data, array_flip($keep)), 'branch_id' => $data['branch_id'] ?? null]);
            if (! $offer->exists) {
                $offer->fill(['company_id' => $company->id, 'user_id' => $request->user()->id]);
            }
            $offer->save();
            $offer->lines()->delete();
            foreach (array_chunk($data['lines'], 500) as $part) {
                DB::table('special_price_lines')->insert(array_map(fn ($l) => ['special_price_id' => $offer->id, 'product_unit_id' => $l['product_unit_id'], 'price' => $l['price']], $part));
            }
            AuditLog::record($before ? 'updated' : 'created', $offer, $before, $shape(), $company->id, $offer->branch_id);
        });

        return response()->json($offer->only('id', 'name'), $offer->wasRecentlyCreated ? 201 : 200);
    }

    private function company(Request $request, string $permission): Company
    {
        $company = Company::find($request->validate(['company_id' => 'required|integer'])['company_id']) ?? $this->access->deny();
        $user = $request->user();
        // Staff of one branch can look, but prices are decided for the whole company.
        $allowed = $permission === 'products.view' ? $this->access->allowsWithin($user, $permission, $company->id) : $this->access->allows($user, $permission, Scope::company($company));

        return $allowed ? $company : $this->access->deny();
    }

    private static function unit(ProductUnit $u): array
    {
        return ['product_unit_id' => $u->id, 'product_id' => $u->product_id, 'name' => $u->product->name, 'name_ar' => $u->product->name_ar, 'sku' => $u->product->sku, 'unit' => $u->unit->name, 'usual' => $u->selling_price, 'min_price' => $u->min_price, 'barcode' => $u->barcode];
    }
}
