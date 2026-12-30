<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\BranchDocument;
use App\Models\Tenant\Delivery;
use App\Models\Tenant\Product;
use App\Models\Tenant\SalesDocument;
use App\Services\Access\AccessControl;
use App\Services\Inventory\SerialService;
use App\Services\Sales\SalesDocumentService;
use App\Services\Sales\SalesForm;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Quotations, sales orders, unfinished invoices, and deliveries. */
class SalesDocumentController extends DocumentController
{
    /** Who may write each type. */
    private const MANAGE = ['quotation' => 'sales.quote', 'proforma' => 'sales.quote', 'order' => 'sales.quote', 'draft' => 'sales.invoice'];

    /** Who may read. Staff who send goods need the orders too. */
    private const READ = ['sales.view', 'sales.quote', 'sales.deliver'];

    private const FIGURES = ['quantity', 'unit_price', 'discount', 'expected_total'];

    /** How the goods travel. Often only known after the delivery note was written. */
    private const TRANSPORT = [
        'driver' => 'nullable|string|max:100', 'driver_phone' => 'nullable|string|max:30', 'vehicle_number' => 'nullable|string|max:30',
        'carrier' => 'nullable|string|max:100', 'waybill' => 'nullable|string|max:60', 'ship_to' => 'nullable|string|max:255',
    ];

    public function __construct(AccessControl $access, private SalesDocumentService $documents, private SalesForm $form)
    {
        parent::__construct($access);
    }

