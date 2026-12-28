<?php

namespace Tests\Feature\Core;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class RbacFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_system_roles_and_default_permission_matrix_idempotently(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertCount(6, Role::where('is_system', true)->get());

        $manager = User::factory()->create();
        $manager->assignRole(SystemRole::OperationalManager->value);

        $this->assertTrue($manager->can(SystemPermission::UsersView->value));
        $this->assertTrue($manager->can(SystemPermission::RolesView->value));
        $this->assertTrue($manager->can(SystemPermission::CompanyProfileView->value));
        $this->assertTrue($manager->can(SystemPermission::AuditLogsView->value));
        $this->assertFalse($manager->can(SystemPermission::UsersCreate->value));
        $this->assertFalse($manager->can(SystemPermission::RolesManage->value));

        $finance = User::factory()->create();
        $finance->assignRole(SystemRole::Finance->value);
        $this->assertTrue($finance->can(SystemPermission::CompanyProfileView->value));
        $this->assertFalse($finance->can(SystemPermission::AuditLogsView->value));
    }

    public function test_super_admin_bypasses_all_permission_checks_and_user_erp_defaults_apply(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        $this->assertTrue($admin->is_active);
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Gate::forUser($admin)->allows(SystemPermission::UsersCreate->value));
        $this->assertTrue(Gate::forUser($admin)->allows('any.future.permission'));
    }

    public function test_module_2_permissions_and_default_role_matrix_match_spec(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertCount(70, SystemPermission::cases());

        $grouped = SystemPermission::grouped();
        $this->assertSame(
            [
                'Users',
                'Roles',
                'Company Profile',
                'Audit Logs',
                'Warehouses',
                'Categories',
                'Units of Measure',
                'Products',
                'Suppliers',
                'Customers',
                'Inventory Stocks',
                'Stock Movements',
                'Stock Transfers',
                'Stock Opnames',
                'Purchase Orders',
                'Goods Receipts',
                'Supplier Invoices',
                'Supplier Payments',
                'Sales Orders',
                'Delivery Orders',
                'Sales Invoices',
                'Customer Payments',
            ],
            array_keys($grouped),
        );

        $groupedNames = [];
        foreach ($grouped as $items) {
            foreach ($items as $item) {
                $groupedNames[] = $item['name'];
            }
        }
        $this->assertSame(SystemPermission::values(), $groupedNames);

        $manager = User::factory()->create();
        $manager->assignRole(SystemRole::OperationalManager->value);
        $this->assertTrue($manager->can(SystemPermission::UsersView->value));
        $this->assertTrue($manager->can(SystemPermission::RolesView->value));
        $this->assertTrue($manager->can(SystemPermission::CompanyProfileView->value));
        $this->assertTrue($manager->can(SystemPermission::AuditLogsView->value));
        $this->assertTrue($manager->can(SystemPermission::WarehousesView->value));
        $this->assertTrue($manager->can(SystemPermission::WarehousesCreate->value));
        $this->assertTrue($manager->can(SystemPermission::WarehousesUpdate->value));
        $this->assertTrue($manager->can(SystemPermission::CategoriesView->value));
        $this->assertTrue($manager->can(SystemPermission::CategoriesCreate->value));
        $this->assertTrue($manager->can(SystemPermission::CategoriesUpdate->value));
        $this->assertTrue($manager->can(SystemPermission::UomsView->value));
        $this->assertTrue($manager->can(SystemPermission::UomsCreate->value));
        $this->assertTrue($manager->can(SystemPermission::UomsUpdate->value));
        $this->assertTrue($manager->can(SystemPermission::ProductsView->value));
        $this->assertTrue($manager->can(SystemPermission::ProductsCreate->value));
        $this->assertTrue($manager->can(SystemPermission::ProductsUpdate->value));
        $this->assertTrue($manager->can(SystemPermission::SuppliersView->value));
        $this->assertTrue($manager->can(SystemPermission::SuppliersCreate->value));
        $this->assertTrue($manager->can(SystemPermission::SuppliersUpdate->value));
        $this->assertTrue($manager->can(SystemPermission::CustomersView->value));
        $this->assertTrue($manager->can(SystemPermission::CustomersCreate->value));
        $this->assertTrue($manager->can(SystemPermission::CustomersUpdate->value));
        $this->assertTrue($manager->can(SystemPermission::CustomersManageCredit->value));
        $this->assertFalse($manager->can(SystemPermission::UsersCreate->value));
        $this->assertFalse($manager->can(SystemPermission::RolesManage->value));

        $purchasing = User::factory()->create();
        $purchasing->assignRole(SystemRole::Purchasing->value);
        $this->assertTrue($purchasing->can(SystemPermission::WarehousesView->value));
        $this->assertTrue($purchasing->can(SystemPermission::CategoriesView->value));
        $this->assertTrue($purchasing->can(SystemPermission::CategoriesCreate->value));
        $this->assertTrue($purchasing->can(SystemPermission::CategoriesUpdate->value));
        $this->assertTrue($purchasing->can(SystemPermission::UomsView->value));
        $this->assertTrue($purchasing->can(SystemPermission::UomsCreate->value));
        $this->assertTrue($purchasing->can(SystemPermission::UomsUpdate->value));
        $this->assertTrue($purchasing->can(SystemPermission::ProductsView->value));
        $this->assertTrue($purchasing->can(SystemPermission::ProductsCreate->value));
        $this->assertTrue($purchasing->can(SystemPermission::ProductsUpdate->value));
        $this->assertTrue($purchasing->can(SystemPermission::SuppliersView->value));
        $this->assertTrue($purchasing->can(SystemPermission::SuppliersCreate->value));
        $this->assertTrue($purchasing->can(SystemPermission::SuppliersUpdate->value));
        $this->assertFalse($purchasing->can(SystemPermission::WarehousesCreate->value));
        $this->assertFalse($purchasing->can(SystemPermission::WarehousesUpdate->value));
        $this->assertFalse($purchasing->can(SystemPermission::CustomersView->value));
        $this->assertFalse($purchasing->can(SystemPermission::CustomersManageCredit->value));

        $warehouse = User::factory()->create();
        $warehouse->assignRole(SystemRole::Warehouse->value);
        $this->assertTrue($warehouse->can(SystemPermission::WarehousesView->value));
        $this->assertTrue($warehouse->can(SystemPermission::CategoriesView->value));
        $this->assertTrue($warehouse->can(SystemPermission::UomsView->value));
        $this->assertTrue($warehouse->can(SystemPermission::ProductsView->value));
        $this->assertTrue($warehouse->can(SystemPermission::SuppliersView->value));
        $this->assertTrue($warehouse->can(SystemPermission::CustomersView->value));
        $this->assertFalse($warehouse->can(SystemPermission::WarehousesCreate->value));
        $this->assertFalse($warehouse->can(SystemPermission::WarehousesUpdate->value));
        $this->assertFalse($warehouse->can(SystemPermission::CategoriesCreate->value));
        $this->assertFalse($warehouse->can(SystemPermission::UomsCreate->value));
        $this->assertFalse($warehouse->can(SystemPermission::ProductsCreate->value));
        $this->assertFalse($warehouse->can(SystemPermission::SuppliersCreate->value));
        $this->assertFalse($warehouse->can(SystemPermission::CustomersCreate->value));
        $this->assertFalse($warehouse->can(SystemPermission::CustomersManageCredit->value));

        $sales = User::factory()->create();
        $sales->assignRole(SystemRole::Sales->value);
        $this->assertTrue($sales->can(SystemPermission::WarehousesView->value));
        $this->assertTrue($sales->can(SystemPermission::CategoriesView->value));
        $this->assertTrue($sales->can(SystemPermission::UomsView->value));
        $this->assertTrue($sales->can(SystemPermission::ProductsView->value));
        $this->assertTrue($sales->can(SystemPermission::CustomersView->value));
        $this->assertTrue($sales->can(SystemPermission::CustomersCreate->value));
        $this->assertTrue($sales->can(SystemPermission::CustomersUpdate->value));
        $this->assertFalse($sales->can(SystemPermission::CustomersManageCredit->value));
        $this->assertFalse($sales->can(SystemPermission::SuppliersView->value));
        $this->assertFalse($sales->can(SystemPermission::ProductsCreate->value));

        $finance = User::factory()->create();
        $finance->assignRole(SystemRole::Finance->value);
        $this->assertTrue($finance->can(SystemPermission::CompanyProfileView->value));
        $this->assertTrue($finance->can(SystemPermission::WarehousesView->value));
        $this->assertTrue($finance->can(SystemPermission::ProductsView->value));
        $this->assertTrue($finance->can(SystemPermission::SuppliersView->value));
        $this->assertTrue($finance->can(SystemPermission::CustomersView->value));
        $this->assertTrue($finance->can(SystemPermission::CustomersManageCredit->value));
        $this->assertFalse($finance->can(SystemPermission::CustomersCreate->value));
        $this->assertFalse($finance->can(SystemPermission::CustomersUpdate->value));
        $this->assertFalse($finance->can(SystemPermission::CategoriesView->value));
        $this->assertFalse($finance->can(SystemPermission::UomsView->value));
    }

    public function test_module_3_permissions_and_default_role_matrix_match_spec(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertCount(70, SystemPermission::cases());
        $this->assertArrayHasKey('Inventory Stocks', SystemPermission::grouped());
        $this->assertArrayHasKey('Stock Movements', SystemPermission::grouped());
        $this->assertArrayHasKey('Stock Transfers', SystemPermission::grouped());
        $this->assertArrayHasKey('Stock Opnames', SystemPermission::grouped());

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::InventoryStocksView->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockMovementsView->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockTransfersView->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockTransfersCreate->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockTransfersShip->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockTransfersReceive->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockTransfersCancelInTransit->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockOpnamesView->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockOpnamesCreate->value));
        $this->assertTrue(Gate::forUser($superAdmin)->allows(SystemPermission::StockOpnamesApprove->value));

        $manager = User::factory()->create();
        $manager->assignRole(SystemRole::OperationalManager->value);
        $this->assertTrue($manager->can(SystemPermission::InventoryStocksView->value));
        $this->assertTrue($manager->can(SystemPermission::StockMovementsView->value));
        $this->assertTrue($manager->can(SystemPermission::StockTransfersView->value));
        $this->assertTrue($manager->can(SystemPermission::StockTransfersCreate->value));
        $this->assertTrue($manager->can(SystemPermission::StockTransfersShip->value));
        $this->assertTrue($manager->can(SystemPermission::StockTransfersReceive->value));
        $this->assertTrue($manager->can(SystemPermission::StockTransfersCancelInTransit->value));
        $this->assertTrue($manager->can(SystemPermission::StockOpnamesView->value));
        $this->assertTrue($manager->can(SystemPermission::StockOpnamesCreate->value));
        $this->assertTrue($manager->can(SystemPermission::StockOpnamesApprove->value));

        $warehouse = User::factory()->create();
        $warehouse->assignRole(SystemRole::Warehouse->value);
        $this->assertTrue($warehouse->can(SystemPermission::InventoryStocksView->value));
        $this->assertTrue($warehouse->can(SystemPermission::StockMovementsView->value));
        $this->assertTrue($warehouse->can(SystemPermission::StockTransfersView->value));
        $this->assertTrue($warehouse->can(SystemPermission::StockTransfersCreate->value));
        $this->assertTrue($warehouse->can(SystemPermission::StockTransfersShip->value));
        $this->assertTrue($warehouse->can(SystemPermission::StockTransfersReceive->value));
        $this->assertTrue($warehouse->can(SystemPermission::StockOpnamesView->value));
        $this->assertTrue($warehouse->can(SystemPermission::StockOpnamesCreate->value));
        $this->assertFalse($warehouse->can(SystemPermission::StockTransfersCancelInTransit->value));
        $this->assertFalse($warehouse->can(SystemPermission::StockOpnamesApprove->value));

        $purchasing = User::factory()->create();
        $purchasing->assignRole(SystemRole::Purchasing->value);
        $this->assertTrue($purchasing->can(SystemPermission::InventoryStocksView->value));
        $this->assertTrue($purchasing->can(SystemPermission::StockMovementsView->value));
        $this->assertTrue($purchasing->can(SystemPermission::StockTransfersView->value));
        $this->assertFalse($purchasing->can(SystemPermission::StockTransfersCreate->value));
        $this->assertFalse($purchasing->can(SystemPermission::StockTransfersShip->value));
        $this->assertFalse($purchasing->can(SystemPermission::StockTransfersReceive->value));
        $this->assertFalse($purchasing->can(SystemPermission::StockTransfersCancelInTransit->value));
        $this->assertFalse($purchasing->can(SystemPermission::StockOpnamesView->value));
        $this->assertFalse($purchasing->can(SystemPermission::StockOpnamesCreate->value));
        $this->assertFalse($purchasing->can(SystemPermission::StockOpnamesApprove->value));

        $sales = User::factory()->create();
        $sales->assignRole(SystemRole::Sales->value);
        $this->assertTrue($sales->can(SystemPermission::InventoryStocksView->value));
        $this->assertFalse($sales->can(SystemPermission::StockMovementsView->value));
        $this->assertFalse($sales->can(SystemPermission::StockTransfersView->value));
        $this->assertFalse($sales->can(SystemPermission::StockTransfersCreate->value));
        $this->assertFalse($sales->can(SystemPermission::StockTransfersShip->value));
        $this->assertFalse($sales->can(SystemPermission::StockTransfersReceive->value));
        $this->assertFalse($sales->can(SystemPermission::StockTransfersCancelInTransit->value));
        $this->assertFalse($sales->can(SystemPermission::StockOpnamesView->value));
        $this->assertFalse($sales->can(SystemPermission::StockOpnamesCreate->value));
        $this->assertFalse($sales->can(SystemPermission::StockOpnamesApprove->value));

        $finance = User::factory()->create();
        $finance->assignRole(SystemRole::Finance->value);
        $this->assertTrue($finance->can(SystemPermission::InventoryStocksView->value));
        $this->assertTrue($finance->can(SystemPermission::StockMovementsView->value));
        $this->assertTrue($finance->can(SystemPermission::StockTransfersView->value));
        $this->assertTrue($finance->can(SystemPermission::StockOpnamesView->value));
        $this->assertFalse($finance->can(SystemPermission::StockTransfersCreate->value));
        $this->assertFalse($finance->can(SystemPermission::StockTransfersShip->value));
        $this->assertFalse($finance->can(SystemPermission::StockTransfersReceive->value));
        $this->assertFalse($finance->can(SystemPermission::StockTransfersCancelInTransit->value));
        $this->assertFalse($finance->can(SystemPermission::StockOpnamesCreate->value));
        $this->assertFalse($finance->can(SystemPermission::StockOpnamesApprove->value));
    }

    public function test_module_4_permissions_and_default_role_matrix_match_spec(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertCount(70, SystemPermission::cases());
        $this->assertCount(22, SystemPermission::grouped());
        foreach (['Purchase Orders', 'Goods Receipts', 'Supplier Invoices', 'Supplier Payments'] as $group) {
            $this->assertArrayHasKey($group, SystemPermission::grouped());
        }

        $manager = User::factory()->create()->assignRole(SystemRole::OperationalManager->value);
        $this->assertTrue($manager->can('purchase-orders.approve'));
        $this->assertTrue($manager->can('purchase-orders.cancel'));
        $this->assertTrue($manager->can('purchase-orders.close'));
        $this->assertTrue($manager->can('goods-receipts.cancel-posted'));
        $this->assertTrue($manager->can('supplier-invoices.view'));
        $this->assertFalse($manager->can('supplier-invoices.create'));
        $this->assertTrue($manager->can('supplier-payments.void'));
        $this->assertFalse($manager->can('supplier-payments.create'));

        $purchasing = User::factory()->create()->assignRole(SystemRole::Purchasing->value);
        $this->assertTrue($purchasing->can('purchase-orders.create'));
        $this->assertTrue($purchasing->can('purchase-orders.cancel'));
        $this->assertTrue($purchasing->can('purchase-orders.close'));
        $this->assertFalse($purchasing->can('purchase-orders.approve'));
        $this->assertTrue($purchasing->can('goods-receipts.view'));
        $this->assertFalse($purchasing->can('goods-receipts.post'));
        $this->assertTrue($purchasing->can('supplier-invoices.view'));
        $this->assertTrue($purchasing->can('supplier-payments.view'));

        $warehouse = User::factory()->create()->assignRole(SystemRole::Warehouse->value);
        $this->assertTrue($warehouse->can('purchase-orders.view'));
        $this->assertFalse($warehouse->can('purchase-orders.create'));
        $this->assertTrue($warehouse->can('goods-receipts.create'));
        $this->assertTrue($warehouse->can('goods-receipts.post'));
        $this->assertFalse($warehouse->can('goods-receipts.cancel-posted'));
        $this->assertFalse($warehouse->can('supplier-invoices.view'));
        $this->assertFalse($warehouse->can('supplier-payments.view'));

        $finance = User::factory()->create()->assignRole(SystemRole::Finance->value);
        $this->assertTrue($finance->can('purchase-orders.view'));
        $this->assertTrue($finance->can('goods-receipts.view'));
        $this->assertTrue($finance->can('supplier-invoices.create'));
        $this->assertTrue($finance->can('supplier-invoices.post'));
        $this->assertTrue($finance->can('supplier-invoices.void'));
        $this->assertTrue($finance->can('supplier-payments.create'));
        $this->assertTrue($finance->can('supplier-payments.void'));

        $sales = User::factory()->create()->assignRole(SystemRole::Sales->value);
        $this->assertFalse($sales->can('purchase-orders.view'));
        $this->assertFalse($sales->can('goods-receipts.view'));
        $this->assertFalse($sales->can('supplier-invoices.view'));
        $this->assertFalse($sales->can('supplier-payments.view'));
    }

    public function test_module_5_permissions_and_default_role_matrix_match_spec(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertCount(70, SystemPermission::cases());
        $this->assertCount(22, SystemPermission::grouped());
        foreach (['Sales Orders', 'Delivery Orders', 'Sales Invoices', 'Customer Payments'] as $group) {
            $this->assertArrayHasKey($group, SystemPermission::grouped());
        }

        $manager = User::factory()->create()->assignRole(SystemRole::OperationalManager->value);
        $this->assertTrue($manager->can('sales-orders.view'));
        $this->assertTrue($manager->can('sales-orders.create'));
        $this->assertTrue($manager->can('sales-orders.approve-credit'));
        $this->assertTrue($manager->can('sales-orders.cancel'));
        $this->assertTrue($manager->can('sales-orders.close'));
        $this->assertTrue($manager->can('delivery-orders.view'));
        $this->assertTrue($manager->can('delivery-orders.create'));
        $this->assertTrue($manager->can('delivery-orders.post'));
        $this->assertTrue($manager->can('delivery-orders.cancel-posted'));
        $this->assertTrue($manager->can('sales-invoices.view'));
        $this->assertTrue($manager->can('sales-invoices.view-margin'));
        $this->assertFalse($manager->can('sales-invoices.create'));
        $this->assertTrue($manager->can('customer-payments.view'));
        $this->assertTrue($manager->can('customer-payments.void'));
        $this->assertFalse($manager->can('customer-payments.create'));

        $sales = User::factory()->create()->assignRole(SystemRole::Sales->value);
        $this->assertTrue($sales->can('sales-orders.view'));
        $this->assertTrue($sales->can('sales-orders.create'));
        $this->assertTrue($sales->can('sales-orders.cancel'));
        $this->assertTrue($sales->can('sales-orders.close'));
        $this->assertFalse($sales->can('sales-orders.approve-credit'));
        $this->assertTrue($sales->can('delivery-orders.view'));
        $this->assertFalse($sales->can('delivery-orders.post'));
        $this->assertTrue($sales->can('sales-invoices.view'));
        $this->assertFalse($sales->can('sales-invoices.view-margin'));
        $this->assertTrue($sales->can('customer-payments.view'));
        $this->assertFalse($sales->can('customer-payments.create'));

        $warehouse = User::factory()->create()->assignRole(SystemRole::Warehouse->value);
        $this->assertTrue($warehouse->can('sales-orders.view'));
        $this->assertFalse($warehouse->can('sales-orders.create'));
        $this->assertTrue($warehouse->can('delivery-orders.view'));
        $this->assertTrue($warehouse->can('delivery-orders.create'));
        $this->assertTrue($warehouse->can('delivery-orders.post'));
        $this->assertFalse($warehouse->can('delivery-orders.cancel-posted'));
        $this->assertFalse($warehouse->can('sales-invoices.view'));
        $this->assertFalse($warehouse->can('sales-invoices.view-margin'));
        $this->assertFalse($warehouse->can('customer-payments.view'));

        $finance = User::factory()->create()->assignRole(SystemRole::Finance->value);
        $this->assertTrue($finance->can('sales-orders.view'));
        $this->assertTrue($finance->can('sales-orders.approve-credit'));
        $this->assertTrue($finance->can('delivery-orders.view'));
        $this->assertTrue($finance->can('sales-invoices.view'));
        $this->assertTrue($finance->can('sales-invoices.view-margin'));
        $this->assertTrue($finance->can('sales-invoices.create'));
        $this->assertTrue($finance->can('sales-invoices.post'));
        $this->assertTrue($finance->can('sales-invoices.void'));
        $this->assertTrue($finance->can('customer-payments.view'));
        $this->assertTrue($finance->can('customer-payments.create'));
        $this->assertTrue($finance->can('customer-payments.void'));

        $purchasing = User::factory()->create()->assignRole(SystemRole::Purchasing->value);
        $this->assertFalse($purchasing->can('sales-orders.view'));
        $this->assertFalse($purchasing->can('delivery-orders.view'));
        $this->assertFalse($purchasing->can('sales-invoices.view'));
        $this->assertFalse($purchasing->can('customer-payments.view'));
    }
}
