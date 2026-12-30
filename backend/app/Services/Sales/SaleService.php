<?php

namespace App\Services\Sales;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Company;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Delivery;
use App\Models\Tenant\JournalLine;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductUnit;
use App\Models\Tenant\Sale;
use App\Models\Tenant\SaleReturn;
use App\Models\Tenant\SaleReturnLine;
use App\Models\Tenant\SalesDocument;
use App\Models\Tenant\Shift;
use App\Models\Tenant\SpecialPrice;
use App\Models\Tenant\User;
use App\Services\Accounting\PostingService;
use App\Services\Accounting\VoucherService;
use App\Services\Companies\Sequence;
use App\Services\Inventory\StockService;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Records a sale or a return: bill, money, stock and accounting together, or nothing at all. */
class SaleService
{
    private const ACCOUNTS = ['cash' => 'cash', 'card' => 'card_clearing', 'bank' => 'bank', 'credit' => 'accounts_receivable'];

    public function __construct(private StockService $stock, private PostingService $posting, private VoucherService $vouchers) {}

    /** A sale at the till, inside the cashier's shift. A bill made without internet can arrive after the shift was closed. */
    public function sell(User $user, int $shiftId, array $data, ?OfflineSale $offline = null): Sale
    {
        return $this->record($user, $data, function () use ($user, $shiftId, $offline) {
            $shift = $offline ? Shift::where(['id' => $shiftId, 'user_id' => $user->id])->lockForUpdate()->firstOrFail() : $this->openShift($user, $shiftId);

            return [$shift->branch, $shift];
        }, offline: $offline);
    }

    /** An invoice written in the office: prices can be changed, and whatever is not paid now is owed by the customer. */
    public function invoice(User $user, Branch $branch, array $data, bool $mayDiscount): Sale
    {
        return $this->record($user, $data, function () use ($branch) {
            $this->assertActive($branch);

            return [$branch, null];
        }, $mayDiscount);
    }