    public function index(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => 'required|in:quotation,proforma,order,draft'])['type'];
        $search = $this->search($request);
        $query = $this->readable($request, SalesDocument::query(), $type)->where('type', $type)->with(['customer:id,name', 'branch.company', 'user:id,name', 'lines'])
            ->when($request->boolean('open'), fn ($q) => $q->where('status', 'open'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")->orWhereLike('reference', "%$search%")
                ->orWhereHas('customer', fn ($c) => $c->whereLike('name', "%$search%")->orWhereLike('mobile', "%$search%"))));

        return $this->page($query, fn (SalesDocument $d) => [
            ...$d->only('id', 'number', 'document_date', 'target_date', 'reference', 'total', 'created_at'), 'customer' => $d->customer?->name, 'branch' => $d->branch->name, 'user' => $d->user->name,
            'status' => $this->status($d, $type === 'order' ? SalesForm::fulfilled($d->id) : []),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json($this->present($this->read($request, SalesDocument::class, $id), $request));
    }

    public function store(Request $request): JsonResponse
    {
        $type = $request->validate(['type' => 'required|in:quotation,proforma,order,draft'])['type'];
        $branch = $this->branch($request, self::MANAGE[$type]);
        $data = $this->validated($request, $type, ['uuid' => 'required|uuid', 'source_id' => isset(SalesDocumentService::SOURCES[$type]) ? 'nullable|integer' : 'prohibited']);
        $document = $this->documents->save($request->user(), $branch, [...$data, 'type' => $type], $this->can($request->user(), 'sales.discount.override', $branch), null);

        return response()->json($document->only('id', 'number', 'total'), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $document = $this->writable($request, $id);
        $data = $this->validated($request, $document->type);
        $document = $this->documents->save($request->user(), $document->branch, $data, $this->can($request->user(), 'sales.discount.override', $document->branch), $document);

        return response()->json($document->only('id', 'number', 'total'));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $document = $this->writable($request, $id);
        abort_unless($document->type === 'draft', 404);
        $this->documents->deleteDraft($document);

        return response()->json(null, 204);
    }

    public function setStatus(Request $request, int $id): JsonResponse
    {
        $action = $request->validate(['action' => 'required|in:cancel,close'])['action'];

        return response()->json($this->present($this->documents->setStatus($this->writable($request, $id), $action), $request));
    }

    /** Everything a form needs to continue from this document. */
    public function form(Request $request, int $id): JsonResponse
    {
        return response()->json($this->form->fill($this->read($request, SalesDocument::class, $id), null));
    }

    public function deliver(Request $request, int $id): JsonResponse
    {
        $order = $this->document($request, SalesDocument::class, $id, 'sales.deliver');
        $data = $this->strings($request->validate([
            'uuid' => 'required|uuid', ...self::TRANSPORT, 'note' => 'nullable|string|max:500', 'lines' => 'required|array|min:1|max:300',
            'lines.*.line_id' => 'required|integer|distinct', 'lines.*.quantity' => ['required', ...self::QUANTITY], ...SerialService::RULES,
        ]), self::FIGURES);

        return response()->json($this->documents->deliver($request->user(), $order, $data)->only('id', 'number'), 201);
    }

    public function transport(Request $request, int $id): JsonResponse
    {
        $delivery = $this->document($request, Delivery::class, $id, 'sales.deliver');

        return response()->json($this->documents->setTransport($delivery, $request->validate(self::TRANSPORT))->only('id', 'number'));
    }

    public function deliveries(Request $request): JsonResponse
    {
        $search = $this->search($request);
        $query = $this->readable($request, Delivery::query())->with(['customer:id,name', 'branch:id,name', 'user:id,name', 'order:id,number', 'sale:id,number,delivery_id'])
            ->when($request->boolean('open'), fn ($q) => $q->whereNull('cancelled_at')->whereDoesntHave('sale'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereLike('number', "%$search%")
                ->orWhereHas('customer', fn ($c) => $c->whereLike('name', "%$search%"))->orWhereHas('order', fn ($o) => $o->whereLike('number', "%$search%"))));

        return $this->page($query, fn (Delivery $d) => [
            ...$d->only('id', 'number', 'created_at', 'driver', 'vehicle_number'), 'customer' => $d->customer->name, 'branch' => $d->branch->name, 'user' => $d->user->name,
            'order_number' => $d->order->number, 'sale_number' => $d->sale?->number, 'status' => self::deliveryStatus($d),
        ]);
    }

    public function delivery(Request $request, int $id): JsonResponse
    {
        $d = $this->read($request, Delivery::class, $id);
        $status = self::deliveryStatus($d);
        $serials = SerialService::onLines($d->lines, SerialService::of('delivery', $d->id));

        return response()->json([
            ...$d->only('id', 'number', 'created_at', 'note', 'sales_document_id', ...array_keys(self::TRANSPORT)), 'branch' => $d->branch->name, 'user' => $d->user->name, 'customer' => $this->customer($d),
            'order_number' => $d->order->number, 'reference' => $d->order->reference, 'sale_id' => $d->sale?->id, 'sale_number' => $d->sale?->number, 'status' => $status,
            'lines' => $d->lines->map(fn ($l) => [...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity'), 'serials' => $serials[$l->id]]),
            'can' => [
                'cancel' => $status === 'open' && $this->can($request->user(), 'sales.deliver', $d->branch), 'transport' => $status !== 'cancelled' && $this->can($request->user(), 'sales.deliver', $d->branch),
                'invoice' => $status === 'open' && $this->can($request->user(), 'sales.invoice', $d->branch),
            ],
        ]);
    }

    public function deliveryForm(Request $request, int $id): JsonResponse
    {
        $delivery = $this->document($request, Delivery::class, $id, 'sales.invoice');

        return response()->json($this->form->fill($delivery->order, $delivery));
    }

    public function cancelDelivery(Request $request, int $id): JsonResponse
    {
        return response()->json($this->documents->cancelDelivery($request->user(), $this->document($request, Delivery::class, $id, 'sales.deliver'))->only('id', 'number'));
    }

    /** @param  array<string, mixed>  $more */
    private function validated(Request $request, string $type, array $more = []): array
    {
        return $this->strings($request->validate([
            ...$more, 'customer_id' => ($type === 'draft' ? 'nullable' : 'required').'|integer', 'document_date' => 'required|date_format:Y-m-d',
            'target_date' => 'nullable|date_format:Y-m-d|after_or_equal:document_date', 'reference' => 'nullable|string|max:100', 'note' => 'nullable|string|max:500',
            'terms' => 'nullable|string|max:2000', 'salesperson_id' => 'nullable|integer',
            'discount' => ['nullable', ...self::AMOUNT], 'expected_total' => ['required', ...self::AMOUNT],
            'lines' => 'required|array|min:1|max:300', 'lines.*.product_unit_id' => 'required|integer|distinct',
            'lines.*.quantity' => ['required', ...self::QUANTITY], 'lines.*.unit_price' => ['required', ...self::AMOUNT], 'lines.*.discount' => ['nullable', ...self::AMOUNT],
        ]), self::FIGURES);
    }

    private function writable(Request $request, int $id): SalesDocument
    {
        return $this->document($request, SalesDocument::class, $id, self::MANAGE[SalesDocument::whereKey($id)->value('type') ?? 'draft']);
    }

    /** @return list<string> */
    private function readers(?string $type): array
    {
        return $type === 'draft' ? [self::MANAGE['draft']] : self::READ;
    }

    /**
     * @template T of BranchDocument
     *
     * @param  class-string<T>  $model
     * @return T
     */
    private function read(Request $request, string $model, int $id): BranchDocument
    {
        $document = $model::with('branch.company')->find($id);
        if (! $document || ! collect($this->readers($document->type))->contains(fn ($p) => $this->can($request->user(), $p, $document->branch))) {
            $this->access->deny();
        }

        return $document;
    }

    private function readable(Request $request, Builder $query, ?string $type = null): Builder
    {
        $user = $request->user();
        $held = array_filter($this->readers($type), fn ($p) => $this->access->allowsAnywhere($user, $p));
        if (! $held) {
            $this->access->deny();
        }
        $table = $query->getModel()->getTable();
        $companyId = (int) $request->validate(['company_id' => 'required|integer'])['company_id'];

        return $query->where("$table.company_id", $companyId)->where(function (Builder $q) use ($held, $user, $table) {
            foreach ($held as $permission) {
                $q->orWhere(fn (Builder $q) => $this->access->restrict($q->whereRaw('true'), $user, $permission, "$table.company_id", "$table.branch_id"));
            }
        });
    }

    private function present(SalesDocument $document, Request $request): array
    {
        $document = SalesDocument::with(['branch.company', 'customer', 'user:id,name', 'salesperson:id,name', 'lines', 'source:id,number,type', 'deliveries.sale:id,number,delivery_id', 'sales:id,number,total,sold_at,sales_document_id'])->find($document->id);
        $done = $document->type === 'order' ? SalesForm::fulfilled($document->id) : [];
        $user = $request->user();
        $numbered = Product::whereIn('id', $document->lines->pluck('product_id'))->where('tracks_serials', true)->pluck('id')->flip();
        $status = $this->status($document, $done);
        $live = in_array($status, ['open', 'partly'], true);
        $manage = $this->can($user, self::MANAGE[$document->type], $document->branch);

        return [
            ...$document->only('id', 'type', 'number', 'document_date', 'target_date', 'reference', 'note', 'terms', 'discount', 'net', 'tax', 'rounding', 'total', 'created_at', 'source_id'), 'status' => $status,
            'source_number' => $document->source?->number, 'source_type' => $document->source?->type, 'branch_id' => $document->branch_id, 'branch' => $document->branch->name, 'user' => $document->user->name, 'salesperson' => ($document->salesperson ?? $document->user)->name, 'customer' => $this->customer($document),
            'lines' => $document->lines->map(fn ($l) => [
                ...$l->only('id', 'name', 'name_ar', 'unit_name', 'quantity', 'unit_price', 'discount', 'tax_rate', 'price_includes_tax', 'net', 'tax', 'total', 'product_id'), 'done' => $done[SalesForm::key($l)] ?? '0', 'factor' => (float) $l->factor, 'tracks_serials' => isset($numbered[$l->product_id]),
            ]),
            'deliveries' => $document->deliveries->map(fn ($d) => [...$d->only('id', 'number', 'created_at'), 'status' => self::deliveryStatus($d)]),
            'sales' => $document->sales->map->only('id', 'number', 'total', 'sold_at'),
            'can' => [
                'edit' => $manage && $document->status === 'open' && ! $done,
                'proforma' => $manage && $document->type === 'quotation' && $status === 'open',
                'order' => $manage && in_array($document->type, SalesDocument::OFFERS, true) && $status === 'open',
                'invoice' => $live && $this->can($user, 'sales.invoice', $document->branch),
                'deliver' => $live && $document->type === 'order' && $this->can($user, 'sales.deliver', $document->branch),
                'cancel' => $manage && $document->status === 'open' && ! $done,
                'close' => $manage && $status === 'partly',
            ],
        ];
    }

    private function customer(SalesDocument|Delivery $document): ?array
    {
        return $document->customer?->only('id', 'name', 'name_ar', 'vat_number', 'mobile', 'building_number', 'street', 'district', 'city', 'postal_code', 'is_walk_in');
    }

    /** What the user should see: an open order is partly or fully done once goods were sent or invoiced. */
    private function status(SalesDocument $document, array $done): string
    {
        if ($document->status !== 'open') {
            return $document->status;
        }
        if ($document->isExpired($document->branch->company->today())) {
            return 'expired';
        }
        if (! $done) {
            return 'open';
        }

        return $document->lines->every(fn ($l) => bccomp($done[SalesForm::key($l)] ?? '0', $l->quantity, 3) >= 0) ? 'done' : 'partly';
    }

    private static function deliveryStatus(Delivery $d): string
    {
        return $d->cancelled_at ? 'cancelled' : ($d->sale ? 'invoiced' : 'open');
    }
}
