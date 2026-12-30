<?php

namespace App\Services\Sales;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Delivery;
use App\Models\Tenant\SalesDocument;
use App\Models\Tenant\User;
use App\Services\Accounting\PostingService;
use App\Services\Companies\Sequence;
use App\Services\Inventory\DocumentLines;
use App\Services\Inventory\StockService;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Quotations, proforma invoices, orders and drafts, which move neither stock nor money, and deliveries, which take goods out of stock. */
class SalesDocumentService
{
    private const NUMBERS = ['quotation' => 'QT', 'proforma' => 'PF', 'order' => 'SO'];

    /** What each type can be made from. */
    public const SOURCES = ['proforma' => ['quotation'], 'order' => ['quotation', 'proforma']];

    private const TRANSPORT = ['driver', 'driver_phone', 'vehicle_number', 'carrier', 'waybill', 'ship_to'];

    public function __construct(private SaleService $sales, private StockService $stock, private DocumentLines $lines) {}

    public function save(User $user, Branch $branch, array $data, bool $mayDiscount, ?SalesDocument $document): SalesDocument
    {
        return DB::transaction(function () use ($user, $branch, $data, $mayDiscount, $document) {
            $source = null;
            if ($document) {
                $document = SalesDocument::lockForUpdate()->find($document->id);
                if (! $document || $document->status !== 'open' || ($document->type === 'order' && $this->started($document))) {
                    throw new ApiException('not_open', 'This document can no longer be changed.');
                }
            } else {
                $this->lines->once('sales_document', $data['uuid']);
                if ($existing = SalesDocument::where(['company_id' => $branch->company_id, 'client_uuid' => $data['uuid']])->first()) {
                    return $existing;
                }
                if (! $branch->is_active || ! $branch->company->is_active) {
                    throw new ApiException('branch_inactive', 'This branch is no longer active.');
                }
                if (isset($data['source_id'])) {
                    $source = SalesDocument::where(['branch_id' => $branch->id, 'status' => 'open'])->whereIn('type', self::SOURCES[$data['type']] ?? [])->lockForUpdate()->find($data['source_id'])
                        ?? throw new ApiException('document_changed', 'This document was changed in the meantime. Open it again.');
                    $this->sales->assertNotExpired($source);
                }
            }
            $type = $document->type ?? $data['type'];
            // A draft may have no customer yet. The walk-in customer stands in, with the usual retail prices.
            $customer = $this->sales->customer($branch->company_id, $data['customer_id'] ?? null);
            if ($type === 'order' && $customer->is_walk_in) {
                throw new ApiException('needs_customer', 'Choose a registered customer for an order.');
            }
            $places = PostingService::decimals($branch->company->currency);
            [$units, $bill] = $this->sales->priced($user, $branch, $customer, $data, $mayDiscount, $document ?? $source);
            $money = fn (int $minor) => Money::fromMinor($minor, $places);
            $values = [
                'customer_id' => $type === 'draft' ? ($data['customer_id'] ?? null) : $customer->id, 'document_date' => $data['document_date'], 'target_date' => $data['target_date'] ?? null,
                'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null, 'terms' => $data['terms'] ?? null,
                'salesperson_id' => $this->sales->seller($branch->company_id, $data['salesperson_id'] ?? null), 'discount' => $data['discount'] ?? '0',
                'net' => $money($bill['net']), 'tax' => $money($bill['tax']), 'rounding' => $money($bill['rounding']), 'total' => $money($bill['total']),
            ];
            if ($document) {
                $before = $document->only('customer_id', 'total');
                $document->update($values);
                $document->lines()->delete();
                AuditLog::record('updated', $document, $before, $document->only('customer_id', 'total'), $branch->company_id, $branch->id);
            } else {
                $document = SalesDocument::create([
                    ...$values, 'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'client_uuid' => $data['uuid'], 'type' => $type, 'status' => 'open', 'source_id' => $source?->id,
                    'number' => isset(self::NUMBERS[$type]) ? Sequence::number($branch, self::NUMBERS[$type]) : null, 'user_id' => $user->id, 'created_at' => now(),
                ]);
                $source?->update(['status' => 'accepted']);
                AuditLog::record('created', $document, null, $document->only('type', 'number', 'total'), $branch->company_id, $branch->id);
            }
            foreach ($data['lines'] as $i => $line) {
                $unit = $units[$line['product_unit_id']];
                $amounts = $bill['lines'][$i];
                $document->lines()->create([
                    'company_id' => $branch->company_id, 'product_id' => $unit->product_id, 'unit_id' => $unit->unit_id, 'name' => $unit->product->name, 'name_ar' => $unit->product->name_ar,
                    'unit_name' => $unit->unit->name, 'factor' => $unit->factor, 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'discount' => $line['discount'] ?? '0',
                    'tax_rate' => $unit->product->taxGroup->rate, 'price_includes_tax' => $unit->product->price_includes_tax,
                    'net' => $money($amounts['net']), 'tax' => $money($amounts['tax']), 'total' => $money($amounts['total']),
                ]);
            }

            return $document;
        });
    }

