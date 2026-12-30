<?php

namespace App\Services\Purchases;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\GoodsReceipt;
use App\Models\Tenant\Product;
use App\Models\Tenant\Purchase;
use App\Models\Tenant\PurchaseOrder;
use App\Models\Tenant\PurchasePayment;
use App\Models\Tenant\PurchaseReturn;
use App\Models\Tenant\PurchaseReturnLine;
use App\Models\Tenant\TaxGroup;
use App\Models\Tenant\User;
use App\Models\Tenant\Vendor;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\VoucherService;
use App\Services\Inventory\DocumentLines;
use App\Services\Inventory\StockService;
use App\Services\Sales\SaleCalculator;
use App\Services\Sales\SaleService;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Orders, received goods, vendor invoices, returns and payments. Each step records stock and accounting
 * together, or nothing at all. An order itself changes neither.
 */
class PurchaseService
{
    /** The largest difference with the paper invoice that counts as rounding. */
    private const MAX_ROUNDING = '1';

    public function __construct(private StockService $stock, private DocumentLines $lines, private VoucherService $vouchers, private PurchaseRequestService $requests) {}

    public function saveOrder(User $user, Branch $branch, array $data, ?PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($user, $branch, $data, $order) {
            if ($order) {
                $order = PurchaseOrder::lockForUpdate()->find($order->id);
                if ($order->status !== 'draft') {
                    throw new ApiException('not_draft', 'Only a draft order can be changed.');
                }
            } else {
                $this->lines->once('order', $data['uuid']);
                if ($existing = PurchaseOrder::where(['company_id' => $branch->company_id, 'client_uuid' => $data['uuid']])->first()) {
                    return $existing;
                }
            }
            $vendor = $this->vendor($branch->company_id, $data['vendor_id']);
            $lines = $this->lines->fromUnits($branch->company_id, $data['lines']);
            $bill = $this->price($branch->company, $vendor, $data, $lines);
            $values = [
                'vendor_id' => $vendor->id, 'order_date' => $data['order_date'], 'expected_date' => $data['expected_date'] ?? null, 'note' => $data['note'] ?? null,
                ...$bill['header'],
            ];
            if ($order) {
                $before = $order->only('vendor_id', 'total');
                $order->update($values);
                $order->lines()->delete();
                AuditLog::record('updated', $order, $before, $order->only('vendor_id', 'total'), $branch->company_id, $branch->id);
            } else {
                $request = isset($data['purchase_request_id']) ? $this->requests->claim((int) $data['purchase_request_id'], $branch) : null;
                $order = PurchaseOrder::create([...$this->lines->header($user, $branch, $data['uuid'], 'PO'), ...$values, 'status' => 'draft', 'purchase_request_id' => $request?->id]);
                AuditLog::record('created', $order, null, $order->only('number', 'total'), $branch->company_id, $branch->id);
            }
            foreach ($lines as $i => $line) {
                $order->lines()->create([...$this->lines->row($line), ...$bill['lines'][$i]]);
            }
            $this->requests->refresh($order->purchase_request_id);

            return $order;
        });
    }

    public function setOrderStatus(User $user, PurchaseOrder $order, string $action): PurchaseOrder
    {
        return DB::transaction(function () use ($user, $order, $action) {
            $order = PurchaseOrder::lockForUpdate()->find($order->id);
            $received = $order->receipts()->whereNull('cancelled_at')->exists();
            $allowed = match ($action) {
                'approve' => $order->status === 'draft',
                'cancel' => in_array($order->status, ['draft', 'approved'], true) && ! $received,
                'close' => $order->status === 'approved' && $received,
            };
            if (! $allowed) {
                throw new ApiException('invalid_status', $action === 'cancel' && $received ? 'Goods were already received for this order. Close it instead.' : 'This order was changed in the meantime. Open it again.');
            }
            $status = ['approve' => 'approved', 'cancel' => 'cancelled', 'close' => 'closed'][$action];
            AuditLog::record($status, $order, ['status' => $order->status], ['status' => $status], $order->company_id, $order->branch_id);
            $order->update(['status' => $status, ...($action === 'approve' ? ['approved_by' => $user->id, 'approved_at' => now()] : [])]);
            $this->requests->refresh($order->purchase_request_id);

            return $order;
        });
    }

    /** Goods arrive for an order. Their value comes from the order until the vendor's invoice is entered. */
    public function receive(User $user, PurchaseOrder $order, array $data): GoodsReceipt
    {
        return DB::transaction(function () use ($user, $order, $data) {
            $this->lines->once('receipt', $data['uuid']);
            if ($existing = GoodsReceipt::where(['company_id' => $order->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $order = PurchaseOrder::lockForUpdate()->find($order->id);
            if ($order->status !== 'approved') {
                throw new ApiException('not_approved', 'Goods can only be received for an approved order.');
            }
            $branch = $order->branch;
            $places = PostingService::decimals($branch->company->currency);
            $recoverable = $branch->company->vat_number !== null;
            $ordered = $order->lines->keyBy('id');
            $already = self::received($order->id);
            $rows = [];
            foreach ($data['lines'] as $input) {
                $line = $ordered[$input['purchase_order_line_id']] ?? throw new ApiException('invalid_line', 'This product is not on the order.');
                $from = $already[$line->id] ?? '0';
                $to = bcadd($from, $input['quantity'], 3);
                if (bccomp($to, $line->quantity, 3) > 0) {
                    throw new ApiException('too_many', "More \"$line->name\" than ordered. Still expected: ".self::plain(bcsub($line->quantity, $from, 3)).'.');
                }
                $this->lines->checkWhole($line->unit_id, $line->name, $input['quantity']);
                $cost = Money::toMinor($line->net, $places) + ($recoverable ? 0 : Money::toMinor($line->tax, $places));
                $rows[] = ['line' => $line, 'quantity' => $input['quantity'], 'cost' => Money::share($cost, $from, $to, $line->quantity), 'batches' => $input['batches'] ?? null, 'serials' => $input['serials'] ?? null];
            }
            $total = array_sum(array_column($rows, 'cost'));
            $products = $this->lines->products($ordered->pluck('product_id')->all());
            $this->stock->lock($branch, array_map(fn ($r) => $r['line']->product_id, $rows));
            $receipt = GoodsReceipt::create([
                ...$this->lines->header($user, $branch, $data['uuid'], 'GRN'), 'vendor_id' => $order->vendor_id, 'purchase_order_id' => $order->id,
                'delivery_note' => $data['delivery_note'] ?? null, 'value' => Money::fromMinor($total, $places),
            ]);
            foreach ($rows as $row) {
                $line = $row['line'];
                $receipt->lines()->create([...$line->only('company_id', 'product_id', 'unit_id', 'name', 'name_ar', 'unit_name', 'factor'),
                    'purchase_order_line_id' => $line->id, 'quantity' => $row['quantity'], 'cost' => Money::fromMinor($row['cost'], $places)]);
                $batches = $this->stock->batches->read($branch, $products[$line->product_id], $row['batches'], $row['quantity'], $line->factor);
                $this->stock->receive($branch, $products[$line->product_id], StockService::base($row['quantity'], $line->factor), $row['cost'], $places, 'receipt', 'goods_receipt', $receipt->id, batches: $batches, serials: $row['serials']);
            }
            $this->lines->post($branch, $branch->company->today(), "Goods received $receipt->number", 'goods_receipt', $receipt->id, $places, ['inventory' => $total, 'goods_received' => -$total]);
            AuditLog::record('created', $receipt, null, $receipt->only('number', 'value'), $branch->company_id, $branch->id);

            return $receipt;
        });
    }

    /** For a receipt entered by mistake. Once it is invoiced, the goods go back through a purchase return. */
    public function cancelReceipt(User $user, GoodsReceipt $receipt): GoodsReceipt
    {
        return DB::transaction(function () use ($user, $receipt) {
            PurchaseOrder::lockForUpdate()->find($receipt->purchase_order_id);
            $receipt = GoodsReceipt::lockForUpdate()->find($receipt->id);
            if ($receipt->cancelled_at || $receipt->purchase()->exists()) {
                throw new ApiException('invalid_status', $receipt->cancelled_at ? 'This receipt is already cancelled.' : 'The vendor invoice was already entered. Use a purchase return instead.');
            }
            $branch = $receipt->branch;
            $places = PostingService::decimals($branch->company->currency);
            $products = $this->lines->products($receipt->lines->pluck('product_id')->all());
            $this->stock->lock($branch, $products->keys()->all());
            $issued = 0;
            foreach ($receipt->lines as $line) {
                $issued += $this->stock->issue($branch, $products[$line->product_id], StockService::base($line->quantity, $line->factor), $places, 'receipt_cancelled', 'goods_receipt', $receipt->id);
            }
            $value = Money::toMinor($receipt->value, $places);
            $this->lines->post($branch, $branch->company->today(), "Cancelled goods receipt $receipt->number", 'goods_receipt_cancelled', $receipt->id, $places,
                ['goods_received' => $value, 'inventory' => -$issued, 'inventory_adjustment' => $issued - $value]);
            $receipt->update(['cancelled_by' => $user->id, 'cancelled_at' => now()]);
            AuditLog::record('cancelled', $receipt, null, $receipt->only('number'), $branch->company_id, $branch->id);

            return $receipt;
        });
    }

    /** Records the vendor's invoice: for goods received earlier, or for goods that arrived together with it. */
    public function buy(User $user, Branch $branch, array $data): Purchase
    {
        return DB::transaction(function () use ($user, $branch, $data) {
            $this->lines->once('purchase', $data['uuid']);
            if ($existing = Purchase::where(['company_id' => $branch->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $company = $branch->company;
            $places = PostingService::decimals($company->currency);
            $money = fn (int $minor) => Money::fromMinor($minor, $places);
            $receipt = null;
            if (isset($data['goods_receipt_id'])) {
                $receipt = GoodsReceipt::lockForUpdate()->where(['company_id' => $company->id, 'branch_id' => $branch->id])->find($data['goods_receipt_id']);
                if (! $receipt || $receipt->cancelled_at || $receipt->purchase()->exists()) {
                    throw new ApiException('invalid_receipt', 'These received goods were already invoiced or cancelled.');
                }
                $data['vendor_id'] = $receipt->vendor_id;
            }
            $vendor = $this->vendor($company->id, $data['vendor_id'], allowInactive: $receipt !== null);
            $number = trim($data['vendor_invoice_number']);
            $this->lines->once("invoice:$vendor->id", mb_strtolower($number));
            foreach (Purchase::where('vendor_id', $vendor->id)->whereRaw('lower(vendor_invoice_number) = lower(?)', [$number])->withSum('returns as returned', 'total')->get() as $other) {
                if (bccomp($other->returned ?? '0', $other->total, 3) < 0) {
                    throw new ApiException('duplicate_invoice', "Invoice $number of this vendor was already entered as $other->number.");
                }
            }

            $lines = $receipt ? $this->receivedLines($receipt, $data['lines']) : $this->lines->fromUnits($company->id, $data['lines']);
            $bill = $this->price($company, $vendor, $data, $lines);
            $rounding = Money::signed($data['rounding'] ?? '0', $places);
            if (abs($rounding) > Money::toMinor(self::MAX_ROUNDING, $places)) {
                throw new ApiException('invalid_rounding', 'The rounding can be 1.00 at most. Check the prices.');
            }
            $recoverable = $company->vat_number !== null;
            $tax = Money::toMinor($bill['header']['tax'], $places);
            $total = Money::toMinor($bill['header']['total'], $places) + $rounding;
            $paid = Money::toMinor($data['payment']['amount'] ?? '0', $places);
            if ($total < 0 || $paid > $total) {
                throw new ApiException('overpaid', 'The payment is more than the invoice total.');
            }

            $purchase = Purchase::create([
                ...$this->lines->header($user, $branch, $data['uuid'], 'PINV'), 'vendor_id' => $vendor->id, 'goods_receipt_id' => $receipt?->id, 'vendor_invoice_number' => $number,
                'invoice_date' => $data['invoice_date'], 'due_date' => $data['due_date'] ?? ($paid < $total ? Company::dueAfter($data['invoice_date'], $vendor->credit_days) : null), 'note' => $data['note'] ?? null,
                ...$bill['header'], 'rounding' => $money($rounding), 'total' => $money($total), 'tax_recoverable' => $recoverable,
            ]);

            $this->stock->lock($branch, array_map(fn ($l) => $l['product']->id, $lines));
            $entry = ['vat_input' => $recoverable ? $tax : 0, 'rounding' => $rounding, 'accounts_payable' => -$total, 'inventory' => 0, 'goods_received' => 0, 'cost_of_goods_sold' => 0];
            $costOf = fn (array $row) => Money::toMinor($row['net'], $places) + ($recoverable ? 0 : Money::toMinor($row['tax'], $places));
            foreach ($bill['charges'] as $charge) {
                $purchase->charges()->create(['company_id' => $company->id, ...$charge]);
            }
            // Freight and customs are part of what the goods cost. Dearer goods carry more of them.
            $extra = array_sum(array_map($costOf, $bill['charges']));
            $weights = array_map($costOf, $bill['lines']);
            $weights = array_sum($weights) > 0 ? $weights : array_map(fn () => 1, $weights);
            $all = array_sum($weights);
            $before = 0;
            foreach ($lines as $i => $line) {
                $priced = $bill['lines'][$i];
                $price = $costOf($priced);
                $cost = $price + Money::share($extra, $before, $before + $weights[$i], $all);
                $before += $weights[$i];
                $base = StockService::base($line['quantity'], $line['factor']);
                $purchase->lines()->create([...$this->lines->row($line), ...$priced, 'cost' => $money($cost)]);
                if ($receipt) {
                    $expected = Money::toMinor($line['cost'], $places);
                    $toStock = $cost === $expected ? 0 : $this->stock->revalue($branch, $line['product'], $base, $cost - $expected, $places, 'purchase', $purchase->id);
                    $entry['goods_received'] += $expected;
                    $entry['inventory'] += $toStock;
                    $entry['cost_of_goods_sold'] += $cost - $expected - $toStock;
                } else {
                    $batches = $this->stock->batches->read($branch, $line['product'], $line['batches'] ?? null, $line['quantity'], $line['factor']);
                    $this->stock->receive($branch, $line['product'], $base, $cost, $places, 'purchase', 'purchase', $purchase->id, batches: $batches, serials: $line['serials'] ?? null);
                    $entry['inventory'] += $cost;
                }
                if ($price > 0) {
                    // The latest price becomes the product's cost price, which new orders start from. The vendor's price, so without the charges.
                    Product::whereKey($line['product']->id)->update(['cost_price' => bcadd(bcdiv($money($price), $base, 8), '0.00005', 4)]);
                }
            }
            $this->lines->post($branch, $data['invoice_date'], "Purchase $purchase->number, invoice $number", 'purchase', $purchase->id, $places, $entry, $vendor->id);
            if ($paid > 0) {
                $this->recordPayment($user, $purchase, ['uuid' => $data['uuid'], 'method' => $data['payment']['method'], 'paid_on' => $data['invoice_date']], $paid, $places);
            }
            AuditLog::record('created', $purchase, null, $purchase->only('number', 'vendor_invoice_number', 'total'), $company->id, $branch->id);

            return $purchase;
        });
    }

    /** The vendor charges less and the goods stay. What is still on the shelf becomes cheaper; the rest lowers the cost of what was sold. */
    public function debitNote(User $user, Purchase $purchase, array $data): PurchaseReturn
    {
        return DB::transaction(function () use ($user, $purchase, $data) {
            $this->lines->once('purchase-return', $data['uuid']);
            if ($existing = PurchaseReturn::where(['company_id' => $purchase->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $purchase = Purchase::lockForUpdate()->find($purchase->id);
            $branch = $purchase->branch;
            $places = PostingService::decimals($branch->company->currency);
            $money = fn (int $minor) => Money::fromMinor($minor, $places);
            $lines = $purchase->lines->keyBy('id');
            $gone = self::gone($purchase->id);
            $rows = [];
            $sum = ['net' => 0, 'tax' => 0, 'total' => 0];
            foreach ($data['lines'] as $input) {
                $line = $lines[$input['purchase_line_id']] ?? throw new ApiException('invalid_line', 'This product is not on the invoice.');
                $done = $gone[$line->id] ?? null;
                $row = SaleService::lower($line, Money::signed($done->net ?? '0', $places), Money::signed($done->tax ?? '0', $places), Money::toMinor($input['amount'], $places), $places);
                foreach ($sum as $key => $_) {
                    $sum[$key] += $row[$key];
                }
                $rows[] = [...$row, 'line' => $line, 'left' => bcsub($line->quantity, $done->quantity ?? '0', 3)];
            }

            $products = $this->lines->products($lines->pluck('product_id')->all());
            $this->stock->lock($branch, array_map(fn ($r) => $r['line']->product_id, $rows));
            $note = PurchaseReturn::create([
                ...$this->lines->header($user, $branch, $data['uuid'], 'DBN'), 'kind' => 'note', 'purchase_id' => $purchase->id, 'reason' => $data['reason'],
                'net' => $money($sum['net']), 'tax' => $money($sum['tax']), 'total' => $money($sum['total']),
            ]);
            $entry = ['accounts_payable' => $sum['total'], 'vat_input' => $purchase->tax_recoverable ? -$sum['tax'] : 0, 'inventory' => 0, 'cost_of_goods_sold' => 0];
            foreach ($rows as $row) {
                $line = $row['line'];
                $cheaper = $purchase->tax_recoverable ? $row['net'] : $row['total'];
                $stock = $this->stock->revalue($branch, $products[$line->product_id], StockService::base($row['left'], $line->factor), -$cheaper, $places, 'purchase_return', $note->id);
                $entry['inventory'] += $stock;
                $entry['cost_of_goods_sold'] -= $cheaper + $stock;
                $note->lines()->create(['purchase_id' => $purchase->id, 'purchase_line_id' => $line->id, 'quantity' => '0',
                    'net' => $money($row['net']), 'tax' => $money($row['tax']), 'total' => $money($row['total']), 'cost' => $money(-$stock)]);
            }
            $this->lines->post($branch, $branch->company->today(), "Debit note $note->number for $purchase->number", 'purchase_return', $note->id, $places, $entry, $purchase->vendor_id);
            AuditLog::record('created', $note, null, $note->only('number', 'reason', 'total'), $branch->company_id, $branch->id);

            return $note;
        });
    }

    /** Sends goods back. The vendor is owed less, or owes the shop if the invoice was already paid. */
    public function sendBack(User $user, Purchase $purchase, array $data): PurchaseReturn
    {
        return DB::transaction(function () use ($user, $purchase, $data) {
            $this->lines->once('purchase-return', $data['uuid']);
            if ($existing = PurchaseReturn::where(['company_id' => $purchase->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $purchase = Purchase::lockForUpdate()->find($purchase->id);
            $branch = $purchase->branch;
            $places = PostingService::decimals($branch->company->currency);
            $money = fn (int $minor) => Money::fromMinor($minor, $places);
            $lines = $purchase->lines->keyBy('id');
            $already = self::returned($purchase->id);
            $gone = self::gone($purchase->id);
            $rows = [];
            $net = $tax = 0;
            foreach ($data['lines'] as $input) {
                $line = $lines[$input['purchase_line_id']] ?? throw new ApiException('invalid_line', 'This product is not on the invoice.');
                $from = $already[$line->id] ?? '0';
                $to = bcadd($from, $input['quantity'], 3);
                if (bccomp($to, $line->quantity, 3) > 0) {
                    throw new ApiException('too_many', 'Only '.self::plain(bcsub($line->quantity, $from, 3))." of \"$line->name\" can still be returned.");
                }
                $this->lines->checkWhole($line->unit_id, $line->name, $input['quantity']);
                $already[$line->id] = $to;
                $done = $gone[$line->id] ?? null;
                $part = fn (string $column) => ($done->lowered ?? false)
                    ? Money::shareOfRest(Money::toMinor($line->$column, $places), Money::signed($done->$column, $places), $from, $to, $line->quantity)
                    : Money::share(Money::toMinor($line->$column, $places), $from, $to, $line->quantity);
                $row = ['line' => $line, 'quantity' => $input['quantity'], 'net' => $part('net'), 'tax' => $part('tax'), 'serials' => $input['serials'] ?? null];
                $net += $row['net'];
                $tax += $row['tax'];
                $rows[] = $row;
            }
            // Returning the last goods also takes back the rounding, so nothing is left to pay.
            $everything = $lines->every(fn ($l) => bccomp($already[$l->id] ?? '0', $l->quantity, 3) === 0);
            $rounding = $everything ? Money::signed($purchase->rounding, $places) : 0;
            $total = $net + $tax + $rounding;

            $products = $this->lines->products($lines->pluck('product_id')->all());
            $this->stock->lock($branch, array_map(fn ($r) => $r['line']->product_id, $rows));
            $return = PurchaseReturn::create([
                ...$this->lines->header($user, $branch, $data['uuid'], 'PRN'), 'purchase_id' => $purchase->id, 'reason' => $data['reason'],
                'net' => $money($net), 'tax' => $money($tax), 'rounding' => $money($rounding), 'total' => $money($total),
            ]);
            $issued = 0;
            foreach ($rows as $row) {
                $line = $row['line'];
                $cost = $this->stock->issue($branch, $products[$line->product_id], StockService::base($row['quantity'], $line->factor), $places, 'purchase_return', 'purchase_return', $return->id,
                    origin: $purchase->goods_receipt_id ? ['goods_receipt', $purchase->goods_receipt_id] : ['purchase', $purchase->id], serials: $row['serials']);
                $issued += $cost;
                $return->lines()->create(['purchase_id' => $purchase->id, 'purchase_line_id' => $line->id, 'quantity' => $row['quantity'],
                    'net' => $money($row['net']), 'tax' => $money($row['tax']), 'total' => $money($row['net'] + $row['tax']), 'cost' => $money($cost)]);
            }
            $recovered = $purchase->tax_recoverable ? $tax : 0;
            // Goods leave at their average cost; the vendor credits the invoice price. The gap is a stock gain or loss.
            $this->lines->post($branch, $branch->company->today(), "Purchase return $return->number for $purchase->number", 'purchase_return', $return->id, $places, [
                'accounts_payable' => $total, 'vat_input' => -$recovered, 'rounding' => -$rounding, 'inventory' => -$issued, 'inventory_adjustment' => $issued - ($net + $tax - $recovered),
            ], $purchase->vendor_id);
            AuditLog::record('created', $return, null, $return->only('number', 'reason', 'total'), $branch->company_id, $branch->id);

            return $return;
        });
    }

    /** Pays what is still owed for an invoice, or records money the vendor gave back. */
    public function pay(User $user, Purchase $purchase, array $data): void
    {
        DB::transaction(function () use ($user, $purchase, $data) {
            $purchase = Purchase::lockForUpdate()->find($purchase->id);
            if (VoucherService::existing($purchase->company_id, $data['uuid'])) {
                return;
            }
            $places = PostingService::decimals($purchase->branch->company->currency);
            $due = Money::signed(self::due($purchase), $places);
            $amount = Money::toMinor($data['amount'], $places) * ($data['refund'] ? -1 : 1);
            if ($data['refund'] ? $amount < $due : $amount > $due) {
                throw new ApiException('overpaid', 'This is more than the open amount. Open the invoice again.');
            }

            $this->vouchers->record($user, $purchase->branch, [
                'uuid' => $data['uuid'], 'type' => $data['refund'] ? 'receipt' : 'payment', 'party_type' => 'vendor', 'party_id' => $purchase->vendor_id, 'account_id' => VoucherService::accountFor($purchase->company_id, $data['method']),
                'amount' => $data['amount'], 'voucher_date' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'allocations' => [['invoice_id' => $purchase->id, 'amount' => $data['amount']]],
            ]);
        });
    }

    /** Positive: the shop still owes the vendor. Negative: the vendor owes the shop. */
    public static function due(Purchase $purchase): string
    {
        $settled = bcadd((string) $purchase->returns()->sum('total'), (string) $purchase->payments()->sum('amount'), 3);

        return bcsub($purchase->total, $settled, 3);
    }

    /** @return array<int, string> received so far, by order line */
    public static function received(int $orderId): array
    {
        return DB::table('goods_receipt_lines')->join('goods_receipts', 'goods_receipts.id', 'goods_receipt_id')->where('purchase_order_id', $orderId)->whereNull('cancelled_at')
            ->groupBy('purchase_order_line_id')->selectRaw('purchase_order_line_id, sum(quantity) AS quantity')->pluck('quantity', 'purchase_order_line_id')->all();
    }

    /** @return array<int, string> returned so far, by invoice line */
    public static function returned(int $purchaseId): array
    {
        return PurchaseReturnLine::where('purchase_id', $purchaseId)->groupBy('purchase_line_id')->selectRaw('purchase_line_id, sum(quantity) AS quantity')->pluck('quantity', 'purchase_line_id')->all();
    }

    /** @return Collection<int, object> quantity, net and tax taken off each invoice line so far; `lowered` when a debit note was part of it */
    private static function gone(int $purchaseId): Collection
    {
        return PurchaseReturnLine::where('purchase_id', $purchaseId)->groupBy('purchase_line_id')
            ->selectRaw('purchase_line_id, sum(quantity) AS quantity, sum(net) AS net, sum(tax) AS tax, bool_or(quantity = 0) AS lowered')->toBase()->get()->keyBy('purchase_line_id');
    }

    /** Paid together with the invoice. Later payments are vouchers. */
    private function recordPayment(User $user, Purchase $purchase, array $data, int $amount, int $places): PurchasePayment
    {
        $payment = $purchase->payments()->create([
            'company_id' => $purchase->company_id, 'client_uuid' => $data['uuid'], 'method' => $data['method'], 'amount' => Money::fromMinor($amount, $places),
            'paid_on' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'user_id' => $user->id, 'created_at' => now(),
        ]);
        $this->lines->post($purchase->branch, $data['paid_on'], "Payment for $purchase->number", 'purchase_payment', $payment->id, $places,
            ['accounts_payable' => $amount, $data['method'] => -$amount], $purchase->vendor_id);
        AuditLog::record('paid', $purchase, null, $payment->only('amount', 'method'), $purchase->company_id, $purchase->branch_id);

        return $payment;
    }

    private function vendor(int $companyId, int $id, bool $allowInactive = false): Vendor
    {
        return Vendor::where('company_id', $companyId)->when(! $allowInactive, fn ($q) => $q->where('is_active', true))->find($id) ?? throw new ApiException('invalid_vendor', 'This vendor cannot be used.');
    }

    /** Received goods are invoiced as a whole. Only the price can differ from the order. */
    private function receivedLines(GoodsReceipt $receipt, array $input): array
    {
        $prices = array_column($input, null, 'goods_receipt_line_id');
        $products = $this->lines->products($receipt->lines->pluck('product_id')->all());
        $out = [];
        foreach ($receipt->lines as $line) {
            $price = $prices[$line->id] ?? throw new ApiException('invalid_line', "The price of \"$line->name\" is missing.");
            $out[] = [
                ...$line->only('unit_id', 'name', 'name_ar', 'unit_name', 'factor', 'quantity', 'cost'),
                'product' => $products[$line->product_id], 'unit_price' => $price['unit_price'], 'discount' => $price['discount'] ?? '0',
            ];
        }
        if (count($input) !== count($out)) {
            throw new ApiException('invalid_line', 'The invoice must contain exactly the goods that were received.');
        }

        return $out;
    }

    /** @return array{header: array, lines: list<array>, charges: list<array>} */
    private function price(Company $company, Vendor $vendor, array $data, array $lines): array
    {
        $places = PostingService::decimals($company->currency);
        $money = fn (int $minor) => Money::fromMinor($minor, $places);
        $rates = array_map(fn ($l) => $data['with_tax'] ? (string) $l['product']->taxGroup->getRawOriginal('rate') : '0', $lines);
        $bill = SaleCalculator::calculate(array_map(fn ($l, $rate) => [
            'price' => $l['unit_price'], 'quantity' => $l['quantity'], 'discount' => $l['discount'] ?? '0', 'rate' => $rate, 'includes_tax' => $data['prices_include_tax'],
        ], $lines, $rates), $data['discount'] ?? '0', $places);
        if (! $bill['valid']) {
            throw new ApiException('invalid_discount', 'The discount is larger than the amount.');
        }
        $charges = $data['charges'] ?? [];
        $groups = TaxGroup::where('company_id', $company->id)->whereIn('id', array_filter(array_column($charges, 'tax_group_id')))->get()->keyBy('id');
        $chargeRates = array_map(fn ($c) => $data['with_tax'] && isset($c['tax_group_id'])
            ? (string) ($groups[$c['tax_group_id']] ?? throw new ApiException('invalid_tax', 'This tax group cannot be used.'))->getRawOriginal('rate') : '0', $charges);
        $extra = SaleCalculator::calculate(array_map(fn ($c, $rate) => [
            'price' => $c['amount'], 'quantity' => '1', 'discount' => '0', 'rate' => $rate, 'includes_tax' => $data['prices_include_tax'],
        ], $charges, $chargeRates), '0', $places);
        foreach (['net', 'tax', 'total'] as $key) {
            $bill[$key] += $extra[$key];
        }
        if ($bill['total'] !== Money::toMinor($data['expected_total'], $places)) {
            throw new ApiException('price_changed', 'A tax rate or product has changed. Close this form and open it again.', 409);
        }
        if ($bill['tax'] > 0 && $company->vat_number !== null && ! $vendor->vat_number) {
            throw new ApiException('vendor_vat_missing', "Add the VAT number of \"$vendor->name\" under Vendors first. Without it the VAT cannot be claimed back.");
        }

        return [
            'header' => ['with_tax' => $data['with_tax'], 'prices_include_tax' => $data['prices_include_tax'], 'discount' => $data['discount'] ?? '0',
                'net' => $money($bill['net']), 'tax' => $money($bill['tax']), 'total' => $money($bill['total'])],
            'lines' => array_map(fn ($l, $rate, $b) => ['unit_price' => $l['unit_price'], 'discount' => $l['discount'] ?? '0', 'tax_rate' => $rate,
                'net' => $money($b['net']), 'tax' => $money($b['tax']), 'total' => $money($b['total'])], $lines, $rates, $bill['lines']),
            'charges' => array_map(fn ($c, $rate, $b) => ['name' => $c['name'], 'amount' => $c['amount'], 'tax_rate' => $rate,
                'net' => $money($b['net']), 'tax' => $money($b['tax']), 'total' => $money($b['total'])], $charges, $chargeRates, $extra['lines']),
        ];
    }

    private static function plain(string $quantity): string
    {
        return rtrim(rtrim($quantity, '0'), '.') ?: '0';
    }
}
