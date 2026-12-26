<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_boundaries_and_system_role_protections(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $sales = User::factory()->create(['is_active' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $superAdminRole = Role::where('name', SystemRole::SuperAdmin->value)->firstOrFail();
        $salesRole = Role::where('name', SystemRole::Sales->value)->firstOrFail();

        $activeAssignedRole = Role::create([
            'name' => 'Regional Coordinator',
            'guard_name' => 'web',
            'is_system' => false,
        ]);
        $activeAssignedUser = User::factory()->create(['is_active' => true]);
        $activeAssignedUser->assignRole($activeAssignedRole);

        $inactiveAssignedRole = Role::create([
            'name' => 'Legacy Dispatcher',
            'guard_name' => 'web',
            'is_system' => false,
        ]);
        $inactiveAssignedUser = User::factory()->create(['is_active' => false]);
        $inactiveAssignedUser->assignRole($inactiveAssignedRole);

        $this->actingAs($manager)
            ->get('/admin/roles')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/roles/Index')
                ->has('roles')
                ->has('permissionGroups')
            );

        $this->actingAs($manager)->post('/admin/roles', [
            'name' => 'Unauthorized Role',
            'permissions' => [],
        ])->assertForbidden();

        $this->actingAs($manager)->put("/admin/roles/{$salesRole->id}", [
            'name' => SystemRole::Sales->value,
            'permissions' => [],
        ])->assertForbidden();

        $this->actingAs($manager)->delete("/admin/roles/{$activeAssignedRole->id}")
            ->assertForbidden();

        $this->actingAs($sales)->get('/admin/roles')->assertForbidden();

        $this->actingAs($superAdmin)->putJson("/admin/roles/{$superAdminRole->id}", [
            'name' => SystemRole::SuperAdmin->value,
            'permissions' => [SystemPermission::UsersView->value],
        ])->assertUnprocessable();

        foreach (SystemRole::cases() as $systemRoleEnum) {
            $systemRole = Role::where('name', $systemRoleEnum->value)->firstOrFail();

            $this->actingAs($superAdmin)->putJson("/admin/roles/{$systemRole->id}", [
                'name' => $systemRole->name.' Renamed',
                'permissions' => [],
            ])->assertUnprocessable();

            $this->assertSame($systemRoleEnum->value, $systemRole->fresh()->name);

            $this->actingAs($superAdmin)->deleteJson("/admin/roles/{$systemRole->id}")
                ->assertUnprocessable();

            $this->assertDatabaseHas('roles', ['id' => $systemRole->id]);
        }

        $this->actingAs($superAdmin)->postJson('/admin/roles', [
            'name' => 'Unknown Perm Role',
            'permissions' => ['nonexistent.permission'],
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions.0');

        $this->assertDatabaseMissing('roles', ['name' => 'Unknown Perm Role']);

        $this->actingAs($superAdmin)->putJson("/admin/roles/{$salesRole->id}", [
            'name' => SystemRole::Sales->value,
            'permissions' => ['ghost.permission'],
        ])->assertUnprocessable()->assertJsonValidationErrors('permissions.0');

        $this->actingAs($superAdmin)->deleteJson("/admin/roles/{$activeAssignedRole->id}")
            ->assertUnprocessable();

        $this->assertDatabaseHas('roles', ['id' => $activeAssignedRole->id]);

        $this->actingAs($superAdmin)->deleteJson("/admin/roles/{$inactiveAssignedRole->id}")
            ->assertUnprocessable();

        $this->assertDatabaseHas('roles', ['id' => $inactiveAssignedRole->id]);
    }

    public function test_super_admin_can_create_custom_role_sync_permissions_with_immediate_effect_and_delete_unused_role(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $salesUser = User::factory()->create(['is_active' => true]);
        $salesUser->assignRole(SystemRole::Sales->value);

        $salesRole = Role::where('name', SystemRole::Sales->value)->firstOrFail();

        $this->assertFalse($salesUser->can(SystemPermission::CompanyProfileView->value));

        $this->actingAs($superAdmin)->post(route('admin.roles.store'), [
            'name' => 'Auditor External',
            'permissions' => [
                SystemPermission::AuditLogsView->value,
                SystemPermission::CompanyProfileView->value,
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $customRole = Role::where('name', 'Auditor External')->firstOrFail();

        $this->assertFalse($customRole->is_system);
        $this->assertSame(
            [
                SystemPermission::AuditLogsView->value,
                SystemPermission::CompanyProfileView->value,
            ],
            $customRole->permissions->pluck('name')->sort()->values()->all(),
        );
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'Role',
            'event' => 'created',
            'subject_id' => $customRole->id,
        ]);

        $this->actingAs($superAdmin)->put(route('admin.roles.update', $customRole), [
            'name' => 'Senior External Auditor',
            'permissions' => [
                SystemPermission::AuditLogsView->value,
                SystemPermission::CompanyProfileView->value,
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Senior External Auditor', $customRole->fresh()->name);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'Role',
            'event' => 'updated',
            'subject_id' => $customRole->id,
        ]);

        $initialSalesPermissions = $salesRole->permissions->pluck('name')->sort()->values()->all();
        $this->assertNotEmpty($initialSalesPermissions);

        $this->actingAs($superAdmin)->put(route('admin.roles.update', $salesRole), [
            'name' => SystemRole::Sales->value,
            'permissions' => [SystemPermission::CompanyProfileView->value],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($salesUser->fresh()->can(SystemPermission::CompanyProfileView->value));

        $syncedLog = Activity::query()
            ->where('log_name', 'Role')
            ->where('event', 'permissions_synced')
            ->where('subject_id', $salesRole->id)
            ->firstOrFail();

        $changes = $syncedLog->attribute_changes?->toArray() ?? [];
        $this->assertSame($initialSalesPermissions, $changes['old']['permissions'] ?? null);
        $this->assertSame(
            [SystemPermission::CompanyProfileView->value],
            $changes['attributes']['permissions'] ?? null,
        );

        $this->actingAs($superAdmin)->delete(route('admin.roles.destroy', $customRole))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('roles', ['id' => $customRole->id]);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'Role',
            'event' => 'deleted',
            'subject_id' => $customRole->id,
        ]);
    }

    public function test_custom_role_deletion_acquires_pessimistic_lock_before_checking_assignments(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $customRole = Role::create([
            'name' => 'Temp Lock Test Role',
            'guard_name' => 'web',
            'is_system' => false,
        ]);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        $this->actingAs($superAdmin)->delete(route('admin.roles.destroy', $customRole))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('roles', ['id' => $customRole->id]);

        $hasRoleLock = collect($queries)->contains(
            fn (string $sql): bool => str_contains($sql, 'for update') && str_contains($sql, '"roles"'),
        );

        $this->assertTrue($hasRoleLock, 'Expected RoleController::destroy() to acquire a FOR UPDATE lock on roles.');
    }
}
