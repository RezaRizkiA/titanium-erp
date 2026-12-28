<?php

namespace Database\Seeders;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class RoleAndPermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (SystemPermission::cases() as $permission) {
            Permission::firstOrCreate([
                'name' => $permission->value,
                'guard_name' => 'web',
            ]);
        }

        $rolePermissions = [
            SystemRole::SuperAdmin->value => [],
            SystemRole::OperationalManager->value => [
                SystemPermission::UsersView->value,
                SystemPermission::RolesView->value,
                SystemPermission::CompanyProfileView->value,
                SystemPermission::AuditLogsView->value,
                SystemPermission::WarehousesView->value,
                SystemPermission::WarehousesCreate->value,
                SystemPermission::WarehousesUpdate->value,
                SystemPermission::CategoriesView->value,
                SystemPermission::CategoriesCreate->value,
                SystemPermission::CategoriesUpdate->value,
                SystemPermission::UomsView->value,
                SystemPermission::UomsCreate->value,
                SystemPermission::UomsUpdate->value,
                SystemPermission::ProductsView->value,
                SystemPermission::ProductsCreate->value,
                SystemPermission::ProductsUpdate->value,
                SystemPermission::SuppliersView->value,
                SystemPermission::SuppliersCreate->value,
                SystemPermission::SuppliersUpdate->value,
                SystemPermission::CustomersView->value,
                SystemPermission::CustomersCreate->value,
                SystemPermission::CustomersUpdate->value,
                SystemPermission::CustomersManageCredit->value,
                SystemPermission::InventoryStocksView->value,
                SystemPermission::StockMovementsView->value,
                SystemPermission::StockTransfersView->value,
                SystemPermission::StockTransfersCreate->value,
                SystemPermission::StockTransfersShip->value,
                SystemPermission::StockTransfersReceive->value,
                SystemPermission::StockTransfersCancelInTransit->value,
                SystemPermission::StockOpnamesView->value,
                SystemPermission::StockOpnamesCreate->value,
                SystemPermission::StockOpnamesApprove->value,
                SystemPermission::PurchaseOrdersView->value,
                SystemPermission::PurchaseOrdersCreate->value,
                SystemPermission::PurchaseOrdersApprove->value,
                SystemPermission::PurchaseOrdersCancel->value,
                SystemPermission::PurchaseOrdersClose->value,
                SystemPermission::GoodsReceiptsView->value,
                SystemPermission::GoodsReceiptsCreate->value,
                SystemPermission::GoodsReceiptsPost->value,
                SystemPermission::GoodsReceiptsCancelPosted->value,
                SystemPermission::SupplierInvoicesView->value,
                SystemPermission::SupplierPaymentsView->value,
                SystemPermission::SupplierPaymentsVoid->value,
                SystemPermission::SalesOrdersView->value,
                SystemPermission::SalesOrdersCreate->value,
                SystemPermission::SalesOrdersApproveCredit->value,
                SystemPermission::SalesOrdersCancel->value,
                SystemPermission::SalesOrdersClose->value,
                SystemPermission::DeliveryOrdersView->value,
                SystemPermission::DeliveryOrdersCreate->value,
                SystemPermission::DeliveryOrdersPost->value,
                SystemPermission::DeliveryOrdersCancelPosted->value,
                SystemPermission::SalesInvoicesView->value,
                SystemPermission::SalesInvoicesViewMargin->value,
                SystemPermission::CustomerPaymentsView->value,
                SystemPermission::CustomerPaymentsVoid->value,
            ],
            SystemRole::Purchasing->value => [
                SystemPermission::WarehousesView->value,
                SystemPermission::CategoriesView->value,
                SystemPermission::CategoriesCreate->value,
                SystemPermission::CategoriesUpdate->value,
                SystemPermission::UomsView->value,
                SystemPermission::UomsCreate->value,
                SystemPermission::UomsUpdate->value,
                SystemPermission::ProductsView->value,
                SystemPermission::ProductsCreate->value,
                SystemPermission::ProductsUpdate->value,
                SystemPermission::SuppliersView->value,
                SystemPermission::SuppliersCreate->value,
                SystemPermission::SuppliersUpdate->value,
                SystemPermission::InventoryStocksView->value,
                SystemPermission::StockMovementsView->value,
                SystemPermission::StockTransfersView->value,
                SystemPermission::PurchaseOrdersView->value,
                SystemPermission::PurchaseOrdersCreate->value,
                SystemPermission::PurchaseOrdersCancel->value,
                SystemPermission::PurchaseOrdersClose->value,
                SystemPermission::GoodsReceiptsView->value,
                SystemPermission::SupplierInvoicesView->value,
                SystemPermission::SupplierPaymentsView->value,
            ],
            SystemRole::Warehouse->value => [
                SystemPermission::WarehousesView->value,
                SystemPermission::CategoriesView->value,
                SystemPermission::UomsView->value,
                SystemPermission::ProductsView->value,
                SystemPermission::SuppliersView->value,
                SystemPermission::CustomersView->value,
                SystemPermission::InventoryStocksView->value,
                SystemPermission::StockMovementsView->value,
                SystemPermission::StockTransfersView->value,
                SystemPermission::StockTransfersCreate->value,
                SystemPermission::StockTransfersShip->value,
                SystemPermission::StockTransfersReceive->value,
                SystemPermission::StockOpnamesView->value,
                SystemPermission::StockOpnamesCreate->value,
                SystemPermission::PurchaseOrdersView->value,
                SystemPermission::GoodsReceiptsView->value,
                SystemPermission::GoodsReceiptsCreate->value,
                SystemPermission::GoodsReceiptsPost->value,
                SystemPermission::SalesOrdersView->value,
                SystemPermission::DeliveryOrdersView->value,
                SystemPermission::DeliveryOrdersCreate->value,
                SystemPermission::DeliveryOrdersPost->value,
            ],
            SystemRole::Sales->value => [
                SystemPermission::WarehousesView->value,
                SystemPermission::CategoriesView->value,
                SystemPermission::UomsView->value,
                SystemPermission::ProductsView->value,
                SystemPermission::CustomersView->value,
                SystemPermission::CustomersCreate->value,
                SystemPermission::CustomersUpdate->value,
                SystemPermission::InventoryStocksView->value,
                SystemPermission::SalesOrdersView->value,
                SystemPermission::SalesOrdersCreate->value,
                SystemPermission::SalesOrdersCancel->value,
                SystemPermission::SalesOrdersClose->value,
                SystemPermission::DeliveryOrdersView->value,
                SystemPermission::SalesInvoicesView->value,
                SystemPermission::CustomerPaymentsView->value,
            ],
            SystemRole::Finance->value => [
                SystemPermission::CompanyProfileView->value,
                SystemPermission::WarehousesView->value,
                SystemPermission::ProductsView->value,
                SystemPermission::SuppliersView->value,
                SystemPermission::CustomersView->value,
                SystemPermission::CustomersManageCredit->value,
                SystemPermission::InventoryStocksView->value,
                SystemPermission::StockMovementsView->value,
                SystemPermission::StockTransfersView->value,
                SystemPermission::StockOpnamesView->value,
                SystemPermission::PurchaseOrdersView->value,
                SystemPermission::GoodsReceiptsView->value,
                SystemPermission::SupplierInvoicesView->value,
                SystemPermission::SupplierInvoicesCreate->value,
                SystemPermission::SupplierInvoicesPost->value,
                SystemPermission::SupplierInvoicesVoid->value,
                SystemPermission::SupplierPaymentsView->value,
                SystemPermission::SupplierPaymentsCreate->value,
                SystemPermission::SupplierPaymentsVoid->value,
                SystemPermission::SalesOrdersView->value,
                SystemPermission::SalesOrdersApproveCredit->value,
                SystemPermission::DeliveryOrdersView->value,
                SystemPermission::SalesInvoicesView->value,
                SystemPermission::SalesInvoicesViewMargin->value,
                SystemPermission::SalesInvoicesCreate->value,
                SystemPermission::SalesInvoicesPost->value,
                SystemPermission::SalesInvoicesVoid->value,
                SystemPermission::CustomerPaymentsView->value,
                SystemPermission::CustomerPaymentsCreate->value,
                SystemPermission::CustomerPaymentsVoid->value,
            ],
        ];

        foreach ($rolePermissions as $roleName => $permissions) {
            $role = Role::updateOrCreate(
                ['name' => $roleName, 'guard_name' => 'web'],
                ['is_system' => true],
            );

            $role->syncPermissions($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
