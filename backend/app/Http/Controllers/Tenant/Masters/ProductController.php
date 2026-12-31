<?php

namespace App\Http\Controllers\Tenant\Masters;

use App\Http\Controllers\Tenant\MasterController;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\InventoryMovement;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductUnit;
use App\Models\Tenant\Unit;
use App\Services\Access\AccessControl;
use App\Services\Access\Scope;
use App\Services\Companies\Sequence;
use App\Services\Inventory\ProductImport;
use App\Services\Inventory\ProductPhotos;
use App\Services\Inventory\ProductWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductController extends MasterController
{
    protected string $model = Product::class;

    protected string $viewPermission = 'products.view';

    protected string $managePermission = 'products.manage';

    protected array $search = ['name', 'name_ar', 'sku'];

    public function __construct(AccessControl $access, private ProductWriter $writer)
    {
        parent::__construct($access);
    }

    protected function query(): Builder
    {
        return Product::with(['units.unit:id,name,name_ar,code,allows_decimals', 'category:id,name,name_ar', 'brand:id,name', 'taxGroup:id,name,rate']);
    }

    protected function applySearch(Builder $q, string $search): void
    {
        $q->search($search);
    }

    protected function rules(Request $request, int $companyId, ?Model $record): array
    {
        return [
            ...$this->names(),
            'sku' => ['nullable', 'string', 'max:50', $this->unique('sku', $companyId, $record)],
            'description' => 'nullable|string|max:2000',
            'photo' => ['sometimes', 'nullable', 'string', 'max:410000', function ($attribute, $value, $fail) {
                if (ProductPhotos::isNew($value) && ! ProductPhotos::read($value)) {
                    $fail('This picture cannot be used. Choose a JPG, PNG or WebP picture.');
                }
            }],
            'type' => 'required|in:stock,service',
            'category_id' => ['required', 'integer', $this->ref('categories', $companyId)],
            'brand_id' => ['nullable', 'integer', $this->ref('brands', $companyId)],
            'tax_group_id' => ['required', 'integer', $this->ref('tax_groups', $companyId)],
            'price_includes_tax' => 'required|boolean',
            'tracks_expiry' => 'sometimes|boolean',
            'tracks_serials' => 'sometimes|boolean',
            'warranty_months' => 'nullable|integer|min:0|max:600',
            'cost_price' => 'nullable|numeric|min:0|max:999999999|decimal:0,4',
            'reorder_level' => 'nullable|numeric|min:0|max:999999999|decimal:0,3',
            'max_stock' => ['nullable', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3', function ($attribute, $value, $fail) use ($request) {
                if ((float) $value < (float) $request->input('reorder_level')) {
                    $fail('The maximum stock cannot be less than the reorder level.');
                }
            }],
            'units' => 'required|array|min:1|max:10',
            'units.*.unit_id' => ['required', 'integer', 'distinct', $this->ref('units', $companyId)],
            'units.*.is_base' => 'required|boolean',
            'units.*.factor' => 'required|numeric|gt:0|max:999999999|decimal:0,6',
            'units.*.selling_price' => 'required|numeric|min:0|max:999999999|decimal:0,3',
            'units.*.wholesale_price' => 'nullable|numeric|min:0|max:999999999|decimal:0,3',
            'units.*.min_price' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3', function ($attribute, $value, $fail) use ($request) {
                if ((float) $value > (float) $request->input(str_replace('min_price', 'selling_price', $attribute))) {
                    $fail('The lowest price cannot be more than the selling price.');
                }
            }],
            'units.*.barcode' => ['nullable', 'string', 'max:50', 'distinct', function ($attribute, $value, $fail) use ($companyId, $record) {
                $other = ProductUnit::where('company_id', $companyId)->where('barcode', $value)->when($record, fn ($q) => $q->where('product_id', '!=', $record->id))->exists();
                if ($other) {
                    $fail("The barcode $value belongs to another product.");
                }
            }],
        ];
    }

    protected function check(array $data, int $companyId, ?Model $record): void
    {
        $base = array_values(array_filter($data['units'], fn ($u) => $u['is_base']));
        if ($record?->family_id && ProductWriter::changesFamily($record, [...$data, 'units' => $base])) {
            throw ValidationException::withMessages(['name' => ProductWriter::FAMILY_MESSAGE]);
        }
        if (count($base) !== 1 || (float) $base[0]['factor'] !== 1.0) {
            throw ValidationException::withMessages(['units' => 'Choose exactly one basic unit, with a quantity of 1.']);
        }
        if ($data['tracks_serials'] ?? $record?->tracks_serials) {
            if ($data['tracks_expiry'] ?? $record?->tracks_expiry) {
                throw ValidationException::withMessages(['tracks_serials' => 'A product can have serial numbers or an expiry date, not both.']);
            }
            if ($data['type'] !== 'stock' || Unit::whereKey($base[0]['unit_id'])->value('allows_decimals')) {
                throw ValidationException::withMessages(['tracks_serials' => 'Serial numbers need a stock product that is counted in whole pieces.']);
            }
        }
        if ($record?->system_key && $data['type'] !== 'service') {
            throw ValidationException::withMessages(['type' => 'The delivery charge is always a service.']);
        }
        if ($record && InventoryMovement::where('product_id', $record->id)->exists()) {
            if ($data['type'] !== $record->type) {
                throw ValidationException::withMessages(['type' => 'This product has stock history, so its type cannot change.']);
            }
            if ($base[0]['unit_id'] !== $record->units->firstWhere('is_base', true)?->unit_id) {
                throw ValidationException::withMessages(['units' => 'This product has stock history, so its basic unit cannot change.']);
            }
        }
    }

    protected function save(Model $record, array $data): Model
    {
        return $this->writer->save($record, $data);
    }

    /** Products from an Excel file. The browser reads the file and sends its rows; with `check` nothing is saved. */
    public function import(Request $request, ProductImport $import): JsonResponse
    {
        $data = $request->validate(['company_id' => 'required|integer', 'branch_id' => 'nullable|integer', 'check' => 'required|boolean', 'rows' => ['required', 'array', 'min:1', 'max:'.($request->boolean('check') ? 5000 : 500), function ($a, $rows, $fail) {
            if (! array_is_list($rows) || array_filter($rows, fn ($r) => ! is_array($r))) {
                $fail('This file could not be read.');
            }
        }]]);
        $this->authorizeManage($request, (int) $data['company_id']);
        $company = Company::findOrFail($data['company_id']);
        $branch = null;
        if (isset($data['branch_id'])) {
            $branch = Branch::where(['company_id' => $company->id, 'is_active' => true])->find($data['branch_id']);
            if (! $branch || ! $this->access->allows($request->user(), 'inventory.adjust', Scope::branch($branch))) {
                $this->access->deny();
            }
        }

        return response()->json($data['check'] ? $import->check($company, $branch, $data['rows']) : $import->run($request->user(), $company, $branch, $data['rows']));
    }

    /** Gives products without a barcode one of the shop's own. Manufacturers never use numbers that start with 29. */
    public function barcodes(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => 'required|integer', 'unit_ids' => 'required|array|min:1|max:500', 'unit_ids.*' => 'integer|distinct']);
        if (! $this->access->allowsWithin($request->user(), $this->managePermission, (int) $data['company_id'])) {
            $this->access->deny();
        }
        $made = DB::transaction(fn () => ProductUnit::where('company_id', $data['company_id'])->whereIn('id', $data['unit_ids'])->whereNull('barcode')->orderBy('id')->lockForUpdate()->get()
            ->mapWithKeys(function (ProductUnit $unit) {
                do {
                    $code = self::ean13('29'.str_pad((string) Sequence::next($unit->company_id, 'barcodes'), 10, '0', STR_PAD_LEFT));
                } while (ProductUnit::where(['company_id' => $unit->company_id, 'barcode' => $code])->exists());
                $unit->update(['barcode' => $code]);
                AuditLog::record('barcode', $unit->product, null, ['barcode' => $code], $unit->company_id);

                return [$unit->id => $code];
            }));

        return response()->json(['data' => (object) $made->all()]);
    }

    /** Adds the check digit to 12 digits. */
    private static function ean13(string $digits): string
    {
        $sum = 0;
        foreach (str_split($digits) as $i => $d) {
            $sum += (int) $d * ($i % 2 ? 3 : 1);
        }

        return $digits.((10 - $sum % 10) % 10);
    }

    protected function snapshot(Model $record): array
    {
        return $this->writer->snapshot($record);
    }

    protected function present(Model $record, Request $request): array
    {
        $out = $record->toArray();
        $user = $request->user();
        // Cashiers can see products but not what the shop paid for them.
        if (! $this->access->allowsWithin($user, 'products.manage', $record->company_id) && ! $this->access->allowsWithin($user, 'purchases.view', $record->company_id)) {
            unset($out['cost_price']);
        }

        return $out;
    }
}
