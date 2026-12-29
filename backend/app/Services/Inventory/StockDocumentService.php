<?php

namespace App\Services\Inventory;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Branch;
use App\Models\Tenant\StockAdjustment;
use App\Models\Tenant\StockTransfer;
use App\Models\Tenant\User;
use App\Services\Accounting\PostingService;
use App\Support\ApiException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/** Corrections of stock, and goods moving between branches of one company. */
class StockDocumentService
{
    public function __construct(private StockService $stock, private DocumentLines $lines, private StockRequestService $requests) {}

    /**
     * Opening stock and counts set the quantity that is on the shelf. Damage takes the lost quantity away.
     *
     * @param  list<array{product_id: int, quantity?: string, lost?: string, unit_cost?: ?string, batches?: ?array, batch_id?: ?int, serials?: ?list<string>}>  $input  in basic units
     */
    public function adjust(User $user, Branch $branch, string $uuid, string $type, array $input, ?string $note): StockAdjustment
    {
        return DB::transaction(function () use ($user, $branch, $uuid, $type, $input, $note) {
            $this->lines->once('adjustment', $uuid);
            if ($existing = StockAdjustment::where(['company_id' => $branch->company_id, 'client_uuid' => $uuid])->first()) {
                return $existing;
            }
            $places = PostingService::decimals($branch->company->currency);
            $ids = array_column($input, 'product_id');
            $products = $this->lines->products($ids)->where('company_id', $branch->company_id)->where('type', 'stock');
            if ($products->count() !== count($ids)) {
                throw new ApiException('product_unavailable', 'A product on this list cannot be used.');
            }
            $this->stock->lock($branch, $ids);

            $rows = [];
            foreach ($input as $line) {
                $product = $products[$line['product_id']];
                $unit = $product->units()->with('unit')->where('is_base', true)->first()->unit;
                $this->lines->checkWhole($unit->id, $product->name, $line['lost'] ?? $line['quantity']);
                $before = $this->stock->balance($branch, $product->id);
                $after = isset($line['lost']) ? bcsub($before['quantity'], $line['lost'], 6) : bcadd($line['quantity'], '0', 6);
                if (bccomp($after, '0', 6) < 0) {
                    throw new ApiException('out_of_stock', "Not enough stock of \"$product->name\". Available: ".(float) $before['quantity'].'.');
                }
                $change = bcsub($after, $before['quantity'], 6);
                if ($type === 'damage' && bccomp($change, '0', 6) > 0) {
                    throw new ApiException('invalid_quantity', 'Damaged goods can only lower the quantity.');
                }
                $rows[] = ['product' => $product, 'unit' => $unit->name, 'before' => $before, 'after' => $after, 'change' => $change, 'cost' => $line['unit_cost'] ?? null,
                    'batches' => $line['batches'] ?? null, 'batch_id' => $line['batch_id'] ?? null, 'serials' => $line['serials'] ?? null];
            }
            if (! array_filter($rows, fn ($r) => bccomp($r['change'], '0', 6) !== 0)) {
                throw new ApiException('no_change', 'The stock already has this quantity.');
            }

            $header = $this->lines->header($user, $branch, $uuid, 'ADJ');
            // The document is permanent, so its value has to be known before it is written: reserve its id first.
            $id = DB::selectOne("SELECT nextval(pg_get_serial_sequence('stock_adjustments', 'id')) AS id")->id;
            $total = 0;
            foreach ($rows as $i => $row) {
                $rows[$i]['value'] = $this->applyChange($branch, $row, $places, $type, $id, $note);
                $total += $rows[$i]['value'];
            }
            $document = StockAdjustment::create([...$header, 'id' => $id, 'type' => $type, 'value' => Money::fromMinor($total, $places), 'note' => $note]);
            foreach ($rows as $row) {
                $document->lines()->create(['company_id' => $branch->company_id, 'product_id' => $row['product']->id, 'name' => $row['product']->name, 'unit_name' => $row['unit'],
                    'before' => $row['before']['quantity'], 'after' => $row['after'], 'value' => Money::fromMinor($row['value'], $places)]);
            }
            $this->lines->post($branch, $branch->company->today(), "Stock $type $document->number", 'stock_adjustment_document', $id, $places,
                ['inventory' => $total, $type === 'opening' ? 'opening_balance' : 'inventory_adjustment' => -$total]);
            AuditLog::record('stock adjusted', $document, null, ['number' => $document->number, 'type' => $type, 'value' => $document->value, 'note' => $note], $branch->company_id, $branch->id);

            return $document;
        });
    }

