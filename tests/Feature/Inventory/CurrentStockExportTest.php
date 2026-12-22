<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Domains\Inventory\Enums\LotStatus;
use App\Domains\Inventory\Models\Item;
use App\Domains\Inventory\Models\StockLot;
use App\Domains\Inventory\Models\Store;
use App\Domains\Inventory\Models\StoreLocation;
use App\Domains\Inventory\Models\Unit;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * The Current Stock report is downloaded for real here (no Excel::fake), because
 * the bug it guards against, enum casts written straight into cells, only shows
 * when PhpSpreadsheet binds the values.
 */
class CurrentStockExportTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSION = 'Inventory.Transactions.List Transactions';

    private User $user;

    private Store $store;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Permission::findOrCreate(self::PERMISSION, 'web');
        $this->user->givePermissionTo(self::PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::create(['name' => 'Box', 'abbreviation' => 'box']);
        $this->store = Store::create(['name' => 'Main', 'code' => 'MN', 'is_active' => true]);
        $this->item = Item::create([
            'item_code' => 'I-CS-001',
            'name' => 'Current Stock Item',
            'department' => 'LAB',
            'material_type' => 'RGT',
            'storage_condition' => 'ROOM_TEMP',
            'default_unit_id' => $unit->id,
            'is_active' => true,
        ]);
    }

    public function test_current_stock_export_writes_enum_codes_into_cells(): void
    {
        $sheet = $this->download(['store_id' => $this->store->id]);

        $this->assertSame('Department', $sheet->getCell('C1')->getValue());
        $this->assertSame('I-CS-001', $sheet->getCell('A2')->getValue());
        $this->assertSame('LAB', $sheet->getCell('C2')->getValue());
        $this->assertSame('RGT', $sheet->getCell('D2')->getValue());
        $this->assertSame('Box', $sheet->getCell('E2')->getValue());
    }

    public function test_locations_column_lists_where_the_stock_sits_in_the_store(): void
    {
        $fridge = $this->location($this->store, 'FR-A-1');
        $shelf = $this->location($this->store, 'SH-3');

        // Two lots in the fridge add up; an expired lot is called out apart.
        $this->lot(['store_location_id' => $fridge->id, 'quantity_base_units' => 100]);
        $this->lot(['store_location_id' => $fridge->id, 'quantity_base_units' => 20.5]);
        $this->lot(['store_location_id' => $shelf->id, 'quantity_base_units' => 40]);
        $this->lot(['store_location_id' => $shelf->id, 'quantity_base_units' => 5, 'expiry_date' => now()->subDay()->toDateString()]);
        $this->lot(['store_location_id' => null, 'quantity_base_units' => 7]);

        // Not on the shelf, or held in another store: left out.
        $this->lot(['store_location_id' => $shelf->id, 'quantity_base_units' => 0]);
        $this->lot(['store_location_id' => $shelf->id, 'quantity_base_units' => 9, 'status' => LotStatus::CONSUMED->value]);
        $other = Store::create(['name' => 'Annex', 'code' => 'AX', 'is_active' => true]);
        $this->lot(['store_id' => $other->id, 'store_location_id' => $this->location($other, 'AX-1')->id, 'quantity_base_units' => 50]);

        $sheet = $this->download(['store_id' => $this->store->id]);

        $this->assertSame('Locations', $sheet->getCell('M1')->getValue());
        $this->assertSame('FR-A-1: 120.5; SH-3: 40 (+5 expired); No location: 7', $sheet->getCell('M2')->getValue());
    }

    public function test_locations_name_the_store_when_the_report_spans_every_store(): void
    {
        $other = Store::create(['name' => 'Annex', 'code' => 'AX', 'is_active' => true]);
        $this->lot(['store_location_id' => $this->location($this->store, 'FR-A-1')->id, 'quantity_base_units' => 10]);
        $this->lot(['store_id' => $other->id, 'store_location_id' => $this->location($other, 'AX-1')->id, 'quantity_base_units' => 50]);

        $sheet = $this->download();

        $this->assertSame('Annex / AX-1: 50; Main / FR-A-1: 10', $sheet->getCell('M2')->getValue());
    }

    public function test_locations_cell_is_empty_for_an_item_with_no_stock(): void
    {
        $sheet = $this->download(['store_id' => $this->store->id]);

        $this->assertNull($sheet->getCell('M2')->getValue());
    }

    /** @param  array<string, mixed>  $query */
    private function download(array $query = []): Worksheet
    {
        $response = $this->actingAs($this->user)
            ->get(route('inventory.reports.export', ['type' => 'current_stock'] + $query))
            ->assertOk();

        $download = $response->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $download);

        return IOFactory::load($download->getFile()->getPathname())->getActiveSheet();
    }

    private function location(Store $store, string $label): StoreLocation
    {
        return StoreLocation::create(['store_id' => $store->id, 'label' => $label, 'is_active' => true]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function lot(array $overrides): StockLot
    {
        return StockLot::create(array_merge([
            'item_id' => $this->item->id,
            'lot_number' => 'LOT-'.uniqid(),
            'received_date' => '2026-08-01',
            'quantity_base_units' => 1,
            'unit_price_base' => 1,
            'store_id' => $this->store->id,
            'status' => LotStatus::ACTIVE->value,
        ], $overrides));
    }
}
