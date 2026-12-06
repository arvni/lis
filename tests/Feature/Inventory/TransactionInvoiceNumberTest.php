<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Domains\Inventory\Models\Item;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\Store;
use App\Domains\Inventory\Models\Supplier;
use App\Domains\Inventory\Models\Unit;
use App\Domains\Inventory\Repositories\StockTransactionRepository;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * An entry may record its supplier's invoice number: optional, and only
 * alongside a supplier.
 */
class TransactionInvoiceNumberTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Item $item;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        foreach (['Inventory.Transactions.Create Transaction', 'Inventory.Transactions.View Transaction'] as $permission) {
            Permission::findOrCreate($permission);
            $user->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user);

        $unit = Unit::create(['name' => 'Piece', 'abbreviation' => 'pc']);
        $this->store = Store::create(['name' => 'Main Store', 'code' => 'MST', 'is_active' => true]);
        $this->supplier = Supplier::create(['name' => 'Lab Supplies Co', 'code' => 'LSC', 'is_active' => true]);
        $this->item = Item::create([
            'item_code' => 'I-INV-001',
            'name' => 'Tubes',
            'department' => 'LAB',
            'material_type' => 'CSM',
            'storage_condition' => 'ROOM_TEMP',
            'default_unit_id' => $unit->id,
            'is_active' => true,
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function entry(array $overrides = []): StockTransaction
    {
        $this->post(route('inventory.transactions.store'), array_merge([
            'transaction_type' => 'ENTRY',
            'transaction_date' => '2026-12-06',
            'store_id' => $this->store->id,
            'lines' => [[
                'item_id' => $this->item->id,
                'unit_id' => $this->item->default_unit_id,
                'quantity' => 5,
            ]],
        ], $overrides))->assertSessionHasNoErrors();

        return StockTransaction::latest('id')->firstOrFail();
    }

    public function test_an_entry_records_the_supplier_invoice_number(): void
    {
        $tx = $this->entry(['supplier_id' => $this->supplier->id, 'invoice_number' => 'INV-2026-0042']);

        $this->assertSame('INV-2026-0042', $tx->invoice_number);
    }

    public function test_the_invoice_number_is_optional(): void
    {
        $tx = $this->entry(['supplier_id' => $this->supplier->id]);

        $this->assertNull($tx->invoice_number);
    }

    public function test_without_a_supplier_the_invoice_number_is_dropped(): void
    {
        $tx = $this->entry(['invoice_number' => 'INV-ORPHAN']);

        $this->assertNull($tx->invoice_number);
    }

    public function test_transactions_can_be_found_by_invoice_number(): void
    {
        $tx = $this->entry(['supplier_id' => $this->supplier->id, 'invoice_number' => 'INV-2026-0042']);
        $this->entry();

        $found = app(StockTransactionRepository::class)->listTransactions(['filters' => ['search' => '0042']]);

        $this->assertSame([$tx->id], collect($found->items())->pluck('id')->all());
    }
}
