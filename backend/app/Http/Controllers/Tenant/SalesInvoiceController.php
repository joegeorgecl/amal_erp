<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Product;
use App\Models\Tenant\Sale;
use App\Services\Access\AccessControl;
use App\Services\Sales\SaleService;
use App\Services\Sales\SalesForm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Sales written in the office instead of at the till. Reading them is in SaleController, together with till sales. */
class SalesInvoiceController extends DocumentController
{
    public function __construct(AccessControl $access, private SaleService $sales, private SalesForm $form)
    {
        parent::__construct($access);
    }

    public function store(Request $request): JsonResponse
    {
        $branch = $this->branch($request, 'sales.invoice');
        $today = $branch->company->today();
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'customer_id' => 'required|integer', 'due_date' => "nullable|date_format:Y-m-d|after_or_equal:$today",
            'document_id' => 'nullable|integer', 'delivery_id' => 'nullable|integer',
            'reference' => 'nullable|string|max:100', 'note' => 'nullable|string|max:500', 'terms' => 'nullable|string|max:2000', 'salesperson_id' => 'nullable|integer',
            'discount' => ['nullable', ...self::AMOUNT], 'expected_total' => ['required', ...self::AMOUNT],
            'lines' => 'required|array|min:1|max:300', 'lines.*.product_unit_id' => 'required|integer|distinct',
            'lines.*.quantity' => ['required', ...self::QUANTITY], 'lines.*.unit_price' => ['required', ...self::AMOUNT], 'lines.*.discount' => ['nullable', ...self::AMOUNT],
            'payment' => 'nullable|array', 'payment.method' => 'required_with:payment|in:cash,card,bank', 'payment.amount' => ['required_with:payment', ...self::AMOUNT],
        ]), ['quantity', 'unit_price', 'discount', 'expected_total', 'amount']);
        if (isset($data['payment']) && ! $this->can($request->user(), 'sales.receive_payment', $branch)) {
            $this->access->deny('You are not allowed to receive payments.');
        }
        $sale = $this->sales->invoice($request->user(), $branch, $data, $this->can($request->user(), 'sales.discount.override', $branch));

        return response()->json($sale->only('id', 'number', 'total'), 201);
    }

    public function pay(Request $request, int $id): JsonResponse
    {
        $sale = Sale::with('branch.company')->find($id);
        if (! $sale || ! $this->can($request->user(), 'sales.receive_payment', $sale->branch)) {
            $this->access->deny();
        }
        $company = $sale->branch->company;
        $sold = $sale->sold_at->copy()->setTimezone($company->timezone())->toDateString();
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', 'method' => 'required|in:cash,card,bank', 'amount' => ['required', ...self::QUANTITY],
            'paid_on' => "required|date_format:Y-m-d|after_or_equal:$sold|before_or_equal:{$company->today()}", 'reference' => 'nullable|string|max:100',
        ]), ['amount']);
        $this->sales->receive($request->user(), $sale, $data);

        return response()->json(['id' => $sale->id], 201);
    }

    /** Quotations and orders use the same form as invoices. */
    private function formBranch(Request $request): Branch
    {
        $branch = Branch::find((int) $request->validate(['branch_id' => 'required|integer'])['branch_id']);

        return $this->branch($request, $branch && $this->can($request->user(), 'sales.quote', $branch) ? 'sales.quote' : 'sales.invoice');
    }

    /** Goods and services to put on an invoice, with today's prices. */
    public function products(Request $request): JsonResponse
    {
        $branch = $this->formBranch($request);
        $like = '%'.$this->search($request).'%';
        $rows = Product::with(['units.unit', 'taxGroup'])->where(['company_id' => $branch->company_id, 'is_active' => true])
            ->where(fn ($q) => $q->whereLike('name', $like)->orWhereLike('name_ar', $like)->orWhereLike('sku', $like)->orWhereHas('units', fn ($u) => $u->where('barcode', $this->search($request))))
            ->orderBy('name')->orderBy('id')->limit(20)->get();

        return response()->json(['data' => $this->form->products($rows, $branch->id)]);
    }

    /** Who can be the salesperson, and the service used for the delivery charge. */
    public function options(Request $request): JsonResponse
    {
        $branch = $this->formBranch($request);
        $delivery = Product::where(['company_id' => $branch->company_id, 'system_key' => 'delivery', 'is_active' => true])->get();

        return response()->json(['sellers' => SalesForm::sellers($branch->company_id), 'delivery' => $this->form->products($delivery, $branch->id)->first()]);
    }

    public function customers(Request $request): JsonResponse
    {
        $branch = $this->formBranch($request);
        $like = '%'.$this->search($request).'%';
        $rows = Customer::where(['company_id' => $branch->company_id, 'is_active' => true])
            ->where(fn ($q) => $q->whereLike('name', $like)->orWhereLike('name_ar', $like)->orWhereLike('mobile', $like)->orWhereLike('code', $like)->orWhereLike('vat_number', $like))
            ->orderByDesc('is_walk_in')->orderBy('name')->limit(20)->get();

        return response()->json(['data' => $this->form->customers($rows)]);
    }
}
