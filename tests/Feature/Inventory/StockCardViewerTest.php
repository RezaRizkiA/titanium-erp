<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockMovementType;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StockCardViewerTest extends TestCase
{
    use RefreshDatabase;

    public function test_rbac_scoping_and_strict_read_only_enforcement_on_stock_card(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Warehouse']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Warehouse']);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);
        $product = Product::factory()->create([
            'sku' => 'SKU-CARD-01',
            'name' => 'Circuit Breaker',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $ledger = app(StockLedgerService::class);
        $movements = $ledger->recordMany([
            new StockLedgerEntryData(
                warehouseId: $whJkt->id,
                productId: $product->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 25,
                unitCost: '15000.00',
                referenceType: 'stock_opname',
                referenceId: 101,
                referenceNumber: 'OPN-JKT-0001',
                actorId: $superAdmin->id,
                occurredAt: CarbonImmutable::parse('2026-12-10 09:00:00'),
            ),
            new StockLedgerEntryData(
                warehouseId: $whSby->id,
                productId: $product->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 40,
                unitCost: '18000.00',
                referenceType: 'stock_opname',
                referenceId: 102,
                referenceNumber: 'OPN-SBY-0001',
                actorId: $superAdmin->id,
                occurredAt: CarbonImmutable::parse('2026-12-11 09:00:00'),
            ),
        ]);

        foreach ([
            SystemRole::OperationalManager->value,
            SystemRole::Warehouse->value,
            SystemRole::Purchasing->value,
            SystemRole::Finance->value,
        ] as $allowedRole) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($allowedRole);

            $this->actingAs($user)
                ->get('/inventory/stock-movements')
                ->assertOk();
        }

        $salesUser = User::factory()->create(['is_active' => true]);
        $salesUser->assignRole(SystemRole::Sales->value);

        $this->actingAs($salesUser)
            ->get('/inventory/stock-movements')
            ->assertForbidden();

        $restrictedRole = Role::create(['name' => 'No Stock Card Role', 'guard_name' => 'web', 'is_system' => false]);
        $restrictedUser = User::factory()->create(['is_active' => true]);
        $restrictedUser->assignRole($restrictedRole);

        $this->actingAs($restrictedUser)
            ->get('/inventory/stock-movements')
            ->assertForbidden();

        $whStaff = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $whStaff->assignRole(SystemRole::Warehouse->value);
        $whStaff->warehouses()->sync([$whJkt->id]);

        $this->actingAs($whStaff)
            ->get('/inventory/stock-movements')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/stock-movements/Index')
                ->has('movements.data', 1)
                ->where('movements.data.0.warehouse_id', $whJkt->id)
                ->where('movements.data.0.warehouse_code', 'WH-JKT-01')
                ->where('movements.data.0.reference_number', 'OPN-JKT-0001')
                ->has('warehouses', 1)
                ->where('warehouses.0.id', $whJkt->id)
            );

        $this->actingAs($whStaff)
            ->get("/inventory/stock-movements?warehouse_id={$whSby->id}")
            ->assertForbidden();

        $targetMovement = $movements[0];

        foreach ([
            ['POST', '/inventory/stock-movements'],
            ['PUT', '/inventory/stock-movements'],
            ['PATCH', '/inventory/stock-movements'],
            ['DELETE', '/inventory/stock-movements'],
            ['POST', "/inventory/stock-movements/{$targetMovement->id}"],
            ['PUT', "/inventory/stock-movements/{$targetMovement->id}"],
            ['PATCH', "/inventory/stock-movements/{$targetMovement->id}"],
            ['DELETE', "/inventory/stock-movements/{$targetMovement->id}"],
        ] as [$method, $uri]) {
            $status = $this->actingAs($superAdmin)
                ->json($method, $uri, ['notes' => 'Tamper attempt'])
                ->status();

            $this->assertContains($status, [404, 405], "Expected 404 or 405 for {$method} {$uri}, got {$status}.");
        }

        $this->assertSame(2, StockMovement::query()->count());
    }

    public function test_stock_card_filters_order_and_strict_postgresql_date_validation(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['name' => 'Maya Manager', 'is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $warehouseStaff = User::factory()->create(['name' => 'Budi Warehouse', 'is_active' => true]);
        $warehouseStaff->assignRole(SystemRole::Warehouse->value);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $alpha = Product::factory()->create([
            'sku' => 'SKU-ALPHA-01',
            'name' => 'Copper Power Cable',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);
        $beta = Product::factory()->create([
            'sku' => 'SKU-BETA-02',
            'name' => 'Galvanized Steel Pipe',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);

        $ledger = app(StockLedgerService::class);

        // 1. Earliest movement (2026-12-05)
        $m1 = $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $alpha->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 100,
            unitCost: '10000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261205-0001',
            actorId: $manager->id,
            notes: 'Initial opening stock',
            occurredAt: CarbonImmutable::parse('2026-12-05 08:30:00'),
        ));

        // 2 & 3. Same occurred_at timestamp (2026-12-10 12:00:00) to verify id DESC tie-breaker
        $m2 = $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $alpha->id,
            movementType: StockMovementType::TransferOut,
            quantityDelta: -20,
            unitCost: null,
            referenceType: 'stock_transfer',
            referenceId: 10,
            referenceNumber: 'TRF-20261210-0010',
            actorId: $warehouseStaff->id,
            notes: 'Shipped to Surabaya',
            occurredAt: CarbonImmutable::parse('2026-12-10 12:00:00'),
        ));

        $m3 = $ledger->record(new StockLedgerEntryData(
            warehouseId: $whSby->id,
            productId: $alpha->id,
            movementType: StockMovementType::TransferIn,
            quantityDelta: 20,
            unitCost: '10000.00',
            referenceType: 'stock_transfer',
            referenceId: 10,
            referenceNumber: 'TRF-20261210-0010',
            actorId: $warehouseStaff->id,
            notes: 'Received in Surabaya',
            occurredAt: CarbonImmutable::parse('2026-12-10 12:00:00'),
        ));

        // 4. Latest movement (2026-12-20 23:59:59)
        $m4 = $ledger->record(new StockLedgerEntryData(
            warehouseId: $whSby->id,
            productId: $beta->id,
            movementType: StockMovementType::AdjustmentIn,
            quantityDelta: 15,
            unitCost: null,
            referenceType: 'stock_opname',
            referenceId: 2,
            referenceNumber: 'OPN-20261220-0002',
            actorId: $manager->id,
            notes: 'Found uncounted batch',
            fallbackUnitCost: '25000.00',
            occurredAt: CarbonImmutable::parse('2026-12-20 23:59:59'),
        ));

        // Default view: newest-first (occurred_at DESC, id DESC) => m4, m3, m2, m1
        $this->actingAs($manager)
            ->get('/inventory/stock-movements')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/stock-movements/Index')
                ->has('movements.data', 4)
                ->has('movementTypes', count(StockMovementType::cases()))
                ->where('movements.data.0.id', $m4->id)
                ->where('movements.data.0.warehouse_code', 'WH-SBY-01')
                ->where('movements.data.0.sku', 'SKU-BETA-02')
                ->where('movements.data.0.uom_code', 'PCS')
                ->where('movements.data.0.movement_type', StockMovementType::AdjustmentIn->value)
                ->where('movements.data.0.movement_type_label', StockMovementType::AdjustmentIn->label())
                ->where('movements.data.0.is_inbound', true)
                ->where('movements.data.0.quantity_delta', 15)
                ->where('movements.data.0.balance_before', 0)
                ->where('movements.data.0.balance_after', 15)
                ->where('movements.data.0.unit_cost', '25000.00')
                ->where('movements.data.0.average_cost_after', '25000.00')
                ->where('movements.data.0.reference_type', 'stock_opname')
                ->where('movements.data.0.reference_id', 2)
                ->where('movements.data.0.reference_number', 'OPN-20261220-0002')
                ->where('movements.data.0.actor_name', 'Maya Manager')
                ->where('movements.data.1.id', $m3->id)
                ->where('movements.data.2.id', $m2->id)
                ->where('movements.data.2.is_inbound', false)
                ->where('movements.data.2.quantity_delta', -20)
                ->where('movements.data.2.balance_before', 100)
                ->where('movements.data.2.balance_after', 80)
                ->where('movements.data.2.actor_name', 'Budi Warehouse')
                ->where('movements.data.3.id', $m1->id)
            );

        // Search by reference_number (case-insensitive)
        $this->actingAs($manager)
            ->get('/inventory/stock-movements?search=trf-20261210-0010')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 2)
                ->where('movements.data.0.id', $m3->id)
                ->where('movements.data.1.id', $m2->id)
            );

        // Search by SKU (case-insensitive)
        $this->actingAs($manager)
            ->get('/inventory/stock-movements?search=sku-beta-02')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 1)
                ->where('movements.data.0.id', $m4->id)
            );

        // Search by product name (case-insensitive)
        $this->actingAs($manager)
            ->get('/inventory/stock-movements?search=copper%20power')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 3)
            );

        // Escaped LIKE wildcard '%' should not match everything
        $this->actingAs($manager)
            ->get('/inventory/stock-movements?search=%25')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 0)
            );

        // Filter by warehouse_id, product_id, movement_type
        $this->actingAs($manager)
            ->get("/inventory/stock-movements?warehouse_id={$whJkt->id}&product_id={$alpha->id}&movement_type=transfer_out")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 1)
                ->where('movements.data.0.id', $m2->id)
            );

        // Valid date_from..date_to range (inclusive boundaries)
        $this->actingAs($manager)
            ->get('/inventory/stock-movements?date_from=2026-12-10&date_to=2026-12-20')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('movements.data', 3)
                ->where('movements.data.0.id', $m4->id)
                ->where('movements.data.1.id', $m3->id)
                ->where('movements.data.2.id', $m2->id)
                ->where('filters.date_from', '2026-12-10')
                ->where('filters.date_to', '2026-12-20')
            );

        // Strict PostgreSQL date validation (422 JSON + Inertia redirect with session errors, never 500)
        $this->actingAs($manager)
            ->getJson('/inventory/stock-movements?date_from=0000-01-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from']);

        $this->actingAs($manager)
            ->getJson('/inventory/stock-movements?date_from=2026-02-31')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from']);

        $this->actingAs($manager)
            ->getJson('/inventory/stock-movements?date_from=not-a-date')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from']);

        $this->actingAs($manager)
            ->getJson('/inventory/stock-movements?date_to=2026-13-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        $this->actingAs($manager)
            ->getJson('/inventory/stock-movements?date_from=2026-12-20&date_to=2026-12-10')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        $this->actingAs($manager)
            ->getJson('/inventory/stock-movements?date_from[]=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from']);

        $this->actingAs($manager)
            ->from('/inventory/stock-movements')
            ->get('/inventory/stock-movements?date_from=0000-01-01')
            ->assertRedirect('/inventory/stock-movements')
            ->assertSessionHasErrors(['date_from']);

        $this->actingAs($manager)
            ->from('/inventory/stock-movements')
            ->get('/inventory/stock-movements?date_from=2026-12-20&date_to=2026-12-10')
            ->assertRedirect('/inventory/stock-movements')
            ->assertSessionHasErrors(['date_to']);

        // Array, non-numeric, and out-of-range bigint params must not 500
        $this->actingAs($manager)
            ->get('/inventory/stock-movements?warehouse_id[]=1&product_id[]=1&movement_type[]=opening_stock&search[]=x')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', '')
                ->where('filters.warehouse_id', '')
                ->where('filters.product_id', '')
                ->where('filters.movement_type', '')
                ->has('movements.data', 4)
            );

        $this->actingAs($manager)
            ->get('/inventory/stock-movements?warehouse_id=abc&product_id=999999999999999999999999&movement_type=invalid')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.warehouse_id', '')
                ->where('filters.product_id', '')
                ->where('filters.movement_type', '')
                ->has('movements.data', 4)
            );
    }

    public function test_unreferred_invalid_date_get_redirects_to_stock_card_index(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['name' => 'Maya Manager', 'is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $this->actingAs($manager)
            ->get('/inventory/stock-movements?date_from=0000-01-01')
            ->assertRedirect('/inventory/stock-movements')
            ->assertSessionHasErrors(['date_from']);

        $this->actingAs($manager)
            ->get('/inventory/stock-movements?date_from=2026-12-20&date_to=2026-12-10')
            ->assertRedirect('/inventory/stock-movements')
            ->assertSessionHasErrors(['date_to']);
    }

    public function test_stock_card_returns_goods_receipt_movement_type_and_reference_fields(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['name' => 'Maya Manager', 'is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $warehouse = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);
        $product = Product::factory()->create([
            'sku' => 'SKU-GRN-01',
            'name' => 'Industrial Relay',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);

        $ledger = app(StockLedgerService::class);
        $ledger->recordMany([
            new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::GoodsReceiptIn,
                quantityDelta: 10,
                unitCost: '120000.00',
                referenceType: 'goods_receipt',
                referenceId: 77,
                referenceNumber: 'GRN-20261227-0077',
                actorId: $manager->id,
                occurredAt: CarbonImmutable::parse('2026-12-27 10:00:00'),
            ),
            new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::GoodsReceiptCancelOut,
                quantityDelta: -4,
                unitCost: '120000.00',
                referenceType: 'goods_receipt',
                referenceId: 77,
                referenceNumber: 'GRN-20261227-0077',
                actorId: $manager->id,
                occurredAt: CarbonImmutable::parse('2026-12-27 11:00:00'),
            ),
        ]);

        $this->actingAs($manager)
            ->get('/inventory/stock-movements')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/stock-movements/Index')
                ->has('movementTypes', count(StockMovementType::cases()))
                ->where('movementTypes', fn ($types) => collect($types)->pluck('value')->contains(StockMovementType::GoodsReceiptIn->value)
                    && collect($types)->pluck('value')->contains(StockMovementType::GoodsReceiptCancelOut->value))
                ->has('movements.data', 2)
                ->where('movements.data.0.movement_type', StockMovementType::GoodsReceiptCancelOut->value)
                ->where('movements.data.0.movement_type_label', 'Goods Receipt Cancel Out')
                ->where('movements.data.0.is_inbound', false)
                ->where('movements.data.0.reference_type', 'goods_receipt')
                ->where('movements.data.0.reference_id', 77)
                ->where('movements.data.0.reference_number', 'GRN-20261227-0077')
                ->where('movements.data.1.movement_type', StockMovementType::GoodsReceiptIn->value)
                ->where('movements.data.1.movement_type_label', 'Goods Receipt In')
                ->where('movements.data.1.is_inbound', true)
                ->where('movements.data.1.reference_type', 'goods_receipt')
                ->where('movements.data.1.reference_id', 77)
                ->where('movements.data.1.reference_number', 'GRN-20261227-0077')
            );
    }

    public function test_stock_card_returns_delivery_order_movement_types_and_reference_fields(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['name' => 'Maya Manager', 'is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $warehouse = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);
        $product = Product::factory()->create([
            'sku' => 'SKU-DO-01',
            'name' => 'Industrial Contactor',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);

        $ledger = app(StockLedgerService::class);
        $ledger->recordMany([
            new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 15,
                unitCost: '80000.00',
                referenceType: 'stock_opname',
                referenceId: 10,
                referenceNumber: 'OPN-20261228-0010',
                actorId: $manager->id,
                occurredAt: CarbonImmutable::parse('2026-12-28 08:00:00'),
            ),
            new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::DeliveryOrderOut,
                quantityDelta: -5,
                unitCost: null,
                referenceType: 'delivery_order',
                referenceId: 88,
                referenceNumber: 'DO-20261228-0088',
                actorId: $manager->id,
                occurredAt: CarbonImmutable::parse('2026-12-28 09:00:00'),
            ),
            new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::DeliveryOrderCancelIn,
                quantityDelta: 5,
                unitCost: '80000.00',
                referenceType: 'delivery_order',
                referenceId: 88,
                referenceNumber: 'DO-20261228-0088',
                actorId: $manager->id,
                occurredAt: CarbonImmutable::parse('2026-12-28 10:00:00'),
            ),
        ]);

        $this->actingAs($manager)
            ->get('/inventory/stock-movements')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/stock-movements/Index')
                ->has('movementTypes', count(StockMovementType::cases()))
                ->where('movementTypes', fn ($types) => collect($types)->pluck('value')->contains(StockMovementType::DeliveryOrderOut->value)
                    && collect($types)->pluck('value')->contains(StockMovementType::DeliveryOrderCancelIn->value))
                ->has('movements.data', 3)
                ->where('movements.data.0.movement_type', StockMovementType::DeliveryOrderCancelIn->value)
                ->where('movements.data.0.movement_type_label', 'Delivery Order Cancel In')
                ->where('movements.data.0.is_inbound', true)
                ->where('movements.data.0.reference_type', 'delivery_order')
                ->where('movements.data.0.reference_id', 88)
                ->where('movements.data.0.reference_number', 'DO-20261228-0088')
                ->where('movements.data.1.movement_type', StockMovementType::DeliveryOrderOut->value)
                ->where('movements.data.1.movement_type_label', 'Delivery Order Out')
                ->where('movements.data.1.is_inbound', false)
                ->where('movements.data.1.reference_type', 'delivery_order')
                ->where('movements.data.1.reference_id', 88)
                ->where('movements.data.1.reference_number', 'DO-20261228-0088')
            );
    }
}