    /** Goods leave the sending branch now, and are on the way until the other branch confirms them. */
    public function send(User $user, Branch $from, Branch $to, array $data): StockTransfer
    {
        return DB::transaction(function () use ($user, $from, $to, $data) {
            $this->lines->once('transfer', $data['uuid']);
            if ($existing = StockTransfer::where(['company_id' => $from->company_id, 'client_uuid' => $data['uuid']])->first()) {
                return $existing;
            }
            $places = PostingService::decimals($from->company->currency);
            $lines = $this->lines->fromUnits($from->company_id, $data['lines']);
            $request = isset($data['stock_request_id']) ? $this->requests->claim($data['stock_request_id'], $from, $to, $lines) : null;
            $this->stock->lock($from, array_map(fn ($l) => $l['product']->id, $lines));
            $transfer = StockTransfer::create(['stock_request_id' => $request?->id, ...$this->lines->header($user, $from, $data['uuid'], 'TRF'), 'to_branch_id' => $to->id, 'status' => 'sent', 'value' => '0', 'note' => $data['note'] ?? null]);
            $total = 0;
            foreach ($lines as $line) {
                $cost = $this->stock->issue($from, $line['product'], StockService::base($line['quantity'], $line['factor']), $places, 'transfer_out', 'stock_transfer', $transfer->id, serials: $line['serials'] ?? null);
                $transfer->lines()->create([...$this->lines->row($line), 'cost' => Money::fromMinor($cost, $places)]);
                $total += $cost;
            }
            $transfer->update(['value' => Money::fromMinor($total, $places)]);
            $this->lines->post($from, $from->company->today(), "Transfer $transfer->number sent", 'transfer_sent', $transfer->id, $places, ['goods_in_transit' => $total, 'inventory' => -$total]);
            $this->requests->refresh($user, $transfer);
            AuditLog::record('sent', $transfer, null, $transfer->only('number', 'value'), $from->company_id, $from->id);

            return $transfer;
        });
    }

    /**
     * The other branch confirms what arrived. Whatever is missing is booked as a loss there.
     *
     * @param  array<int, string>  $quantities  by line id
     * @param  array<int, ?list<string>>  $serials  by line id, needed only when some pieces are missing
     */
    public function receive(User $user, StockTransfer $transfer, array $quantities, array $serials = []): StockTransfer
    {
        return $this->finish($user, $transfer, 'received', $transfer->toBranch, 'transfer_in', $serials, function ($line) use ($quantities) {
            $quantity = $quantities[$line->id] ?? throw new ApiException('invalid_line', "Enter how much of \"$line->name\" arrived.");
            if (bccomp($quantity, $line->quantity, 3) > 0) {
                throw new ApiException('too_many', "More \"$line->name\" than was sent.");
            }
            $this->lines->checkWhole($line->unit_id, $line->name, $quantity);

            return $quantity;
        });
    }

    /** The goods go back on the shelf of the branch that sent them. */
    public function cancel(User $user, StockTransfer $transfer): StockTransfer
    {
        return $this->finish($user, $transfer, 'cancelled', $transfer->branch, 'transfer_cancelled', [], fn ($line) => $line->quantity);
    }

