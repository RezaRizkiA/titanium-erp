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
            ],
            SystemRole::Purchasing->value => [],
            SystemRole::Warehouse->value => [],
            SystemRole::Sales->value => [],
            SystemRole::Finance->value => [
                SystemPermission::CompanyProfileView->value,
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
