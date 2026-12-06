<?php

declare(strict_types=1);

namespace App\Domains\Inventory\Services;

use App\Domains\Inventory\Enums\LotStatus;
use App\Domains\Inventory\Enums\TransactionType;
use App\Domains\Inventory\Models\Item;
use App\Domains\Inventory\Models\StockLot;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\StockTransactionLine;
use App\Domains\Inventory\Models\TransactionHistory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Corrects a transaction whose stock has already been booked.
 *
 * The lines are rewritten in place, so line ids (and the lots tied to them)
 * survive. For an ENTRY or RETURN the lots the line opened follow it directly:
 * quantity, cost, lot number, expiry and so on. Every item the edit touches is
 * then recalculated from the approved ledger, which settles what the direct
 * changes cannot, such as an export drawing more or less from the store.
 *
 * An edit is refused when the ledger would then send out stock that never came
 * in, for example cutting an entry below what has already been used from it.
 */
readonly class ApprovedTransactionEditService
{
    private const EPSILON = 0.0000005;

    public function __construct(
        private StockMutationService $mutations,
        private StockLedgerReplayService $replay,
        private StockReconciliationService $reconciliation,
        private UnitConversionService $conversions,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated transaction fields and lines
     */
    public function edit(StockTransaction $tx, array $data, int $userId, string $reason): StockTransaction
    {
        if (! $tx->isApproved()) {
            throw new RuntimeException('Only APPROVED transactions are edited this way.');
        }

        $this->guardStores($tx, $data);

        return DB::transaction(function () use ($tx, $data, $userId, $reason) {
            $tx->load('lines.lots');
            $oldLines = $tx->lines->keyBy('id');
            $lines = $this->prepareLines($tx, $data['lines'] ?? []);

            $itemIds = $oldLines->pluck('item_id')
                ->merge(array_column($lines, 'item_id'))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $shortfallsBefore = $this->shortfalls($itemIds);

            $tx->update([
                'transaction_date' => $data['transaction_date'] ?? $tx->transaction_date,
                'supplier_id' => $data['supplier_id'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            [$kept, $created] = $this->writeLines($tx, $lines, $oldLines);
            $removed = $oldLines->except(array_keys($kept));

            $this->refuseNewShortfalls($itemIds, $shortfallsBefore);

            if (in_array($tx->transaction_type, [TransactionType::ENTRY, TransactionType::RETURN], true)) {
                $this->syncEntryLots($tx, $kept, $created, $removed);
            }

            foreach ($removed as $line) {
                $line->delete();
            }

            $tx->update(['total_value' => $tx->lines()->sum('total_price')]);

            $notes = "Re-synced after editing approved transaction {$tx->reference_number}.";
            foreach (Item::whereIn('id', $itemIds)->get() as $item) {
                $this->reconciliation->recalculate($item, $userId, null, $notes);
            }

            TransactionHistory::create([
                'transaction_id' => $tx->id,
                'user_id' => $userId,
                'event' => 'EDITED_AFTER_APPROVAL',
                'notes' => $reason,
            ]);

            return $tx->refresh();
        });
    }

    /**
     * Moving booked stock to another store is a transfer, not a correction.
     *
     * @param  array<string, mixed>  $data
     */
    private function guardStores(StockTransaction $tx, array $data): void
    {
        $store = isset($data['store_id']) ? (int) $data['store_id'] : $tx->store_id;
        $destination = isset($data['destination_store_id']) && $data['destination_store_id'] !== ''
            ? (int) $data['destination_store_id']
            : null;

        if ($store !== $tx->store_id || ($tx->destination_store_id !== null && $destination !== $tx->destination_store_id)) {
            throw new RuntimeException('The store of an approved transaction cannot be changed. Record a transfer instead.');
        }
    }

    /**
     * Base units and line totals, as for a new transaction. An outgoing line's
     * total is the cost of the lots it drew, so a kept line scales its old
     * cost to the new quantity rather than inventing a price.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function prepareLines(StockTransaction $tx, array $lines): array
    {
        $isEntry = in_array($tx->transaction_type, [TransactionType::ENTRY, TransactionType::RETURN], true);
        $old = $tx->lines->keyBy('id');

        foreach ($lines as &$line) {
            $line['quantity_base_units'] = $this->conversions->toBaseUnits(
                (int) $line['item_id'], (int) $line['unit_id'], (float) $line['quantity']
            );

            if ($isEntry) {
                $line['total_price'] = isset($line['unit_price']) && $line['unit_price'] !== ''
                    ? (float) $line['unit_price'] * (float) $line['quantity']
                    : null;

                continue;
            }

            $previous = isset($line['id']) ? $old->get((int) $line['id']) : null;
            $line['total_price'] = $previous !== null
                && $previous->item_id === (int) $line['item_id']
                && $previous->total_price !== null
                && (float) $previous->quantity_base_units > 0
                    ? (float) $previous->total_price * $line['quantity_base_units'] / (float) $previous->quantity_base_units
                    : null;
        }
        unset($line);

        return $lines;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  Collection<int, StockTransactionLine>  $oldLines
     * @return array{0: array<int, array{line: StockTransactionLine, before: StockTransactionLine}>, 1: array<int, StockTransactionLine>}
     */
    private function writeLines(StockTransaction $tx, array $lines, $oldLines): array
    {
        $kept = [];
        $created = [];

        foreach ($lines as $attributes) {
            $id = isset($attributes['id']) ? (int) $attributes['id'] : null;
            unset($attributes['id']);

            $existing = $id !== null ? $oldLines->get($id) : null;

            if ($existing === null) {
                $created[] = $tx->lines()->create($attributes);

                continue;
            }

            $before = clone $existing;
            $existing->update($attributes);
            $kept[$existing->id] = ['line' => $existing, 'before' => $before];
        }

        return [$kept, $created];
    }

    /**
     * @param  array<int, int>  $itemIds
     * @return array<int, array<int, float>> item id => store id => base units short
     */
    private function shortfalls(array $itemIds): array
    {
        $shortfalls = [];
        foreach ($itemIds as $itemId) {
            $shortfalls[$itemId] = $this->replay->shortfallByStore($itemId);
        }

        return $shortfalls;
    }

    /**
     * @param  array<int, int>  $itemIds
     * @param  array<int, array<int, float>>  $before
     */
    private function refuseNewShortfalls(array $itemIds, array $before): void
    {
        $problems = [];
        $after = $this->shortfalls($itemIds);
        $names = Item::whereIn('id', $itemIds)->pluck('name', 'id');

        foreach ($after as $itemId => $stores) {
            foreach ($stores as $storeId => $short) {
                if ($short - ($before[$itemId][$storeId] ?? 0.0) > self::EPSILON) {
                    $problems[] = '• '.($names[$itemId] ?? "Item #{$itemId}").': '.rtrim(rtrim(number_format($short, 6, '.', ''), '0'), '.')
                        .' base units would go out that were never received';
                }
            }
        }

        if ($problems !== []) {
            throw new RuntimeException(
                "Cannot save. Stock that has already been used would go below zero:\n".implode("\n", $problems)
            );
        }
    }

    /**
     * Make the lots an ENTRY/RETURN opened match its corrected lines.
     *
     * @param  array<int, array{line: StockTransactionLine, before: StockTransactionLine}>  $kept
     * @param  array<int, StockTransactionLine>  $created
     * @param  Collection<int, StockTransactionLine>  $removed
     */
    private function syncEntryLots(StockTransaction $tx, array $kept, array $created, $removed): void
    {
        foreach ($removed as $line) {
            $this->emptyLots($tx, $line);
        }

        foreach ($kept as ['line' => $line, 'before' => $before]) {
            if ($line->item_id !== $before->item_id || $line->lots->where('store_id', $tx->store_id)->isEmpty()) {
                // A line now booking a different item, or one whose lot can't be
                // found, is booked out and in again rather than patched.
                $this->emptyLots($tx, $before);
                $this->mutations->openLot($tx, $line);

                continue;
            }

            $this->correctLots($tx, $line, $before);
        }

        foreach ($created as $line) {
            $this->mutations->openLot($tx, $line);
        }
    }

    private function correctLots(StockTransaction $tx, StockTransactionLine $line, StockTransactionLine $before): void
    {
        $cost = $this->mutations->costPerBaseUnit($line);
        $delta = (float) $line->quantity_base_units - (float) $before->quantity_base_units;

        // The lot the line opened in its own store carries the quantity; copies
        // a transfer carried elsewhere only share its cost and labelling.
        $home = $line->lots->where('store_id', $tx->store_id)->sortBy('id')->first();

        /** @var StockLot $lot */
        foreach ($line->lots as $lot) {
            $changes = [
                'brand' => $line->brand,
                'expiry_date' => $line->expiry_date,
                'unit_price_base' => $cost,
            ];

            if ($line->lot_number) {
                $changes['lot_number'] = $line->lot_number;
            }

            if ($lot->id === $home?->id) {
                $quantity = max(0.0, (float) $lot->quantity_base_units + $delta);
                $changes += [
                    'quantity_base_units' => $quantity,
                    'received_date' => $tx->transaction_date,
                    'store_location_id' => $line->store_location_id,
                    'status' => $this->statusFor($lot, $line, $quantity),
                ];

                if ($line->barcode) {
                    $changes['barcode'] = $line->barcode;
                }
            }

            $lot->update($changes);
        }
    }

    private function statusFor(StockLot $lot, StockTransactionLine $line, float $quantity): string
    {
        if ($quantity <= 0) {
            return LotStatus::CONSUMED->value;
        }

        if ($lot->status === LotStatus::QUARANTINE) {
            return LotStatus::QUARANTINE->value;
        }

        return $line->is_expired ? LotStatus::EXPIRED->value : LotStatus::ACTIVE->value;
    }

    /** Book out whatever is left of the lots a line opened in its store. */
    private function emptyLots(StockTransaction $tx, StockTransactionLine $line): void
    {
        $line->lots()
            ->where('store_id', $tx->store_id)
            ->update(['quantity_base_units' => 0, 'status' => LotStatus::CONSUMED->value]);
    }
}
