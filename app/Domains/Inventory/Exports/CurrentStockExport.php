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
    /** @var array<int, list<array{store: ?string, location: ?string, usable: float, expired: float}>> */
    private array $locations = [];

    public function __construct(private ?int $storeId = null) {}

    /** @return Collection<int, array<string, mixed>> */
    public function collection(): Collection
    {
        $service = app(StockCardService::class);
        $stock = $service->getCurrentStock($this->storeId);

        $this->locations = $service->getLocationBreakdown(
            $stock->map(fn (array $row) => $row['item']->id)->all(),
            $this->storeId,
        );

        return $stock;
    }

    /** @return array<int, string> */
    public function headings(): array
    {
        return [
            'Item Code', 'Item Name', 'Department', 'Material Type', 'Default Unit',
            'Qty (Base Units)', 'Expired (Base Units)', 'Min Stock Level',
            'Avg Cost / Base Unit', 'Stock Value', 'Expired Value', 'Status', 'Locations',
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
            $this->locationsCell($item->id),
        ];
    }

    /**
     * Every place the item sits, e.g. "FR-A-1: 120; SH-3: 40 (+5 expired)",
     * in base units like the quantity columns. The store is named only when
     * the report spans every store, where labels can repeat.
     */
    private function locationsCell(int $itemId): string
    {
        return collect($this->locations[$itemId] ?? [])
            ->map(function (array $place) {
                $label = $place['location'] ?? 'No location';
                if ($this->storeId === null && $place['store'] !== null) {
                    $label = $place['store'].' / '.$label;
                }

                $text = $label.': '.$this->quantity($place['usable']);
                if ($place['expired'] > 0) {
                    $text .= ' (+'.$this->quantity($place['expired']).' expired)';
                }

                return $text;
            })
            ->implode('; ');
    }

    private function quantity(float $baseUnits): string
    {
        return rtrim(rtrim(number_format($baseUnits, 3, '.', ''), '0'), '.');
    }

    public function title(): string
    {
        return 'Current Stock';
    }
}