    private function finish(User $user, StockTransfer $transfer, string $status, Branch $branch, string $movement, array $serials, callable $quantityOf): StockTransfer
    {
        return DB::transaction(function () use ($user, $transfer, $status, $branch, $movement, $serials, $quantityOf) {
            $transfer = StockTransfer::lockForUpdate()->find($transfer->id);
            if ($transfer->status !== 'sent') {
                throw new ApiException('invalid_status', "This transfer is already $transfer->status.");
            }
            $places = PostingService::decimals($branch->company->currency);
            $products = $this->lines->products($transfer->lines->pluck('product_id')->all());
            $this->stock->lock($branch, $products->keys()->all());
            $arrived = $sent = 0;
            $quantities = $transfer->lines->mapWithKeys(fn ($l) => [$l->id => $quantityOf($l)]);
            $short = $transfer->lines->filter(fn ($l) => bccomp($quantities[$l->id], $l->quantity, 3) < 0)->pluck('product_id')->flip();
            $sentSerials = SerialService::open([['stock_transfer', $transfer->id]], ['transit'])->map->all()->all();
            foreach ($transfer->lines as $line) {
                $quantity = $quantities[$line->id];
                $numbers = $serials[$line->id] ?? null;
                if (! $numbers && ! isset($short[$line->product_id]) && isset($sentSerials[$line->product_id])) {
                    $numbers = array_splice($sentSerials[$line->product_id], 0, (int) StockService::base($quantity, $line->factor)); // everything arrived
                }
                $cost = Money::toMinor($line->cost, $places);
                $value = Money::share($cost, '0', $quantity, $line->quantity);
                if (bccomp($quantity, '0', 3) > 0) {
                    $this->stock->receive($branch, $products[$line->product_id], StockService::base($quantity, $line->factor), $value, $places, $movement, 'stock_transfer', $transfer->id, origins: [['stock_transfer', $transfer->id]], serials: $numbers);
                }
                if ($status === 'received') {
                    $line->update(['received_quantity' => $quantity]);
                }
                $arrived += $value;
                $sent += $cost;
            }
            if ($status === 'received') {
                $this->stock->serials->lose($branch, 'stock_transfer', $transfer->id);
            }
            $this->lines->post($branch, $branch->company->today(), "Transfer $transfer->number $status", 'transfer_finished', $transfer->id, $places,
                ['inventory' => $arrived, 'inventory_adjustment' => $sent - $arrived, 'goods_in_transit' => -$sent]);
            $transfer->update(['status' => $status, 'finished_by' => $user->id, 'finished_at' => now()]);
            if ($status === 'cancelled') {
                $this->requests->refresh($user, $transfer);
            }
            AuditLog::record($status, $transfer, null, $transfer->only('number'), $branch->company_id, $branch->id);

            return $transfer;
        });
    }

    /** @return int the change in value, negative when stock was lost */
    private function applyChange(Branch $branch, array $row, int $places, string $type, int $id, ?string $note): int
    {
        $sign = bccomp($row['change'], '0', 6);
        if ($sign === 0) {
            return 0;
        }
        if ($sign < 0) {
            return -$this->stock->issue($branch, $row['product'], ltrim($row['change'], '-'), $places, $type, 'stock_adjustment', $id, $note, batchId: $row['batch_id'], serials: $row['serials']);
        }
        $before = $row['before'];
        // Extra goods are valued at the given cost, or else like the ones already there.
        $value = $row['cost'] !== null || bccomp($before['quantity'], '0', 6) === 0
            ? Money::mulDiv(bcmul($row['change'], (string) ($row['cost'] ?? $row['product']->cost_price), 10), bcpow('10', (string) $places), 1)
            : Money::mulDiv(Money::toMinor($before['value'], $places), $row['change'], $before['quantity']);
        $batches = $this->stock->batches->read($branch, $row['product'], $row['batches'], $row['change'], 1, required: false);
        $this->stock->receive($branch, $row['product'], $row['change'], $value, $places, $type, 'stock_adjustment', $id, $note, $batches, serials: $row['serials']);

        return $value;
    }
}
