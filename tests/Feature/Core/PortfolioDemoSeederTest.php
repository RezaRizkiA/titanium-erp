<?php

namespace Tests\Feature\Core;

use App\Enums\StockMovementType;
use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Enums\StockTransferStatus;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\DocumentNumberGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PortfolioDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_is_idempotent_and_creates_company_and_eight_demo_accounts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('users', [
            'email' => 'admin@titanium-erp.test',
        ]);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, CompanyProfile::query()->count());

        $company = CompanyProfile::current();
        $this->assertSame('PT Titanium Jaya Distribusi', $company->name);
        $this->assertSame('IDR', $company->currency_code);
        $this->assertNotEmpty($company->tax_id);
        $this->assertNotEmpty($company->email);
        $this->assertNotEmpty($company->phone);
        $this->assertNotEmpty($company->address);

        $this->assertSame(6, Role::query()->count());
        $this->assertSame(count(SystemPermission::cases()), Permission::query()->count());
        $this->assertSame(8, User::query()->count());

        $expectedAccounts = [
            ['email' => 'admin@titanium-erp.test', 'role' => SystemRole::SuperAdmin->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'manager@titanium-erp.test', 'role' => SystemRole::OperationalManager->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'purchasing@titanium-erp.test', 'role' => SystemRole::Purchasing->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'warehouse@titanium-erp.test', 'role' => SystemRole::Warehouse->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'sales@titanium-erp.test', 'role' => SystemRole::Sales->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'finance@titanium-erp.test', 'role' => SystemRole::Finance->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'newstaff@titanium-erp.test', 'role' => SystemRole::Sales->value, 'is_active' => true, 'must_change_password' => true],
            ['email' => 'inactive@titanium-erp.test', 'role' => SystemRole::Warehouse->value, 'is_active' => false, 'must_change_password' => false],
        ];

        foreach ($expectedAccounts as $expected) {
            $user = User::query()->where('email', $expected['email'])->firstOrFail();

            $this->assertSame([$expected['role']], $user->getRoleNames()->values()->all());
            $this->assertSame($expected['is_active'], $user->is_active);
            $this->assertSame($expected['must_change_password'], $user->must_change_password);
            $this->assertNotNull($user->email_verified_at);
            $this->assertTrue(Hash::check('password', $user->password));
        }
    }

    public function test_database_seeder_seeds_module_2_master_data_and_warehouse_scoping_idempotently(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(3, Warehouse::query()->count());
        $this->assertSame(2, Warehouse::query()->where('is_active', true)->count());
        $this->assertSame(1, Warehouse::query()->where('is_active', false)->count());
        $this->assertSame(
            ['WH-JKT-01', 'WH-SBY-01'],
            Warehouse::query()->where('is_active', true)->orderBy('code')->pluck('code')->all(),
        );
        $this->assertSame(
            ['WH-BDG-01'],
            Warehouse::query()->where('is_active', false)->pluck('code')->all(),
        );

        $this->assertSame(5, Category::query()->count());
        $this->assertSame(4, Category::query()->where('is_active', true)->count());
        $this->assertSame(1, Category::query()->where('is_active', false)->count());
        $this->assertEqualsCanonicalizing(
            ['CAT-ELK', 'CAT-FST', 'CAT-LUB', 'CAT-PPE', 'CAT-PLB'],
            Category::query()->pluck('code')->all(),
        );
        $this->assertFalse(Category::query()->where('code', 'CAT-PLB')->firstOrFail()->is_active);

        $this->assertSame(5, Uom::query()->count());
        $this->assertSame(5, Uom::query()->where('is_active', true)->count());
        $this->assertEqualsCanonicalizing(
            ['PCS', 'BOX', 'DRUM', 'ROLL', 'SET'],
            Uom::query()->pluck('code')->all(),
        );

        $this->assertSame(10, Product::query()->count());
        $this->assertSame(9, Product::query()->where('is_active', true)->count());
        $this->assertSame(1, Product::query()->where('is_active', false)->count());

        $this->assertSame(4, Supplier::query()->count());
        $this->assertSame(3, Supplier::query()->where('is_active', true)->count());
        $this->assertSame(1, Supplier::query()->where('is_active', false)->count());

        $customers = Customer::query()->get();
        $this->assertCount(5, $customers);
        $this->assertSame(4, $customers->where('is_active', true)->count());
        $this->assertSame(1, $customers->where('is_active', false)->count());
        $this->assertTrue(
            $customers->contains(fn (Customer $customer): bool => $customer->payment_terms_days === 0 && (float) $customer->credit_limit === 0.0),
        );
        $this->assertTrue(
            $customers->contains(fn (Customer $customer): bool => $customer->payment_terms_days > 0 && (float) $customer->credit_limit > 0.0),
        );
        foreach ($customers as $customer) {
            $this->assertSame(
                $customer->payment_terms_days === 0,
                (float) $customer->credit_limit === 0.0,
                "Customer {$customer->code} violates COD/credit consistency.",
            );
        }

        $warehouseStaff = User::query()->where('email', 'warehouse@titanium-erp.test')->firstOrFail();
        $this->assertFalse($warehouseStaff->has_all_warehouse_access);
        $this->assertSame(['WH-JKT-01'], $warehouseStaff->warehouses()->pluck('code')->all());

        $inactiveStaff = User::query()->where('email', 'inactive@titanium-erp.test')->firstOrFail();
        $this->assertFalse($inactiveStaff->has_all_warehouse_access);
        $this->assertSame(['WH-SBY-01'], $inactiveStaff->warehouses()->pluck('code')->all());

        $globalAccessEmails = [
            'admin@titanium-erp.test',
            'manager@titanium-erp.test',
            'purchasing@titanium-erp.test',
            'sales@titanium-erp.test',
            'finance@titanium-erp.test',
            'newstaff@titanium-erp.test',
        ];
        foreach ($globalAccessEmails as $email) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue($user->has_all_warehouse_access, "Expected {$email} to have all warehouse access.");
            $this->assertSame(0, $user->warehouses()->count(), "Expected {$email} to have no explicit warehouse pivots.");
        }
    }

    public function test_database_seeder_seeds_module_3_inventory_ledger_workflows_idempotently(): void
    {
        $this->seed(DatabaseSeeder::class);

        $firstCounts = [
            'opnames' => StockOpname::query()->count(),
            'transfers' => StockTransfer::query()->count(),
            'stocks' => InventoryStock::query()->count(),
            'movements' => StockMovement::query()->count(),
        ];

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($firstCounts, [
            'opnames' => StockOpname::query()->count(),
            'transfers' => StockTransfer::query()->count(),
            'stocks' => InventoryStock::query()->count(),
            'movements' => StockMovement::query()->count(),
        ]);

        $jkt = Warehouse::query()->where('code', 'WH-JKT-01')->firstOrFail();
        $sby = Warehouse::query()->where('code', 'WH-SBY-01')->firstOrFail();
        $manager = User::query()->where('email', 'manager@titanium-erp.test')->firstOrFail();
        $warehouseStaff = User::query()->where('email', 'warehouse@titanium-erp.test')->firstOrFail();

        $this->assertSame(4, StockOpname::query()->count());

        $jktOpening = StockOpname::query()
            ->with('items.product')
            ->where('warehouse_id', $jkt->id)
            ->where('type', StockOpnameType::OpeningStock)
            ->where('status', StockOpnameStatus::Approved)
            ->firstOrFail();
        $this->assertSame($manager->id, $jktOpening->approved_by);
        $this->assertCount(8, $jktOpening->items);
        $this->assertTrue($jktOpening->items->every(fn ($item): bool => (bool) $item->product?->is_active));

        $sbyOpening = StockOpname::query()
            ->with('items.product')
            ->where('warehouse_id', $sby->id)
            ->where('type', StockOpnameType::OpeningStock)
            ->where('status', StockOpnameStatus::Approved)
            ->firstOrFail();
        $this->assertSame($manager->id, $sbyOpening->approved_by);
        $this->assertCount(6, $sbyOpening->items);
        $this->assertTrue($sbyOpening->items->every(fn ($item): bool => (bool) $item->product?->is_active));

        $approvedPeriodic = StockOpname::query()
            ->with('items')
            ->where('warehouse_id', $jkt->id)
            ->where('type', StockOpnameType::PeriodicCount)
            ->where('status', StockOpnameStatus::Approved)
            ->firstOrFail();
        $this->assertSame($warehouseStaff->id, $approvedPeriodic->submitted_by);
        $this->assertSame($manager->id, $approvedPeriodic->approved_by);
        $this->assertCount(2, $approvedPeriodic->items);

        $deficitItem = $approvedPeriodic->items->firstWhere('difference_qty', '<', 0);
        $zeroDiffItem = $approvedPeriodic->items->firstWhere('difference_qty', 0);
        $this->assertNotNull($deficitItem);
        $this->assertNotNull($zeroDiffItem);
        $this->assertGreaterThan(0, (float) $deficitItem->unit_cost);
        $this->assertSame(
            1,
            StockMovement::query()
                ->where('reference_type', 'stock_opname')
                ->where('reference_id', $approvedPeriodic->id)
                ->where('product_id', $deficitItem->product_id)
                ->where('movement_type', StockMovementType::AdjustmentOut)
                ->count(),
        );
        $zeroDiffStock = InventoryStock::query()
            ->where('warehouse_id', $jkt->id)
            ->where('product_id', $zeroDiffItem->product_id)
            ->firstOrFail();
        $this->assertSame(
            bcadd((string) $zeroDiffStock->average_cost, '0', 2),
            bcadd((string) $zeroDiffItem->unit_cost, '0', 2),
        );
        $this->assertSame(
            0,
            StockMovement::query()
                ->where('reference_type', 'stock_opname')
                ->where('reference_id', $approvedPeriodic->id)
                ->where('product_id', $zeroDiffItem->product_id)
                ->count(),
        );

        $pendingPeriodic = StockOpname::query()
            ->with('items')
            ->where('warehouse_id', $jkt->id)
            ->where('type', StockOpnameType::PeriodicCount)
            ->where('status', StockOpnameStatus::PendingApproval)
            ->firstOrFail();
        $this->assertSame($warehouseStaff->id, $pendingPeriodic->submitted_by);
        $this->assertNotNull($pendingPeriodic->submitted_at);
        $this->assertNull($pendingPeriodic->approved_by);
        $this->assertNotEmpty($pendingPeriodic->items);
        foreach ($pendingPeriodic->items as $item) {
            $liveQty = (int) InventoryStock::query()
                ->where('warehouse_id', $jkt->id)
                ->where('product_id', $item->product_id)
                ->value('qty_on_hand');
            $this->assertSame($liveQty, (int) $item->system_qty);
        }

        $this->assertSame(3, StockTransfer::query()->count());
        $receivedTransfer = StockTransfer::query()
            ->with('items.product')
            ->where('source_warehouse_id', $jkt->id)
            ->where('destination_warehouse_id', $sby->id)
            ->where('status', StockTransferStatus::Received)
            ->firstOrFail();
        $shippedTransfer = StockTransfer::query()
            ->with('items')
            ->where('source_warehouse_id', $jkt->id)
            ->where('destination_warehouse_id', $sby->id)
            ->where('status', StockTransferStatus::Shipped)
            ->firstOrFail();
        $draftTransfer = StockTransfer::query()
            ->with('items')
            ->where('source_warehouse_id', $jkt->id)
            ->where('destination_warehouse_id', $sby->id)
            ->where('status', StockTransferStatus::Draft)
            ->firstOrFail();

        $this->assertSame($warehouseStaff->id, $receivedTransfer->shipped_by);
        $this->assertSame($manager->id, $receivedTransfer->received_by);
        $this->assertTrue($receivedTransfer->items->every(fn ($item): bool => $item->unit_cost !== null));

        $this->assertSame($warehouseStaff->id, $shippedTransfer->shipped_by);
        $this->assertNull($shippedTransfer->received_by);
        $this->assertTrue($shippedTransfer->items->every(fn ($item): bool => $item->unit_cost !== null));

        $this->assertNull($draftTransfer->shipped_by);
        $this->assertNull($draftTransfer->received_by);
        $this->assertTrue($draftTransfer->items->every(fn ($item): bool => $item->unit_cost === null));
        $this->assertSame(
            0,
            StockMovement::query()
                ->where('reference_type', 'stock_transfer')
                ->where('reference_id', $draftTransfer->id)
                ->count(),
        );

        $shippedProductIds = $shippedTransfer->items->pluck('product_id')->all();
        $pendingProductIds = $pendingPeriodic->items->pluck('product_id')->all();
        $this->assertSame([], array_values(array_intersect($shippedProductIds, $pendingProductIds)));

        $activeProducts = Product::query()->where('is_active', true)->get();
        $uninitializedCount = $activeProducts->filter(
            fn (Product $product): bool => StockMovement::query()
                ->where('warehouse_id', $jkt->id)
                ->where('product_id', $product->id)
                ->count() === 0,
        )->count();
        $this->assertGreaterThanOrEqual(1, $uninitializedCount);

        $lowStockCount = InventoryStock::query()
            ->join('products', 'products.id', '=', 'inventory_stocks.product_id')
            ->where('inventory_stocks.warehouse_id', $jkt->id)
            ->where('inventory_stocks.qty_on_hand', '>', 0)
            ->whereColumn('inventory_stocks.qty_on_hand', '<=', 'products.min_stock')
            ->count();
        $this->assertGreaterThanOrEqual(2, $lowStockCount);

        $allStocks = InventoryStock::query()->get();
        $this->assertNotEmpty($allStocks);
        foreach ($allStocks as $stock) {
            $ledgerSum = (int) StockMovement::query()
                ->where('warehouse_id', $stock->warehouse_id)
                ->where('product_id', $stock->product_id)
                ->sum('quantity_delta');
            $this->assertSame(
                $ledgerSum,
                (int) $stock->qty_on_hand,
                "InventoryStock mismatch for warehouse {$stock->warehouse_id}, product {$stock->product_id}.",
            );
        }

        $nymProduct = Product::query()->where('sku', 'ELK-CBL-NYM315')->firstOrFail();
        $sbyOpeningNym = $sbyOpening->items->firstWhere('product_id', $nymProduct->id);
        $receivedNym = $receivedTransfer->items->firstWhere('product_id', $nymProduct->id);
        $this->assertNotNull($sbyOpeningNym);
        $this->assertNotNull($receivedNym);
        $this->assertNotSame(
            bcadd((string) $sbyOpeningNym->unit_cost, '0', 2),
            bcadd((string) $receivedNym->unit_cost, '0', 2),
        );

        $combinedValue = bcadd(
            bcmul((string) $sbyOpeningNym->counted_qty, bcadd((string) $sbyOpeningNym->unit_cost, '0', 2), 2),
            bcmul((string) $receivedNym->quantity, bcadd((string) $receivedNym->unit_cost, '0', 2), 2),
            2,
        );
        $combinedQty = (string) ((int) $sbyOpeningNym->counted_qty + (int) $receivedNym->quantity);
        $expectedAvgCost = bcdiv($combinedValue, $combinedQty, 2);

        $sbyNymStock = InventoryStock::query()
            ->where('warehouse_id', $sby->id)
            ->where('product_id', $nymProduct->id)
            ->firstOrFail();
        $this->assertSame($expectedAvgCost, bcadd((string) $sbyNymStock->average_cost, '0', 2));

        $demoDate = CarbonImmutable::create(2026, 12, 27, 8, 0, 0, config('app.timezone'));
        $generator = app(DocumentNumberGenerator::class);
        $nextTransferNumber = $generator->generate('TRF', $demoDate);
        $nextOpnameNumber = $generator->generate('OPN', $demoDate);

        $this->assertSame('TRF-20261227-0004', $nextTransferNumber);
        $this->assertSame('OPN-20261227-0005', $nextOpnameNumber);
        $this->assertDatabaseMissing('stock_transfers', ['transfer_number' => $nextTransferNumber]);
        $this->assertDatabaseMissing('stock_opnames', ['opname_number' => $nextOpnameNumber]);

        $this->seed(DatabaseSeeder::class);
        $this->assertSame('TRF-20261227-0005', $generator->generate('TRF', $demoDate));
        $this->assertSame('OPN-20261227-0006', $generator->generate('OPN', $demoDate));
    }
}
