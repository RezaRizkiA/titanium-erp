<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockMovementType;
use App\Enums\StockTransferStatus;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class StockTransferWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function createScopedWarehouseUser(Warehouse $warehouse, string $name = 'Warehouse Staff'): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $user->assignRole(SystemRole::Warehouse->value);
        $user->warehouses()->sync([$warehouse->id]);

        return $user;
    }

    /**
     * @return array{whJkt: Warehouse, whSby: Warehouse, productA: Product, productB: Product}
     */
    private function seedWarehousesAndProducts(): array
    {
        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-TRF-01',
            'name' => 'Copper Power Cable',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);
        $productB = Product::factory()->create([
            'sku' => 'SKU-TRF-02',
            'name' => 'Circuit Breaker',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);

        return compact('whJkt', 'whSby', 'productA', 'productB');
    }

    public function test_two_step_in_transit_transfer_lifecycle_across_scoped_warehouses_with_weighted_average(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        ['whJkt' => $whJkt, 'whSby' => $whSby, 'productA' => $productA] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $surabayaStaff = $this->createScopedWarehouseUser($whSby, 'Sari Surabaya');

        $ledger = app(StockLedgerService::class);
        // WH-JKT-01 starts with 100 @ 100.00
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $productA->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 100,
            unitCost: '100.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-INIT-JKT',
            actorId: $jakartaStaff->id,
        ));
        // WH-SBY-01 starts with 10 @ 200.00
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whSby->id,
            productId: $productA->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '200.00',
            referenceType: 'stock_opname',
            referenceId: 2,
            referenceNumber: 'OPN-INIT-SBY',
            actorId: $surabayaStaff->id,
        ));

        // Jakarta staff creates Draft WH-JKT-01 -> WH-SBY-01 (destination outside own scope allowed)
        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.10.1.15', 'HTTP_USER_AGENT' => 'TitaniumBrowser/1.0'])
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'notes' => 'Initial replenishment',
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 150, 'notes' => 'Too much initially'],
                ],
            ])
            ->assertRedirect();

        $transfer = StockTransfer::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^TRF-\d{8}-0001$/', $transfer->transfer_number);
        $this->assertSame(StockTransferStatus::Draft, $transfer->status);
        $this->assertSame($jakartaStaff->id, $transfer->created_by);
        $this->assertNull($transfer->items()->first()->unit_cost);

        // Surabaya staff does NOT see Draft in index and gets 403 on show
        $this->actingAs($surabayaStaff)
            ->get('/inventory/transfers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/transfers/Index')
                ->has('transfers.data', 0)
            );

        $this->actingAs($surabayaStaff)
            ->get("/inventory/transfers/{$transfer->id}")
            ->assertForbidden();

        // Insufficient stock rejected 422 while qty is 150 (only 100 on hand in WH-JKT-01)
        $this->actingAs($jakartaStaff)
            ->postJson("/inventory/transfers/{$transfer->id}/ship")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock']);

        $this->assertSame(StockTransferStatus::Draft, $transfer->fresh()->status);

        // Jakarta staff edits Draft down to qty 30
        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.10.1.16', 'HTTP_USER_AGENT' => 'TitaniumBrowser/1.1'])
            ->put("/inventory/transfers/{$transfer->id}", [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'notes' => 'Adjusted replenishment',
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 30, 'notes' => 'Standard pallet'],
                ],
            ])
            ->assertRedirect("/inventory/transfers/{$transfer->id}");

        $this->assertSame(30, $transfer->fresh()->items()->first()->quantity);

        // Jakarta staff ships -> status='shipped', item.unit_cost locked at 100.00, transfer_out logged, WH-JKT-01 deducted to 70
        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.10.1.17', 'HTTP_USER_AGENT' => 'TitaniumBrowser/1.2'])
            ->post("/inventory/transfers/{$transfer->id}/ship")
            ->assertRedirect("/inventory/transfers/{$transfer->id}");

        $transfer->refresh();
        $this->assertSame(StockTransferStatus::Shipped, $transfer->status);
        $this->assertSame($jakartaStaff->id, $transfer->shipped_by);
        $this->assertNotNull($transfer->shipped_at);
        $this->assertSame('100.00', (string) $transfer->items()->first()->unit_cost);

        $jktStock = InventoryStock::query()
            ->where('warehouse_id', $whJkt->id)
            ->where('product_id', $productA->id)
            ->firstOrFail();
        $this->assertSame(70, $jktStock->qty_on_hand);
        $this->assertSame('100.00', (string) $jktStock->average_cost);

        $transferOut = StockMovement::query()
            ->where('reference_type', 'stock_transfer')
            ->where('reference_id', $transfer->id)
            ->where('movement_type', StockMovementType::TransferOut->value)
            ->firstOrFail();
        $this->assertSame(-30, $transferOut->quantity_delta);
        $this->assertSame('100.00', (string) $transferOut->unit_cost);
        $this->assertSame($transfer->transfer_number, $transferOut->reference_number);

        // Shipped transfer cannot be edited or draft-cancelled
        $this->actingAs($jakartaStaff)
            ->putJson("/inventory/transfers/{$transfer->id}", [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 10],
                ],
            ])
            ->assertUnprocessable();

        $this->actingAs($jakartaStaff)
            ->postJson("/inventory/transfers/{$transfer->id}/cancel")
            ->assertUnprocessable();

        // Jakarta staff attempting Receive gets 403
        $this->actingAs($jakartaStaff)
            ->post("/inventory/transfers/{$transfer->id}/receive")
            ->assertForbidden();

        // Surabaya staff now sees shipped transfer in index and show
        $this->actingAs($surabayaStaff)
            ->get('/inventory/transfers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/transfers/Index')
                ->has('transfers.data', 1)
                ->where('transfers.data.0.id', $transfer->id)
                ->where('transfers.data.0.status', StockTransferStatus::Shipped->value)
            );

        $this->actingAs($surabayaStaff)
            ->get("/inventory/transfers/{$transfer->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/transfers/Show')
                ->where('transfer.id', $transfer->id)
                ->where('transfer.items.0.unit_cost', '100.00')
                ->where('transfer.items.0.line_value', '3000.00')
                ->where('transfer.total_value', '3000.00')
            );

        // Surabaya staff receives -> weighted average: (10*200 + 30*100) / (10+30) = 5000 / 40 = 125.00
        $this->actingAs($surabayaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.1.99', 'HTTP_USER_AGENT' => 'TitaniumBrowser/2.0'])
            ->post("/inventory/transfers/{$transfer->id}/receive")
            ->assertRedirect("/inventory/transfers/{$transfer->id}");

        $transfer->refresh();
        $this->assertSame(StockTransferStatus::Received, $transfer->status);
        $this->assertSame($surabayaStaff->id, $transfer->received_by);
        $this->assertNotNull($transfer->received_at);

        $sbyStock = InventoryStock::query()
            ->where('warehouse_id', $whSby->id)
            ->where('product_id', $productA->id)
            ->firstOrFail();
        $this->assertSame(40, $sbyStock->qty_on_hand);
        $this->assertSame('125.00', (string) $sbyStock->average_cost);

        $transferIn = StockMovement::query()
            ->where('reference_type', 'stock_transfer')
            ->where('reference_id', $transfer->id)
            ->where('movement_type', StockMovementType::TransferIn->value)
            ->firstOrFail();
        $this->assertSame(30, $transferIn->quantity_delta);
        $this->assertSame('100.00', (string) $transferIn->unit_cost);
        $this->assertSame('125.00', (string) $transferIn->average_cost_after);

        // Verify forensic StockTransfer audit logs for created, updated, shipped, received (NO duplicate LogsActivity)
        $logs = Activity::query()
            ->where('log_name', 'StockTransfer')
            ->where('subject_id', $transfer->id)
            ->orderBy('id')
            ->get();

        $this->assertSame(['created', 'updated', 'shipped', 'received'], $logs->pluck('event')->all());
        $this->assertSame('10.10.1.15', $logs[0]->properties->get('ip_address'));
        $this->assertSame('TitaniumBrowser/1.0', $logs[0]->properties->get('user_agent'));
        $this->assertSame('10.10.1.16', $logs[1]->properties->get('ip_address'));
        $this->assertSame('10.10.1.17', $logs[2]->properties->get('ip_address'));
        $this->assertSame('10.20.1.99', $logs[3]->properties->get('ip_address'));
        $this->assertSame('TitaniumBrowser/2.0', $logs[3]->properties->get('user_agent'));
    }

    public function test_cancel_draft_vs_manager_only_cancel_in_transit_with_weighted_average_recalculation(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        ['whJkt' => $whJkt, 'whSby' => $whSby, 'productA' => $productA] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $manager = User::factory()->create(['name' => 'Maya Manager', 'is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $ledger = app(StockLedgerService::class);
        // WH-JKT-01 starts with 20 @ 100.00
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $productA->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 20,
            unitCost: '100.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-JKT-BASE',
            actorId: $manager->id,
        ));

        // 1. Draft cancel by Jakarta staff -> status='cancelled', 0 stock_movements
        $this->actingAs($jakartaStaff)
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                ],
            ])
            ->assertRedirect();

        $draftTransfer = StockTransfer::query()->firstOrFail();

        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.10.2.1', 'HTTP_USER_AGENT' => 'TitaniumBrowser/1.0'])
            ->post("/inventory/transfers/{$draftTransfer->id}/cancel", [
                'cancellation_reason' => 'No longer required',
            ])
            ->assertRedirect("/inventory/transfers/{$draftTransfer->id}");

        $draftTransfer->refresh();
        $this->assertSame(StockTransferStatus::Cancelled, $draftTransfer->status);
        $this->assertSame($jakartaStaff->id, $draftTransfer->cancelled_by);
        $this->assertSame('No longer required', $draftTransfer->cancellation_reason);
        $this->assertSame(0, StockMovement::query()->where('reference_type', 'stock_transfer')->count());

        // 2. Shipped transfer: create and ship 10 units @ 100.00 -> WH-JKT-01 becomes 10 @ 100.00
        $this->actingAs($jakartaStaff)
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 10],
                ],
            ])
            ->assertRedirect();

        $shippedTransfer = StockTransfer::query()->orderByDesc('id')->firstOrFail();
        $this->assertMatchesRegularExpression('/^TRF-\d{8}-0002$/', $shippedTransfer->transfer_number);

        $this->actingAs($jakartaStaff)
            ->post("/inventory/transfers/{$shippedTransfer->id}/ship")
            ->assertRedirect("/inventory/transfers/{$shippedTransfer->id}");

        // Warehouse staff attempting cancel-in-transit gets 403
        $this->actingAs($jakartaStaff)
            ->post("/inventory/transfers/{$shippedTransfer->id}/cancel-in-transit", [
                'cancellation_reason' => 'Truck broke down',
            ])
            ->assertForbidden();

        // Manager POST /cancel-in-transit without or whitespace-only cancellation_reason -> 422
        $this->actingAs($manager)
            ->postJson("/inventory/transfers/{$shippedTransfer->id}/cancel-in-transit", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cancellation_reason']);

        $this->actingAs($manager)
            ->postJson("/inventory/transfers/{$shippedTransfer->id}/cancel-in-transit", [
                'cancellation_reason' => '   ',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cancellation_reason']);

        // Interim stock changes WH-JKT-01 average_cost:
        // Currently 10 @ 100.00. Add 10 @ 200.00 -> becomes 20 @ 150.00
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $productA->id,
            movementType: StockMovementType::GoodsReceiptIn,
            quantityDelta: 10,
            unitCost: '200.00',
            referenceType: 'goods_receipt',
            referenceId: 99,
            referenceNumber: 'GR-JKT-INTERIM',
            actorId: $manager->id,
        ));

        // Manager cancels in-transit with reason -> returns 10 @ locked 100.00
        // Weighted avg: (20*150 + 10*100) / (20+10) = 4000 / 30 = 133.33
        $this->actingAs($manager)
            ->withServerVariables(['REMOTE_ADDR' => '10.30.1.77', 'HTTP_USER_AGENT' => 'ManagerApp/3.0'])
            ->post("/inventory/transfers/{$shippedTransfer->id}/cancel-in-transit", [
                'cancellation_reason' => 'Truck damaged on toll road',
            ])
            ->assertRedirect("/inventory/transfers/{$shippedTransfer->id}");

        $shippedTransfer->refresh();
        $this->assertSame(StockTransferStatus::Cancelled, $shippedTransfer->status);
        $this->assertSame($manager->id, $shippedTransfer->cancelled_by);
        $this->assertNotNull($shippedTransfer->cancelled_at);
        $this->assertSame('Truck damaged on toll road', $shippedTransfer->cancellation_reason);

        $jktStock = InventoryStock::query()
            ->where('warehouse_id', $whJkt->id)
            ->where('product_id', $productA->id)
            ->firstOrFail();
        $this->assertSame(30, $jktStock->qty_on_hand);
        $this->assertSame('133.33', (string) $jktStock->average_cost);

        $cancelIn = StockMovement::query()
            ->where('reference_type', 'stock_transfer')
            ->where('reference_id', $shippedTransfer->id)
            ->where('movement_type', StockMovementType::TransferCancelIn->value)
            ->firstOrFail();
        $this->assertSame(10, $cancelIn->quantity_delta);
        $this->assertSame('100.00', (string) $cancelIn->unit_cost);
        $this->assertSame('133.33', (string) $cancelIn->average_cost_after);

        $cancelLog = Activity::query()
            ->where('log_name', 'StockTransfer')
            ->where('subject_id', $shippedTransfer->id)
            ->where('event', 'cancelled_in_transit')
            ->firstOrFail();
        $this->assertSame('Truck damaged on toll road', $cancelLog->properties->get('cancellation_reason'));
        $this->assertSame('10.30.1.77', $cancelLog->properties->get('ip_address'));
        $this->assertSame('ManagerApp/3.0', $cancelLog->properties->get('user_agent'));
    }

    public function test_deactivated_warehouse_or_product_blocks_shipping_draft_but_allows_receiving_or_cancelling_in_transit(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        ['whJkt' => $whJkt, 'whSby' => $whSby, 'productA' => $productA, 'productB' => $productB] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $surabayaStaff = $this->createScopedWarehouseUser($whSby, 'Sari Surabaya');
        $manager = User::factory()->create(['name' => 'Maya Manager', 'is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $ledger = app(StockLedgerService::class);
        foreach ([$productA, $productB] as $product) {
            $ledger->record(new StockLedgerEntryData(
                warehouseId: $whJkt->id,
                productId: $product->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 50,
                unitCost: '100.00',
                referenceType: 'stock_opname',
                referenceId: 1,
                referenceNumber: 'OPN-INIT',
                actorId: $manager->id,
            ));
        }

        // Draft transfer A (for deactivation before ship checks)
        $this->actingAs($jakartaStaff)
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                ],
            ])
            ->assertRedirect();
        $draft = StockTransfer::query()->firstOrFail();

        // Deactivate destination warehouse while draft -> edit still shows it with is_active=false, ship blocked 422
        $whSby->update(['is_active' => false]);
        $this->actingAs($jakartaStaff)
            ->get("/inventory/transfers/{$draft->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/transfers/Edit')
                ->where('destinationWarehouses', fn ($warehouses) => collect($warehouses)->contains(
                    fn ($warehouse) => $warehouse['id'] === $whSby->id && $warehouse['is_active'] === false,
                ))
            );
        $this->actingAs($jakartaStaff)
            ->postJson("/inventory/transfers/{$draft->id}/ship")
            ->assertUnprocessable();
        $whSby->update(['is_active' => true]);

        // Deactivate product while draft -> edit still shows it with is_active=false, ship blocked 422
        $productA->update(['is_active' => false]);
        $this->actingAs($jakartaStaff)
            ->get("/inventory/transfers/{$draft->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/transfers/Edit')
                ->where('products', fn ($products) => collect($products)->contains(
                    fn ($product) => $product['id'] === $productA->id && $product['is_active'] === false,
                ))
            );
        $this->actingAs($jakartaStaff)
            ->postJson("/inventory/transfers/{$draft->id}/ship")
            ->assertUnprocessable();
        $productA->update(['is_active' => true]);

        // Create and ship two transfers while everything is active
        $this->actingAs($jakartaStaff)
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 10],
                ],
            ])
            ->assertRedirect();
        $shippedForReceive = StockTransfer::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($jakartaStaff)->post("/inventory/transfers/{$shippedForReceive->id}/ship")->assertRedirect();

        $this->actingAs($jakartaStaff)
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productB->id, 'quantity' => 10],
                ],
            ])
            ->assertRedirect();
        $shippedForCancel = StockTransfer::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($jakartaStaff)->post("/inventory/transfers/{$shippedForCancel->id}/ship")->assertRedirect();

        // NOW deactivate destination warehouse AND both products after shipping
        $whSby->update(['is_active' => false]);
        $productA->update(['is_active' => false]);
        $productB->update(['is_active' => false]);

        // Receiving already-shipped transfer MUST still succeed (302)
        $this->actingAs($surabayaStaff)
            ->post("/inventory/transfers/{$shippedForReceive->id}/receive")
            ->assertRedirect("/inventory/transfers/{$shippedForReceive->id}");
        $this->assertSame(StockTransferStatus::Received, $shippedForReceive->fresh()->status);

        // Manager cancelling already-shipped transfer MUST still succeed (302)
        $this->actingAs($manager)
            ->post("/inventory/transfers/{$shippedForCancel->id}/cancel-in-transit", [
                'cancellation_reason' => 'Destination closed permanently',
            ])
            ->assertRedirect("/inventory/transfers/{$shippedForCancel->id}");
        $this->assertSame(StockTransferStatus::Cancelled, $shippedForCancel->fresh()->status);
    }

    public function test_rbac_validation_guards_and_no_delete_route_on_stock_transfers(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        ['whJkt' => $whJkt, 'whSby' => $whSby, 'productA' => $productA] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $surabayaStaff = $this->createScopedWarehouseUser($whSby, 'Sari Surabaya');

        // Same source & destination -> 422
        $this->actingAs($jakartaStaff)
            ->postJson('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whJkt->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['destination_warehouse_id']);

        // Mixed-type string/int same source & destination -> 422 (never PG CHECK 500)
        $this->actingAs($jakartaStaff)
            ->postJson('/inventory/transfers', [
                'source_warehouse_id' => (string) $whJkt->id,
                'destination_warehouse_id' => $whJkt->id,
                'items' => [
                    ['product_id' => (string) $productA->id, 'quantity' => '5'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['destination_warehouse_id']);

        // Duplicate product_id lines -> 422
        $this->actingAs($jakartaStaff)
            ->postJson('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                    ['product_id' => $productA->id, 'quantity' => 3],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id', 'items.1.product_id']);

        // Quantity <= 0 -> 422
        $this->actingAs($jakartaStaff)
            ->postJson('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 0],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.quantity']);

        // Out-of-scope source warehouse on store -> 403
        $this->actingAs($surabayaStaff)
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                ],
            ])
            ->assertForbidden();

        // Inactive out-of-scope warehouse on store -> 403 for scoped user, 422 for global-access manager
        $inactiveWarehouse = Warehouse::factory()->create(['code' => 'WH-OLD-01', 'is_active' => false]);
        $this->actingAs($surabayaStaff)
            ->postJson('/inventory/transfers', [
                'source_warehouse_id' => $inactiveWarehouse->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                ],
            ])
            ->assertForbidden();

        $manager = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);
        $this->actingAs($manager)
            ->postJson('/inventory/transfers', [
                'source_warehouse_id' => $inactiveWarehouse->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source_warehouse_id']);

        // Create a valid draft transfer for RBAC matrix
        $this->actingAs($jakartaStaff)
            ->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 5],
                ],
            ])
            ->assertRedirect();
        $transfer = StockTransfer::query()->firstOrFail();

        // Out-of-scope source warehouse on update -> 403 (even with invalid payload)
        $this->actingAs($surabayaStaff)
            ->put("/inventory/transfers/{$transfer->id}", [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [
                    ['product_id' => $productA->id, 'quantity' => 2],
                ],
            ])
            ->assertForbidden();
        $this->actingAs($surabayaStaff)
            ->putJson("/inventory/transfers/{$transfer->id}", [
                'source_warehouse_id' => null,
                'destination_warehouse_id' => null,
                'items' => [],
            ])
            ->assertForbidden();

        // Out-of-scope warehouse filter on index -> 403
        $this->actingAs($surabayaStaff)
            ->get("/inventory/transfers?warehouse_id={$whJkt->id}")
            ->assertForbidden();

        // Purchasing & Finance: 200 on index/show, 403 on create/store/edit/update/ship/receive/cancel/cancel-in-transit
        foreach ([SystemRole::Purchasing->value, SystemRole::Finance->value] as $viewerRole) {
            $viewer = User::factory()->create(['is_active' => true]);
            $viewer->assignRole($viewerRole);

            $this->actingAs($viewer)->get('/inventory/transfers')->assertOk();
            $this->actingAs($viewer)->get("/inventory/transfers/{$transfer->id}")->assertOk();
            $this->actingAs($viewer)->get('/inventory/transfers/create')->assertForbidden();
            $this->actingAs($viewer)->post('/inventory/transfers', [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [['product_id' => $productA->id, 'quantity' => 1]],
            ])->assertForbidden();
            $this->actingAs($viewer)->get("/inventory/transfers/{$transfer->id}/edit")->assertForbidden();
            $this->actingAs($viewer)->put("/inventory/transfers/{$transfer->id}", [
                'source_warehouse_id' => $whJkt->id,
                'destination_warehouse_id' => $whSby->id,
                'items' => [['product_id' => $productA->id, 'quantity' => 1]],
            ])->assertForbidden();
            $this->actingAs($viewer)->post("/inventory/transfers/{$transfer->id}/ship")->assertForbidden();
            $this->actingAs($viewer)->post("/inventory/transfers/{$transfer->id}/receive")->assertForbidden();
            $this->actingAs($viewer)->post("/inventory/transfers/{$transfer->id}/cancel")->assertForbidden();
            $this->actingAs($viewer)->post("/inventory/transfers/{$transfer->id}/cancel-in-transit", [
                'cancellation_reason' => 'Not allowed',
            ])->assertForbidden();
        }

        // Sales: 403 on index/show
        $sales = User::factory()->create(['is_active' => true]);
        $sales->assignRole(SystemRole::Sales->value);
        $this->actingAs($sales)->get('/inventory/transfers')->assertForbidden();
        $this->actingAs($sales)->get("/inventory/transfers/{$transfer->id}")->assertForbidden();

        // No DELETE route
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);
        $deleteStatus = $this->actingAs($superAdmin)->json('DELETE', "/inventory/transfers/{$transfer->id}")->status();
        $this->assertContains($deleteStatus, [404, 405]);
        $this->assertDatabaseHas('stock_transfers', ['id' => $transfer->id]);
    }
}
