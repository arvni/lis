<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ties every lot to the ENTRY/RETURN line that booked it in, so that editing an
 * approved transaction can find the lots it created, and stock can be valued.
 *
 * It also repairs lot costs. unit_price_base is the cost of one base unit, but
 * earlier versions of the approval code derived it from the entered unit price
 * with the conversion the wrong way round (a box of 100 at 6 became 600 a piece
 * instead of 0.06). The line's total price is what was actually paid, so the
 * cost is re-derived from it. The column also gains two decimals: per-piece
 * costs of a few baisa lost most of their precision at four.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_lots', function (Blueprint $table) {
            $table->foreignId('source_line_id')->nullable()->after('store_location_id')
                ->constrained('stock_transaction_lines')->nullOnDelete();
            $table->decimal('unit_price_base', 15, 6)->default(0)->change();
        });

        $this->linkLotsToLines();
        $this->repairCosts();
    }

    public function down(): void
    {
        Schema::table('stock_lots', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_line_id');
            $table->decimal('unit_price_base', 15, 4)->default(0)->change();
        });
    }

    /**
     * A lot was opened in the transaction's store, on its date, under the line's
     * lot number (or LOT-<date>-<line id> when the line had none). Lines that
     * repeat the same lot in one transaction take the matching lots in order.
     */
    private function linkLotsToLines(): void
    {
        $lines = DB::table('stock_transaction_lines as l')
            ->join('stock_transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('t.status', 'APPROVED')
            ->whereIn('t.transaction_type', ['ENTRY', 'RETURN'])
            ->orderBy('l.id')
            ->get(['l.id', 'l.item_id', 'l.lot_number', 't.store_id', 't.transaction_date']);

        foreach ($lines as $line) {
            $lotId = DB::table('stock_lots')
                ->whereNull('source_line_id')
                ->where('item_id', $line->item_id)
                ->where('store_id', $line->store_id)
                ->whereDate('received_date', $line->transaction_date)
                ->when(
                    $line->lot_number !== null && $line->lot_number !== '',
                    fn ($q) => $q->where('lot_number', $line->lot_number),
                    fn ($q) => $q->where('lot_number', 'like', 'LOT-%-'.$line->id),
                )
                ->orderBy('id')
                ->value('id');

            if ($lotId !== null) {
                DB::table('stock_lots')->where('id', $lotId)->update(['source_line_id' => $line->id]);
            }
        }
    }

    private function repairCosts(): void
    {
        DB::table('stock_lots')
            ->join('stock_transaction_lines', 'stock_transaction_lines.id', '=', 'stock_lots.source_line_id')
            ->where('stock_transaction_lines.total_price', '>', 0)
            ->where('stock_transaction_lines.quantity_base_units', '>', 0)
            ->update([
                'stock_lots.unit_price_base' => DB::raw('stock_transaction_lines.total_price / stock_transaction_lines.quantity_base_units'),
            ]);
    }
};
