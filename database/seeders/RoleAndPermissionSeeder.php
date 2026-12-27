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
