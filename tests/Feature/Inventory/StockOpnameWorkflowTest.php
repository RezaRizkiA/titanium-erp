<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockMovementType;
use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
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

class StockOpnameWorkflowTest extends TestCase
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

    private function createManagerUser(string $name = 'Maya Manager'): User
    {
        $manager = User::factory()->create([
            'name' => $name,
            'is_active' => true,
        ]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        return $manager;
    }

    /**
     * @return array{whJkt: Warehouse, whSby: Warehouse, productA: Product, productB: Product, productC: Product}
     */
    private function seedWarehousesAndProducts(): array
    {
        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-OPN-A',
            'name' => 'Steel Angle Bar',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '690000.00',
        ]);
        $productB = Product::factory()->create([
            'sku' => 'SKU-OPN-B',
            'name' => 'Galvanized Bolt Pack',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '150000.00',
        ]);
        $productC = Product::factory()->create([
            'sku' => 'SKU-OPN-C',
            'name' => 'Heavy Duty Hinge',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '25000.00',
        ]);

        return compact('whJkt', 'whSby', 'productA', 'productB', 'productC');
    }

    public function test_opening_stock_three_layer_eligibility_guard_and_approval_posting(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        [
            'whJkt' => $whJkt,
            'productA' => $productA,
            'productB' => $productB,
            'productC' => $productC,
        ] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $manager = $this->createManagerUser();

        // Opening Stock with counted_qty = 0 fails 422
        $this->actingAs($jakartaStaff)
            ->postJson('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productA->id, 'counted_qty' => 0, 'unit_cost' => '690000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.counted_qty']);

        // Valid Opening Stock on uninitialized (WH-JKT-01, SKU-OPN-A) with counted_qty=20, unit_cost='690000.00'
        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.10.10.1', 'HTTP_USER_AGENT' => 'TitaniumOpname/1.0'])
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'notes' => 'Initial warehouse count for SKU-A',
                'items' => [
                    ['product_id' => $productA->id, 'counted_qty' => 20, 'unit_cost' => '690000.00', 'notes' => 'Rack A1'],
                ],
            ])
            ->assertRedirect();

        $opnameA = StockOpname::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^OPN-\d{8}-0001$/', $opnameA->opname_number);
        $this->assertSame(StockOpnameType::OpeningStock, $opnameA->type);
        $this->assertSame(StockOpnameStatus::Draft, $opnameA->status);
        $this->assertSame(0, $opnameA->items()->first()->system_qty);
        $this->assertSame(20, $opnameA->items()->first()->counted_qty);
        $this->assertSame(20, $opnameA->items()->first()->difference_qty);
        $this->assertSame('690000.00', (string) $opnameA->items()->first()->unit_cost);

        // Submit -> pending_approval
        $this->actingAs($jakartaStaff)
            ->post("/inventory/stock-opnames/{$opnameA->id}/submit")
            ->assertRedirect("/inventory/stock-opnames/{$opnameA->id}");

        $this->assertSame(StockOpnameStatus::PendingApproval, $opnameA->fresh()->status);

        // Manager approves -> posts opening_stock (+20) and sets average_cost='690000.00'
        $this->actingAs($manager)
            ->post("/inventory/stock-opnames/{$opnameA->id}/approve")
            ->assertRedirect("/inventory/stock-opnames/{$opnameA->id}");

        $opnameA->refresh();
        $this->assertSame(StockOpnameStatus::Approved, $opnameA->status);
        $this->assertSame($manager->id, $opnameA->approved_by);
        $this->assertNotNull($opnameA->approved_at);

        $stockA = InventoryStock::query()
            ->where('warehouse_id', $whJkt->id)
            ->where('product_id', $productA->id)
            ->firstOrFail();
        $this->assertSame(20, $stockA->qty_on_hand);
        $this->assertSame('690000.00', (string) $stockA->average_cost);

        $movementA = StockMovement::query()
            ->where('reference_type', 'stock_opname')
            ->where('reference_id', $opnameA->id)
            ->firstOrFail();
        $this->assertSame(StockMovementType::OpeningStock, $movementA->movement_type);
        $this->assertSame(20, $movementA->quantity_delta);
        $this->assertSame('690000.00', (string) $movementA->unit_cost);
        $this->assertSame('690000.00', (string) $movementA->average_cost_after);

        // Layer 2: Creating Opening Stock for (WH-JKT-01, SKU-OPN-A) now that it has a stock_movements row fails 422
        $this->actingAs($jakartaStaff)
            ->postJson('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productA->id, 'counted_qty' => 5, 'unit_cost' => '700000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id']);

        // Also submitting a pre-existing Draft Opening Stock for SKU-OPN-A fails 422
        $staleDraftA = StockOpname::query()->create([
            'opname_number' => 'OPN-PREEXISTING-A',
            'warehouse_id' => $whJkt->id,
            'type' => StockOpnameType::OpeningStock,
            'status' => StockOpnameStatus::Draft,
            'counted_at' => '2026-12-27',
            'created_by' => $jakartaStaff->id,
        ]);
        $staleDraftA->items()->create([
            'product_id' => $productA->id,
            'system_qty' => 0,
            'counted_qty' => 5,
            'difference_qty' => 5,
            'unit_cost' => '700000.00',
        ]);
        $this->actingAs($jakartaStaff)
            ->postJson("/inventory/stock-opnames/{$staleDraftA->id}/submit")
            ->assertUnprocessable();

        // Layer 2 (pending conflict): First Opening Stock for SKU-OPN-B submitted -> pending_approval
        $this->actingAs($jakartaStaff)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productB->id, 'counted_qty' => 10, 'unit_cost' => '150000.00'],
                ],
            ])
            ->assertRedirect();
        $opnameB1 = StockOpname::query()->orderByDesc('id')->firstOrFail();

        // Create a second Draft for SKU-OPN-B while first is still Draft (allowed until one is submitted)
        $this->actingAs($jakartaStaff)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productB->id, 'counted_qty' => 12, 'unit_cost' => '155000.00'],
                ],
            ])
            ->assertRedirect();
        $opnameB2 = StockOpname::query()->orderByDesc('id')->firstOrFail();

        // Submit first -> pending_approval
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$opnameB1->id}/submit")->assertRedirect();

        // Creating a third Opening Stock for SKU-OPN-B while first is pending_approval fails 422
        $this->actingAs($jakartaStaff)
            ->postJson('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productB->id, 'counted_qty' => 8, 'unit_cost' => '150000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id']);

        // Submitting the second Draft for SKU-OPN-B while first is pending_approval fails 422
        $this->actingAs($jakartaStaff)
            ->postJson("/inventory/stock-opnames/{$opnameB2->id}/submit")
            ->assertUnprocessable();

        // Layer 3 (atomic approval guard): Movement lands on (WH-JKT-01, SKU-OPN-C) while Opening Stock is pending_approval
        $this->actingAs($jakartaStaff)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productC->id, 'counted_qty' => 15, 'unit_cost' => '25000.00'],
                ],
            ])
            ->assertRedirect();
        $opnameC = StockOpname::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$opnameC->id}/submit")->assertRedirect();

        app(StockLedgerService::class)->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $productC->id,
            movementType: StockMovementType::AdjustmentIn,
            quantityDelta: 3,
            unitCost: null,
            referenceType: 'stock_opname',
            referenceId: 9999,
            referenceNumber: 'OPN-RACE-C',
            actorId: $manager->id,
            fallbackUnitCost: '25000.00',
        ));

        // Manager POST /approve MUST fail 422 without mutating inventory_stocks or average_cost
        $this->actingAs($manager)
            ->postJson("/inventory/stock-opnames/{$opnameC->id}/approve")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $opnameC->refresh();
        $this->assertSame(StockOpnameStatus::PendingApproval, $opnameC->status);

        $stockC = InventoryStock::query()
            ->where('warehouse_id', $whJkt->id)
            ->where('product_id', $productC->id)
            ->firstOrFail();
        $this->assertSame(3, $stockC->qty_on_hand);
        $this->assertSame('25000.00', (string) $stockC->average_cost);
    }

    public function test_periodic_count_maker_checker_approval_rejection_and_zero_delta_skip(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        [
            'whJkt' => $whJkt,
            'productA' => $productA,
            'productB' => $productB,
            'productC' => $productC,
        ] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $manager = $this->createManagerUser();

        $ledger = app(StockLedgerService::class);
        $ledger->recordMany([
            new StockLedgerEntryData(
                warehouseId: $whJkt->id,
                productId: $productA->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 10,
                unitCost: '100.00',
                referenceType: 'stock_opname',
                referenceId: 1,
                referenceNumber: 'OPN-BASE-1',
                actorId: $manager->id,
            ),
            new StockLedgerEntryData(
                warehouseId: $whJkt->id,
                productId: $productB->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 10,
                unitCost: '200.00',
                referenceType: 'stock_opname',
                referenceId: 2,
                referenceNumber: 'OPN-BASE-2',
                actorId: $manager->id,
            ),
            new StockLedgerEntryData(
                warehouseId: $whJkt->id,
                productId: $productC->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 10,
                unitCost: '300.00',
                referenceType: 'stock_opname',
                referenceId: 3,
                referenceNumber: 'OPN-BASE-3',
                actorId: $manager->id,
            ),
        ]);

        // 1. Draft created -> updated -> cancelled (verify forensic audit events)
        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.0.1', 'HTTP_USER_AGENT' => 'OpnameUA/1.0'])
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::PeriodicCount->value,
                'counted_at' => '2026-12-27',
                'notes' => 'Draft to cancel',
                'items' => [
                    ['product_id' => $productA->id, 'system_qty' => 999, 'counted_qty' => 8],
                ],
            ])
            ->assertRedirect();

        $cancelledOpname = StockOpname::query()->firstOrFail();
        // Client-spoofed system_qty ignored in favor of DB qty_on_hand (10)
        $this->assertSame(10, $cancelledOpname->items()->first()->system_qty);
        $this->assertSame(-2, $cancelledOpname->items()->first()->difference_qty);

        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.0.2', 'HTTP_USER_AGENT' => 'OpnameUA/1.1'])
            ->put("/inventory/stock-opnames/{$cancelledOpname->id}", [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::PeriodicCount->value,
                'counted_at' => '2026-12-27',
                'notes' => 'Edited draft before cancel',
                'items' => [
                    ['product_id' => $productA->id, 'system_qty' => 555, 'counted_qty' => 9],
                ],
            ])
            ->assertRedirect("/inventory/stock-opnames/{$cancelledOpname->id}");

        $this->assertSame(10, $cancelledOpname->fresh()->items()->first()->system_qty);
        $this->assertSame(-1, $cancelledOpname->fresh()->items()->first()->difference_qty);

        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.0.3', 'HTTP_USER_AGENT' => 'OpnameUA/1.2'])
            ->post("/inventory/stock-opnames/{$cancelledOpname->id}/cancel")
            ->assertRedirect("/inventory/stock-opnames/{$cancelledOpname->id}");

        $this->assertSame(StockOpnameStatus::Cancelled, $cancelledOpname->fresh()->status);
        $this->assertSame($jakartaStaff->id, $cancelledOpname->fresh()->cancelled_by);

        $cancelLogs = Activity::query()
            ->where('log_name', 'StockOpname')
            ->where('subject_id', $cancelledOpname->id)
            ->orderBy('id')
            ->get();
        $this->assertSame(['created', 'updated', 'cancelled'], $cancelLogs->pluck('event')->all());
        $this->assertSame('10.20.0.1', $cancelLogs[0]->properties->get('ip_address'));
        $this->assertSame('OpnameUA/1.0', $cancelLogs[0]->properties->get('user_agent'));
        $this->assertSame('10.20.0.2', $cancelLogs[1]->properties->get('ip_address'));
        $this->assertSame('10.20.0.3', $cancelLogs[2]->properties->get('ip_address'));

        // 2. Periodic count with 3 SKUs: deficit (-2), surplus (+3), zero-diff (0) -> submitted -> rejected
        $this->actingAs($jakartaStaff)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::PeriodicCount->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productA->id, 'system_qty' => 999, 'counted_qty' => 8],
                    ['product_id' => $productB->id, 'system_qty' => 888, 'counted_qty' => 13],
                    ['product_id' => $productC->id, 'system_qty' => 777, 'counted_qty' => 10],
                ],
            ])
            ->assertRedirect();

        $rejectedOpname = StockOpname::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($jakartaStaff)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.0.4', 'HTTP_USER_AGENT' => 'OpnameUA/1.3'])
            ->post("/inventory/stock-opnames/{$rejectedOpname->id}/submit")
            ->assertRedirect("/inventory/stock-opnames/{$rejectedOpname->id}");

        $this->assertSame(StockOpnameStatus::PendingApproval, $rejectedOpname->fresh()->status);

        // Warehouse staff cannot approve or reject -> 403
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$rejectedOpname->id}/approve")->assertForbidden();
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$rejectedOpname->id}/reject", [
            'rejection_reason' => 'Not authorized',
        ])->assertForbidden();

        // Manager reject without reason or whitespace -> 422
        $this->actingAs($manager)
            ->postJson("/inventory/stock-opnames/{$rejectedOpname->id}/reject", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rejection_reason']);

        $this->actingAs($manager)
            ->postJson("/inventory/stock-opnames/{$rejectedOpname->id}/reject", ['rejection_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rejection_reason']);

        // Manager rejects with reason -> terminal 'rejected', 0 movements
        $this->actingAs($manager)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.0.5', 'HTTP_USER_AGENT' => 'ManagerUA/1.0'])
            ->post("/inventory/stock-opnames/{$rejectedOpname->id}/reject", [
                'rejection_reason' => 'Recount bin B2 before adjusting',
            ])
            ->assertRedirect("/inventory/stock-opnames/{$rejectedOpname->id}");

        $rejectedOpname->refresh();
        $this->assertSame(StockOpnameStatus::Rejected, $rejectedOpname->status);
        $this->assertSame($manager->id, $rejectedOpname->rejected_by);
        $this->assertSame('Recount bin B2 before adjusting', $rejectedOpname->rejection_reason);
        $this->assertSame(0, StockMovement::query()->where('reference_id', $rejectedOpname->id)->count());

        $rejectLogs = Activity::query()
            ->where('log_name', 'StockOpname')
            ->where('subject_id', $rejectedOpname->id)
            ->orderBy('id')
            ->get();
        $this->assertSame(['created', 'submitted', 'rejected'], $rejectLogs->pluck('event')->all());
        $this->assertSame('Recount bin B2 before adjusting', $rejectLogs[2]->properties->get('rejection_reason'));
        $this->assertSame('10.20.0.5', $rejectLogs[2]->properties->get('ip_address'));
        $this->assertSame('ManagerUA/1.0', $rejectLogs[2]->properties->get('user_agent'));

        // 3. Fresh submitted periodic_count -> approved posts 2 movements (zero-diff skipped) & persists unit_cost
        $this->actingAs($jakartaStaff)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::PeriodicCount->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productA->id, 'counted_qty' => 8],  // -2 @ 100.00
                    ['product_id' => $productB->id, 'counted_qty' => 13], // +3 @ 200.00
                    ['product_id' => $productC->id, 'counted_qty' => 10], //  0 (skipped)
                ],
            ])
            ->assertRedirect();

        $approvedOpname = StockOpname::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$approvedOpname->id}/submit")->assertRedirect();

        $this->actingAs($manager)
            ->withServerVariables(['REMOTE_ADDR' => '10.20.0.6', 'HTTP_USER_AGENT' => 'ManagerUA/2.0'])
            ->post("/inventory/stock-opnames/{$approvedOpname->id}/approve")
            ->assertRedirect("/inventory/stock-opnames/{$approvedOpname->id}");

        $approvedOpname->refresh();
        $this->assertSame(StockOpnameStatus::Approved, $approvedOpname->status);

        $movements = StockMovement::query()
            ->where('reference_type', 'stock_opname')
            ->where('reference_id', $approvedOpname->id)
            ->orderBy('product_id')
            ->get();
        $this->assertCount(2, $movements);

        $this->assertSame($productA->id, $movements[0]->product_id);
        $this->assertSame(StockMovementType::AdjustmentOut, $movements[0]->movement_type);
        $this->assertSame(-2, $movements[0]->quantity_delta);
        $this->assertSame('100.00', (string) $movements[0]->unit_cost);

        $this->assertSame($productB->id, $movements[1]->product_id);
        $this->assertSame(StockMovementType::AdjustmentIn, $movements[1]->movement_type);
        $this->assertSame(3, $movements[1]->quantity_delta);
        $this->assertSame('200.00', (string) $movements[1]->unit_cost);

        // unit_cost persisted on items
        $itemsByProduct = $approvedOpname->items()->get()->keyBy('product_id');
        $this->assertSame('100.00', (string) $itemsByProduct[$productA->id]->unit_cost);
        $this->assertSame('200.00', (string) $itemsByProduct[$productB->id]->unit_cost);

        $approveLog = Activity::query()
            ->where('log_name', 'StockOpname')
            ->where('subject_id', $approvedOpname->id)
            ->where('event', 'approved')
            ->firstOrFail();
        $this->assertSame(2, $approveLog->properties->get('posted_movements_count'));
        $this->assertSame('10.20.0.6', $approveLog->properties->get('ip_address'));

        // 4. Manager can create, submit, and approve own opname (no self-approval block)
        $this->actingAs($manager)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::PeriodicCount->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productC->id, 'counted_qty' => 11], // +1
                ],
            ])
            ->assertRedirect();
        $managerOpname = StockOpname::query()->orderByDesc('id')->firstOrFail();
        $this->actingAs($manager)->post("/inventory/stock-opnames/{$managerOpname->id}/submit")->assertRedirect();
        $this->actingAs($manager)->post("/inventory/stock-opnames/{$managerOpname->id}/approve")->assertRedirect();
        $this->assertSame(StockOpnameStatus::Approved, $managerOpname->fresh()->status);
        $this->assertSame(11, InventoryStock::query()->where('warehouse_id', $whJkt->id)->where('product_id', $productC->id)->value('qty_on_hand'));
    }

    public function test_stale_count_guard_rejects_approval_when_live_stock_moved_after_submit(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        ['whJkt' => $whJkt, 'productA' => $productA] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $manager = $this->createManagerUser();

        $ledger = app(StockLedgerService::class);
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $productA->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 50,
            unitCost: '100.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-STALE-BASE',
            actorId: $manager->id,
        ));

        // Create & submit periodic_count with counted_qty=48, system_qty=50
        $this->actingAs($jakartaStaff)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whJkt->id,
                'type' => StockOpnameType::PeriodicCount->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productA->id, 'counted_qty' => 48],
                ],
            ])
            ->assertRedirect();

        $opname = StockOpname::query()->firstOrFail();
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$opname->id}/submit")->assertRedirect();

        // Intervening -5 movement changes qty_on_hand from 50 to 45
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $productA->id,
            movementType: StockMovementType::AdjustmentOut,
            quantityDelta: -5,
            unitCost: null,
            referenceType: 'stock_opname',
            referenceId: 888,
            referenceNumber: 'OPN-INTERVENING',
            actorId: $manager->id,
        ));

        // Manager POST /approve fails 422 mentioning the stale SKU
        $response = $this->actingAs($manager)
            ->postJson("/inventory/stock-opnames/{$opname->id}/approve")
            ->assertUnprocessable();

        $this->assertStringContainsString('SKU-OPN-A', $response->content());

        $this->assertSame(StockOpnameStatus::PendingApproval, $opname->fresh()->status);
        $this->assertSame(
            45,
            InventoryStock::query()
                ->where('warehouse_id', $whJkt->id)
                ->where('product_id', $productA->id)
                ->value('qty_on_hand'),
        );
    }

    public function test_warehouse_scoping_rbac_and_no_delete_route_on_stock_opnames(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        ['whJkt' => $whJkt, 'whSby' => $whSby, 'productA' => $productA] = $this->seedWarehousesAndProducts();

        $jakartaStaff = $this->createScopedWarehouseUser($whJkt, 'Budi Jakarta');
        $surabayaStaff = $this->createScopedWarehouseUser($whSby, 'Sari Surabaya');

        // Create an opname in WH-SBY-01
        $this->actingAs($surabayaStaff)
            ->post('/inventory/stock-opnames', [
                'warehouse_id' => $whSby->id,
                'type' => StockOpnameType::OpeningStock->value,
                'counted_at' => '2026-12-27',
                'items' => [
                    ['product_id' => $productA->id, 'counted_qty' => 10, 'unit_cost' => '690000.00'],
                ],
            ])
            ->assertRedirect();

        $sbyOpname = StockOpname::query()->firstOrFail();

        // WH-JKT-01-scoped staff gets 403 on WH-SBY-01 opname show/edit/update/submit/cancel and index filter
        $this->actingAs($jakartaStaff)
            ->get('/inventory/stock-opnames')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/stock-opnames/Index')
                ->has('opnames.data', 0)
            );
        $this->actingAs($jakartaStaff)->get("/inventory/stock-opnames?warehouse_id={$whSby->id}")->assertForbidden();
        $this->actingAs($jakartaStaff)->get("/inventory/stock-opnames/{$sbyOpname->id}")->assertForbidden();
        $this->actingAs($jakartaStaff)->get("/inventory/stock-opnames/{$sbyOpname->id}/edit")->assertForbidden();
        $this->actingAs($jakartaStaff)->put("/inventory/stock-opnames/{$sbyOpname->id}", [
            'warehouse_id' => $whSby->id,
            'type' => StockOpnameType::OpeningStock->value,
            'counted_at' => '2026-12-27',
            'items' => [
                ['product_id' => $productA->id, 'counted_qty' => 5, 'unit_cost' => '690000.00'],
            ],
        ])->assertForbidden();
        $this->actingAs($jakartaStaff)->putJson("/inventory/stock-opnames/{$sbyOpname->id}", [
            'warehouse_id' => null,
            'items' => [],
        ])->assertForbidden();

        // Inactive out-of-scope warehouse on store -> 403 for scoped user, 422 for global-access manager
        $inactiveWarehouse = Warehouse::factory()->create(['code' => 'WH-OLD-01', 'is_active' => false]);
        $this->actingAs($jakartaStaff)->postJson('/inventory/stock-opnames', [
            'warehouse_id' => $inactiveWarehouse->id,
            'type' => StockOpnameType::OpeningStock->value,
            'counted_at' => '2026-12-27',
            'items' => [
                ['product_id' => $productA->id, 'counted_qty' => 5, 'unit_cost' => '690000.00'],
            ],
        ])->assertForbidden();

        $globalManager = $this->createManagerUser('Global Opname Manager');
        $this->actingAs($globalManager)->postJson('/inventory/stock-opnames', [
            'warehouse_id' => $inactiveWarehouse->id,
            'type' => StockOpnameType::OpeningStock->value,
            'counted_at' => '2026-12-27',
            'items' => [
                ['product_id' => $productA->id, 'counted_qty' => 5, 'unit_cost' => '690000.00'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_id']);
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$sbyOpname->id}/submit")->assertForbidden();
        $this->actingAs($jakartaStaff)->post("/inventory/stock-opnames/{$sbyOpname->id}/cancel")->assertForbidden();

        // Finance gets 200 on index/show and 403 on create/store/edit/update/submit/cancel/approve/reject
        $finance = User::factory()->create(['is_active' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $this->actingAs($finance)
            ->get('/inventory/stock-opnames')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/stock-opnames/Index')
                ->has('opnames.data', 1)
            );
        $this->actingAs($finance)->get("/inventory/stock-opnames/{$sbyOpname->id}")->assertOk();
        $this->actingAs($finance)->get('/inventory/stock-opnames/create')->assertForbidden();
        $this->actingAs($finance)->post('/inventory/stock-opnames', [
            'warehouse_id' => $whSby->id,
            'type' => StockOpnameType::OpeningStock->value,
            'counted_at' => '2026-12-27',
            'items' => [['product_id' => $productA->id, 'counted_qty' => 1, 'unit_cost' => '100.00']],
        ])->assertForbidden();
        $this->actingAs($finance)->get("/inventory/stock-opnames/{$sbyOpname->id}/edit")->assertForbidden();
        $this->actingAs($finance)->put("/inventory/stock-opnames/{$sbyOpname->id}", [])->assertForbidden();
        $this->actingAs($finance)->post("/inventory/stock-opnames/{$sbyOpname->id}/submit")->assertForbidden();
        $this->actingAs($finance)->post("/inventory/stock-opnames/{$sbyOpname->id}/cancel")->assertForbidden();
        $this->actingAs($finance)->post("/inventory/stock-opnames/{$sbyOpname->id}/approve")->assertForbidden();
        $this->actingAs($finance)->post("/inventory/stock-opnames/{$sbyOpname->id}/reject", [
            'rejection_reason' => 'Not allowed',
        ])->assertForbidden();

        // Purchasing & Sales get 403 on index/show
        foreach ([SystemRole::Purchasing->value, SystemRole::Sales->value] as $deniedRole) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($deniedRole);

            $this->actingAs($user)->get('/inventory/stock-opnames')->assertForbidden();
            $this->actingAs($user)->get("/inventory/stock-opnames/{$sbyOpname->id}")->assertForbidden();
        }

        // DELETE /inventory/stock-opnames/{stockOpname} returns 404/405 even for Super Admin
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);
        $deleteStatus = $this->actingAs($superAdmin)->json('DELETE', "/inventory/stock-opnames/{$sbyOpname->id}")->status();
        $this->assertContains($deleteStatus, [404, 405]);
        $this->assertDatabaseHas('stock_opnames', ['id' => $sbyOpname->id]);
    }
}
