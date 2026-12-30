<?php

namespace Tests\Feature\Admin;

use App\Enums\DeliveryOrderStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\Carbon;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PrivilegeCeilingAndScopingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{
     *     whA: Warehouse,
     *     whB: Warehouse,
     *     customerA: Customer,
     *     customerB: Customer,
     *     supplierA: Supplier,
     *     supplierB: Supplier,
     *     scopedExec: User,
     *     allAccessExec: User,
     *     zeroWhExec: User
     * }
     */
    private function seedDashboardDataset(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-12-28 10:00:00'));
        $this->seed(RoleAndPermissionSeeder::class);

        $whA = Warehouse::factory()->create(['code' => 'WH-A', 'name' => 'Warehouse A', 'is_active' => true]);
        $whB = Warehouse::factory()->create(['code' => 'WH-B', 'name' => 'Warehouse B', 'is_active' => true]);

        $customerA = Customer::factory()->withCredit(50000000.00, 30)->create(['code' => 'CUST-A', 'name' => 'Alpha Corp']);
        $customerB = Customer::factory()->withCredit(50000000.00, 30)->create(['code' => 'CUST-B', 'name' => 'Beta Corp']);
        $supplierA = Supplier::factory()->create(['code' => 'SUP-A', 'name' => 'Supplier A']);
        $supplierB = Supplier::factory()->create(['code' => 'SUP-B', 'name' => 'Supplier B']);

        $execRole = Role::create(['name' => 'Branch Executive', 'guard_name' => 'web', 'is_system' => false]);
        $execRole->syncPermissions([
            SystemPermission::SalesInvoicesView->value,
            SystemPermission::SalesInvoicesViewMargin->value,
            SystemPermission::SalesInvoicesCreate->value,
            SystemPermission::SalesOrdersApproveCredit->value,
            SystemPermission::SupplierInvoicesView->value,
            SystemPermission::SupplierInvoicesCreate->value,
            SystemPermission::PurchaseOrdersApprove->value,
            SystemPermission::AuditLogsView->value,
        ]);

        $scopedExec = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $scopedExec->assignRole($execRole);
        $scopedExec->warehouses()->sync([$whA->id]);

        $allAccessExec = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $allAccessExec->assignRole($execRole);

        $zeroWhExec = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $zeroWhExec->assignRole($execRole);

        // WH-A Sales Orders & Invoices
        $soA = SalesOrder::create([
            'so_number' => 'SO-WHA-001',
            'customer_id' => $customerA->id,
            'warehouse_id' => $whA->id,
            'order_date' => '2026-12-01',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '1000000.00',
            'tax_amount' => '110000.00',
            'grand_total' => '1110000.00',
            'status' => SalesOrderStatus::Delivered,
            'created_by' => $allAccessExec->id,
        ]);
        SalesOrder::create([
            'so_number' => 'SO-WHA-PEND',
            'customer_id' => $customerA->id,
            'warehouse_id' => $whA->id,
            'order_date' => '2026-12-05',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '200000.00',
            'tax_amount' => '22000.00',
            'grand_total' => '222000.00',
            'status' => SalesOrderStatus::PendingCreditApproval,
            'created_by' => $allAccessExec->id,
        ]);
        SalesInvoice::create([
            'invoice_number' => 'SI-WHA-DEC',
            'sales_order_id' => $soA->id,
            'customer_id' => $customerA->id,
            'invoice_date' => '2026-12-10',
            'due_date' => '2026-12-20',
            'tax_rate' => '11.00',
            'subtotal' => '1000000.00',
            'tax_amount' => '110000.00',
            'grand_total' => '1110000.00',
            'total_cogs' => '600000.00',
            'paid_amount' => '110000.00',
            'status' => SalesInvoiceStatus::PartiallyPaid,
            'created_by' => $allAccessExec->id,
        ]);
        SalesInvoice::create([
            'invoice_number' => 'SI-WHA-NOV',
            'sales_order_id' => $soA->id,
            'customer_id' => $customerA->id,
            'invoice_date' => '2026-11-12',
            'due_date' => '2026-12-12',
            'tax_rate' => '11.00',
            'subtotal' => '400000.00',
            'tax_amount' => '44000.00',
            'grand_total' => '444000.00',
            'total_cogs' => '250000.00',
            'paid_amount' => '444000.00',
            'status' => SalesInvoiceStatus::Paid,
            'created_by' => $allAccessExec->id,
        ]);
        DeliveryOrder::create([
            'delivery_number' => 'DO-WHA-001',
            'sales_order_id' => $soA->id,
            'warehouse_id' => $whA->id,
            'delivery_date' => '2026-12-15',
            'status' => DeliveryOrderStatus::Posted,
            'created_by' => $allAccessExec->id,
        ]);

        // WH-B Sales Orders & Invoices
        $soB = SalesOrder::create([
            'so_number' => 'SO-WHB-001',
            'customer_id' => $customerB->id,
            'warehouse_id' => $whB->id,
            'order_date' => '2026-12-01',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '5000000.00',
            'tax_amount' => '550000.00',
            'grand_total' => '5550000.00',
            'status' => SalesOrderStatus::Delivered,
            'created_by' => $allAccessExec->id,
        ]);
        SalesOrder::create([
            'so_number' => 'SO-WHB-PEND-1',
            'customer_id' => $customerB->id,
            'warehouse_id' => $whB->id,
            'order_date' => '2026-12-06',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '300000.00',
            'tax_amount' => '33000.00',
            'grand_total' => '333000.00',
            'status' => SalesOrderStatus::PendingCreditApproval,
            'created_by' => $allAccessExec->id,
        ]);
        SalesOrder::create([
            'so_number' => 'SO-WHB-PEND-2',
            'customer_id' => $customerB->id,
            'warehouse_id' => $whB->id,
            'order_date' => '2026-12-07',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '300000.00',
            'tax_amount' => '33000.00',
            'grand_total' => '333000.00',
            'status' => SalesOrderStatus::PendingCreditApproval,
            'created_by' => $allAccessExec->id,
        ]);
        SalesInvoice::create([
            'invoice_number' => 'SI-WHB-DEC',
            'sales_order_id' => $soB->id,
            'customer_id' => $customerB->id,
            'invoice_date' => '2026-12-11',
            'due_date' => '2026-12-22',
            'tax_rate' => '11.00',
            'subtotal' => '5000000.00',
            'tax_amount' => '550000.00',
            'grand_total' => '5550000.00',
            'total_cogs' => '3000000.00',
            'paid_amount' => '0.00',
            'status' => SalesInvoiceStatus::Unpaid,
            'created_by' => $allAccessExec->id,
        ]);
        DeliveryOrder::create([
            'delivery_number' => 'DO-WHB-001',
            'sales_order_id' => $soB->id,
            'warehouse_id' => $whB->id,
            'delivery_date' => '2026-12-16',
            'status' => DeliveryOrderStatus::Posted,
            'created_by' => $allAccessExec->id,
        ]);
        DeliveryOrder::create([
            'delivery_number' => 'DO-WHB-002',
            'sales_order_id' => $soB->id,
            'warehouse_id' => $whB->id,
            'delivery_date' => '2026-12-17',
            'status' => DeliveryOrderStatus::Posted,
            'created_by' => $allAccessExec->id,
        ]);

        // WH-A Purchase Orders, Supplier Invoices & GRs
        $poA = PurchaseOrder::create([
            'po_number' => 'PO-WHA-001',
            'supplier_id' => $supplierA->id,
            'warehouse_id' => $whA->id,
            'order_date' => '2026-12-01',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '300000.00',
            'tax_amount' => '33000.00',
            'grand_total' => '333000.00',
            'status' => PurchaseOrderStatus::Approved,
            'created_by' => $allAccessExec->id,
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-WHA-PEND',
            'supplier_id' => $supplierA->id,
            'warehouse_id' => $whA->id,
            'order_date' => '2026-12-04',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '150000.00',
            'tax_amount' => '16500.00',
            'grand_total' => '166500.00',
            'status' => PurchaseOrderStatus::PendingApproval,
            'created_by' => $allAccessExec->id,
        ]);
        SupplierInvoice::create([
            'invoice_number' => 'PI-WHA-DEC',
            'supplier_invoice_number' => 'SUP-WHA-DEC',
            'purchase_order_id' => $poA->id,
            'supplier_id' => $supplierA->id,
            'invoice_date' => '2026-12-08',
            'due_date' => '2026-12-18',
            'tax_rate' => '11.00',
            'subtotal' => '300000.00',
            'tax_amount' => '33000.00',
            'grand_total' => '333000.00',
            'paid_amount' => '33000.00',
            'status' => SupplierInvoiceStatus::PartiallyPaid,
            'created_by' => $allAccessExec->id,
        ]);
        GoodsReceipt::create([
            'receipt_number' => 'GR-WHA-001',
            'purchase_order_id' => $poA->id,
            'warehouse_id' => $whA->id,
            'received_date' => '2026-12-09',
            'status' => GoodsReceiptStatus::Posted,
            'created_by' => $allAccessExec->id,
        ]);

        // WH-B Purchase Orders, Supplier Invoices & GRs
        $poB = PurchaseOrder::create([
            'po_number' => 'PO-WHB-001',
            'supplier_id' => $supplierB->id,
            'warehouse_id' => $whB->id,
            'order_date' => '2026-12-01',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '2000000.00',
            'tax_amount' => '220000.00',
            'grand_total' => '2220000.00',
            'status' => PurchaseOrderStatus::Approved,
            'created_by' => $allAccessExec->id,
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-WHB-PEND-1',
            'supplier_id' => $supplierB->id,
            'warehouse_id' => $whB->id,
            'order_date' => '2026-12-05',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '200000.00',
            'tax_amount' => '22000.00',
            'grand_total' => '222000.00',
            'status' => PurchaseOrderStatus::PendingApproval,
            'created_by' => $allAccessExec->id,
        ]);
        PurchaseOrder::create([
            'po_number' => 'PO-WHB-PEND-2',
            'supplier_id' => $supplierB->id,
            'warehouse_id' => $whB->id,
            'order_date' => '2026-12-06',
            'payment_terms_days' => 30,
            'tax_rate' => '11.00',
            'subtotal' => '200000.00',
            'tax_amount' => '22000.00',
            'grand_total' => '222000.00',
            'status' => PurchaseOrderStatus::PendingApproval,
            'created_by' => $allAccessExec->id,
        ]);
        SupplierInvoice::create([
            'invoice_number' => 'PI-WHB-DEC',
            'supplier_invoice_number' => 'SUP-WHB-DEC',
            'purchase_order_id' => $poB->id,
            'supplier_id' => $supplierB->id,
            'invoice_date' => '2026-12-09',
            'due_date' => '2026-12-19',
            'tax_rate' => '11.00',
            'subtotal' => '2000000.00',
            'tax_amount' => '220000.00',
            'grand_total' => '2220000.00',
            'paid_amount' => '0.00',
            'status' => SupplierInvoiceStatus::Unpaid,
            'created_by' => $allAccessExec->id,
        ]);
        GoodsReceipt::create([
            'receipt_number' => 'GR-WHB-001',
            'purchase_order_id' => $poB->id,
            'warehouse_id' => $whB->id,
            'received_date' => '2026-12-10',
            'status' => GoodsReceiptStatus::Posted,
            'created_by' => $allAccessExec->id,
        ]);
        GoodsReceipt::create([
            'receipt_number' => 'GR-WHB-002',
            'purchase_order_id' => $poB->id,
            'warehouse_id' => $whB->id,
            'received_date' => '2026-12-11',
            'status' => GoodsReceiptStatus::Posted,
            'created_by' => $allAccessExec->id,
        ]);

        return compact('whA', 'whB', 'customerA', 'customerB', 'supplierA', 'supplierB', 'scopedExec', 'allAccessExec', 'zeroWhExec');
    }

    public function test_dashboard_kpis_trends_top_customers_and_pending_actions_are_scoped_for_warehouse_user(): void
    {
        $ctx = $this->seedDashboardDataset();

        $this->actingAs($ctx['scopedExec'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('is_warehouse_scoped', true)
                ->where('sales_kpis.net_sales_dpp', '1000000.00')
                ->where('sales_kpis.invoice_count', 1)
                ->where('sales_kpis.outstanding_ar', '1000000.00')
                ->where('sales_kpis.overdue_ar', '1000000.00')
                ->where('sales_kpis.overdue_count', 1)
                ->where('sales_kpis.margin.total_cogs', '600000.00')
                ->where('sales_kpis.margin.gross_profit', '400000.00')
                ->where('procurement_kpis.outstanding_ap', '300000.00')
                ->where('procurement_kpis.overdue_ap', '300000.00')
                ->where('procurement_kpis.overdue_count', 1)
                ->where('monthly_trend.4.month_key', '2026-11')
                ->where('monthly_trend.4.sales_dpp', '400000.00')
                ->where('monthly_trend.4.gross_profit', '150000.00')
                ->where('monthly_trend.5.month_key', '2026-12')
                ->where('monthly_trend.5.sales_dpp', '1000000.00')
                ->where('monthly_trend.5.purchases_dpp', '300000.00')
                ->where('monthly_trend.5.gross_profit', '400000.00')
                ->has('top_customers', 1)
                ->where('top_customers.0.customer_name', 'Alpha Corp')
                ->where('top_customers.0.net_sales_dpp', '1000000.00')
                ->where('pending_actions', fn ($actions): bool => collect($actions)->pluck('count', 'key')->all() === [
                    'so_pending_credit_approval' => 1,
                    'unbilled_posted_dos' => 1,
                    'po_pending_approval' => 1,
                    'unbilled_posted_grs' => 1,
                ])
                ->where('welcome_shortcuts', fn ($shortcuts): bool => collect($shortcuts)->doesntContain('href', '/admin/audit-logs'))
            );

        // Zero assigned warehouses returns safe zeros without invalid WHERE IN () SQL
        $this->actingAs($ctx['zeroWhExec'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('is_warehouse_scoped', true)
                ->where('sales_kpis.net_sales_dpp', '0.00')
                ->where('sales_kpis.invoice_count', 0)
                ->where('sales_kpis.outstanding_ar', '0.00')
                ->where('procurement_kpis.outstanding_ap', '0.00')
                ->where('monthly_trend.5.sales_dpp', '0.00')
                ->where('monthly_trend.5.purchases_dpp', '0.00')
                ->has('top_customers', 0)
                ->where('pending_actions', fn ($actions): bool => collect($actions)->pluck('count', 'key')->all() === [
                    'so_pending_credit_approval' => 0,
                    'unbilled_posted_dos' => 0,
                    'po_pending_approval' => 0,
                    'unbilled_posted_grs' => 0,
                ])
            );
    }

    public function test_all_warehouse_user_receives_company_wide_dashboard_figures(): void
    {
        $ctx = $this->seedDashboardDataset();

        $this->actingAs($ctx['allAccessExec'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('is_warehouse_scoped', false)
                ->where('sales_kpis.net_sales_dpp', '6000000.00')
                ->where('sales_kpis.invoice_count', 2)
                ->where('sales_kpis.outstanding_ar', '6550000.00')
                ->where('procurement_kpis.outstanding_ap', '2520000.00')
                ->where('monthly_trend.5.sales_dpp', '6000000.00')
                ->where('monthly_trend.5.purchases_dpp', '2300000.00')
                ->has('top_customers', 2)
                ->where('top_customers.0.customer_name', 'Beta Corp')
                ->where('top_customers.1.customer_name', 'Alpha Corp')
                ->where('pending_actions', fn ($actions): bool => collect($actions)->pluck('count', 'key')->all() === [
                    'so_pending_credit_approval' => 3,
                    'unbilled_posted_dos' => 3,
                    'po_pending_approval' => 3,
                    'unbilled_posted_grs' => 3,
                ])
                ->where('welcome_shortcuts', fn ($shortcuts): bool => collect($shortcuts)->contains('href', '/admin/audit-logs'))
            );
    }

    public function test_audit_logs_endpoint_requires_all_warehouse_access(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $scopedAuditor = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $scopedAuditor->assignRole(SystemRole::OperationalManager->value);

        $globalAuditor = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $globalAuditor->assignRole(SystemRole::OperationalManager->value);

        $this->actingAs($scopedAuditor)
            ->get('/admin/audit-logs')
            ->assertForbidden();

        $this->actingAs($globalAuditor)
            ->get('/admin/audit-logs')
            ->assertOk();
    }

    public function test_user_index_hides_super_admins_all_warehouse_staff_and_other_warehouse_staff_from_scoped_actor(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whA = Warehouse::factory()->create(['code' => 'WH-A', 'is_active' => true]);
        $whB = Warehouse::factory()->create(['code' => 'WH-B', 'is_active' => true]);

        $actor = User::factory()->create(['name' => 'Actor WH-A', 'is_active' => true, 'has_all_warehouse_access' => false]);
        $actor->assignRole(SystemRole::OperationalManager->value);
        $actor->warehouses()->sync([$whA->id]);

        $superAdmin = User::factory()->create(['name' => 'Root Super Admin', 'is_active' => true, 'has_all_warehouse_access' => false]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $allWarehouseStaff = User::factory()->create(['name' => 'Global Staff', 'is_active' => true, 'has_all_warehouse_access' => true]);
        $allWarehouseStaff->assignRole(SystemRole::Sales->value);

        $whBStaff = User::factory()->create(['name' => 'WH-B Staff', 'is_active' => true, 'has_all_warehouse_access' => false]);
        $whBStaff->assignRole(SystemRole::Warehouse->value);
        $whBStaff->warehouses()->sync([$whB->id]);

        $mixedStaff = User::factory()->create(['name' => 'Mixed Staff', 'is_active' => true, 'has_all_warehouse_access' => false]);
        $mixedStaff->assignRole(SystemRole::Warehouse->value);
        $mixedStaff->warehouses()->sync([$whA->id, $whB->id]);

        $whAStaff = User::factory()->create(['name' => 'WH-A Staff', 'is_active' => true, 'has_all_warehouse_access' => false]);
        $whAStaff->assignRole(SystemRole::Warehouse->value);
        $whAStaff->warehouses()->sync([$whA->id]);

        $this->actingAs($actor)
            ->get('/admin/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('users.data', function ($rows) use ($actor, $whAStaff): bool {
                    $ids = collect($rows)->pluck('id')->sort()->values()->all();
                    $expected = collect([$actor->id, $whAStaff->id])->sort()->values()->all();

                    return $ids === $expected;
                })
            );

        // Actor with zero assigned warehouses sees only self
        $zeroActor = User::factory()->create(['name' => 'Zero WH Actor', 'is_active' => true, 'has_all_warehouse_access' => false]);
        $zeroActor->assignRole(SystemRole::OperationalManager->value);

        $unassignedStaff = User::factory()->create(['name' => 'Unassigned Staff', 'is_active' => true, 'has_all_warehouse_access' => false]);
        $unassignedStaff->assignRole(SystemRole::Warehouse->value);

        $this->actingAs($zeroActor)
            ->get('/admin/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('users.data', fn ($rows): bool => collect($rows)->pluck('id')->all() === [$zeroActor->id])
            );
    }

    public function test_non_super_admin_cannot_change_own_role_assign_higher_role_or_see_higher_roles_in_dropdown(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $actor = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $actor->assignRole(SystemRole::OperationalManager->value);
        $actor->givePermissionTo([
            SystemPermission::UsersCreate->value,
            SystemPermission::UsersUpdate->value,
        ]);

        $salesStaff = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $salesStaff->assignRole(SystemRole::Sales->value);

        $higherCustomRole = Role::create(['name' => 'Billing Specialist', 'guard_name' => 'web', 'is_system' => false]);
        $higherCustomRole->syncPermissions([SystemPermission::SalesInvoicesCreate->value]);

        // Dropdown excludes Super Admin, Finance, and higher custom role
        $this->actingAs($actor)
            ->get('/admin/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('roles', function ($roles): bool {
                    $list = collect($roles)->all();

                    return ! in_array(SystemRole::SuperAdmin->value, $list, true)
                        && ! in_array(SystemRole::Finance->value, $list, true)
                        && ! in_array('Billing Specialist', $list, true)
                        && in_array(SystemRole::Sales->value, $list, true)
                        && in_array(SystemRole::Purchasing->value, $list, true)
                        && in_array(SystemRole::Warehouse->value, $list, true);
                })
            );

        // Cannot store user with role exceeding actor permissions
        $this->actingAs($actor)
            ->postJson('/admin/users', [
                'name' => 'Unauthorized Finance',
                'email' => 'unauth.finance@titanium-erp.test',
                'role' => SystemRole::Finance->value,
                'password' => 'TempPass123!',
            ])
            ->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'unauth.finance@titanium-erp.test']);

        // Cannot update user to role exceeding actor permissions
        $this->actingAs($actor)
            ->putJson("/admin/users/{$salesStaff->id}", [
                'name' => $salesStaff->name,
                'email' => $salesStaff->email,
                'role' => 'Billing Specialist',
            ])
            ->assertForbidden();
        $this->assertSame([SystemRole::Sales->value], $salesStaff->fresh()->getRoleNames()->all());

        // Cannot change own role to higher role (403)
        $this->actingAs($actor)
            ->putJson("/admin/users/{$actor->id}", [
                'name' => $actor->name,
                'email' => $actor->email,
                'role' => SystemRole::Finance->value,
            ])
            ->assertForbidden();
        $this->assertSame([SystemRole::OperationalManager->value], $actor->fresh()->getRoleNames()->all());

        // Cannot change own role even to a lower role (422)
        $this->actingAs($actor)
            ->putJson("/admin/users/{$actor->id}", [
                'name' => $actor->name,
                'email' => $actor->email,
                'role' => SystemRole::Sales->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('role');
        $this->assertSame([SystemRole::OperationalManager->value], $actor->fresh()->getRoleNames()->all());

        // Updating own non-role profile fields remains allowed
        $this->actingAs($actor)
            ->put("/admin/users/{$actor->id}", [
                'name' => 'Updated Manager Name',
                'email' => $actor->email,
                'role' => SystemRole::OperationalManager->value,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('Updated Manager Name', $actor->fresh()->name);
    }

    public function test_non_super_admin_gets_forbidden_mutating_existing_user_with_higher_privileged_role(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $actor = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $actor->assignRole(SystemRole::OperationalManager->value);
        $actor->givePermissionTo([
            SystemPermission::UsersUpdate->value,
        ]);

        $financeUser = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => 'FinanceOriginal123!',
            'has_all_warehouse_access' => true,
        ]);
        $financeUser->assignRole(SystemRole::Finance->value);

        $directPermUser = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => 'SalesOriginal123!',
            'has_all_warehouse_access' => true,
        ]);
        $directPermUser->assignRole(SystemRole::Sales->value);
        $directPermUser->givePermissionTo(SystemPermission::SupplierInvoicesCreate->value);

        foreach ([$financeUser, $directPermUser] as $target) {
            $originalRole = $target->getRoleNames()->first();
            $originalPassword = $target->password;

            $this->actingAs($actor)
                ->putJson("/admin/users/{$target->id}", [
                    'name' => 'Hijacked Name',
                    'email' => $target->email,
                    'role' => $originalRole,
                ])
                ->assertForbidden();

            $this->actingAs($actor)
                ->putJson("/admin/users/{$target->id}", [
                    'name' => 'Downgraded Name',
                    'email' => $target->email,
                    'role' => SystemRole::Sales->value,
                ])
                ->assertForbidden();

            $this->actingAs($actor)
                ->patchJson("/admin/users/{$target->id}/toggle-status")
                ->assertForbidden();

            $this->actingAs($actor)
                ->postJson("/admin/users/{$target->id}/reset-password", [
                    'password' => 'TakeoverPass999!',
                    'password_confirmation' => 'TakeoverPass999!',
                ])
                ->assertForbidden();

            $fresh = $target->fresh();
            $this->assertTrue($fresh->is_active);
            $this->assertFalse($fresh->must_change_password);
            $this->assertSame($originalRole, $fresh->getRoleNames()->first());
            $this->assertSame($originalPassword, $fresh->password);
        }

        $this->assertTrue(Hash::check('FinanceOriginal123!', $financeUser->fresh()->password));
    }

    public function test_non_super_admin_role_manager_cannot_assign_unheld_permissions_or_manage_own_or_higher_roles(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $actor = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $actor->assignRole(SystemRole::OperationalManager->value);
        $actor->givePermissionTo(SystemPermission::RolesManage->value);

        $ownRole = Role::where('name', SystemRole::OperationalManager->value)->firstOrFail();
        $superAdminRole = Role::where('name', SystemRole::SuperAdmin->value)->firstOrFail();

        $lowerRole = Role::create(['name' => 'Customer Reader', 'guard_name' => 'web', 'is_system' => false]);
        $lowerRole->syncPermissions([SystemPermission::CustomersView->value]);

        $higherRole = Role::create(['name' => 'AP Poster', 'guard_name' => 'web', 'is_system' => false]);
        $higherRole->syncPermissions([SystemPermission::SupplierInvoicesCreate->value]);

        // Blocked: creating role with unheld permission
        $this->actingAs($actor)
            ->postJson('/admin/roles', [
                'name' => 'Escalated Role',
                'permissions' => [SystemPermission::SalesInvoicesCreate->value],
            ])
            ->assertForbidden();
        $this->assertDatabaseMissing('roles', ['name' => 'Escalated Role']);

        // Blocked: updating lower role to add unheld permission
        $this->actingAs($actor)
            ->putJson("/admin/roles/{$lowerRole->id}", [
                'name' => 'Customer Reader',
                'permissions' => [SystemPermission::CustomersView->value, SystemPermission::SalesInvoicesCreate->value],
            ])
            ->assertForbidden();
        $this->assertSame([SystemPermission::CustomersView->value], $lowerRole->fresh()->permissions->pluck('name')->all());

        // Blocked: modifying or deleting own role
        $this->actingAs($actor)
            ->putJson("/admin/roles/{$ownRole->id}", [
                'name' => $ownRole->name,
                'permissions' => [SystemPermission::CustomersView->value],
            ])
            ->assertForbidden();
        $this->actingAs($actor)
            ->deleteJson("/admin/roles/{$ownRole->id}")
            ->assertForbidden();

        // Blocked: updating or deleting role with higher permissions
        $this->actingAs($actor)
            ->putJson("/admin/roles/{$higherRole->id}", [
                'name' => 'AP Poster',
                'permissions' => [SystemPermission::CustomersView->value],
            ])
            ->assertForbidden();
        $this->actingAs($actor)
            ->deleteJson("/admin/roles/{$higherRole->id}")
            ->assertForbidden();
        $this->assertDatabaseHas('roles', ['id' => $higherRole->id]);

        // Blocked: updating or deleting Super Admin role
        $this->actingAs($actor)
            ->putJson("/admin/roles/{$superAdminRole->id}", [
                'name' => $superAdminRole->name,
                'permissions' => [SystemPermission::CustomersView->value],
            ])
            ->assertForbidden();
        $this->actingAs($actor)
            ->deleteJson("/admin/roles/{$superAdminRole->id}")
            ->assertForbidden();

        // Allowed: create, update, delete role strictly within actor permissions
        $this->actingAs($actor)
            ->post('/admin/roles', [
                'name' => 'Catalog Helper',
                'permissions' => [SystemPermission::ProductsView->value],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->actingAs($actor)
            ->put("/admin/roles/{$lowerRole->id}", [
                'name' => 'Catalog Reader',
                'permissions' => [SystemPermission::CustomersView->value, SystemPermission::ProductsView->value],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame('Catalog Reader', $lowerRole->fresh()->name);

        $this->actingAs($actor)
            ->delete("/admin/roles/{$lowerRole->id}")
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('roles', ['id' => $lowerRole->id]);
    }
}
