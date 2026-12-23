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
        // $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        $this->assertTrue($admin->is_active);
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Gate::forUser($admin)->allows(SystemPermission::UsersCreate->value));
        $this->assertTrue(Gate::forUser($admin)->allows('any.future.permission'));
    }
}
