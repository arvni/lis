<?php

declare(strict_types=1);

namespace App\Domains\Inventory\Exports;

use App\Domains\Inventory\Services\StockCardService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * The Current Stock page as a spreadsheet. It reads the same figures as the
 * page, so the two never disagree.
 */
class CurrentStockExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithTitle
{
    public function __construct(private ?int $storeId = null) {}

    /** @return Collection<int, array<string, mixed>> */
    public function collection(): Collection
    {
        return app(StockCardService::class)->getCurrentStock($this->storeId);
    }

    /** @return array<int, string> */
    public function headings(): array
    {
        return [
            'Item Code', 'Item Name', 'Department', 'Material Type', 'Default Unit',
            'Qty (Base Units)', 'Expired (Base Units)', 'Min Stock Level',
            'Avg Cost / Base Unit', 'Stock Value', 'Expired Value', 'Status',
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, mixed>
     */
    public function map($row): array
    {
        $item = $row['item'];
        $qty = (float) $row['total_base'];

        $status = array_filter([
            $row['is_low_stock'] ? 'LOW STOCK' : 'OK',
            $row['has_expired'] ? 'HAS EXPIRED' : null,
            $row['unpriced_lots'] > 0 ? 'SOME LOTS UNPRICED' : null,
        ]);

        return [
            $item->item_code,
            $item->name,
            $item->department?->value,
            $item->material_type?->value,
            $item->defaultUnit?->name,
            $qty,
            (float) $row['expired_base'],
            (float) $item->minimum_stock_level,
            $qty > 0 ? round($row['value'] / $qty, 6) : 0,
            $row['value'],
            $row['expired_value'],
            implode(' + ', $status),
        ];
    }

    public function title(): string
    {
        return 'Current Stock';
    }
}
