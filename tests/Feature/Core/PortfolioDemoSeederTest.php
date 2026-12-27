<?php

namespace Tests\Feature\Core;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SupplierPaymentStatus;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\GoodsReceipt;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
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
        $this->assertSame(
            '0.00',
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

    public function test_database_seeder_seeds_module_4_procurement_workflows_idempotently(): void
    {
        $this->seed(DatabaseSeeder::class);

        $firstCounts = [
            'purchase_orders' => PurchaseOrder::query()->count(),
            'goods_receipts' => GoodsReceipt::query()->count(),
            'supplier_invoices' => SupplierInvoice::query()->count(),
            'supplier_payments' => SupplierInvoicePayment::query()->count(),
            'inventory_stocks' => InventoryStock::query()->count(),
            'stock_movements' => StockMovement::query()->count(),
        ];

        $this->seed(DatabaseSeeder::class);

        $this->assertSame($firstCounts, [
            'purchase_orders' => PurchaseOrder::query()->count(),
            'goods_receipts' => GoodsReceipt::query()->count(),
            'supplier_invoices' => SupplierInvoice::query()->count(),
            'supplier_payments' => SupplierInvoicePayment::query()->count(),
            'inventory_stocks' => InventoryStock::query()->count(),
            'stock_movements' => StockMovement::query()->count(),
        ]);

        $this->assertSame(6, PurchaseOrder::query()->count());
        $this->assertSame(4, GoodsReceipt::query()->count());
        $this->assertSame(3, SupplierInvoice::query()->count());
        $this->assertSame(2, SupplierInvoicePayment::query()->count());

        $sup1 = Supplier::query()->where('code', 'SUP-001')->firstOrFail();
        $sup2 = Supplier::query()->where('code', 'SUP-002')->firstOrFail();
        $sup3 = Supplier::query()->where('code', 'SUP-003')->firstOrFail();
        $jkt = Warehouse::query()->where('code', 'WH-JKT-01')->firstOrFail();
        $sby = Warehouse::query()->where('code', 'WH-SBY-01')->firstOrFail();
        $purchasing = User::query()->where('email', 'purchasing@titanium-erp.test')->firstOrFail();

        // PO-1: received (SUP-001, WH-JKT-01, tax_rate=11.00) -> 1 posted GR -> 1 paid invoice -> 1 posted full payment
        $po1 = PurchaseOrder::query()
            ->with(['items', 'goodsReceipts', 'supplierInvoices.payments'])
            ->where('status', PurchaseOrderStatus::Received)
            ->firstOrFail();
        $this->assertSame($sup1->id, $po1->supplier_id);
        $this->assertSame($jkt->id, $po1->warehouse_id);
        $this->assertSame('11.00', bcadd((string) $po1->tax_rate, '0', 2));
        $this->assertCount(1, $po1->goodsReceipts);
        $this->assertSame(GoodsReceiptStatus::Posted, $po1->goodsReceipts->first()->status);
        $this->assertCount(1, $po1->supplierInvoices);
        $po1Invoice = $po1->supplierInvoices->first();
        $this->assertSame(SupplierInvoiceStatus::Paid, $po1Invoice->status);
        $this->assertSame(
            bcadd((string) $po1Invoice->grand_total, '0', 2),
            bcadd((string) $po1Invoice->paid_amount, '0', 2),
        );
        $this->assertCount(1, $po1Invoice->payments);
        $this->assertSame(SupplierPaymentStatus::Posted, $po1Invoice->payments->first()->status);

        // PO-2: partially_received (SUP-002, WH-SBY-01, tax_rate=11.00) -> 2 posted GRs:
        // GR-1 billed to partially_paid & overdue invoice (~40% paid); GR-2 unbilled
        $po2 = PurchaseOrder::query()
            ->with(['items', 'goodsReceipts' => fn ($q) => $q->orderBy('id'), 'supplierInvoices.payments'])
            ->where('status', PurchaseOrderStatus::PartiallyReceived)
            ->firstOrFail();
        $this->assertSame($sup2->id, $po2->supplier_id);
        $this->assertSame($sby->id, $po2->warehouse_id);
        $this->assertSame('11.00', bcadd((string) $po2->tax_rate, '0', 2));
        $this->assertCount(2, $po2->goodsReceipts);
        $this->assertTrue($po2->goodsReceipts->every(fn (GoodsReceipt $gr): bool => $gr->status === GoodsReceiptStatus::Posted));
        $this->assertSame(1, $po2->goodsReceipts->filter(fn (GoodsReceipt $gr): bool => $gr->hasActiveInvoiceClaim())->count());
        $this->assertSame(1, $po2->goodsReceipts->filter(fn (GoodsReceipt $gr): bool => ! $gr->hasActiveInvoiceClaim())->count());

        $this->assertCount(1, $po2->supplierInvoices);
        $po2Invoice = $po2->supplierInvoices->first();
        $this->assertSame(SupplierInvoiceStatus::PartiallyPaid, $po2Invoice->status);
        $this->assertTrue($po2Invoice->is_overdue);
        $this->assertTrue($po2Invoice->due_date->lt(today()));
        $this->assertGreaterThan(0, (float) $po2Invoice->paid_amount);
        $this->assertLessThan((float) $po2Invoice->grand_total, (float) $po2Invoice->paid_amount);
        $this->assertCount(1, $po2Invoice->payments);
        $this->assertSame(SupplierPaymentStatus::Posted, $po2Invoice->payments->first()->status);

        // PO-3: approved (SUP-003, WH-JKT-01, received_qty = 0)
        $po3 = PurchaseOrder::query()
            ->with('items')
            ->where('status', PurchaseOrderStatus::Approved)
            ->firstOrFail();
        $this->assertSame($sup3->id, $po3->supplier_id);
        $this->assertSame($jkt->id, $po3->warehouse_id);
        $this->assertSame(0, (int) $po3->items->sum('received_qty'));

        // PO-4: pending_approval created by purchasing@titanium-erp.test
        $po4 = PurchaseOrder::query()
            ->where('status', PurchaseOrderStatus::PendingApproval)
            ->firstOrFail();
        $this->assertSame($purchasing->id, $po4->created_by);

        // PO-5: closed (SUP-001, WH-JKT-01, tax_rate=0.00) -> 1 partial posted GR -> 1 unpaid invoice
        $po5 = PurchaseOrder::query()
            ->with(['items', 'goodsReceipts', 'supplierInvoices.payments'])
            ->where('status', PurchaseOrderStatus::Closed)
            ->firstOrFail();
        $this->assertSame($sup1->id, $po5->supplier_id);
        $this->assertSame($jkt->id, $po5->warehouse_id);
        $this->assertSame('0.00', bcadd((string) $po5->tax_rate, '0', 2));
        $this->assertLessThan((int) $po5->items->sum('ordered_qty'), (int) $po5->items->sum('received_qty'));
        $this->assertCount(1, $po5->goodsReceipts);
        $this->assertSame(GoodsReceiptStatus::Posted, $po5->goodsReceipts->first()->status);
        $this->assertCount(1, $po5->supplierInvoices);
        $po5Invoice = $po5->supplierInvoices->first();
        $this->assertSame(SupplierInvoiceStatus::Unpaid, $po5Invoice->status);
        $this->assertSame('0.00', bcadd((string) $po5Invoice->paid_amount, '0', 2));
        $this->assertCount(0, $po5Invoice->payments);

        // PO-6: draft created by purchasing@titanium-erp.test
        $po6 = PurchaseOrder::query()
            ->where('status', PurchaseOrderStatus::Draft)
            ->firstOrFail();
        $this->assertSame($purchasing->id, $po6->created_by);

        // Cross-module reconciliation: InventoryStock matches SUM(stock_movements.quantity_delta)
        foreach (InventoryStock::query()->get() as $stock) {
            $ledgerSum = (int) StockMovement::query()
                ->where('warehouse_id', $stock->warehouse_id)
                ->where('product_id', $stock->product_id)
                ->sum('quantity_delta');
            $this->assertSame(
                $ledgerSum,
                (int) $stock->qty_on_hand,
                "InventoryStock reconciliation failed for warehouse {$stock->warehouse_id}, product {$stock->product_id}.",
            );
        }

        // Cross-module reconciliation: SupplierInvoice.paid_amount matches SUM(posted payments)
        foreach (SupplierInvoice::query()->get() as $invoice) {
            $postedSum = (string) (SupplierInvoicePayment::query()
                ->where('supplier_invoice_id', $invoice->id)
                ->where('status', SupplierPaymentStatus::Posted->value)
                ->sum('amount') ?? '0');
            $this->assertSame(
                bcadd($postedSum, '0', 2),
                bcadd((string) $invoice->paid_amount, '0', 2),
                "SupplierInvoice reconciliation failed for invoice {$invoice->invoice_number}.",
            );
        }
    }
}
