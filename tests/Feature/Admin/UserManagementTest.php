<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

        $initialRoleLog = Activity::query()
            ->where('log_name', 'User')
            ->where('event', 'role_assigned')
            ->where('subject_type', User::class)
            ->where('subject_id', $staff->id)
            ->firstOrFail();

        $initialRoleChanges = $initialRoleLog->attribute_changes?->toArray() ?? [];
        $this->assertSame($superAdmin->id, $initialRoleLog->causer_id);
        $this->assertSame([], $initialRoleChanges['old'] ?? null);
        $this->assertSame(SystemRole::Warehouse->value, $initialRoleChanges['attributes']['role'] ?? null);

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
            ->assertForbidden();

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

    public function test_delegated_non_super_admin_cannot_create_promote_modify_or_reset_super_admin(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create([
            'is_active' => true,
            'must_change_password' => false,
            'password' => 'OriginalSuperPass123!',
        ]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $secondSuperAdmin = User::factory()->create(['is_active' => true]);
        $secondSuperAdmin->assignRole(SystemRole::SuperAdmin->value);

        $salesStaff = User::factory()->create(['is_active' => true]);
        $salesStaff->assignRole(SystemRole::Sales->value);

        $delegatedAdmin = User::factory()->create(['is_active' => true]);
        $delegatedAdmin->assignRole(SystemRole::OperationalManager->value);
        $delegatedAdmin->givePermissionTo([
            SystemPermission::UsersCreate->value,
            SystemPermission::UsersUpdate->value,
        ]);

        // Allowed: managing regular non-Super Admin staff still works
        $this->actingAs($delegatedAdmin)->post('/admin/users', [
            'name' => 'Allowed Regular Staff',
            'email' => 'regular@titanium-erp.test',
            'role' => SystemRole::Warehouse->value,
            'password' => 'TempPass123!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'regular@titanium-erp.test']);

        $this->actingAs($delegatedAdmin)->put("/admin/users/{$salesStaff->id}", [
            'name' => 'Updated Sales Staff',
            'email' => $salesStaff->email,
            'role' => SystemRole::Purchasing->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([SystemRole::Purchasing->value], $salesStaff->fresh()->getRoleNames()->all());

        // Blocked: creating a Super Admin
        $this->actingAs($delegatedAdmin)->postJson('/admin/users', [
            'name' => 'Escalated Admin',
            'email' => 'escalated@titanium-erp.test',
            'role' => SystemRole::SuperAdmin->value,
            'password' => 'TempPass123!',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'escalated@titanium-erp.test']);

        // Blocked: self-promotion to Super Admin
        $this->actingAs($delegatedAdmin)->putJson("/admin/users/{$delegatedAdmin->id}", [
            'name' => $delegatedAdmin->name,
            'email' => $delegatedAdmin->email,
            'role' => SystemRole::SuperAdmin->value,
        ])->assertForbidden();

        $this->assertSame([SystemRole::OperationalManager->value], $delegatedAdmin->fresh()->getRoleNames()->all());

        // Blocked: promoting another staff member to Super Admin
        $this->actingAs($delegatedAdmin)->putJson("/admin/users/{$salesStaff->id}", [
            'name' => $salesStaff->name,
            'email' => $salesStaff->email,
            'role' => SystemRole::SuperAdmin->value,
        ])->assertForbidden();

        $this->assertSame([SystemRole::Purchasing->value], $salesStaff->fresh()->getRoleNames()->all());

        // Blocked: editing/demoting an existing Super Admin (even when 2 active Super Admins exist)
        $this->actingAs($delegatedAdmin)->putJson("/admin/users/{$superAdmin->id}", [
            'name' => 'Tampered Super Admin',
            'email' => $superAdmin->email,
            'role' => SystemRole::Sales->value,
        ])->assertForbidden();

        $this->assertSame([SystemRole::SuperAdmin->value], $superAdmin->fresh()->getRoleNames()->all());

        // Blocked: deactivating a Super Admin (even when 2 active Super Admins exist)
        $this->actingAs($delegatedAdmin)->patchJson("/admin/users/{$superAdmin->id}/toggle-status")
            ->assertForbidden();

        $this->assertTrue($superAdmin->fresh()->is_active);

        // Blocked: resetting a Super Admin's temporary password
        $this->actingAs($delegatedAdmin)->postJson("/admin/users/{$superAdmin->id}/reset-password", [
            'password' => 'HijackedPass999!',
        ])->assertForbidden();

        $superAdmin->refresh();
        $this->assertFalse($superAdmin->must_change_password);
        $this->assertTrue(Hash::check('OriginalSuperPass123!', $superAdmin->password));
    }

    public function test_staff_emails_are_normalized_to_lowercase_and_unique_case_insensitively(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $otherStaff = User::factory()->create(['is_active' => true]);
        $otherStaff->assignRole(SystemRole::Sales->value);

        $this->actingAs($superAdmin)->post(route('admin.users.store'), [
            'name' => 'Alice Case Test',
            'email' => '  Alice@Titanium-ERP.test  ',
            'role' => SystemRole::Sales->value,
            'password' => 'TempPass123!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $alice = User::where('email', 'alice@titanium-erp.test')->firstOrFail();

        $this->actingAs($superAdmin)->postJson(route('admin.users.store'), [
            'name' => 'Alice Duplicate',
            'email' => 'ALICE@TITANIUM-ERP.TEST',
            'role' => SystemRole::Sales->value,
            'password' => 'TempPass123!',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->actingAs($superAdmin)->put(route('admin.users.update', $alice), [
            'name' => 'Alice Updated',
            'email' => '  Alice.Updated@Titanium-ERP.test  ',
            'role' => SystemRole::Sales->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('alice.updated@titanium-erp.test', $alice->fresh()->email);

        $this->actingAs($superAdmin)->putJson(route('admin.users.update', $otherStaff), [
            'name' => $otherStaff->name,
            'email' => 'ALICE.UPDATED@TITANIUM-ERP.TEST',
            'role' => SystemRole::Sales->value,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $directUser = User::factory()->create([
            'email' => '  Direct.Model@Titanium-ERP.TEST  ',
        ]);

        $this->assertSame('direct.model@titanium-erp.test', $directUser->fresh()->email);
    }

    public function test_staff_mutations_acquire_pessimistic_locks_for_anti_lockout_and_role_assignment(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $secondSuperAdmin = User::factory()->create(['is_active' => true]);
        $secondSuperAdmin->assignRole(SystemRole::SuperAdmin->value);

        $salesStaff = User::factory()->create(['is_active' => true]);
        $salesStaff->assignRole(SystemRole::Sales->value);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        // 1. store() locks roles row with FOR UPDATE
        $queries = [];
        $this->actingAs($superAdmin)->post(route('admin.users.store'), [
            'name' => 'Locked Store Staff',
            'email' => 'locked.store@titanium-erp.test',
            'role' => SystemRole::Sales->value,
            'password' => 'TempPass123!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $storeRolesLockIndex = $this->findLockQueryIndex($queries, '"roles"');
        $this->assertNotNull($storeRolesLockIndex, 'Expected store() to acquire a FOR UPDATE lock on roles.');

        // 2. update() locks roles row(s) before users row with FOR UPDATE
        $queries = [];
        $this->actingAs($superAdmin)->put(route('admin.users.update', $secondSuperAdmin), [
            'name' => $secondSuperAdmin->name,
            'email' => $secondSuperAdmin->email,
            'role' => SystemRole::Sales->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $updateRolesLockIndex = $this->findLockQueryIndex($queries, '"roles"');
        $updateUsersLockIndex = $this->findLockQueryIndex($queries, '"users"');
        $this->assertNotNull($updateRolesLockIndex, 'Expected update() to acquire a FOR UPDATE lock on roles.');
        $this->assertNotNull($updateUsersLockIndex, 'Expected update() to acquire a FOR UPDATE lock on users.');
        $this->assertLessThan($updateUsersLockIndex, $updateRolesLockIndex, 'Expected update() to lock roles before users.');

        // 3. toggleStatus() locks roles row before users row with FOR UPDATE
        $queries = [];
        $this->actingAs($superAdmin)->patch(route('admin.users.toggle-status', $salesStaff))
            ->assertRedirect()->assertSessionHasNoErrors();

        $toggleRolesLockIndex = $this->findLockQueryIndex($queries, '"roles"');
        $toggleUsersLockIndex = $this->findLockQueryIndex($queries, '"users"');
        $this->assertNotNull($toggleRolesLockIndex, 'Expected toggleStatus() to acquire a FOR UPDATE lock on roles.');
        $this->assertNotNull($toggleUsersLockIndex, 'Expected toggleStatus() to acquire a FOR UPDATE lock on users.');
        $this->assertLessThan($toggleUsersLockIndex, $toggleRolesLockIndex, 'Expected toggleStatus() to lock roles before users.');

        // 4. resetPassword() locks roles row before users row with FOR UPDATE
        $queries = [];
        $this->actingAs($superAdmin)->post(route('admin.users.reset-password', $salesStaff), [
            'password' => 'ResetLockPass123!',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $resetRolesLockIndex = $this->findLockQueryIndex($queries, '"roles"');
        $resetUsersLockIndex = $this->findLockQueryIndex($queries, '"users"');
        $this->assertNotNull($resetRolesLockIndex, 'Expected resetPassword() to acquire a FOR UPDATE lock on roles.');
        $this->assertNotNull($resetUsersLockIndex, 'Expected resetPassword() to acquire a FOR UPDATE lock on users.');
        $this->assertLessThan($resetUsersLockIndex, $resetRolesLockIndex, 'Expected resetPassword() to lock roles before users.');
    }

    /**
     * @param  list<string>  $queries
     */
    private function findLockQueryIndex(array $queries, string $table): ?int
    {
        foreach ($queries as $index => $sql) {
            if (str_contains($sql, 'for update') && str_contains($sql, $table)) {
                return $index;
            }
        }

        return null;
    }
}
