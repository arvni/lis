<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Domains\Inventory\Models\Item;
use App\Domains\Inventory\Models\Unit;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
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

    public function test_current_stock_export_writes_enum_codes_into_cells(): void
    {
        $user = User::factory()->create();
        Permission::findOrCreate(self::PERMISSION, 'web');
        $user->givePermissionTo(self::PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $unit = Unit::create(['name' => 'Box', 'abbreviation' => 'box']);
        Item::create([
            'item_code' => 'I-CS-001',
            'name' => 'Current Stock Item',
            'department' => 'LAB',
            'material_type' => 'RGT',
            'storage_condition' => 'ROOM_TEMP',
            'default_unit_id' => $unit->id,
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->get(route('inventory.reports.export', ['type' => 'current_stock']))
            ->assertOk();

        $download = $response->baseResponse;

        $this->assertInstanceOf(BinaryFileResponse::class, $download);

        $sheet = IOFactory::load($download->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('Department', $sheet->getCell('C1')->getValue());
        $this->assertSame('I-CS-001', $sheet->getCell('A2')->getValue());
        $this->assertSame('LAB', $sheet->getCell('C2')->getValue());
        $this->assertSame('RGT', $sheet->getCell('D2')->getValue());
        $this->assertSame('Box', $sheet->getCell('E2')->getValue());
    }
}