    public function setStatus(SalesDocument $document, string $action): SalesDocument
    {
        return DB::transaction(function () use ($document, $action) {
            $document = SalesDocument::lockForUpdate()->find($document->id);
            $started = $document && $this->started($document);
            if (! $document || $document->status !== 'open' || $document->type === 'draft' || ($action === 'close') !== $started) {
                throw new ApiException('invalid_status', $action === 'cancel' && $started ? 'Goods were already sent for this order. Close it instead.' : 'This document was changed in the meantime. Open it again.');
            }
            $status = ['cancel' => 'cancelled', 'close' => 'closed'][$action];
            AuditLog::record($status, $document, ['status' => 'open'], ['status' => $status], $document->company_id, $document->branch_id);
            $document->update(['status' => $status]);

            return $document;
        });
    }

    public function deleteDraft(SalesDocument $document): void
    {
        DB::transaction(function () use ($document) {
            AuditLog::record('deleted', $document, $document->only('customer_id', 'total'), null, $document->company_id, $document->branch_id);
            SalesDocument::where(['id' => $document->id, 'type' => 'draft'])->delete();
        });
    }

    /** Goods leave the shop now and are invoiced later. Until then they wait at cost in their own account. */
    public function deliver(User $user, SalesDocument $order, array $data): Delivery
    {
        return DB::transaction(function () use ($user, $order, $data) {
            $this->lines->once('delivery', $data['uuid']);
            if ($existing = Delivery::where(['company_id' => $order->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $order = SalesDocument::lockForUpdate()->find($order->id);
            if ($order?->type !== 'order' || $order->status !== 'open') {
                throw new ApiException('not_open', 'This order is no longer open.');
            }
            $branch = $order->branch;
            $places = PostingService::decimals($branch->company->currency);
            $ordered = $order->lines->keyBy('id');
            $taken = SalesForm::fulfilled($order->id);
            foreach ($data['lines'] as $input) {
                $line = $ordered[$input['line_id']] ?? throw new ApiException('invalid_line', 'This product is not on the order.');
                $left = bcsub($line->quantity, $taken[SalesForm::key($line)] ?? '0', 3);
                if (bccomp($input['quantity'], $left, 3) > 0) {
                    throw new ApiException('too_many', "More \"$line->name\" than ordered. Still open: ".SalesForm::plain($left).'.');
                }
                $this->lines->checkWhole($line->unit_id, $line->name, $input['quantity']);
            }
            $products = $this->lines->products($ordered->pluck('product_id')->all());
            $this->stock->lock($branch, $products->where('type', 'stock')->pluck('id')->all());

            // Stock movements refer to the delivery, so it is created first and gets its value afterwards.
            $delivery = Delivery::create([
                ...$this->lines->header($user, $branch, $data['uuid'], 'DN'), 'sales_document_id' => $order->id, 'customer_id' => $order->customer_id,
                ...array_intersect_key($data, array_flip(self::TRANSPORT)), 'note' => $data['note'] ?? null, 'value' => '0',
            ]);
            $total = 0;
            foreach ($data['lines'] as $input) {
                $line = $ordered[$input['line_id']];
                $product = $products[$line->product_id];
                $cost = $product->type === 'stock' ? $this->stock->issue($branch, $product, StockService::base($input['quantity'], $line->factor), $places, 'delivery', 'delivery', $delivery->id, serials: $input['serials'] ?? null) : 0;
                $total += $cost;
                $delivery->lines()->create([...$line->only('company_id', 'product_id', 'unit_id', 'name', 'name_ar', 'unit_name', 'factor'), 'quantity' => $input['quantity'], 'cost' => Money::fromMinor($cost, $places)]);
            }
            $delivery->update(['value' => Money::fromMinor($total, $places)]);
            $this->lines->post($branch, $branch->company->today(), "Delivery $delivery->number", 'delivery', $delivery->id, $places, ['goods_delivered' => $total, 'inventory' => -$total]);
            AuditLog::record('created', $delivery, null, $delivery->only('number', 'value'), $branch->company_id, $branch->id);

            return $delivery;
        });
    }

    /** Goods and money stay as they are, so this can be written down at any time. */
    public function setTransport(Delivery $delivery, array $data): Delivery
    {
        return DB::transaction(function () use ($delivery, $data) {
            $delivery = Delivery::lockForUpdate()->find($delivery->id);
            if ($delivery->cancelled_at) {
                throw new ApiException('invalid_status', 'This delivery was cancelled.');
            }
            $before = $delivery->only(self::TRANSPORT);
            $delivery->update(array_intersect_key($data, $before));
            AuditLog::record('updated', $delivery, $before, $delivery->only(self::TRANSPORT), $delivery->company_id, $delivery->branch_id);

            return $delivery;
        });
    }

    /** The goods came back before they were invoiced. After the invoice, a sales return does this. */
    public function cancelDelivery(User $user, Delivery $delivery): Delivery
    {
        return DB::transaction(function () use ($user, $delivery) {
            SalesDocument::lockForUpdate()->find($delivery->sales_document_id);
            $delivery = Delivery::lockForUpdate()->find($delivery->id);
            if ($delivery->cancelled_at || $delivery->sale()->exists()) {
                throw new ApiException('already_invoiced', $delivery->cancelled_at ? 'This delivery was cancelled.' : 'This delivery already has an invoice. Return the goods from the invoice instead.');
            }
            $branch = $delivery->branch;
            $places = PostingService::decimals($branch->company->currency);
            $products = $this->lines->products($delivery->lines->pluck('product_id')->all());
            $this->stock->lock($branch, $products->where('type', 'stock')->pluck('id')->all());
            foreach ($delivery->lines as $line) {
                if ($products[$line->product_id]->type === 'stock') {
                    $this->stock->receive($branch, $products[$line->product_id], StockService::base($line->quantity, $line->factor), Money::toMinor($line->cost, $places), $places, 'delivery_cancelled', 'delivery', $delivery->id, origins: [['delivery', $delivery->id]]);
                }
            }
            $total = Money::toMinor($delivery->value, $places);
            $this->lines->post($branch, $branch->company->today(), "Delivery $delivery->number cancelled", 'delivery_cancelled', $delivery->id, $places, ['inventory' => $total, 'goods_delivered' => -$total]);
            $delivery->update(['cancelled_by' => $user->id, 'cancelled_at' => now()]);
            AuditLog::record('cancelled', $delivery, null, $delivery->only('number'), $branch->company_id, $branch->id);

            return $delivery;
        });
    }

    private function started(SalesDocument $document): bool
    {
        return SalesForm::fulfilled($document->id) !== [];
    }
}