    /** @param  callable(): array{Branch, ?Shift}  $place */
    private function record(User $user, array $data, callable $place, bool $mayDiscount = true, ?OfflineSale $offline = null): Sale
    {
        return DB::transaction(function () use ($user, $data, $place, $mayDiscount, $offline) {
            $this->lockUuid($data['uuid']);
            // A screen that lost the reply sends the sale again, perhaps as an offline bill. It gets the recorded one, even if the shift is closed by now.
            if ($existing = Sale::where(['user_id' => $user->id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            [$branch, $shift] = $place();
            [$document, $delivery] = $shift ? [null, null] : $this->source($branch, $data);
            $company = $branch->company;
            $places = PostingService::decimals($company->currency);

            $customer = $this->customer($company->id, $data['customer_id'] ?? null);
            if ($shift) {
                $units = $this->units($branch, array_column($data['lines'], 'product_unit_id'));
                foreach ($data['lines'] as &$line) {
                    $usual = $this->unitPrice($units[$line['product_unit_id']], $customer);
                    // Without internet the till used the last prices it knew, and the customer has paid them.
                    if ($offline && bccomp($line['price'], $usual, 3) !== 0) {
                        $offline->remarks[] = "\"{$units[$line['product_unit_id']]->product->name}\" was sold for ".SalesForm::plain($line['price']).'. The price is now '.SalesForm::plain($usual).'.';
                    }
                    $line['price'] = $offline ? $line['price'] : $usual;
                }
                unset($line);
                $bill = $this->price($company, $units, $data, $places);
                $this->checkMinimum($offline->approver ?? $user, $units, $customer, $data['lines'], $bill, null, $places);
            } else {
                [$units, $bill, $data] = $this->priced($user, $branch, $customer, $data, $mayDiscount, $document);
                $this->checkSource($document, $delivery, $customer, $units, $data['lines']);
            }
            $delivered = $delivery?->lines->keyBy(fn ($l) => SalesForm::key($l));
            [$payments, $tendered, $change] = $shift
                ? $this->payments($data['payments'], $bill['total'], $places)
                : $this->firstPayment($data['payment'] ?? null, $bill['total'], $places);
            $credit = $payments['credit'] ?? 0;
            if ($credit > 0) {
                $this->checkCredit($customer, $credit, $places);
            }

            $money = fn (int $minor) => Money::fromMinor($minor, $places);
            if (! $delivery) {
                $this->stock->lock($branch, $units->filter(fn ($u) => $u->product->type === 'stock')->pluck('product_id')->all());
            }
            $sale = Sale::create([
                'company_id' => $company->id, 'branch_id' => $branch->id, 'shift_id' => $shift?->id, 'client_uuid' => $data['uuid'],
                'number' => $this->number($branch, $offline), 'customer_id' => $customer->id, 'user_id' => $user->id,
                'discount' => $money($bill['discount']), 'net' => $money($bill['net']), 'tax' => $money($bill['tax']), 'rounding' => $money($bill['rounding']), 'total' => $money($bill['total']),
                'tendered' => $money($tendered), 'change' => $money($change), 'sold_at' => $offline->soldAt ?? now(),
                'due_date' => isset($payments['credit']) ? ($data['due_date'] ?? Company::dueAfter($company->today(), $customer->credit_days)) : null,
                'terms' => $data['terms'] ?? null, 'salesperson_id' => $this->seller($company->id, $data['salesperson_id'] ?? null), 'reference' => $data['reference'] ?? null, 'note' => $data['note'] ?? null,
                'sales_document_id' => $document?->type === 'draft' ? null : $document?->id, 'delivery_id' => $delivery?->id,
            ]);

            $cost = 0;
            foreach ($data['lines'] as $i => $input) {
                $unit = $units[$input['product_unit_id']];
                $product = $unit->product;
                $amounts = $bill['lines'][$i];
                $lineCost = 0;
                $sent = $delivered[SalesForm::key($unit)] ?? null;
                if ($sent) {
                    $lineCost = Money::toMinor($sent->cost, $places); // these goods already left the stock
                } elseif ($product->type === 'stock') {
                    $lineCost = $this->stock->issue($branch, $product, StockService::base($input['quantity'], $unit->factor), $places, 'sale', 'sale', $sale->id, serials: $input['serials'] ?? null);
                }
                $cost += $lineCost;
                $sale->lines()->create([
                    'company_id' => $company->id, 'product_id' => $product->id, 'unit_id' => $unit->unit_id, 'name' => $product->name, 'name_ar' => $product->name_ar,
                    'unit_name' => $unit->unit->name, 'factor' => $sent->factor ?? $unit->factor, 'quantity' => $input['quantity'], 'unit_price' => $input['price'],
                    'discount' => $money($amounts['discount']), 'price_includes_tax' => $product->price_includes_tax, 'tax_rate' => $product->taxGroup->rate,
                    'tax_category' => $product->taxGroup->category, 'exemption_reason' => $product->taxGroup->exemption_reason,
                    'net' => $money($amounts['net']), 'tax' => $money($amounts['tax']), 'total' => $money($amounts['total']), 'cost' => $money($lineCost),
                ]);
            }
            foreach ($payments as $method => $amount) {
                $sale->payments()->create(['shift_id' => $shift?->id, 'method' => $method, 'amount' => $money($amount), 'user_id' => $user->id]);
            }

            $entries = [];
            foreach ($payments as $method => $amount) {
                $entries[] = ['account' => self::ACCOUNTS[$method], 'debit' => $money($amount), 'customer_id' => $method === 'credit' ? $customer->id : null];
            }
            array_push($entries,
                ['account' => 'sales_discount', 'debit' => $money($bill['full_net'] - $bill['net'])],
                ['account' => 'sales', 'credit' => $money($bill['full_net'])],
                ['account' => 'vat_output', 'credit' => $money($bill['tax'])],
                ['account' => 'rounding', $bill['rounding'] < 0 ? 'debit' : 'credit' => $money(abs($bill['rounding']))],
                ['account' => 'cost_of_goods_sold', 'debit' => $money($cost)],
                ['account' => $delivery ? 'goods_delivered' : 'inventory', 'credit' => $money($cost)],
            );
            $this->postEntries($branch, "Sale $sale->number", 'sale', $sale->id, $entries, $offline?->soldAt->setTimezone($company->timezone())->toDateString());
            if ($shift?->closed_at) {
                $this->addToClosedShift($shift, $sale, $payments['cash'] ?? 0, $places);
            }
            if ($document?->type === 'draft') {
                $document->delete();
            } elseif (in_array($document?->type, SalesDocument::OFFERS, true)) {
                $document->update(['status' => 'accepted']);
            }

            return $sale;
        });
    }

    /**
     * The quotation, order or draft an invoice is made from, and its delivery note if the goods left before.
     *
     * @return array{?SalesDocument, ?Delivery}
     */
    private function source(Branch $branch, array $data): array
    {
        $deliveryId = $data['delivery_id'] ?? null;
        $id = $deliveryId ? Delivery::whereKey($deliveryId)->value('sales_document_id') : ($data['document_id'] ?? null);
        if (! $deliveryId && ! $id) {
            return [null, null];
        }
        $document = SalesDocument::where('branch_id', $branch->id)->lockForUpdate()->find($id);
        if ($document && $deliveryId) {
            $delivery = Delivery::with('lines')->lockForUpdate()->find($deliveryId);
            if ($delivery->cancelled_at || $delivery->sale()->exists()) {
                throw new ApiException('already_invoiced', $delivery->cancelled_at ? 'This delivery was cancelled.' : 'This delivery already has an invoice.');
            }

            return [$document, $delivery];
        }
        if ($document?->status !== 'open') {
            throw new ApiException('document_changed', 'This document was changed in the meantime. Open it again.');
        }
        $this->assertNotExpired($document);

        return [$document, null];
    }

    public function assertNotExpired(SalesDocument $document): void
    {
        if ($document->isExpired($document->branch->company->today())) {
            throw new ApiException('expired', ($document->type === 'proforma' ? 'This proforma invoice' : 'This quotation').' has expired. Give it a new date first.');
        }
    }

    /** An invoice may not take more than the order still has, and exactly what a delivery note says. */
    private function checkSource(?SalesDocument $document, ?Delivery $delivery, Customer $customer, Collection $units, array $lines): void
    {
        if ($document?->type !== 'order') {
            return;
        }
        if ($customer->id !== $document->customer_id) {
            throw new ApiException('other_customer', 'This order belongs to another customer.');
        }
        $wanted = $extra = [];
        foreach ($lines as $line) {
            $unit = $units[$line['product_unit_id']];
            $wanted[SalesForm::key($unit)] = $line['quantity'];
            if ($unit->product->system_key === 'delivery') {
                $extra[SalesForm::key($unit)] = true;
            }
        }
        if ($delivery) {
            $sent = $delivery->lines->keyBy(fn ($l) => SalesForm::key($l))->map->quantity->all();
            $wanted = array_diff_key($wanted, array_diff_key($extra, $sent)); // the charge for the delivery is not on its own note
            if (array_diff_key($wanted, $sent) || array_diff_key($sent, $wanted) || array_filter($sent, fn ($q, $key) => bccomp($wanted[$key], $q, 3) !== 0, ARRAY_FILTER_USE_BOTH)) {
                throw new ApiException('not_as_delivered', 'The invoice must have the same goods as the delivery note.');
            }

            return;
        }
        $taken = SalesForm::fulfilled($document->id);
        $ordered = $document->lines->keyBy(fn ($l) => SalesForm::key($l));
        if (! array_intersect_key($wanted, $ordered->all())) {
            throw new ApiException('invalid_line', 'None of these products is on the order.');
        }
        foreach ($ordered as $key => $l) {
            $left = bcsub($l->quantity, $taken[$key] ?? '0', 3);
            if (isset($wanted[$key]) && bccomp($wanted[$key], $left, 3) > 0) {
                throw new ApiException('too_many', "More \"$l->name\" than ordered. Still open: ".SalesForm::plain($left).'.');
            }
        }
    }

    /**
     * Prices a document written in the office. Somebody who may not give discounts can still use what $agreed promised.
     *
     * @return array{Collection, array, array} units, calculated amounts, and the data with a price on each line
     */
    public function priced(User $user, Branch $branch, Customer $customer, array $data, bool $mayDiscount, ?SalesDocument $agreed = null): array
    {
        $places = PostingService::decimals($branch->company->currency);
        $units = $this->units($branch, array_column($data['lines'], 'product_unit_id'));
        $data['lines'] = array_map(fn ($l) => [...$l, 'price' => $l['unit_price']], $data['lines']);
        if (! $mayDiscount) {
            $this->checkPromised($units, $customer, $data, $agreed, $places);
        }

        $bill = $this->price($branch->company, $units, $data, $places);
        $this->checkMinimum($user, $units, $customer, $data['lines'], $bill, $agreed, $places);

        return [$units, $bill, $data];
    }

    /** Only the owner sells below a product's lowest price, or whoever keeps what an earlier document promised this customer. cart.ts shows the same limit. */
    private function checkMinimum(User $user, Collection $units, Customer $customer, array $lines, array $bill, ?SalesDocument $agreed, int $places): void
    {
        if ($user->is_owner) {
            return;
        }
        $promises = $agreed && in_array($agreed->customer_id, [null, $customer->id], true) ? $agreed->lines->keyBy(fn ($l) => SalesForm::key($l)) : collect();
        foreach ($lines as $i => $l) {
            $unit = $units[$l['product_unit_id']];
            if ($unit->min_price === null) {
                continue;
            }
            // The usual price is always fine, also a wholesale or special price that is lower than the limit.
            $usual = $this->unitPrice($unit, $customer);
            $lowest = bccomp($usual, $unit->min_price, 3) < 0 ? $usual : $unit->min_price;
            $paid = $bill['lines'][$i]['gross'] - $bill['lines'][$i]['discount'];
            if ($paid >= Money::mulDiv(bcmul($lowest, $l['quantity'], 6), bcpow('10', (string) $places), 1)) {
                continue;
            }
            $promise = $promises[SalesForm::key($unit)] ?? null;
            $promised = $promise ? Money::toMinor($promise->price_includes_tax ? $promise->total : $promise->net, $places) : 0;
            // Sharing out a discount can round by one.
            if (! $promise || $paid + 1 < Money::mulDiv($promised, $l['quantity'], $promise->quantity)) {
                throw new ApiException('below_minimum', "\"{$unit->product->name}\" cannot be sold for less than ".bcadd($lowest, '0', $places).'. Only the owner can go lower.');
            }
        }
    }

    private function checkPromised(Collection $units, Customer $customer, array $data, ?SalesDocument $agreed, int $places): void
    {
        // Another customer does not get this customer's prices.
        $promises = $agreed && in_array($agreed->customer_id, [null, $customer->id], true) ? $agreed->lines->keyBy(fn ($l) => SalesForm::key($l)) : collect();
        $denied = new ApiException('forbidden', 'You are not allowed to give a discount.', 403);
        $part = 0;
        foreach ($data['lines'] as $l) {
            $unit = $units[$l['product_unit_id']];
            $usual = $this->unitPrice($unit, $customer);
            $promise = $promises[SalesForm::key($unit)] ?? null;
            $lowest = $promise && bccomp($promise->unit_price, $usual, 3) < 0 ? $promise->unit_price : $usual;
            $allowed = $promise ? Money::mulDiv(Money::toMinor($promise->discount, $places), $l['quantity'], $promise->quantity) : 0;
            if (bccomp($l['price'], $lowest, 3) < 0 || Money::toMinor($l['discount'] ?? '0', $places) > $allowed) {
                throw $denied;
            }
            $part += SalesForm::value($l['price'], $l['quantity'], $l['discount'] ?? '0', $places);
        }
        $whole = $promises->sum(fn ($p) => SalesForm::value($p->unit_price, $p->quantity, $p->discount, $places));
        $allowed = $whole > 0 ? Money::mulDiv(Money::toMinor($agreed->discount, $places), $part, $whole) : 0;
        if (Money::toMinor($data['discount'] ?? '0', $places) > $allowed) {
            throw $denied;
        }
    }

    /** Money that a customer brings later for a bill on credit. */
    public function receive(User $user, Sale $sale, array $data): void
    {
        DB::transaction(function () use ($user, $sale, $data) {
            $sale = Sale::lockForUpdate()->findOrFail($sale->id); // one payment or return at a time per sale
            if (VoucherService::existing($sale->company_id, $data['uuid'])) {
                return;
            }
            $branch = $sale->branch;
            $places = PostingService::decimals($branch->company->currency);
            $owed = Money::signed($sale->payments()->where('method', 'credit')->sum('amount'), $places);
            $amount = Money::toMinor($data['amount'], $places);
            if ($amount > $owed) {
                throw new ApiException('overpaid', $owed > 0 ? 'Only '.bcadd(Money::fromMinor($owed, $places), '0', $places).' is still to be paid.' : 'This invoice is already paid.');
            }
            $this->vouchers->record($user, $branch, [
                'uuid' => $data['uuid'], 'type' => 'receipt', 'party_type' => 'customer', 'party_id' => $sale->customer_id, 'account_id' => VoucherService::accountFor($sale->company_id, $data['method']),
                'amount' => $data['amount'], 'voucher_date' => $data['paid_on'], 'reference' => $data['reference'] ?? null, 'allocations' => [['invoice_id' => $sale->id, 'amount' => $data['amount']]],
            ]);
        });
    }

    /** The customer keeps the goods but pays less for them. Each line says by how much, tax included. */
    public function creditNote(User $user, Sale $sale, array $data): SaleReturn
    {
        return $this->takeBack($user, $sale, $data, note: true);
    }

    /** Takes back part or all of a sale. Amounts follow from what the customer paid, never from today's prices. */
    public function takeBack(User $user, Sale $sale, array $data, bool $note = false): SaleReturn
    {
        return DB::transaction(function () use ($user, $sale, $data, $note) {
            $this->lockUuid($data['uuid']);
            if ($existing = SaleReturn::where(['company_id' => $sale->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $shift = Shift::where(['user_id' => $user->id, 'branch_id' => $sale->branch_id])->whereNull('closed_at')->lockForUpdate()->first();
            $sale = Sale::lockForUpdate()->findOrFail($sale->id); // one return at a time per sale
            $branch = $sale->branch;
            $places = PostingService::decimals($branch->company->currency);
            $money = fn (int $minor) => Money::fromMinor($minor, $places);

            $lines = $sale->lines()->get()->keyBy('id');
            $already = SaleReturnLine::where('sale_id', $sale->id)->groupBy('sale_line_id')
                ->selectRaw('sale_line_id, sum(quantity) AS quantity, sum(net) AS net, sum(tax) AS tax, bool_or(quantity = 0) AS lowered')->toBase()->get()->keyBy('sale_line_id');
            $rows = [];
            $sum = ['net' => 0, 'tax' => 0, 'total' => 0, 'cost' => 0];
            foreach ($data['lines'] as $input) {
                $line = $lines[$input['sale_line_id']] ?? throw new ApiException('invalid_line', 'This product is not on the bill.');
                $gone = $already[$line->id] ?? null;
                $done = fn (string $column) => Money::signed($gone->$column ?? '0', $places);
                if ($note) {
                    $row = ['line' => $line, 'quantity' => '0', 'restocked' => false, 'cost' => 0,
                        ...self::lower($line, $done('net'), $done('tax'), Money::toMinor($input['amount'], $places), $places)];
                    foreach ($sum as $key => $_) {
                        $sum[$key] += $row[$key];
                    }
                    $rows[] = $row;

                    continue;
                }
                $from = $gone->quantity ?? '0';
                $to = bcadd($from, $input['quantity'], 3);
                if (bccomp($to, $line->quantity, 3) > 0) {
                    throw new ApiException('too_many', 'Only '.rtrim(rtrim(bcsub($line->quantity, $from, 3), '0'), '.')." of \"$line->name\" can still be returned.");
                }
                if (bccomp($line->quantity, bcadd($line->quantity, '0', 0), 3) === 0 && bccomp($input['quantity'], bcadd($input['quantity'], '0', 0), 3) !== 0) {
                    throw new ApiException('invalid_quantity', "\"$line->name\" was sold in whole units.");
                }
                $part = fn (string $column) => Money::share(Money::toMinor($line->$column, $places), $from, $to, $line->quantity);
                $paid = fn (string $column) => ($gone->lowered ?? false) ? Money::shareOfRest(Money::toMinor($line->$column, $places), $done($column), $from, $to, $line->quantity) : $part($column);
                $row = ['line' => $line, 'quantity' => $input['quantity'], 'net' => $paid('net'), 'tax' => $paid('tax'), 'restocked' => $input['restock'], 'serials' => $input['serials'] ?? null];
                $row['total'] = $row['net'] + $row['tax'];
                $row['cost'] = $input['restock'] ? $part('cost') : 0;
                foreach ($sum as $key => $_) {
                    $sum[$key] += $row[$key];
                }
                $rows[] = $row;
            }

            // Refunds are rounded like bills. Counted over all returns of the bill, so together they never pay back more than was paid, and the last one leaves nothing.
            $paid = Money::signed($sale->total, $places);
            $before = Money::signed($sale->returns()->sum('total'), $places);
            $gone = $already->sum(fn ($a) => Money::signed($a->net, $places) + Money::signed($a->tax, $places)) + $sum['total'];
            $target = match (true) {
                $gone >= Money::signed($sale->net, $places) + Money::signed($sale->tax, $places) => $paid,
                $note => $before + $sum['total'],
                default => $gone + SaleCalculator::rounding($gone, $branch->company, $places),
            };
            $rounding = max(0, min($target, $paid) - $before) - $sum['total'];
            $sum['total'] += $rounding;

            // Whatever the customer still owes for this bill is cancelled first. Only money really paid is handed back.
            $owed = max(0, Money::signed($sale->payments()->where('method', 'credit')->sum('amount'), $places));
            $refunds = array_filter(['credit' => min($owed, $sum['total'])]);
            if ($sum['total'] > ($refunds['credit'] ?? 0)) {
                $refunds[$data['method']] = $sum['total'] - ($refunds['credit'] ?? 0);
            }
            if (isset($refunds['cash']) && ! $shift) {
                throw new ApiException('no_shift', 'Open a shift in this branch first, because the refund comes out of the cash drawer.');
            }

            $products = Product::whereIn('id', $lines->pluck('product_id'))->get()->keyBy('id');
            $this->stock->lock($branch, $products->where('type', 'stock')->pluck('id')->all());
            $return = SaleReturn::create([
                'company_id' => $sale->company_id, 'branch_id' => $branch->id, 'sale_id' => $sale->id, 'client_uuid' => $data['uuid'],
                'kind' => $note ? 'note' : 'return', 'number' => Sequence::number($branch, $note ? 'CN' : 'SRN'), 'user_id' => $user->id, 'reason' => $data['reason'],
                'net' => $money($sum['net']), 'tax' => $money($sum['tax']), 'rounding' => $money($rounding), 'total' => $money($sum['total']), 'returned_at' => now(),
            ]);
            foreach ($rows as $row) {
                $product = $products[$row['line']->product_id];
                if (! $note && $product->type === 'stock') {
                    $base = StockService::base($row['quantity'], $row['line']->factor);
                    $origins = [['sale', $sale->id], ...($sale->delivery_id ? [['delivery', $sale->delivery_id]] : [])];
                    if ($row['restocked']) {
                        $this->stock->receive($branch, $product, $base, $row['cost'], $places, 'return', 'sale_return', $return->id, origins: $origins, serials: $row['serials']);
                    } else {
                        $this->stock->serials->discard($branch, $product, $base, 'return_damaged', 'sale_return', $return->id, $row['serials'], $origins);
                    }
                }
                $return->lines()->create([
                    'sale_id' => $sale->id, 'sale_line_id' => $row['line']->id, 'quantity' => $row['quantity'], 'restocked' => $row['restocked'],
                    'net' => $money($row['net']), 'tax' => $money($row['tax']), 'total' => $money($row['total']), 'cost' => $money($row['cost']),
                ]);
            }

            $entries = [
                ['account' => $note ? 'sales_discount' : 'sales_returns', 'debit' => $money($sum['net'])],
                ['account' => 'vat_output', 'debit' => $money($sum['tax'])],
                ['account' => 'rounding', $rounding < 0 ? 'credit' : 'debit' => $money(abs($rounding))],
                ['account' => 'inventory', 'debit' => $money($sum['cost'])],
                ['account' => 'cost_of_goods_sold', 'credit' => $money($sum['cost'])],
            ];
            foreach ($refunds as $method => $amount) {
                $return->payments()->create(['sale_id' => $sale->id, 'shift_id' => $shift?->id, 'method' => $method, 'amount' => '-'.$money($amount)]);
                $entries[] = ['account' => self::ACCOUNTS[$method], 'credit' => $money($amount), 'customer_id' => $method === 'credit' ? $sale->customer_id : null];
            }
            $this->postEntries($branch, ($note ? 'Credit note' : 'Return')." $return->number for $sale->number", 'sale_return', $return->id, $entries);
            AuditLog::record('created', $return, null, $return->only('number', 'reason', 'total'), $sale->company_id, $branch->id);

            return $return;
        });
    }

    /**
     * Splits an amount taken off an invoice line into net and tax, the way the line itself is split.
     *
     * @return array{net: int, tax: int, total: int}
     */
    public static function lower(object $line, int $net, int $tax, int $amount, int $places): array
    {
        $leftTax = Money::toMinor($line->tax, $places) - $tax;
        $left = Money::toMinor($line->net, $places) - $net + $leftTax;
        if ($amount <= 0 || $amount > $left) {
            throw new ApiException('too_much', 'At most '.bcadd(Money::fromMinor($left, $places), '0', $places)." can be taken off \"$line->name\".");
        }
        $tax = Money::mulDiv($amount, $leftTax, $left);

        return ['net' => $amount - $tax, 'tax' => $tax, 'total' => $amount];
    }

    /** The person a sale is credited to. Nobody chosen means whoever writes it. */
    public function seller(int $companyId, ?int $id): ?int
    {
        if ($id !== null && ! SalesForm::sellers($companyId)->contains('id', $id)) {
            throw new ApiException('invalid_seller', 'This salesperson cannot be used.');
        }

        return $id;
    }

    public function expectedCash(Shift $shift): string
    {
        return bcadd($shift->opening_cash, (string) DB::table('sale_payments')->where(['shift_id' => $shift->id, 'method' => 'cash'])->sum('amount'), 3);
    }

    /** Counts the drawer and books any difference. */
    public function closeShift(User $user, int $shiftId, string $counted, ?string $note): Shift
    {
        return DB::transaction(function () use ($user, $shiftId, $counted, $note) {
            $shift = Shift::lockForUpdate()->findOrFail($shiftId);
            if ($shift->closed_at) {
                throw new ApiException('shift_closed', 'This shift is already closed.');
            }
            $expected = $this->expectedCash($shift);
            $shift->update(['expected_cash' => $expected, 'counted_cash' => $counted, 'note' => $note, 'closed_by' => $user->id, 'closed_at' => now()]);
            $difference = bcsub($counted, $expected, 3);
            $amount = ltrim($difference, '-');
            $short = bccomp($difference, '0', 3) < 0;
            $this->postEntries($shift->branch, "Cash difference, shift $shift->id", 'shift', $shift->id, [
                ['account' => 'cash_difference', $short ? 'debit' : 'credit' => $amount],
                ['account' => 'cash', $short ? 'credit' : 'debit' => $amount],
            ]);
            AuditLog::record('closed', $shift, null, ['expected' => $expected, 'counted' => $counted], $shift->company_id, $shift->branch_id);

            return $shift;
        });
    }

    /** The cash of this bill was already counted when the shift was closed, and booked as too much in the drawer. */
    private function addToClosedShift(Shift $shift, Sale $sale, int $cash, int $places): void
    {
        $amount = Money::fromMinor($cash, $places);
        $shift->update(['expected_cash' => bcadd($shift->expected_cash, $amount, 3)]);
        $this->postEntries($shift->branch, "Cash of late bill $sale->number, shift $shift->id", 'late_bill', $sale->id, [['account' => 'cash_difference', 'debit' => $amount], ['account' => 'cash', 'credit' => $amount]]);
    }

    /** A bill keeps the number that is printed on the customer's receipt. */
    private function number(Branch $branch, ?OfflineSale $offline): string
    {
        return $offline && ! Sale::where(['company_id' => $branch->company_id, 'number' => $offline->number])->exists() ? $offline->number : Sequence::number($branch, 'INV');
    }

    private function openShift(User $user, int $shiftId): Shift
    {
        $shift = Shift::where(['id' => $shiftId, 'user_id' => $user->id])->lockForUpdate()->first();
        if (! $shift || $shift->closed_at) {
            throw new ApiException('no_shift', 'Your shift is closed. Open a new shift to continue selling.');
        }
        $this->assertActive($shift->branch);

        return $shift;
    }

    private function assertActive(Branch $branch): void
    {
        if (! $branch->is_active || ! $branch->company->is_active) {
            throw new ApiException('branch_inactive', 'This branch is no longer active.');
        }
    }

    public function customer(int $companyId, ?int $id): Customer
    {
        $customer = Customer::where('company_id', $companyId)->where('is_active', true)
            ->when($id, fn ($q) => $q->whereKey($id), fn ($q) => $q->where('is_walk_in', true))->first();

        return $customer ?? throw new ApiException('invalid_customer', 'This customer cannot be used.');
    }

    private function units(Branch $branch, array $ids): Collection
    {
        $units = ProductUnit::with(['product.taxGroup', 'unit'])->where('company_id', $branch->company_id)->whereIn('id', $ids)->get()->keyBy('id');
        $special = SpecialPrice::today($branch, $ids);
        foreach ($ids as $id) {
            if (! isset($units[$id]) || ! $units[$id]->product->is_active) {
                throw new ApiException('product_unavailable', isset($units[$id]) ? "\"{$units[$id]->product->name}\" is no longer sold." : 'A product on this bill is no longer sold.');
            }
            $units[$id]->special = $special[$id] ?? null;
        }

        return $units;
    }

    private function price(Company $company, Collection $units, array $data, int $places): array
    {
        $lines = [];
        foreach ($data['lines'] as $l) {
            $unit = $units[$l['product_unit_id']];
            if (! $unit->unit->allows_decimals && bccomp($l['quantity'], bcadd($l['quantity'], '0', 0), 3) !== 0) {
                throw new ApiException('invalid_quantity', "\"{$unit->product->name}\" is sold in whole units only.");
            }
            $lines[] = [
                'price' => $l['price'], 'quantity' => $l['quantity'], 'discount' => $l['discount'] ?? '0',
                'rate' => (string) $unit->product->taxGroup->getRawOriginal('rate'), 'includes_tax' => $unit->product->price_includes_tax,
            ];
        }
        $bill = SaleCalculator::calculate($lines, $data['discount'] ?? '0', $places);
        if (! $bill['valid']) {
            throw new ApiException('invalid_discount', 'The discount is larger than the amount.');
        }
        $bill['rounding'] = SaleCalculator::rounding($bill['total'], $company, $places);
        $bill['total'] += $bill['rounding'];
        if ($bill['total'] !== Money::toMinor($data['expected_total'], $places)) {
            throw new ApiException('price_changed', 'A price or tax rate has changed. Check the new total and take the payment again.', 409);
        }

        return $bill;
    }

    private function unitPrice(ProductUnit $unit, Customer $customer): string
    {
        $usual = $customer->price_level === 'wholesale' && $unit->wholesale_price !== null ? $unit->wholesale_price : $unit->selling_price;

        return $unit->special !== null && bccomp($unit->special, $usual, 3) < 0 ? $unit->special : $usual;
    }

    /** @return array{array<string, int>, int, int} amounts kept per method, cash handed over, change */
    private function payments(array $input, int $total, int $places): array
    {
        $paid = [];
        foreach ($input as $p) {
            $paid[$p['method']] = ($paid[$p['method']] ?? 0) + Money::toMinor($p['amount'], $places);
        }
        $cash = $paid['cash'] ?? 0;
        $other = array_sum($paid) - $cash;
        if ($other > $total) {
            throw new ApiException('overpaid', 'Only cash can be more than the total, because only cash gets change.');
        }
        if ($other + $cash < $total) {
            throw new ApiException('underpaid', 'The payment is less than the total.');
        }
        $paid['cash'] = $total - $other;

        return [array_filter($paid), $cash, $cash - $paid['cash']];
    }

    /** @return array{array<string, int>, int, int} like payments(), with the unpaid part on credit */
    private function firstPayment(?array $payment, int $total, int $places): array
    {
        $paid = $payment ? Money::toMinor($payment['amount'], $places) : 0;
        if ($paid > $total) {
            throw new ApiException('overpaid', 'The payment is more than the total.');
        }

        return [array_filter([($payment['method'] ?? 'cash') => $paid, 'credit' => $total - $paid]), ($payment['method'] ?? '') === 'cash' ? $paid : 0, 0];
    }

    private function checkCredit(Customer $customer, int $credit, int $places): void
    {
        $customer = Customer::lockForUpdate()->find($customer->id); // two tills cannot use the same limit at once
        if ($customer->is_walk_in || $customer->credit_limit === null) {
            throw new ApiException('no_credit', 'Credit is only for customers who have a credit limit.');
        }
        $owed = Money::signed(JournalLine::where('customer_id', $customer->id)->sum(DB::raw('debit - credit')), $places);
        if ($owed + $credit > Money::toMinor($customer->credit_limit, $places)) {
            throw new ApiException('credit_limit', "This is more than the customer's credit limit. They already owe ".bcadd(Money::fromMinor(max(0, $owed), $places), '0', $places).'.');
        }
    }

    private function lockUuid(string $uuid): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["sale:$uuid"]);
    }

    private function postEntries(Branch $branch, string $description, string $source, int $id, array $entries, ?string $date = null): void
    {
        $entries = array_values(array_filter($entries, fn ($e) => bccomp($e['debit'] ?? $e['credit'], '0', 3) !== 0));
        if ($entries) {
            $this->posting->post($branch->company, $date ?? $branch->company->today(), $description, $source, $id, $entries, $branch->id);
        }
    }
}
