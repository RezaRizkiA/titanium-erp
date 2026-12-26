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

        $this->assertCount(27, SystemPermission::cases());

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
}
