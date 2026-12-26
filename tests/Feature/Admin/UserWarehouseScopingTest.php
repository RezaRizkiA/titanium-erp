<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class UserWarehouseScopingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_update_staff_with_specific_warehouses_and_audit_log(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $whJkt = Warehouse::factory()->create([
            'code' => 'WH-JKT-01',
            'name' => 'Jakarta Central Warehouse',
            'is_active' => true,
        ]);
        $whSby = Warehouse::factory()->create([
            'code' => 'WH-SBY-01',
            'name' => 'Surabaya Branch Warehouse',
            'is_active' => true,
        ]);

        Activity::query()->delete();

        $this->actingAs($superAdmin)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.10.20.30',
                'HTTP_USER_AGENT' => 'TitaniumAuditTest/1.0',
            ])
            ->post(route('admin.users.store'), [
                'name' => 'Andi Wijaya',
                'email' => 'andi.warehouse@titanium-erp.test',
                'phone' => '081200001111',
                'position' => 'Warehouse Staff Jakarta',
                'role' => SystemRole::Warehouse->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $staff = User::query()->where('email', 'andi.warehouse@titanium-erp.test')->firstOrFail();

        $this->assertFalse($staff->has_all_warehouse_access);
        $this->assertSame([$whJkt->id], $staff->accessibleWarehouseIds());
        $this->assertDatabaseHas('user_warehouse', [
            'user_id' => $staff->id,
            'warehouse_id' => $whJkt->id,
        ]);

        $assignedLog = Activity::query()
            ->where('log_name', 'User')
            ->where('event', 'warehouse_access_assigned')
            ->where('subject_type', User::class)
            ->where('subject_id', $staff->id)
            ->firstOrFail();

        $assignedChanges = $assignedLog->attribute_changes?->toArray() ?? [];
        $this->assertSame($superAdmin->id, $assignedLog->causer_id);
        $this->assertSame([], $assignedChanges['old'] ?? null);
        $this->assertSame([
            'scope' => 'specific',
            'warehouses' => ['WH-JKT-01'],
        ], $assignedChanges['attributes'] ?? null);
        $this->assertSame('10.10.20.30', $assignedLog->properties->get('ip_address'));
        $this->assertSame('TitaniumAuditTest/1.0', $assignedLog->properties->get('user_agent'));

        $this->actingAs($superAdmin)
            ->put(route('admin.users.update', $staff), [
                'name' => 'Andi Wijaya',
                'email' => 'andi.warehouse@titanium-erp.test',
                'phone' => '081200001111',
                'position' => 'Warehouse Lead',
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whSby->id, $whJkt->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $staff->refresh();
        $this->assertFalse($staff->has_all_warehouse_access);
        $this->assertEqualsCanonicalizing([$whJkt->id, $whSby->id], $staff->accessibleWarehouseIds());

        $updatedLog = Activity::query()
            ->where('log_name', 'User')
            ->where('event', 'warehouse_access_updated')
            ->where('subject_id', $staff->id)
            ->firstOrFail();

        $updatedChanges = $updatedLog->attribute_changes?->toArray() ?? [];
        $this->assertSame([
            'scope' => 'specific',
            'warehouses' => ['WH-JKT-01'],
        ], $updatedChanges['old'] ?? null);
        $this->assertSame([
            'scope' => 'specific',
            'warehouses' => ['WH-JKT-01', 'WH-SBY-01'],
        ], $updatedChanges['attributes'] ?? null);

        // Re-submitting identical warehouse set should not log a duplicate warehouse_access_updated event
        $this->actingAs($superAdmin)
            ->put(route('admin.users.update', $staff), [
                'name' => 'Andi Wijaya',
                'email' => 'andi.warehouse@titanium-erp.test',
                'phone' => '081200001111',
                'position' => 'Warehouse Lead',
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id, $whSby->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(
            1,
            Activity::query()
                ->where('log_name', 'User')
                ->where('event', 'warehouse_access_updated')
                ->where('subject_id', $staff->id)
                ->count(),
        );

        // Specific warehouse mode with empty or omitted warehouse_ids fails 422 on store and update
        $this->actingAs($superAdmin)
            ->postJson(route('admin.users.store'), [
                'name' => 'Empty Warehouse Staff',
                'email' => 'empty.wh@titanium-erp.test',
                'role' => SystemRole::Warehouse->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_ids']);

        $this->actingAs($superAdmin)
            ->postJson(route('admin.users.store'), [
                'name' => 'Missing Warehouse Staff',
                'email' => 'missing.wh@titanium-erp.test',
                'role' => SystemRole::Warehouse->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_ids']);

        $this->actingAs($superAdmin)
            ->putJson(route('admin.users.update', $staff), [
                'name' => $staff->name,
                'email' => $staff->email,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_ids']);
    }

    public function test_super_admin_role_forces_all_warehouse_access_and_clears_pivot_on_promotion(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $whJkt = Warehouse::factory()->create([
            'code' => 'WH-JKT-01',
            'is_active' => true,
        ]);

        // Creating a Super Admin with has_all_warehouse_access=false still forces all-warehouse access
        $this->actingAs($superAdmin)
            ->post(route('admin.users.store'), [
                'name' => 'New Super Admin',
                'email' => 'new.super@titanium-erp.test',
                'role' => SystemRole::SuperAdmin->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $createdSuperAdmin = User::query()->where('email', 'new.super@titanium-erp.test')->firstOrFail();
        $this->assertTrue($createdSuperAdmin->has_all_warehouse_access);
        $this->assertSame(0, $createdSuperAdmin->warehouses()->count());

        // Review Focus #2: Promoting a warehouse-scoped user to Super Admin forces all-warehouse access and clears pivot
        $scopedStaff = User::factory()->create([
            'name' => 'Scoped Staff',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedStaff->assignRole(SystemRole::Warehouse->value);
        $scopedStaff->warehouses()->sync([$whJkt->id]);

        Activity::query()->delete();

        $this->actingAs($superAdmin)
            ->put(route('admin.users.update', $scopedStaff), [
                'name' => $scopedStaff->name,
                'email' => $scopedStaff->email,
                'role' => SystemRole::SuperAdmin->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $scopedStaff->refresh();
        $this->assertTrue($scopedStaff->has_all_warehouse_access);
        $this->assertSame(0, $scopedStaff->warehouses()->count());
        $this->assertDatabaseMissing('user_warehouse', [
            'user_id' => $scopedStaff->id,
        ]);

        $updatedLog = Activity::query()
            ->where('log_name', 'User')
            ->where('event', 'warehouse_access_updated')
            ->where('subject_id', $scopedStaff->id)
            ->firstOrFail();

        $changes = $updatedLog->attribute_changes?->toArray() ?? [];
        $this->assertSame([
            'scope' => 'specific',
            'warehouses' => ['WH-JKT-01'],
        ], $changes['old'] ?? null);
        $this->assertSame([
            'scope' => 'all',
            'warehouses' => [],
        ], $changes['attributes'] ?? null);
    }

    public function test_inactive_warehouse_rejected_for_new_assignment_but_existing_inactive_assignment_is_preserved(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $whJkt = Warehouse::factory()->create([
            'code' => 'WH-JKT-01',
            'is_active' => true,
        ]);
        $whBdg = Warehouse::factory()->inactive()->create([
            'code' => 'WH-BDG-01',
        ]);

        // Creating staff with inactive warehouse fails 422
        $this->actingAs($superAdmin)
            ->postJson(route('admin.users.store'), [
                'name' => 'Inactive Warehouse Staff',
                'email' => 'inactive.wh@titanium-erp.test',
                'role' => SystemRole::Warehouse->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whBdg->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_ids']);

        // Updating staff to newly add an inactive warehouse fails 422
        $jktStaff = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $jktStaff->assignRole(SystemRole::Warehouse->value);
        $jktStaff->warehouses()->sync([$whJkt->id]);

        $this->actingAs($superAdmin)
            ->putJson(route('admin.users.update', $jktStaff), [
                'name' => $jktStaff->name,
                'email' => $jktStaff->email,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id, $whBdg->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_ids']);

        // Editing staff already linked to a now-inactive warehouse while keeping it succeeds 302
        $legacyStaff = User::factory()->create([
            'name' => 'Legacy Bandung Staff',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $legacyStaff->assignRole(SystemRole::Warehouse->value);
        $legacyStaff->warehouses()->sync([$whBdg->id]);

        $this->actingAs($superAdmin)
            ->put(route('admin.users.update', $legacyStaff), [
                'name' => 'Legacy Bandung Staff Updated',
                'email' => $legacyStaff->email,
                'position' => 'Transit Coordinator',
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whBdg->id, $whJkt->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $legacyStaff->refresh();
        $this->assertSame('Legacy Bandung Staff Updated', $legacyStaff->name);
        $this->assertEqualsCanonicalizing([$whBdg->id, $whJkt->id], $legacyStaff->accessibleWarehouseIds());
    }

    public function test_scoped_delegated_admin_cannot_escalate_warehouse_access_beyond_own_scope(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create([
            'code' => 'WH-JKT-01',
            'is_active' => true,
        ]);
        $whSby = Warehouse::factory()->create([
            'code' => 'WH-SBY-01',
            'is_active' => true,
        ]);

        $scopedAdmin = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedAdmin->assignRole(SystemRole::OperationalManager->value);
        $scopedAdmin->givePermissionTo([
            SystemPermission::UsersView->value,
            SystemPermission::UsersCreate->value,
            SystemPermission::UsersUpdate->value,
        ]);
        $scopedAdmin->warehouses()->sync([$whJkt->id]);

        $allAccessTarget = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $allAccessTarget->assignRole(SystemRole::Sales->value);

        $sbyTarget = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $sbyTarget->assignRole(SystemRole::Warehouse->value);
        $sbyTarget->warehouses()->sync([$whSby->id]);

        $mixedTarget = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $mixedTarget->assignRole(SystemRole::Warehouse->value);
        $mixedTarget->warehouses()->sync([$whJkt->id, $whSby->id]);

        $jktTarget = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $jktTarget->assignRole(SystemRole::Warehouse->value);
        $jktTarget->warehouses()->sync([$whJkt->id]);

        // Index picker warehouses are scoped to actor's accessible warehouses only
        $this->actingAs($scopedAdmin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/users/Index')
                ->has('warehouses', 1)
                ->where('warehouses.0.id', $whJkt->id)
                ->where('warehouses.0.code', 'WH-JKT-01')
            );

        // Blocked: creating user with All Warehouses (explicit or omitted default)
        $this->actingAs($scopedAdmin)
            ->postJson(route('admin.users.store'), [
                'name' => 'Escalated Global Staff',
                'email' => 'escalated.global@titanium-erp.test',
                'role' => SystemRole::Sales->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => true,
            ])
            ->assertForbidden();

        $this->actingAs($scopedAdmin)
            ->postJson(route('admin.users.store'), [
                'name' => 'Escalated Default Staff',
                'email' => 'escalated.default@titanium-erp.test',
                'role' => SystemRole::Sales->value,
                'password' => 'TempPass123!',
            ])
            ->assertForbidden();

        // Blocked: creating user assigned to WH-SBY-01 outside actor's scope
        $this->actingAs($scopedAdmin)
            ->postJson(route('admin.users.store'), [
                'name' => 'Escalated SBY Staff',
                'email' => 'escalated.sby@titanium-erp.test',
                'role' => SystemRole::Warehouse->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whSby->id],
            ])
            ->assertForbidden();

        // Blocked: updating user who holds All Warehouses or out-of-scope warehouse
        $this->actingAs($scopedAdmin)
            ->putJson(route('admin.users.update', $allAccessTarget), [
                'name' => 'Tampered Global Staff',
                'email' => $allAccessTarget->email,
                'role' => SystemRole::Sales->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id],
            ])
            ->assertForbidden();

        $this->actingAs($scopedAdmin)
            ->putJson(route('admin.users.update', $sbyTarget), [
                'name' => 'Tampered SBY Staff',
                'email' => $sbyTarget->email,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id],
            ])
            ->assertForbidden();

        $this->actingAs($scopedAdmin)
            ->putJson(route('admin.users.update', $mixedTarget), [
                'name' => 'Tampered Mixed Staff',
                'email' => $mixedTarget->email,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id],
            ])
            ->assertForbidden();

        // Allowed: creating and updating staff strictly within WH-JKT-01
        $this->actingAs($scopedAdmin)
            ->post(route('admin.users.store'), [
                'name' => 'Jakarta Operator',
                'email' => 'jkt.operator@titanium-erp.test',
                'role' => SystemRole::Warehouse->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'jkt.operator@titanium-erp.test',
            'has_all_warehouse_access' => false,
        ]);

        $this->actingAs($scopedAdmin)
            ->put(route('admin.users.update', $jktTarget), [
                'name' => 'Updated Jakarta Staff',
                'email' => $jktTarget->email,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$whJkt->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Updated Jakarta Staff', $jktTarget->fresh()->name);
    }

    public function test_scoped_delegated_admin_cannot_toggle_status_or_reset_password_outside_own_scope(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'is_active' => true]);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'is_active' => true]);

        $scopedAdmin = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedAdmin->assignRole(SystemRole::OperationalManager->value);
        $scopedAdmin->givePermissionTo([
            SystemPermission::UsersView->value,
            SystemPermission::UsersUpdate->value,
        ]);
        $scopedAdmin->warehouses()->sync([$whJkt->id]);

        $allAccessTarget = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $allAccessTarget->assignRole(SystemRole::Sales->value);

        $sbyTarget = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $sbyTarget->assignRole(SystemRole::Warehouse->value);
        $sbyTarget->warehouses()->sync([$whSby->id]);

        $mixedTarget = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => false]);
        $mixedTarget->assignRole(SystemRole::Warehouse->value);
        $mixedTarget->warehouses()->sync([$whJkt->id, $whSby->id]);

        $jktTarget = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'has_all_warehouse_access' => false,
        ]);
        $jktTarget->assignRole(SystemRole::Warehouse->value);
        $jktTarget->warehouses()->sync([$whJkt->id]);

        foreach ([$allAccessTarget, $sbyTarget, $mixedTarget] as $outOfScope) {
            $this->actingAs($scopedAdmin)
                ->patchJson(route('admin.users.toggle-status', $outOfScope))
                ->assertForbidden();
            $this->assertTrue($outOfScope->fresh()->is_active);

            $this->actingAs($scopedAdmin)
                ->postJson(route('admin.users.reset-password', $outOfScope), [
                    'password' => 'Takeover123!',
                    'password_confirmation' => 'Takeover123!',
                ])
                ->assertForbidden();
            $this->assertFalse($outOfScope->fresh()->must_change_password);
        }

        // Allowed for target strictly within WH-JKT-01
        $this->actingAs($scopedAdmin)
            ->patch(route('admin.users.toggle-status', $jktTarget))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();
        $this->assertFalse($jktTarget->fresh()->is_active);

        $this->actingAs($scopedAdmin)
            ->post(route('admin.users.reset-password', $jktTarget), [
                'password' => 'NewTemp123!',
                'password_confirmation' => 'NewTemp123!',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();
        $this->assertTrue($jktTarget->fresh()->must_change_password);
    }

    public function test_out_of_range_warehouse_id_returns_422_instead_of_500(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->postJson(route('admin.users.store'), [
                'name' => 'Overflow WH Staff',
                'email' => 'overflow.wh@titanium-erp.test',
                'role' => SystemRole::Warehouse->value,
                'password' => 'TempPass123!',
                'has_all_warehouse_access' => false,
                'warehouse_ids' => ['99999999999999999999'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_ids.0']);

        $staff = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $staff->assignRole(SystemRole::Warehouse->value);

        $this->actingAs($superAdmin)
            ->putJson(route('admin.users.update', $staff), [
                'name' => $staff->name,
                'email' => $staff->email,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => ['99999999999999999999'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['warehouse_ids.0']);
    }

    public function test_index_warehouse_filter_supports_all_warehouses_and_explicit_warehouse_id(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create([
            'code' => 'WH-JKT-01',
            'name' => 'Jakarta Central Warehouse',
            'is_active' => true,
        ]);
        $whSby = Warehouse::factory()->create([
            'code' => 'WH-SBY-01',
            'name' => 'Surabaya Branch Warehouse',
            'is_active' => true,
        ]);

        $superAdmin = User::factory()->create([
            'name' => 'Admin Global',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $salesGlobal = User::factory()->create([
            'name' => 'Sales Global',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $salesGlobal->assignRole(SystemRole::Sales->value);

        $jktStaff = User::factory()->create([
            'name' => 'Warehouse JKT',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $jktStaff->assignRole(SystemRole::Warehouse->value);
        $jktStaff->warehouses()->sync([$whJkt->id]);

        $sbyStaff = User::factory()->create([
            'name' => 'Warehouse SBY',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $sbyStaff->assignRole(SystemRole::Warehouse->value);
        $sbyStaff->warehouses()->sync([$whSby->id]);

        $this->actingAs($superAdmin)
            ->get('/admin/users?warehouse=all')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/users/Index')
                ->has('users.data', 2)
                ->where('filters.warehouse', 'all')
                ->where('users.data.0.has_all_warehouse_access', true)
                ->where('users.data.1.has_all_warehouse_access', true)
            );

        $this->actingAs($superAdmin)
            ->get("/admin/users?warehouse={$whJkt->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/users/Index')
                ->has('users.data', 1)
                ->where('filters.warehouse', (string) $whJkt->id)
                ->where('users.data.0.id', $jktStaff->id)
                ->where('users.data.0.has_all_warehouse_access', false)
                ->where('users.data.0.warehouses.0.id', $whJkt->id)
                ->where('users.data.0.warehouses.0.code', 'WH-JKT-01')
            );
    }
}
