<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Domains\Inventory\Enums\LotStatus;
use App\Domains\Inventory\Enums\TransactionType;
use App\Domains\Inventory\Models\Item;
use App\Domains\Inventory\Models\ItemUnitConversion;
use App\Domains\Inventory\Models\StockLot;
use App\Domains\Inventory\Models\StockReconciliation;
use App\Domains\Inventory\Models\StockTransaction;
use App\Domains\Inventory\Models\Store;
use App\Domains\Inventory\Models\Unit;
use App\Domains\Inventory\Services\StockTransactionService;
use App\Domains\User\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A user with the higher "Edit Approved Transaction" permission can correct a
 * transaction after its stock was booked; the stock then follows the change.
 */
class ApprovedTransactionEditTest extends TestCase
{
    use RefreshDatabase;

    private const EDIT_APPROVED = 'Inventory.Transactions.Edit Approved Transaction';

    private User $manager;

    private Store $store;

    private Store $otherStore;

    private Item $item;

    private Unit $piece;

    private Unit $box;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Permission::findOrCreate('Inventory.ReorderAlerts.View Reorder Alerts');

        $this->manager = $this->userWithPermissions([
            'Inventory.Transactions.List Transactions',
            'Inventory.Transactions.View Transaction',
            'Inventory.Transactions.Create Transaction',
            'Inventory.Transactions.Approve Transaction',
            'Inventory.Stock.View Stock',
            self::EDIT_APPROVED,
        ]);
        $this->actingAs($this->manager);

