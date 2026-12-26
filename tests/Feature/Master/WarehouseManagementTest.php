<?php

namespace Tests\Feature\Master;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class WarehouseManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_scopes_warehouses_for_restricted_staff_and_shows_all_for_global_staff(): void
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
        $whBdg = Warehouse::factory()->inactive()->create([
            'code' => 'WH-BDG-01',
            'name' => 'Bandung Transit Warehouse',
        ]);

        $warehouseStaff = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $warehouseStaff->assignRole(SystemRole::Warehouse->value);
        $warehouseStaff->warehouses()->sync([$whJkt->id]);

        $manager = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $this->actingAs($warehouseStaff)
            ->get('/master/warehouses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/warehouses/Index')
                ->has('warehouses.data', 1)
                ->where('warehouses.data.0.id', $whJkt->id)
                ->where('warehouses.data.0.code', 'WH-JKT-01')
                ->where('auth.warehouse_scope', [
                    'has_all_access' => false,
                    'warehouse_ids' => [$whJkt->id],
                ])
            );

        $this->actingAs($manager)
            ->get('/master/warehouses')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/warehouses/Index')
                ->has('warehouses.data', 3)
                ->where('auth.warehouse_scope', [
                    'has_all_access' => true,
                    'warehouse_ids' => [],
                ])
            );

        $this->actingAs($manager)
            ->get('/master/warehouses?search=surabaya')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/warehouses/Index')
                ->has('warehouses.data', 1)
                ->where('warehouses.data.0.id', $whSby->id)
            );

        $this->actingAs($manager)
            ->get('/master/warehouses?search=wh-jkt')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/warehouses/Index')
                ->has('warehouses.data', 1)
                ->where('warehouses.data.0.id', $whJkt->id)
            );

        $this->actingAs($manager)
            ->get('/master/warehouses?status=inactive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/warehouses/Index')
                ->has('warehouses.data', 1)
                ->where('warehouses.data.0.id', $whBdg->id)
            );

        $this->actingAs($manager)
            ->get('/master/warehouses?status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/warehouses/Index')
                ->has('warehouses.data', 2)
            );
    }

    public function test_all_access_user_can_create_update_and_toggle_warehouse_with_uppercase_normalization_and_audit_log(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        Activity::query()->delete();

        $this->actingAs($manager)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.1.5',
                'HTTP_USER_AGENT' => 'TitaniumTest/2.0',
            ])
            ->post('/master/warehouses', [
                'code' => '  wh-jkt-01  ',
                'name' => 'Jakarta Central Warehouse',
                'address' => 'Kawasan Industri Pulogadung',
                'phone' => '021-4601234',
                'pic_name' => 'Andi Wijaya',
            ])
            ->assertRedirect(route('master.warehouses.index'))
            ->assertSessionHasNoErrors();

        $warehouse = Warehouse::query()->where('code', 'WH-JKT-01')->firstOrFail();
        $this->assertTrue($warehouse->is_active);
        $this->assertSame('Jakarta Central Warehouse', $warehouse->name);
        $this->assertSame('Andi Wijaya', $warehouse->pic_name);

        $createdLog = Activity::query()
            ->where('log_name', 'Warehouse')
            ->where('event', 'created')
            ->where('subject_id', $warehouse->id)
            ->firstOrFail();
        $this->assertSame('10.99.1.5', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumTest/2.0', $createdLog->properties->get('user_agent'));

        // Review Focus #1: Case-insensitive duplicate with whitespace must fail 422, not PostgreSQL 500
        $this->actingAs($manager)
            ->postJson('/master/warehouses', [
                'code' => ' wh-jkt-01 ',
                'name' => 'Duplicate Warehouse',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $otherWarehouse = Warehouse::factory()->create([
            'code' => 'WH-SBY-01',
            'name' => 'Surabaya Branch Warehouse',
        ]);

        // Updating while keeping own code (lowercase + spaces) succeeds
        $this->actingAs($manager)
            ->put("/master/warehouses/{$warehouse->id}", [
                'code' => ' wh-jkt-01 ',
                'name' => 'Jakarta Main Hub',
                'address' => 'Pulogadung Block B',
                'phone' => '021-4609999',
                'pic_name' => 'Bambang',
            ])
            ->assertRedirect(route('master.warehouses.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Jakarta Main Hub', $warehouse->fresh()->name);
        $this->assertSame('WH-JKT-01', $warehouse->fresh()->code);

        // Colliding with another warehouse code fails 422
        $this->actingAs($manager)
            ->putJson("/master/warehouses/{$warehouse->id}", [
                'code' => ' wh-sby-01 ',
                'name' => 'Jakarta Main Hub',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->assertSame($otherWarehouse->id, Warehouse::query()->where('code', 'WH-SBY-01')->value('id'));

        $assignedStaff = User::factory()->create(['has_all_warehouse_access' => false]);
        $assignedStaff->warehouses()->attach($warehouse->id);

        Activity::query()->delete();

        $this->actingAs($manager)
            ->patch("/master/warehouses/{$warehouse->id}/toggle-status")
            ->assertRedirect(route('master.warehouses.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($warehouse->fresh()->is_active);
        $this->assertDatabaseHas('user_warehouse', [
            'user_id' => $assignedStaff->id,
            'warehouse_id' => $warehouse->id,
        ]);

        $toggledLog = Activity::query()
            ->where('log_name', 'Warehouse')
            ->where('event', 'updated')
            ->where('subject_id', $warehouse->id)
            ->firstOrFail();
        $changes = $toggledLog->attribute_changes?->toArray() ?? [];
        $this->assertTrue($changes['old']['is_active'] ?? null);
        $this->assertFalse($changes['attributes']['is_active'] ?? null);
    }

    public function test_scoped_user_cannot_create_warehouse_or_mutate_outside_scope_warehouse(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01']);

        $scopedManagerRole = Role::create([
            'name' => 'Branch Warehouse Manager',
            'guard_name' => 'web',
            'is_system' => false,
        ]);
        $scopedManagerRole->syncPermissions([
            SystemPermission::WarehousesView->value,
            SystemPermission::WarehousesCreate->value,
            SystemPermission::WarehousesUpdate->value,
        ]);

        $scopedManager = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedManager->assignRole($scopedManagerRole);
        $scopedManager->warehouses()->sync([$whJkt->id]);

        $this->actingAs($scopedManager)
            ->post('/master/warehouses', [
                'code' => 'WH-MED-01',
                'name' => 'Medan Branch Warehouse',
            ])
            ->assertForbidden();

        $this->actingAs($scopedManager)
            ->put("/master/warehouses/{$whSby->id}", [
                'code' => 'WH-SBY-01',
                'name' => 'Unauthorized Rename',
            ])
            ->assertForbidden();

        $this->actingAs($scopedManager)
            ->patch("/master/warehouses/{$whSby->id}/toggle-status")
            ->assertForbidden();

        $this->actingAs($scopedManager)
            ->put("/master/warehouses/{$whJkt->id}", [
                'code' => 'WH-JKT-01',
                'name' => 'Updated Jakarta Warehouse',
            ])
            ->assertRedirect(route('master.warehouses.index'))
            ->assertSessionHasNoErrors();

        $this->actingAs($scopedManager)
            ->patch("/master/warehouses/{$whJkt->id}/toggle-status")
            ->assertRedirect(route('master.warehouses.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($whJkt->fresh()->is_active);

        // Super Admin always bypasses warehouse scope restrictions
        $superAdmin = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->assertTrue($superAdmin->hasAllWarehouseAccess());
        $this->assertNull($superAdmin->accessibleWarehouseIds());
        $this->assertTrue($superAdmin->canAccessWarehouse($whSby));
        $this->assertTrue($superAdmin->canAccessWarehouse($whSby->id));
    }

    public function test_unauthorized_user_gets_403_and_delete_route_does_not_exist(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $warehouse = Warehouse::factory()->create(['code' => 'WH-JKT-01']);

        $noAccessRole = Role::create([
            'name' => 'Restricted Clerk',
            'guard_name' => 'web',
            'is_system' => false,
        ]);

        $restrictedUser = User::factory()->create(['is_active' => true]);
        $restrictedUser->assignRole($noAccessRole);

        $this->actingAs($restrictedUser)->get('/master/warehouses')->assertForbidden();
        $this->actingAs($restrictedUser)->post('/master/warehouses', [
            'code' => 'WH-NEW-01',
            'name' => 'Blocked Warehouse',
        ])->assertForbidden();
        $this->actingAs($restrictedUser)->put("/master/warehouses/{$warehouse->id}", [
            'code' => 'WH-JKT-01',
            'name' => 'Blocked Update',
        ])->assertForbidden();
        $this->actingAs($restrictedUser)->patch("/master/warehouses/{$warehouse->id}/toggle-status")->assertForbidden();

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $this->actingAs($purchasing)->get('/master/warehouses')->assertOk();
        $this->actingAs($purchasing)->post('/master/warehouses', [
            'code' => 'WH-NEW-02',
            'name' => 'Blocked For Purchasing',
        ])->assertForbidden();
        $this->actingAs($purchasing)->put("/master/warehouses/{$warehouse->id}", [
            'code' => 'WH-JKT-01',
            'name' => 'Blocked For Purchasing',
        ])->assertForbidden();
        $this->actingAs($purchasing)->patch("/master/warehouses/{$warehouse->id}/toggle-status")->assertForbidden();

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->delete("/master/warehouses/{$warehouse->id}")
            ->assertStatus(405);
    }
}
