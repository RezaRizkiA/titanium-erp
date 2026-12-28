<?php

namespace Tests\Feature\Dashboard;

use App\Enums\DeliveryOrderStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\GoodsReceipt;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\Carbon;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExecutiveDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     productA: Product,
     *     productB: Product,
     *     customer1: Customer,
     *     customer2: Customer,
     *     supplier1: Supplier,
     *     superAdmin: User,
     *     finance: User,
     *     manager: User,
     *     sales: User,
     *     warehouseJkt: User,
     *     warehouseNone: User,
     *     purchasing: User,
     *     customCustomerViewer: User
     * }
     */
    private function seedRoleContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central', 'is_active' => true]);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub', 'is_active' => true]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-DASH-A',
            'name' => 'Hydraulic Pump',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 10,
            'purchase_price' => '50000.00',
            'selling_price' => '100000.00',
            'is_active' => true,
        ]);

        $productB = Product::factory()->create([
            'sku' => 'SKU-DASH-B',
            'name' => 'Control Valve',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'min_stock' => 5,
            'purchase_price' => '80000.00',
            'selling_price' => '150000.00',
            'is_active' => true,
        ]);

        $customer1 = Customer::factory()->withCredit(50000000.00, 30)->create([
            'code' => 'CUST-D01',
            'name' => 'PT Alpha Mandiri',
            'is_active' => true,
        ]);

        $customer2 = Customer::factory()->withCredit(50000000.00, 30)->create([
            'code' => 'CUST-D02',
            'name' => 'CV Beta Sentosa',
            'is_active' => true,
        ]);

        $supplier1 = Supplier::factory()->create([
            'code' => 'SUP-D01',
            'name' => 'PT Supplier Nusantara',
            'is_active' => true,
        ]);

        $superAdmin = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $finance = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $manager = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $sales = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $warehouseJkt = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $warehouseJkt->assignRole(SystemRole::Warehouse->value);
        $warehouseJkt->warehouses()->sync([$whJkt->id]);

        $warehouseNone = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $warehouseNone->assignRole(SystemRole::Warehouse->value);

        $purchasing = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $customRole = Role::create(['name' => 'Customer Viewer', 'guard_name' => 'web', 'is_system' => false]);
        $customRole->syncPermissions([SystemPermission::CustomersView->value]);
        $customCustomerViewer = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $customCustomerViewer->assignRole($customRole);

        return compact(
            'whJkt',
            'whSby',
            'productA',
            'productB',
            'customer1',
            'customer2',
            'supplier1',
            'superAdmin',
            'finance',
            'manager',
            'sales',
            'warehouseJkt',
            'warehouseNone',
            'purchasing',
            'customCustomerViewer',
        );
    }

    private function createSalesOrder(
        Customer $customer,
        Warehouse $warehouse,
        User $creator,
        SalesOrderStatus $status,
        string $number,
        string $orderDate = '2026-12-01',
    ): SalesOrder {
        return SalesOrder::create([
            'so_number' => $number,
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'order_date' => $orderDate,
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '1000000.00',
            'tax_amount' => '110000.00',
            'grand_total' => '1110000.00',
            'status' => $status,
            'created_by' => $creator->id,
        ]);
    }

    private function createSalesInvoice(
        SalesOrder $salesOrder,
        Customer $customer,
        User $creator,
        SalesInvoiceStatus $status,
        string $number,
        string $invoiceDate,
        string $dueDate,
        string $subtotal,
        string $totalCogs,
        string $paidAmount = '0.00',
        string $taxRate = '11.00',
    ): SalesInvoice {
        $taxAmount = bcmul($subtotal, bcdiv($taxRate, '100', 4), 2);
        $grandTotal = bcadd($subtotal, $taxAmount, 2);

        return SalesInvoice::create([
            'invoice_number' => $number,
            'sales_order_id' => $salesOrder->id,
            'customer_id' => $customer->id,
            'invoice_date' => $invoiceDate,
            'due_date' => $dueDate,
            'tax_rate' => $taxRate,
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            'total_cogs' => $totalCogs,
            'paid_amount' => $paidAmount,
            'status' => $status,
            'created_by' => $creator->id,
        ]);
    }

    private function createPurchaseOrder(
        Supplier $supplier,
        Warehouse $warehouse,
        User $creator,
        PurchaseOrderStatus $status,
        string $number,
        string $orderDate = '2026-12-01',
    ): PurchaseOrder {
        return PurchaseOrder::create([
            'po_number' => $number,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'order_date' => $orderDate,
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '500000.00',
            'tax_amount' => '55000.00',
            'grand_total' => '555000.00',
            'status' => $status,
            'created_by' => $creator->id,
        ]);
    }

    private function createSupplierInvoice(
        PurchaseOrder $purchaseOrder,
        Supplier $supplier,
        User $creator,
        SupplierInvoiceStatus $status,
        string $number,
        string $invoiceDate,
        string $dueDate,
        string $subtotal,
        string $paidAmount = '0.00',
        string $taxRate = '11.00',
    ): SupplierInvoice {
        $taxAmount = bcmul($subtotal, bcdiv($taxRate, '100', 4), 2);
        $grandTotal = bcadd($subtotal, $taxAmount, 2);

        return SupplierInvoice::create([
            'invoice_number' => $number,
            'supplier_invoice_number' => 'SUP-'.$number,
            'purchase_order_id' => $purchaseOrder->id,
            'supplier_id' => $supplier->id,
            'invoice_date' => $invoiceDate,
            'due_date' => $dueDate,
            'tax_rate' => $taxRate,
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            'paid_amount' => $paidAmount,
            'status' => $status,
            'created_by' => $creator->id,
        ]);
    }

    public function test_dashboard_isolates_props_by_role_and_warehouse_scope(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));
        $ctx = $this->seedRoleContext();

        // Inventory balances:
        // WH-JKT-01: productA = 4 (low_stock, min 10, val 200,000), productB = 0 (out_of_stock)
        // WH-SBY-01: productA = 20 (healthy, val 1,000,000), productB = 2 (low_stock, min 5, val 160,000)
        InventoryStock::create([
            'warehouse_id' => $ctx['whJkt']->id,
            'product_id' => $ctx['productA']->id,
            'qty_on_hand' => 4,
            'average_cost' => '50000.00',
        ]);
        InventoryStock::create([
            'warehouse_id' => $ctx['whSby']->id,
            'product_id' => $ctx['productA']->id,
            'qty_on_hand' => 20,
            'average_cost' => '50000.00',
        ]);
        InventoryStock::create([
            'warehouse_id' => $ctx['whSby']->id,
            'product_id' => $ctx['productB']->id,
            'qty_on_hand' => 2,
            'average_cost' => '80000.00',
        ]);

        // Sales & Procurement posted invoices
        $soJktConfirmed = $this->createSalesOrder($ctx['customer1'], $ctx['whJkt'], $ctx['sales'], SalesOrderStatus::Confirmed, 'SO-DASH-001');
        $soJktPartial = $this->createSalesOrder($ctx['customer1'], $ctx['whJkt'], $ctx['sales'], SalesOrderStatus::PartiallyDelivered, 'SO-DASH-002');
        $soSbyConfirmed = $this->createSalesOrder($ctx['customer2'], $ctx['whSby'], $ctx['sales'], SalesOrderStatus::Confirmed, 'SO-DASH-003');
        $soPendingCredit = $this->createSalesOrder($ctx['customer2'], $ctx['whSby'], $ctx['sales'], SalesOrderStatus::PendingCreditApproval, 'SO-DASH-004');
        $soDelivered = $this->createSalesOrder($ctx['customer1'], $ctx['whJkt'], $ctx['sales'], SalesOrderStatus::Delivered, 'SO-DASH-005');

        $siPosted = $this->createSalesInvoice(
            $soDelivered,
            $ctx['customer1'],
            $ctx['finance'],
            SalesInvoiceStatus::Unpaid,
            'SI-DASH-001',
            '2026-12-10',
            '2026-12-20',
            '1000000.00',
            '600000.00',
        );

        // Delivery Orders: 1 unbilled posted, 1 billed posted (active claim)
        DeliveryOrder::create([
            'delivery_number' => 'DO-DASH-001',
            'sales_order_id' => $soJktPartial->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'delivery_date' => '2026-12-12',
            'status' => DeliveryOrderStatus::Posted,
            'created_by' => $ctx['warehouseJkt']->id,
        ]);
        $doBilled = DeliveryOrder::create([
            'delivery_number' => 'DO-DASH-002',
            'sales_order_id' => $soDelivered->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'delivery_date' => '2026-12-10',
            'status' => DeliveryOrderStatus::Posted,
            'created_by' => $ctx['warehouseJkt']->id,
        ]);
        DB::table('sales_invoice_delivery_orders')->insert([
            'sales_invoice_id' => $siPosted->id,
            'delivery_order_id' => $doBilled->id,
            'is_active_claim' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Purchase Orders & Goods Receipts
        $poPending = $this->createPurchaseOrder($ctx['supplier1'], $ctx['whJkt'], $ctx['purchasing'], PurchaseOrderStatus::PendingApproval, 'PO-DASH-001');
        $poApproved = $this->createPurchaseOrder($ctx['supplier1'], $ctx['whSby'], $ctx['purchasing'], PurchaseOrderStatus::Approved, 'PO-DASH-002');
        $supInv = $this->createSupplierInvoice(
            $poApproved,
            $ctx['supplier1'],
            $ctx['finance'],
            SupplierInvoiceStatus::Unpaid,
            'PI-DASH-001',
            '2026-12-08',
            '2026-12-15',
            '400000.00',
        );

        GoodsReceipt::create([
            'receipt_number' => 'GR-DASH-001',
            'purchase_order_id' => $poPending->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'received_date' => '2026-12-11',
            'status' => GoodsReceiptStatus::Posted,
            'created_by' => $ctx['warehouseJkt']->id,
        ]);
        $grBilled = GoodsReceipt::create([
            'receipt_number' => 'GR-DASH-002',
            'purchase_order_id' => $poApproved->id,
            'warehouse_id' => $ctx['whSby']->id,
            'received_date' => '2026-12-08',
            'status' => GoodsReceiptStatus::Posted,
            'created_by' => $ctx['warehouseJkt']->id,
        ]);
        DB::table('supplier_invoice_goods_receipts')->insert([
            'supplier_invoice_id' => $supInv->id,
            'goods_receipt_id' => $grBilled->id,
            'is_active_claim' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Stock Opnames: 1 pending in JKT, 1 pending in SBY
        StockOpname::create([
            'opname_number' => 'OPN-DASH-001',
            'warehouse_id' => $ctx['whJkt']->id,
            'type' => StockOpnameType::PeriodicCount,
            'status' => StockOpnameStatus::PendingApproval,
            'counted_at' => '2026-12-20',
            'created_by' => $ctx['warehouseJkt']->id,
        ]);
        StockOpname::create([
            'opname_number' => 'OPN-DASH-002',
            'warehouse_id' => $ctx['whSby']->id,
            'type' => StockOpnameType::PeriodicCount,
            'status' => StockOpnameStatus::PendingApproval,
            'counted_at' => '2026-12-21',
            'created_by' => $ctx['warehouseJkt']->id,
        ]);

        // Stock Transfers: 1 shipped JKT->SBY, 1 shipped SBY->WH3 (outside JKT)
        $whBdg = Warehouse::factory()->create(['code' => 'WH-BDG-01', 'name' => 'Bandung Depot', 'is_active' => true]);
        StockTransfer::create([
            'transfer_number' => 'TRF-DASH-001',
            'source_warehouse_id' => $ctx['whJkt']->id,
            'destination_warehouse_id' => $ctx['whSby']->id,
            'status' => StockTransferStatus::Shipped,
            'created_by' => $ctx['warehouseJkt']->id,
        ]);
        StockTransfer::create([
            'transfer_number' => 'TRF-DASH-002',
            'source_warehouse_id' => $ctx['whSby']->id,
            'destination_warehouse_id' => $whBdg->id,
            'status' => StockTransferStatus::Shipped,
            'created_by' => $ctx['manager']->id,
        ]);
        // Draft transfer should not count as in-transit
        StockTransfer::create([
            'transfer_number' => 'TRF-DASH-003',
            'source_warehouse_id' => $ctx['whJkt']->id,
            'destination_warehouse_id' => $whBdg->id,
            'status' => StockTransferStatus::Draft,
            'created_by' => $ctx['warehouseJkt']->id,
        ]);

        // Keep reference to silence unused var notice
        $this->assertNotNull($soJktConfirmed);
        $this->assertNotNull($soSbyConfirmed);
        $this->assertNotNull($soPendingCredit);

        // 1. Super Admin sees everything including all 7 pending queues
        $this->actingAs($ctx['superAdmin'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('period', 'this_month')
                ->where('sales_kpis.net_sales_dpp', '1000000.00')
                ->where('sales_kpis.invoice_count', 1)
                ->where('sales_kpis.outstanding_ar', '1110000.00')
                ->where('sales_kpis.overdue_ar', '1110000.00')
                ->where('sales_kpis.overdue_count', 1)
                ->where('sales_kpis.margin.total_cogs', '600000.00')
                ->where('sales_kpis.margin.gross_profit', '400000.00')
                ->where('sales_kpis.margin.gross_margin_percent', '40.00')
                ->where('procurement_kpis.outstanding_ap', '444000.00')
                ->where('procurement_kpis.overdue_ap', '444000.00')
                ->where('procurement_kpis.overdue_count', 1)
                ->where('inventory_kpis.total_valuation', '1360000.00')
                ->where('inventory_kpis.low_stock_count', 2)
                ->where('inventory_kpis.out_of_stock_count', 3)
                ->has('monthly_trend', 6)
                ->where('monthly_trend.5.month_key', '2026-12')
                ->where('monthly_trend.5.sales_dpp', '1000000.00')
                ->where('monthly_trend.5.purchases_dpp', '400000.00')
                ->where('monthly_trend.5.gross_profit', '400000.00')
                ->has('top_customers', 1)
                ->where('top_customers.0.customer_name', 'PT Alpha Mandiri')
                ->has('stock_attention')
                ->has('pending_actions', 7)
                ->where('pending_actions.0.href', '/sales/sales-orders?status=pending_credit_approval')
                ->where('pending_actions.0.count', 1)
                ->where('pending_actions.1.href', '/sales/sales-orders?status=ready_to_deliver')
                ->where('pending_actions.1.count', 3)
                ->where('pending_actions.2.href', '/sales/delivery-orders?status=posted&billing_status=unbilled')
                ->where('pending_actions.2.count', 1)
                ->where('pending_actions.3.href', '/procurement/purchase-orders?status=pending_approval')
                ->where('pending_actions.3.count', 1)
                ->where('pending_actions.4.href', '/procurement/goods-receipts?status=posted&billing_status=unbilled')
                ->where('pending_actions.4.count', 1)
                ->where('pending_actions.5.href', '/inventory/stock-opnames?status=pending_approval')
                ->where('pending_actions.5.count', 2)
                ->where('pending_actions.6.href', '/inventory/transfers?status=shipped')
                ->where('pending_actions.6.count', 2)
            );

        // 2. Finance sees sales (with margin), procurement, inventory, and all 3 trend series
        $this->actingAs($ctx['finance'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sales_kpis.margin.gross_profit', '400000.00')
                ->where('procurement_kpis.outstanding_ap', '444000.00')
                ->where('inventory_kpis.total_valuation', '1360000.00')
                ->has('monthly_trend', 6)
                ->where('monthly_trend.5.sales_dpp', '1000000.00')
                ->where('monthly_trend.5.purchases_dpp', '400000.00')
                ->where('monthly_trend.5.gross_profit', '400000.00')
                ->has('top_customers', 1)
                ->has('stock_attention')
                ->has('pending_actions', 4) // approve-credit, sales-invoices.create, supplier-invoices.create, stock-transfers.view
            );

        // 3. Sales sees sales_kpis WITHOUT margin, no procurement, only sales_dpp series in trend, no total_cogs SQL leak
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($ctx['sales'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sales_kpis.net_sales_dpp', '1000000.00')
                ->where('sales_kpis.margin', null)
                ->where('procurement_kpis', null)
                ->has('monthly_trend', 6)
                ->where('monthly_trend.5.sales_dpp', '1000000.00')
                ->where('monthly_trend.5.purchases_dpp', null)
                ->where('monthly_trend.5.gross_profit', null)
                ->has('top_customers', 1)
                ->has('pending_actions', 0)
            );
        $salesQueries = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($salesQueries as $entry) {
            $this->assertStringNotContainsStringIgnoringCase('supplier_invoices', $entry['query']);
            $this->assertStringNotContainsStringIgnoringCase('total_cogs', $entry['query']);
        }

        // 4. Warehouse (scoped WH-JKT-01) sees only WH-JKT-01 inventory/attention/pending queues; zero finance queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($ctx['warehouseJkt'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sales_kpis', null)
                ->where('procurement_kpis', null)
                ->where('monthly_trend', null)
                ->where('top_customers', null)
                ->where('inventory_kpis.total_valuation', '200000.00')
                ->where('inventory_kpis.low_stock_count', 1)
                ->where('inventory_kpis.out_of_stock_count', 1)
                ->has('stock_attention', 2)
                ->where('stock_attention.0.warehouse_code', 'WH-JKT-01')
                ->where('stock_attention.0.sku', 'SKU-DASH-B')
                ->where('stock_attention.0.stock_status', 'out_of_stock')
                ->where('stock_attention.1.warehouse_code', 'WH-JKT-01')
                ->where('stock_attention.1.sku', 'SKU-DASH-A')
                ->where('stock_attention.1.stock_status', 'low_stock')
                ->has('pending_actions', 2)
                ->where('pending_actions.0.href', '/sales/sales-orders?status=ready_to_deliver')
                ->where('pending_actions.0.count', 2)
                ->where('pending_actions.1.href', '/inventory/transfers?status=shipped')
                ->where('pending_actions.1.count', 1)
            );
        $whQueries = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($whQueries as $entry) {
            $this->assertStringNotContainsStringIgnoringCase('sales_invoices', $entry['query']);
            $this->assertStringNotContainsStringIgnoringCase('supplier_invoices', $entry['query']);
        }

        // 5. Warehouse with zero assigned warehouses gets safe zero counts & empty attention
        $this->actingAs($ctx['warehouseNone'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('inventory_kpis.total_valuation', '0.00')
                ->where('inventory_kpis.low_stock_count', 0)
                ->where('inventory_kpis.out_of_stock_count', 0)
                ->has('stock_attention', 0)
                ->has('pending_actions', 2)
                ->where('pending_actions.0.count', 0)
                ->where('pending_actions.1.count', 0)
            );

        // 6. Purchasing sees procurement_kpis and only purchases_dpp in monthly_trend
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($ctx['purchasing'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sales_kpis', null)
                ->where('top_customers', null)
                ->where('procurement_kpis.outstanding_ap', '444000.00')
                ->has('monthly_trend', 6)
                ->where('monthly_trend.5.sales_dpp', null)
                ->where('monthly_trend.5.purchases_dpp', '400000.00')
                ->where('monthly_trend.5.gross_profit', null)
                ->has('pending_actions', 1)
                ->where('pending_actions.0.href', '/inventory/transfers?status=shipped')
            );
        $purchasingQueries = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($purchasingQueries as $entry) {
            $this->assertStringNotContainsStringIgnoringCase('sales_invoices', $entry['query']);
        }

        // 7. Custom Role with only customers.view gets HTTP 200, all blocks null, welcome_shortcuts non-empty, zero ERP queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($ctx['customCustomerViewer'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sales_kpis', null)
                ->where('procurement_kpis', null)
                ->where('inventory_kpis', null)
                ->where('monthly_trend', null)
                ->where('top_customers', null)
                ->where('stock_attention', null)
                ->has('pending_actions', 0)
                ->has('welcome_shortcuts', 1)
                ->where('welcome_shortcuts.0.label', 'Customers')
                ->where('welcome_shortcuts.0.href', '/master/customers')
            );
        $customQueries = DB::getQueryLog();
        DB::disableQueryLog();
        foreach ($customQueries as $entry) {
            $this->assertStringNotContainsStringIgnoringCase('sales_invoices', $entry['query']);
            $this->assertStringNotContainsStringIgnoringCase('supplier_invoices', $entry['query']);
            $this->assertStringNotContainsStringIgnoringCase('inventory_stocks', $entry['query']);
        }
    }

    public function test_dashboard_period_filters_and_live_snapshot_metrics_are_accurate(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));
        $ctx = $this->seedRoleContext();

        InventoryStock::create([
            'warehouse_id' => $ctx['whJkt']->id,
            'product_id' => $ctx['productA']->id,
            'qty_on_hand' => 15,
            'average_cost' => '50000.00',
        ]);

        // 6 distinct customers to verify Top 5 cap on YTD
        $customers = [
            $ctx['customer1'],
            $ctx['customer2'],
            Customer::factory()->create(['code' => 'CUST-D03', 'name' => 'Customer Three']),
            Customer::factory()->create(['code' => 'CUST-D04', 'name' => 'Customer Four']),
            Customer::factory()->create(['code' => 'CUST-D05', 'name' => 'Customer Five']),
            Customer::factory()->create(['code' => 'CUST-D06', 'name' => 'Customer Six']),
        ];

        $so = $this->createSalesOrder($customers[0], $ctx['whJkt'], $ctx['sales'], SalesOrderStatus::Delivered, 'SO-PER-001');
        $this->createSalesOrder($customers[0], $ctx['whJkt'], $ctx['sales'], SalesOrderStatus::PendingCreditApproval, 'SO-PER-002');
        $po = $this->createPurchaseOrder($ctx['supplier1'], $ctx['whJkt'], $ctx['purchasing'], PurchaseOrderStatus::Approved, 'PO-PER-001');

        // Current month (2026-12-10): in this_month, last_30_days, this_quarter, ytd — unpaid & NOT overdue
        $this->createSalesInvoice($so, $customers[0], $ctx['finance'], SalesInvoiceStatus::Unpaid, 'SI-PER-DEC', '2026-12-10', '2027-01-10', '1000000.00', '600000.00', '0.00', '10.00');
        // Late Nov (2026-11-30): in last_30_days (starts 2026-11-29), this_quarter, ytd; NOT in this_month — partially paid & overdue
        $this->createSalesInvoice($so, $customers[1], $ctx['finance'], SalesInvoiceStatus::PartiallyPaid, 'SI-PER-NOV', '2026-11-30', '2026-12-15', '2000000.00', '1100000.00', '500000.00', '10.00');
        // Oct (2026-10-15): T-2 months, in this_quarter & ytd; NOT in last_30_days or this_month — negative gross profit!
        $this->createSalesInvoice($so, $customers[2], $ctx['finance'], SalesInvoiceStatus::Paid, 'SI-PER-OCT', '2026-10-15', '2026-11-15', '500000.00', '700000.00', '550000.00', '10.00');
        // Jan (2026-01-20): only in ytd (and outside 6-month trend window)
        $this->createSalesInvoice($so, $customers[3], $ctx['finance'], SalesInvoiceStatus::Paid, 'SI-PER-JAN1', '2026-01-20', '2026-02-20', '300000.00', '100000.00', '330000.00', '10.00');
        $this->createSalesInvoice($so, $customers[4], $ctx['finance'], SalesInvoiceStatus::Paid, 'SI-PER-JAN2', '2026-01-21', '2026-02-21', '400000.00', '200000.00', '440000.00', '10.00');
        $this->createSalesInvoice($so, $customers[5], $ctx['finance'], SalesInvoiceStatus::Paid, 'SI-PER-JAN3', '2026-01-22', '2026-02-22', '100000.00', '50000.00', '110000.00', '10.00');

        // Non-posted invoices MUST be excluded everywhere
        $this->createSalesInvoice($so, $customers[0], $ctx['finance'], SalesInvoiceStatus::Draft, 'SI-PER-DRAFT', '2026-12-12', '2026-12-15', '9999999.00', '1000.00');
        $this->createSalesInvoice($so, $customers[0], $ctx['finance'], SalesInvoiceStatus::Cancelled, 'SI-PER-CAN', '2026-12-12', '2026-12-15', '8888888.00', '1000.00');
        $this->createSalesInvoice($so, $customers[0], $ctx['finance'], SalesInvoiceStatus::Void, 'SI-PER-VOID', '2026-12-12', '2026-12-15', '7777777.00', '1000.00');

        // Supplier invoices (T-1 month overdue + current month unpaid + draft excluded)
        $this->createSupplierInvoice($po, $ctx['supplier1'], $ctx['finance'], SupplierInvoiceStatus::Paid, 'PI-PER-NOV', '2026-11-10', '2026-12-01', '800000.00', '880000.00', '10.00');
        $this->createSupplierInvoice($po, $ctx['supplier1'], $ctx['finance'], SupplierInvoiceStatus::Unpaid, 'PI-PER-DEC', '2026-12-05', '2026-12-20', '300000.00', '0.00', '10.00');
        $this->createSupplierInvoice($po, $ctx['supplier1'], $ctx['finance'], SupplierInvoiceStatus::Void, 'PI-PER-VOID', '2026-12-05', '2026-12-10', '5000000.00', '0.00', '10.00');

        // Expected live snapshot values (identical across all 4 periods):
        // AR: SI-PER-DEC (1,100,000 unpaid, not overdue) + SI-PER-NOV (2,200,000 - 500,000 = 1,700,000 overdue) = 2,800,000.00
        // AP: PI-PER-DEC (330,000 unpaid & overdue) = 330,000.00
        $assertLiveSnapshot = function (Assert $page): Assert {
            return $page
                ->where('sales_kpis.outstanding_ar', '2800000.00')
                ->where('sales_kpis.overdue_ar', '1700000.00')
                ->where('sales_kpis.overdue_count', 1)
                ->where('procurement_kpis.outstanding_ap', '330000.00')
                ->where('procurement_kpis.overdue_ap', '330000.00')
                ->where('procurement_kpis.overdue_count', 1)
                ->where('inventory_kpis.total_valuation', '750000.00')
                ->where('pending_actions.0.count', 1)
                ->has('monthly_trend', 6)
                ->where('monthly_trend.0.month_key', '2026-07')
                ->where('monthly_trend.0.sales_dpp', '0.00')
                ->where('monthly_trend.3.month_key', '2026-10')
                ->where('monthly_trend.3.sales_dpp', '500000.00')
                ->where('monthly_trend.3.gross_profit', '-200000.00')
                ->where('monthly_trend.4.month_key', '2026-11')
                ->where('monthly_trend.4.sales_dpp', '2000000.00')
                ->where('monthly_trend.4.purchases_dpp', '800000.00')
                ->where('monthly_trend.4.gross_profit', '900000.00')
                ->where('monthly_trend.5.month_key', '2026-12')
                ->where('monthly_trend.5.sales_dpp', '1000000.00')
                ->where('monthly_trend.5.purchases_dpp', '300000.00')
                ->where('monthly_trend.5.gross_profit', '400000.00');
        };

        // Invalid period falls back safely to this_month
        $this->actingAs($ctx['superAdmin'])
            ->get('/dashboard?period=bogus_value')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $assertLiveSnapshot($page)
                ->where('period', 'this_month')
                ->where('period_range.start', '2026-12-01')
                ->where('period_range.end', '2026-12-28')
                ->where('sales_kpis.net_sales_dpp', '1000000.00')
                ->where('sales_kpis.invoice_count', 1)
                ->where('sales_kpis.margin.gross_profit', '400000.00')
                ->where('sales_kpis.margin.gross_margin_percent', '40.00')
                ->has('top_customers', 1)
            );

        // last_30_days (2026-11-29 to 2026-12-28)
        $this->actingAs($ctx['superAdmin'])
            ->get('/dashboard?period=last_30_days')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $assertLiveSnapshot($page)
                ->where('period', 'last_30_days')
                ->where('period_range.start', '2026-11-29')
                ->where('period_range.end', '2026-12-28')
                ->where('sales_kpis.net_sales_dpp', '3000000.00')
                ->where('sales_kpis.invoice_count', 2)
                ->where('sales_kpis.margin.total_cogs', '1700000.00')
                ->where('sales_kpis.margin.gross_profit', '1300000.00')
                ->where('sales_kpis.margin.gross_margin_percent', '43.33')
                ->has('top_customers', 2)
                ->where('top_customers.0.customer_name', 'CV Beta Sentosa')
                ->where('top_customers.0.net_sales_dpp', '2000000.00')
            );

        // this_quarter (2026-10-01 to 2026-12-28)
        $this->actingAs($ctx['superAdmin'])
            ->get('/dashboard?period=this_quarter')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $assertLiveSnapshot($page)
                ->where('period', 'this_quarter')
                ->where('period_range.start', '2026-10-01')
                ->where('period_range.end', '2026-12-28')
                ->where('sales_kpis.net_sales_dpp', '3500000.00')
                ->where('sales_kpis.invoice_count', 3)
                ->where('sales_kpis.margin.total_cogs', '2400000.00')
                ->where('sales_kpis.margin.gross_profit', '1100000.00')
                ->where('sales_kpis.margin.gross_margin_percent', '31.43')
                ->has('top_customers', 3)
            );

        // ytd (2026-01-01 to 2026-12-28), Top 5 cap enforced
        $this->actingAs($ctx['superAdmin'])
            ->get('/dashboard?period=ytd')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $assertLiveSnapshot($page)
                ->where('period', 'ytd')
                ->where('period_range.start', '2026-01-01')
                ->where('period_range.end', '2026-12-28')
                ->where('sales_kpis.net_sales_dpp', '4300000.00')
                ->where('sales_kpis.invoice_count', 6)
                ->where('sales_kpis.margin.total_cogs', '2750000.00')
                ->where('sales_kpis.margin.gross_profit', '1550000.00')
                ->where('sales_kpis.margin.gross_margin_percent', '36.05')
                ->has('top_customers', 5)
                ->where('top_customers.4.net_sales_dpp', '300000.00')
            );
    }

    public function test_dashboard_zero_activity_returns_safe_defaults(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));
        $ctx = $this->seedRoleContext();

        $this->actingAs($ctx['superAdmin'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('sales_kpis.net_sales_dpp', '0.00')
                ->where('sales_kpis.invoice_count', 0)
                ->where('sales_kpis.outstanding_ar', '0.00')
                ->where('sales_kpis.overdue_ar', '0.00')
                ->where('sales_kpis.overdue_count', 0)
                ->where('sales_kpis.margin.total_cogs', '0.00')
                ->where('sales_kpis.margin.gross_profit', '0.00')
                ->where('sales_kpis.margin.gross_margin_percent', null)
                ->where('procurement_kpis.outstanding_ap', '0.00')
                ->has('monthly_trend', 6)
                ->where('monthly_trend.0.sales_dpp', '0.00')
                ->where('monthly_trend.0.purchases_dpp', '0.00')
                ->where('monthly_trend.0.gross_profit', '0.00')
                ->where('monthly_trend.5.sales_dpp', '0.00')
                ->where('monthly_trend.5.purchases_dpp', '0.00')
                ->where('monthly_trend.5.gross_profit', '0.00')
                ->has('top_customers', 0)
            );
    }
}