        $this->piece = Unit::create(['name' => 'Piece', 'abbreviation' => 'pc']);
        $this->box = Unit::create(['name' => 'Box', 'abbreviation' => 'box']);
        $this->store = Store::create(['name' => 'Main Store', 'code' => 'MST', 'is_active' => true]);
        $this->otherStore = Store::create(['name' => 'Annex', 'code' => 'ANX', 'is_active' => true]);
        $this->item = Item::create([
            'item_code' => 'I-EDIT-001',
            'name' => 'Pipette Tips',
            'department' => 'LAB',
            'material_type' => 'CSM',
            'storage_condition' => 'ROOM_TEMP',
            'default_unit_id' => $this->piece->id,
            'is_active' => true,
        ]);
        ItemUnitConversion::create(['item_id' => $this->item->id, 'unit_id' => $this->box->id, 'conversion_to_base' => 100]);
    }

    /** @param array<int, string> $permissions */
    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission);
            $user->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * Create, submit and approve a transaction through the real service, so
     * its lots are booked exactly as in production.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function approved(TransactionType $type, array $lines): StockTransaction
    {
        $service = app(StockTransactionService::class);
        $tx = $service->createTransaction([
            'transaction_type' => $type->value,
            'transaction_date' => '2026-12-01',
            'store_id' => $this->store->id,
            'lines' => $lines,
        ]);
        $service->submitForApproval($tx);

        return $service->approve($tx->fresh());
    }

    /** Two boxes of 100 at 6 a box. */
    private function entry(): StockTransaction
    {
        return $this->approved(TransactionType::ENTRY, [[
            'item_id' => $this->item->id,
            'unit_id' => $this->box->id,
            'quantity' => 2,
            'unit_price' => 6,
            'lot_number' => 'LOT-TIPS',
        ]]);
    }

    /** @param array<string, mixed> $line */
    private function update(StockTransaction $tx, array $line, array $overrides = []): TestResponse
    {
        $tx->load('lines');

        return $this->put(route('inventory.transactions.update', $tx->id), array_merge([
            'transaction_date' => '2026-12-01',
            'store_id' => $this->store->id,
            'edit_reason' => 'Supplier invoice corrected',
            'lines' => [array_merge([
                'id' => $tx->lines->first()->id,
                'item_id' => $this->item->id,
                'unit_id' => $this->box->id,
                'quantity' => 2,
                'unit_price' => 6,
                'lot_number' => 'LOT-TIPS',
            ], $line)],
        ], $overrides));
    }

    private function homeLot(): StockLot
    {
        return StockLot::where('item_id', $this->item->id)->where('lot_number', 'LOT-TIPS')->sole();
    }

    public function test_approval_books_the_cost_of_one_base_unit(): void
    {
        $tx = $this->entry();

        $lot = $this->homeLot();
        $this->assertEqualsWithDelta(0.06, (float) $lot->unit_price_base, 0.000001);
        $this->assertEqualsWithDelta(200, (float) $lot->quantity_base_units, 0.000001);
        $this->assertSame($tx->lines->first()->id, $lot->source_line_id);
    }

    public function test_without_the_permission_an_approved_transaction_cannot_be_edited(): void
    {
        $tx = $this->entry();
        $approver = $this->userWithPermissions([
            'Inventory.Transactions.Create Transaction',
            'Inventory.Transactions.Approve Transaction',
        ]);

        $this->actingAs($approver)->get(route('inventory.transactions.edit', $tx->id))->assertForbidden();
        $this->actingAs($approver)->put(route('inventory.transactions.update', $tx->id), [])->assertForbidden();
    }

    public function test_the_edit_page_opens_for_an_approved_transaction(): void
    {
        $tx = $this->entry();

        $this->get(route('inventory.transactions.edit', $tx->id))->assertOk();
    }

    public function test_a_reason_is_required(): void
    {
        $tx = $this->entry();

        $this->update($tx, ['quantity' => 3], ['edit_reason' => ''])->assertSessionHasErrors('edit_reason');
        $this->assertEqualsWithDelta(200, (float) $this->homeLot()->quantity_base_units, 0.000001);
    }

    public function test_correcting_an_entry_moves_its_lot_and_cost_and_is_audited(): void
    {
        $tx = $this->entry();
        $lineId = $tx->lines->first()->id;

        $this->update($tx, ['quantity' => 3, 'unit_price' => 9, 'lot_number' => 'LOT-TIPS'])
            ->assertRedirect(route('inventory.transactions.show', $tx->id))
            ->assertSessionHas('success', true);

        $lot = $this->homeLot();
        $this->assertEqualsWithDelta(300, (float) $lot->quantity_base_units, 0.000001);
        $this->assertEqualsWithDelta(0.09, (float) $lot->unit_price_base, 0.000001);
        $this->assertSame($lineId, $lot->source_line_id);

        $tx->refresh();
        $this->assertSame($lineId, $tx->lines()->sole()->id);
        $this->assertEqualsWithDelta(27, (float) $tx->total_value, 0.0001);
        $this->assertTrue($tx->histories()->where('event', 'EDITED_AFTER_APPROVAL')
            ->where('notes', 'Supplier invoice corrected')->exists());
    }

    public function test_an_entry_cannot_be_cut_below_what_was_already_used(): void
    {
        $tx = $this->entry();
        $this->approved(TransactionType::EXPORT, [[
            'item_id' => $this->item->id,
            'unit_id' => $this->piece->id,
            'quantity' => 150,
        ]]);

        $this->update($tx, ['quantity' => 1])
            ->assertSessionHas('success', false);

        $this->assertEqualsWithDelta(50, (float) $this->homeLot()->quantity_base_units, 0.000001);
        $this->assertEqualsWithDelta(2, (float) $tx->lines()->sole()->quantity, 0.000001);
    }

    public function test_correcting_an_export_resyncs_the_stock(): void
    {
        $this->entry();
        $export = $this->approved(TransactionType::EXPORT, [[
            'item_id' => $this->item->id,
            'unit_id' => $this->piece->id,
            'quantity' => 150,
        ]]);
        $this->assertEqualsWithDelta(50, (float) $this->homeLot()->quantity_base_units, 0.000001);

        $this->update($export, ['unit_id' => $this->piece->id, 'quantity' => 40, 'unit_price' => null])
            ->assertSessionHas('success', true);

        $this->assertEqualsWithDelta(160, (float) $this->homeLot()->quantity_base_units, 0.000001);
        $this->assertSame(LotStatus::ACTIVE, $this->homeLot()->status);
    }

    public function test_a_price_fix_leaves_stock_levels_alone_even_when_they_had_drifted(): void
    {
        $tx = $this->entry();
        // The shelf already disagrees with the ledger (200) before the edit.
        $this->homeLot()->update(['quantity_base_units' => 150]);

        $this->update($tx, ['unit_price' => 9])->assertSessionHas('success', true);

        $lot = $this->homeLot();
        $this->assertEqualsWithDelta(150, (float) $lot->quantity_base_units, 0.000001);
        $this->assertEqualsWithDelta(0.09, (float) $lot->unit_price_base, 0.000001);
        $this->assertSame(0, StockReconciliation::count());
    }

    public function test_a_quantity_fix_moves_stock_only_by_its_own_difference(): void
    {
        $this->entry();
        $export = $this->approved(TransactionType::EXPORT, [[
            'item_id' => $this->item->id,
            'unit_id' => $this->piece->id,
            'quantity' => 50,
        ]]);
        // Ledger says 150 on the shelf; someone's count left 140.
        $this->homeLot()->update(['quantity_base_units' => 140]);

        $this->update($export, ['unit_id' => $this->piece->id, 'quantity' => 40, 'unit_price' => null])
            ->assertSessionHas('success', true);

        // 10 fewer went out, so 10 come back; the older drift of 10 stays.
        $this->assertEqualsWithDelta(150, (float) $this->homeLot()->quantity_base_units, 0.000001);
        $this->assertSame(1, StockReconciliation::count());
    }

    public function test_items_the_edit_does_not_change_are_left_alone(): void
    {
        $other = Item::create([
            'item_code' => 'I-EDIT-002',
            'name' => 'Gloves',
            'department' => 'LAB',
            'material_type' => 'PPE',
            'storage_condition' => 'ROOM_TEMP',
            'default_unit_id' => $this->piece->id,
            'is_active' => true,
        ]);
        $tx = $this->approved(TransactionType::ENTRY, [
            ['item_id' => $this->item->id, 'unit_id' => $this->piece->id, 'quantity' => 10, 'lot_number' => 'LOT-TIPS'],
            ['item_id' => $other->id, 'unit_id' => $this->piece->id, 'quantity' => 10, 'lot_number' => 'LOT-GLOVES'],
        ]);
        $gloves = StockLot::where('item_id', $other->id)->sole();
        $gloves->update(['quantity_base_units' => 7]); // drifted

        $tx->load('lines');
        [$tips, $glovesLine] = [$tx->lines[0], $tx->lines[1]];

        $this->put(route('inventory.transactions.update', $tx->id), [
            'transaction_date' => '2026-12-01',
            'store_id' => $this->store->id,
            'edit_reason' => 'Miscounted tips',
            'lines' => [
                ['id' => $tips->id, 'item_id' => $this->item->id, 'unit_id' => $this->piece->id, 'quantity' => 12, 'lot_number' => 'LOT-TIPS'],
                ['id' => $glovesLine->id, 'item_id' => $other->id, 'unit_id' => $this->piece->id, 'quantity' => 10, 'lot_number' => 'LOT-GLOVES'],
            ],
        ])->assertSessionHas('success', true);

        $this->assertEqualsWithDelta(12, (float) $this->homeLot()->quantity_base_units, 0.000001);
        $this->assertEqualsWithDelta(7, (float) $gloves->fresh()->quantity_base_units, 0.000001);
    }

    public function test_the_store_of_an_approved_transaction_cannot_change(): void
    {
        $tx = $this->entry();

        $this->update($tx, [], ['store_id' => $this->otherStore->id])
            ->assertSessionHas('success', false);

        $this->assertSame($this->store->id, $this->homeLot()->store_id);
    }

    public function test_current_stock_shows_what_the_stock_is_worth(): void
    {
        $this->entry();
        // Booked in without a price: counted as 0 and flagged.
        $this->approved(TransactionType::ENTRY, [[
            'item_id' => $this->item->id,
            'unit_id' => $this->piece->id,
            'quantity' => 10,
            'lot_number' => 'LOT-FREE',
        ]]);

        $this->get(route('inventory.stock.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stock.0.value', 12)
                ->where('stock.0.unpriced_lots', 1));

        $this->get(route('inventory.stock.card', $this->item->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stockCard.total_value', 12)
                ->where('stockCard.unpriced_lots', 1));
    }
}
