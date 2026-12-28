<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockMovementType;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryStockQueryService;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StockBalanceViewerTest extends TestCase
{
    use RefreshDatabase;

    public function test_matrix_cross_join_shows_zero_balance_active_skus_and_handles_inactive_entities_correctly(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $category = Category::factory()->create(['code' => 'CAT-01', 'name' => 'Electrical']);
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $whJkt = Warehouse::factory()->create([
            'code' => 'WH-JKT-01',
            'name' => 'Jakarta Central',
            'is_active' => true,
        ]);
        $whBdg = Warehouse::factory()->inactive()->create([
            'code' => 'WH-BDG-01',
            'name' => 'Bandung Closed',
        ]);

        $skuA = Product::factory()->create([
            'sku' => 'SKU-A',
            'name' => 'Active Product A',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 10,
            'is_active' => true,
        ]);
        $skuB = Product::factory()->create([
            'sku' => 'SKU-B',
            'name' => 'Active Product B',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
            'is_active' => true,
        ]);
        $skuC = Product::factory()->inactive()->create([
            'sku' => 'SKU-C',
            'name' => 'Inactive Product C',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
        ]);
        $skuD = Product::factory()->inactive()->create([
            'sku' => 'SKU-D',
            'name' => 'Inactive Product D',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
        ]);

        $ledger = app(StockLedgerService::class);
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whJkt->id,
            productId: $skuA->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 50,
            unitCost: '100000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261227-0001',
            actorId: $manager->id,
        ));
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $whBdg->id,
            productId: $skuD->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 3,
            unitCost: '50000.00',
            referenceType: 'stock_opname',
            referenceId: 2,
            referenceNumber: 'OPN-20261227-0002',
            actorId: $manager->id,
        ));

        // Expected ordered rows (warehouses.code ASC, products.sku ASC):
        // 0: WH-BDG-01 x SKU-D (inactive WH & inactive SKU, qty=3 > 0)
        // 1: WH-JKT-01 x SKU-A (active WH & active SKU, qty=50)
        // 2: WH-JKT-01 x SKU-B (active WH & active SKU, qty=0, no history)
        $this->actingAs($manager)
            ->get('/inventory/stocks')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/stocks/Index')
                ->where('summary.total_valuation', '5150000.00')
                ->where('summary.low_stock_count', 1)
                ->where('summary.out_of_stock_count', 1)
                ->has('stocks.data', 3)
                ->where('stocks.data.0.warehouse_id', $whBdg->id)
                ->where('stocks.data.0.warehouse_code', 'WH-BDG-01')
                ->where('stocks.data.0.warehouse_is_active', false)
                ->where('stocks.data.0.product_id', $skuD->id)
                ->where('stocks.data.0.sku', 'SKU-D')
                ->where('stocks.data.0.product_is_active', false)
                ->where('stocks.data.0.qty_on_hand', 3)
                ->where('stocks.data.0.average_cost', '50000.00')
                ->where('stocks.data.0.total_value', '150000.00')
                ->where('stocks.data.0.stock_status', 'low_stock')
                ->where('stocks.data.1.warehouse_code', 'WH-JKT-01')
                ->where('stocks.data.1.sku', 'SKU-A')
                ->where('stocks.data.1.qty_on_hand', 50)
                ->where('stocks.data.1.average_cost', '100000.00')
                ->where('stocks.data.1.total_value', '5000000.00')
                ->where('stocks.data.1.stock_status', 'in_stock')
                ->where('stocks.data.2.warehouse_code', 'WH-JKT-01')
                ->where('stocks.data.2.warehouse_is_active', true)
                ->where('stocks.data.2.product_id', $skuB->id)
                ->where('stocks.data.2.sku', 'SKU-B')
                ->where('stocks.data.2.product_is_active', true)
                ->where('stocks.data.2.category_name', 'Electrical')
                ->where('stocks.data.2.uom_code', 'PCS')
                ->where('stocks.data.2.min_stock', 5)
                ->where('stocks.data.2.qty_on_hand', 0)
                ->where('stocks.data.2.average_cost', '0.00')
                ->where('stocks.data.2.total_value', '0.00')
                ->where('stocks.data.2.stock_status', 'out_of_stock')
            );

        // Explicitly confirm WH-BDG-01 x SKU-A and WH-JKT-01 x SKU-C are excluded when searching
        $this->actingAs($manager)
            ->get('/inventory/stocks?search=SKU-C')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 0)
                ->where('summary.total_valuation', '5150000.00')
            );
    }

    public function test_stock_status_classification_filters_search_and_kpis_work_accurately(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $catCable = Category::factory()->create(['code' => 'CAT-CBL', 'name' => 'Cables']);
        $catTool = Category::factory()->create(['code' => 'CAT-TOL', 'name' => 'Hand Tools']);
        $uom = Uom::factory()->create(['code' => 'UNIT', 'name' => 'Unit']);

        $wh = Warehouse::factory()->create(['code' => 'WH-MAIN', 'name' => 'Main Hub']);

        // 1. Out of stock: qty = 0 (min_stock = 10)
        $skuOut = Product::factory()->create([
            'sku' => 'SKU-OUT',
            'name' => 'Alpha Cable',
            'category_id' => $catCable->id,
            'uom_id' => $uom->id,
            'min_stock' => 10,
        ]);
        // 2. Low stock boundary: qty = 5 === min_stock = 5 (0 < qty <= min_stock)
        $skuLow = Product::factory()->create([
            'sku' => 'SKU-LOW',
            'name' => 'Beta Breaker',
            'category_id' => $catCable->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
        ]);
        // 3. In stock above min_stock: qty = 11 > min_stock = 10
        $skuInAbove = Product::factory()->create([
            'sku' => 'SKU-IN-ABOVE',
            'name' => 'Gamma Switch',
            'category_id' => $catCable->id,
            'uom_id' => $uom->id,
            'min_stock' => 10,
        ]);
        // 4. In stock with min_stock == 0: qty = 1 > 0 && min_stock == 0
        $skuInZeroMin = Product::factory()->create([
            'sku' => 'SKU-IN-NOMIN',
            'name' => 'Delta Pliers',
            'category_id' => $catTool->id,
            'uom_id' => $uom->id,
            'min_stock' => 0,
        ]);

        $ledger = app(StockLedgerService::class);
        $ledger->recordMany([
            new StockLedgerEntryData($wh->id, $skuLow->id, StockMovementType::OpeningStock, 5, '10000.00', 'stock_opname', 1, 'OPN-1', $manager->id),
            new StockLedgerEntryData($wh->id, $skuInAbove->id, StockMovementType::OpeningStock, 11, '20000.00', 'stock_opname', 2, 'OPN-2', $manager->id),
            new StockLedgerEntryData($wh->id, $skuInZeroMin->id, StockMovementType::OpeningStock, 1, '30000.00', 'stock_opname', 3, 'OPN-3', $manager->id),
        ]);

        // Unfiltered KPI check:
        // total_valuation = 5*10000 + 11*20000 + 1*30000 = 50000 + 220000 + 30000 = 300000.00
        // low_stock_count = 1 (SKU-LOW)
        // out_of_stock_count = 1 (SKU-OUT)
        $this->actingAs($manager)
            ->get('/inventory/stocks')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_valuation', '300000.00')
                ->where('summary.low_stock_count', 1)
                ->where('summary.out_of_stock_count', 1)
                ->has('stocks.data', 4)
            );

        // Filter: stock_status=out_of_stock
        $this->actingAs($manager)
            ->get('/inventory/stocks?stock_status=out_of_stock')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.sku', 'SKU-OUT')
                ->where('stocks.data.0.stock_status', 'out_of_stock')
            );

        // Filter: stock_status=low_stock
        $this->actingAs($manager)
            ->get('/inventory/stocks?stock_status=low_stock')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.sku', 'SKU-LOW')
                ->where('stocks.data.0.stock_status', 'low_stock')
            );

        // Filter: stock_status=in_stock
        $this->actingAs($manager)
            ->get('/inventory/stocks?stock_status=in_stock')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 2)
                ->where('stocks.data.0.sku', 'SKU-IN-ABOVE')
                ->where('stocks.data.0.stock_status', 'in_stock')
                ->where('stocks.data.1.sku', 'SKU-IN-NOMIN')
                ->where('stocks.data.1.stock_status', 'in_stock')
            );

        // Filter: stock_status=attention (low_stock + out_of_stock)
        // KPIs remain unscoped by search/category/stock_status filters
        $this->actingAs($manager)
            ->get('/inventory/stocks?stock_status=attention')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_valuation', '300000.00')
                ->where('summary.low_stock_count', 1)
                ->where('summary.out_of_stock_count', 1)
                ->has('stocks.data', 2)
                ->where('stocks.data.0.sku', 'SKU-LOW')
                ->where('stocks.data.1.sku', 'SKU-OUT')
            );

        // Case-insensitive search on SKU, product name, and warehouse code/name
        $this->actingAs($manager)
            ->get('/inventory/stocks?search=delta%20pliers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.sku', 'SKU-IN-NOMIN')
            );

        $this->actingAs($manager)
            ->get('/inventory/stocks?search=sku-in-above')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.sku', 'SKU-IN-ABOVE')
            );

        $this->actingAs($manager)
            ->get('/inventory/stocks?search=main%20hub')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 4)
            );

        // Escaped LIKE wildcard '%' should not match everything
        $this->actingAs($manager)
            ->get('/inventory/stocks?search=%25')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 0)
            );

        // Category filter + KPI stays untouched by category filter
        $this->actingAs($manager)
            ->get("/inventory/stocks?category_id={$catTool->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.sku', 'SKU-IN-NOMIN')
                ->where('summary.total_valuation', '300000.00')
            );
    }

    public function test_warehouse_scoping_and_rbac_enforced_including_out_of_scope_warehouse_probe(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Warehouse']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Warehouse']);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create();
        $product = Product::factory()->create([
            'sku' => 'SKU-SCOPE-01',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
        ]);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $ledger = app(StockLedgerService::class);
        $ledger->recordMany([
            new StockLedgerEntryData($whJkt->id, $product->id, StockMovementType::OpeningStock, 10, '10000.00', 'stock_opname', 1, 'OPN-JKT', $manager->id),
            new StockLedgerEntryData($whSby->id, $product->id, StockMovementType::OpeningStock, 20, '25000.00', 'stock_opname', 2, 'OPN-SBY', $manager->id),
        ]);

        // Warehouse staff scoped strictly to WH-JKT-01
        $whStaff = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $whStaff->assignRole(SystemRole::Warehouse->value);
        $whStaff->warehouses()->sync([$whJkt->id]);

        // Sees only WH-JKT-01 rows, dropdown, and KPIs (10 * 10000 = 100000.00)
        $this->actingAs($whStaff)
            ->get('/inventory/stocks')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_valuation', '100000.00')
                ->where('summary.low_stock_count', 0)
                ->where('summary.out_of_stock_count', 0)
                ->has('stocks.data', 1)
                ->where('stocks.data.0.warehouse_id', $whJkt->id)
                ->where('stocks.data.0.warehouse_code', 'WH-JKT-01')
                ->has('warehouses', 1)
                ->where('warehouses.0.id', $whJkt->id)
            );

        // Out-of-scope warehouse_id probe must return 403 Forbidden
        $this->actingAs($whStaff)
            ->get("/inventory/stocks?warehouse_id={$whSby->id}")
            ->assertForbidden();

        // Non-numeric, out-of-range PostgreSQL bigint, and array query params must not 500
        $this->actingAs($whStaff)
            ->get('/inventory/stocks?warehouse_id=abc&category_id=999999999999999999999999&stock_status=invalid')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.warehouse_id', '')
                ->where('filters.category_id', '')
                ->where('filters.stock_status', 'all')
                ->has('stocks.data', 1)
            );

        $this->actingAs($whStaff)
            ->get('/inventory/stocks?warehouse_id[]=1&category_id[]=1&search[]=x&stock_status[]=low_stock')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', '')
                ->where('filters.warehouse_id', '')
                ->where('filters.category_id', '')
                ->where('filters.stock_status', 'all')
                ->has('stocks.data', 1)
            );

        // RBAC: Purchasing, Sales, Finance, Operational Manager, and Warehouse all receive 200
        foreach ([
            SystemRole::Purchasing->value,
            SystemRole::Sales->value,
            SystemRole::Finance->value,
            SystemRole::OperationalManager->value,
            SystemRole::Warehouse->value,
        ] as $roleName) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($roleName);

            $this->actingAs($user)
                ->get('/inventory/stocks')
                ->assertOk();
        }

        // User lacking inventory-stocks.view receives 403
        $restrictedRole = Role::create(['name' => 'No Stock Viewer', 'guard_name' => 'web', 'is_system' => false]);
        $restrictedUser = User::factory()->create(['is_active' => true]);
        $restrictedUser->assignRole($restrictedRole);

        $this->actingAs($restrictedUser)
            ->get('/inventory/stocks')
            ->assertForbidden();
    }

    public function test_inventory_stock_query_service_matches_controller_summary_and_orders_attention_items(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $category = Category::factory()->create(['code' => 'CAT-SVC', 'name' => 'Service Cat']);
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $whA = Warehouse::factory()->create(['code' => 'WH-A', 'name' => 'Warehouse Alpha']);
        $whB = Warehouse::factory()->create(['code' => 'WH-B', 'name' => 'Warehouse Beta']);

        $skuLow = Product::factory()->create([
            'sku' => 'SKU-1-LOW',
            'name' => 'Low Stock Item',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 10,
        ]);
        $skuOut = Product::factory()->create([
            'sku' => 'SKU-2-OUT',
            'name' => 'Out of Stock Item',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
        ]);
        $skuOk = Product::factory()->create([
            'sku' => 'SKU-3-OK',
            'name' => 'Healthy Stock Item',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
        ]);

        $ledger = app(StockLedgerService::class);
        $ledger->recordMany([
            new StockLedgerEntryData($whA->id, $skuLow->id, StockMovementType::OpeningStock, 4, '10000.00', 'stock_opname', 1, 'OPN-1', $manager->id),
            new StockLedgerEntryData($whA->id, $skuOk->id, StockMovementType::OpeningStock, 20, '15000.00', 'stock_opname', 2, 'OPN-2', $manager->id),
            new StockLedgerEntryData($whB->id, $skuLow->id, StockMovementType::OpeningStock, 8, '10000.00', 'stock_opname', 3, 'OPN-3', $manager->id),
            new StockLedgerEntryData($whB->id, $skuOk->id, StockMovementType::OpeningStock, 12, '15000.00', 'stock_opname', 4, 'OPN-4', $manager->id),
        ]);

        $queryService = app(InventoryStockQueryService::class);
        $managerSummary = $queryService->summary($manager);

        $this->actingAs($manager)
            ->get('/inventory/stocks')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('summary.total_valuation', $managerSummary['total_valuation'])
                ->where('summary.low_stock_count', $managerSummary['low_stock_count'])
                ->where('summary.out_of_stock_count', $managerSummary['out_of_stock_count'])
            );

        $this->assertSame([
            'total_valuation' => '600000.00',
            'low_stock_count' => 2,
            'out_of_stock_count' => 2,
        ], $managerSummary);

        $whBSummary = $queryService->summary($manager, $whB->id);
        $this->assertSame([
            'total_valuation' => '260000.00',
            'low_stock_count' => 1,
            'out_of_stock_count' => 1,
        ], $whBSummary);

        // Attention items: out_of_stock first (WH-A SKU-2-OUT, WH-B SKU-2-OUT), then low_stock (WH-A SKU-1-LOW, WH-B SKU-1-LOW)
        $attentionAll = $queryService->attentionItems($manager);
        $this->assertCount(4, $attentionAll);
        $this->assertSame([
            ['warehouse_code' => 'WH-A', 'sku' => 'SKU-2-OUT', 'stock_status' => 'out_of_stock'],
            ['warehouse_code' => 'WH-B', 'sku' => 'SKU-2-OUT', 'stock_status' => 'out_of_stock'],
            ['warehouse_code' => 'WH-A', 'sku' => 'SKU-1-LOW', 'stock_status' => 'low_stock'],
            ['warehouse_code' => 'WH-B', 'sku' => 'SKU-1-LOW', 'stock_status' => 'low_stock'],
        ], array_map(
            static fn (array $row): array => [
                'warehouse_code' => $row['warehouse_code'],
                'sku' => $row['sku'],
                'stock_status' => $row['stock_status'],
            ],
            $attentionAll,
        ));

        $this->assertSame([
            'warehouse_id' => $whA->id,
            'warehouse_code' => 'WH-A',
            'warehouse_name' => 'Warehouse Alpha',
            'product_id' => $skuOut->id,
            'sku' => 'SKU-2-OUT',
            'product_name' => 'Out of Stock Item',
            'uom_code' => 'PCS',
            'qty_on_hand' => 0,
            'min_stock' => 5,
            'stock_status' => 'out_of_stock',
        ], $attentionAll[0]);

        $this->assertCount(2, $queryService->attentionItems($manager, 2));

        // Warehouse scoping with has_all_warehouse_access = false
        $whStaff = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $whStaff->assignRole(SystemRole::Warehouse->value);
        $whStaff->warehouses()->sync([$whB->id]);

        $staffSummary = $queryService->summary($whStaff);
        $this->assertSame($whBSummary, $staffSummary);

        $staffAttention = $queryService->attentionItems($whStaff);
        $this->assertCount(2, $staffAttention);
        $this->assertSame([
            ['warehouse_id' => $whB->id, 'sku' => 'SKU-2-OUT', 'stock_status' => 'out_of_stock'],
            ['warehouse_id' => $whB->id, 'sku' => 'SKU-1-LOW', 'stock_status' => 'low_stock'],
        ], array_map(
            static fn (array $row): array => [
                'warehouse_id' => $row['warehouse_id'],
                'sku' => $row['sku'],
                'stock_status' => $row['stock_status'],
            ],
            $staffAttention,
        ));
    }

    public function test_attention_filter_respects_warehouse_scope_search_and_category_filters(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $catElectrical = Category::factory()->create(['code' => 'CAT-ELC', 'name' => 'Electrical']);
        $catPlumbing = Category::factory()->create(['code' => 'CAT-PLB', 'name' => 'Plumbing']);
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $whA = Warehouse::factory()->create(['code' => 'WH-A', 'name' => 'Warehouse Alpha']);
        $whB = Warehouse::factory()->create(['code' => 'WH-B', 'name' => 'Warehouse Beta']);

        $skuAlphaLow = Product::factory()->create([
            'sku' => 'SKU-ALPHA-LOW',
            'name' => 'Alpha Cable',
            'category_id' => $catElectrical->id,
            'uom_id' => $uom->id,
            'min_stock' => 10,
        ]);
        $skuBetaLow = Product::factory()->create([
            'sku' => 'SKU-BETA-LOW',
            'name' => 'Beta Pipe',
            'category_id' => $catPlumbing->id,
            'uom_id' => $uom->id,
            'min_stock' => 10,
        ]);
        $skuAlphaOk = Product::factory()->create([
            'sku' => 'SKU-ALPHA-OK',
            'name' => 'Alpha Healthy',
            'category_id' => $catElectrical->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
        ]);

        $ledger = app(StockLedgerService::class);
        $ledger->recordMany([
            new StockLedgerEntryData($whA->id, $skuAlphaLow->id, StockMovementType::OpeningStock, 4, '10000.00', 'stock_opname', 1, 'OPN-1', $manager->id),
            new StockLedgerEntryData($whB->id, $skuAlphaLow->id, StockMovementType::OpeningStock, 4, '10000.00', 'stock_opname', 2, 'OPN-2', $manager->id),
            new StockLedgerEntryData($whA->id, $skuBetaLow->id, StockMovementType::OpeningStock, 3, '12000.00', 'stock_opname', 3, 'OPN-3', $manager->id),
            new StockLedgerEntryData($whB->id, $skuBetaLow->id, StockMovementType::OpeningStock, 3, '12000.00', 'stock_opname', 4, 'OPN-4', $manager->id),
            new StockLedgerEntryData($whA->id, $skuAlphaOk->id, StockMovementType::OpeningStock, 20, '15000.00', 'stock_opname', 5, 'OPN-5', $manager->id),
            new StockLedgerEntryData($whB->id, $skuAlphaOk->id, StockMovementType::OpeningStock, 20, '15000.00', 'stock_opname', 6, 'OPN-6', $manager->id),
        ]);

        $whStaff = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $whStaff->assignRole(SystemRole::Warehouse->value);
        $whStaff->warehouses()->sync([$whA->id]);

        // Only authorized WH-A attention rows may appear (never WH-B low-stock rows).
        $this->actingAs($whStaff)
            ->get('/inventory/stocks?stock_status=attention')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 2)
                ->where('stocks.data.0.warehouse_id', $whA->id)
                ->where('stocks.data.0.sku', 'SKU-ALPHA-LOW')
                ->where('stocks.data.0.stock_status', 'low_stock')
                ->where('stocks.data.1.warehouse_id', $whA->id)
                ->where('stocks.data.1.sku', 'SKU-BETA-LOW')
                ->where('stocks.data.1.stock_status', 'low_stock')
            );

        // Combining stock_status=attention with category_id must not leak other categories or WH-B.
        $this->actingAs($whStaff)
            ->get("/inventory/stocks?stock_status=attention&category_id={$catElectrical->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.warehouse_id', $whA->id)
                ->where('stocks.data.0.sku', 'SKU-ALPHA-LOW')
            );

        // Combining stock_status=attention with search must not leak non-matching SKUs or WH-B.
        $this->actingAs($whStaff)
            ->get('/inventory/stocks?stock_status=attention&search=Cable')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('stocks.data', 1)
                ->where('stocks.data.0.warehouse_id', $whA->id)
                ->where('stocks.data.0.sku', 'SKU-ALPHA-LOW')
            );
    }
}
