<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_permission_boundaries_for_staff_endpoints(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $sales = User::factory()->create(['is_active' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $target = User::factory()->create(['is_active' => true]);
        $target->assignRole(SystemRole::Warehouse->value);

        $this->actingAs($manager)->get('/admin/users')->assertOk();

        $this->actingAs($manager)->post('/admin/users', [
            'name' => 'Unauthorized Create',
            'email' => 'unauth-create@titanium-erp.test',
            'phone' => '081200000001',
            'position' => 'Sales Staff',
            'role' => SystemRole::Sales->value,
            'password' => 'TempPass123!',
        ])->assertForbidden();

        $this->actingAs($manager)->put("/admin/users/{$target->id}", [
            'name' => 'Unauthorized Update',
            'email' => $target->email,
            'phone' => '081200000002',
            'position' => 'Warehouse Staff',
            'role' => SystemRole::Warehouse->value,
        ])->assertForbidden();

        $this->actingAs($manager)->patch("/admin/users/{$target->id}/toggle-status")
            ->assertForbidden();

        $this->actingAs($manager)->post("/admin/users/{$target->id}/reset-password", [
            'password' => 'ResetTemp123!',
        ])->assertForbidden();

        $this->actingAs($sales)->get('/admin/users')->assertForbidden();

        $deleteResponse = $this->actingAs($superAdmin)->delete("/admin/users/{$target->id}");
        $this->assertContains($deleteResponse->getStatusCode(), [404, 405]);
    }

    public function test_super_admin_can_create_edit_filter_and_reset_temporary_password_without_logging_secrets(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        User::factory()->create([
            'name' => 'Siti Rahayu',
            'email' => 'siti@titanium-erp.test',
            'is_active' => false,
        ])->assignRole(SystemRole::Sales->value);

        $this->actingAs($superAdmin)->post(route('admin.users.store'), [
            'name' => 'Budi Santoso',
            'email' => 'budi@titanium-erp.test',
            'phone' => '081234567890',
            'position' => 'Warehouse Lead Surabaya',
            'role' => SystemRole::Warehouse->value,
            'password' => 'TempPass123!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $staff = User::where('email', 'budi@titanium-erp.test')->firstOrFail();

        $this->assertSame('Budi Santoso', $staff->name);
        $this->assertSame('081234567890', $staff->phone);
        $this->assertSame('Warehouse Lead Surabaya', $staff->position);
        $this->assertNotNull($staff->email_verified_at);
        $this->assertTrue($staff->is_active);
        $this->assertTrue($staff->must_change_password);
        $this->assertTrue(Hash::check('TempPass123!', $staff->password));
        $this->assertSame([SystemRole::Warehouse->value], $staff->getRoleNames()->all());

        $this->actingAs($superAdmin)
            ->get('/admin/users?search=Budi&role=Warehouse&status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/users/Index')
                ->has('users.data', 1)
                ->where('users.data.0.email', 'budi@titanium-erp.test')
                ->where('users.data.0.role', SystemRole::Warehouse->value)
                ->where('filters.search', 'Budi')
                ->where('filters.role', SystemRole::Warehouse->value)
                ->where('filters.status', 'active')
                ->has('roles')
            );

        $this->actingAs($superAdmin)->put("/admin/users/{$staff->id}", [
            'name' => 'Budi Pratama',
            'email' => 'budi.pratama@titanium-erp.test',
            'phone' => '081298765432',
            'position' => 'Purchasing Supervisor',
            'role' => SystemRole::Purchasing->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $staff->refresh();

        $this->assertSame('Budi Pratama', $staff->name);
        $this->assertSame('budi.pratama@titanium-erp.test', $staff->email);
        $this->assertSame('081298765432', $staff->phone);
        $this->assertSame('Purchasing Supervisor', $staff->position);
        $this->assertSame([SystemRole::Purchasing->value], $staff->getRoleNames()->all());

        $roleChangedLog = Activity::query()
            ->where('log_name', 'User')
            ->where('event', 'role_changed')
            ->where('subject_id', $staff->id)
            ->firstOrFail();

        $roleChanges = $roleChangedLog->attribute_changes?->toArray() ?? [];
        $this->assertSame(SystemRole::Warehouse->value, $roleChanges['old']['role'] ?? null);
        $this->assertSame(SystemRole::Purchasing->value, $roleChanges['attributes']['role'] ?? null);

        $staff->update(['must_change_password' => false]);

        $this->actingAs($superAdmin)->post("/admin/users/{$staff->id}/reset-password", [
            'password' => 'ResetTemp456!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $staff->refresh();

        $this->assertTrue($staff->must_change_password);
        $this->assertTrue(Hash::check('ResetTemp456!', $staff->password));
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'User',
            'event' => 'temporary_password_reset',
            'subject_id' => $staff->id,
        ]);

        foreach (Activity::all() as $activity) {
            $changes = $activity->attribute_changes?->toArray() ?? [];
            $properties = $activity->properties?->toArray() ?? [];

            $this->assertArrayNotHasKey('password', $changes);
            $this->assertArrayNotHasKey('remember_token', $changes);
            $this->assertArrayNotHasKey('password', $changes['attributes'] ?? []);
            $this->assertArrayNotHasKey('remember_token', $changes['attributes'] ?? []);
            $this->assertArrayNotHasKey('password', $changes['old'] ?? []);
            $this->assertArrayNotHasKey('remember_token', $changes['old'] ?? []);
            $this->assertArrayNotHasKey('password', $properties);
            $this->assertArrayNotHasKey('remember_token', $properties);

            $serializedChanges = json_encode($changes) ?: '';
            $serializedProperties = json_encode($properties) ?: '';

            $this->assertStringNotContainsString('TempPass123!', $serializedChanges);
            $this->assertStringNotContainsString('ResetTemp456!', $serializedChanges);
            $this->assertStringNotContainsString('TempPass123!', $serializedProperties);
            $this->assertStringNotContainsString('ResetTemp456!', $serializedProperties);
        }
    }

    public function test_anti_lockout_and_unknown_role_protections(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        User::factory()->create(['is_active' => false])
            ->assignRole(SystemRole::SuperAdmin->value);

        $salesStaff = User::factory()->create(['is_active' => true]);
        $salesStaff->assignRole(SystemRole::Sales->value);

        $delegatedUpdater = User::factory()->create(['is_active' => true]);
        $delegatedUpdater->assignRole(SystemRole::OperationalManager->value);
        $delegatedUpdater->givePermissionTo(SystemPermission::UsersUpdate->value);

        $this->actingAs($superAdmin)->postJson('/admin/users', [
            'name' => 'Forged Role Staff',
            'email' => 'forged@titanium-erp.test',
            'role' => 'NonExistentRole',
            'password' => 'TempPass123!',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'forged@titanium-erp.test']);

        $this->actingAs($superAdmin)->putJson("/admin/users/{$salesStaff->id}", [
            'name' => $salesStaff->name,
            'email' => $salesStaff->email,
            'role' => 'GhostRole',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');

        $this->assertSame([SystemRole::Sales->value], $salesStaff->fresh()->getRoleNames()->all());

        $this->actingAs($superAdmin)->patchJson("/admin/users/{$superAdmin->id}/toggle-status")
            ->assertUnprocessable();

        $this->assertTrue($superAdmin->fresh()->is_active);

        $this->actingAs($superAdmin)->putJson("/admin/users/{$superAdmin->id}", [
            'name' => $superAdmin->name,
            'email' => $superAdmin->email,
            'role' => SystemRole::Sales->value,
        ])->assertUnprocessable()->assertJsonValidationErrors('role');

        $this->assertSame([SystemRole::SuperAdmin->value], $superAdmin->fresh()->getRoleNames()->all());

        $this->actingAs($delegatedUpdater)->patchJson("/admin/users/{$superAdmin->id}/toggle-status")
            ->assertUnprocessable();

        $this->assertTrue($superAdmin->fresh()->is_active);

        $secondSuperAdmin = User::factory()->create(['is_active' => true]);
        $secondSuperAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($secondSuperAdmin)->patch("/admin/users/{$superAdmin->id}/toggle-status")
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertFalse($superAdmin->fresh()->is_active);

        $this->actingAs($secondSuperAdmin)->patch("/admin/users/{$superAdmin->id}/toggle-status")
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertTrue($superAdmin->fresh()->is_active);

        $this->actingAs($secondSuperAdmin)->put("/admin/users/{$superAdmin->id}", [
            'name' => $superAdmin->name,
            'email' => $superAdmin->email,
            'role' => SystemRole::Sales->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([SystemRole::Sales->value], $superAdmin->fresh()->getRoleNames()->all());
    }
}
