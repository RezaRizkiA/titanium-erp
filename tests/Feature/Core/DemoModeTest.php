<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\DemoMode;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     users: array<string, User>,
     *     warehouses: array{jkt: Warehouse, sby: Warehouse}
     * }
     */
    private function seedDemoAccounts(): array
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

        $definitions = [
            [
                'name' => 'Budi Santoso',
                'email' => 'admin@titanium-erp.test',
                'phone' => '08111000001',
                'position' => 'System Administrator',
                'role' => SystemRole::SuperAdmin,
                'is_active' => true,
                'must_change_password' => false,
                'all_warehouses' => true,
                'warehouses' => [],
            ],
            [
                'name' => 'Dewi Kusuma',
                'email' => 'manager@titanium-erp.test',
                'phone' => '08111000002',
                'position' => 'Operational Manager',
                'role' => SystemRole::OperationalManager,
                'is_active' => true,
                'must_change_password' => false,
                'all_warehouses' => true,
                'warehouses' => [],
            ],
            [
                'name' => 'Rizky Pratama',
                'email' => 'purchasing@titanium-erp.test',
                'phone' => '08111000003',
                'position' => 'Purchasing Lead',
                'role' => SystemRole::Purchasing,
                'is_active' => true,
                'must_change_password' => false,
                'all_warehouses' => true,
                'warehouses' => [],
            ],
            [
                'name' => 'Andi Wijaya',
                'email' => 'warehouse@titanium-erp.test',
                'phone' => '08111000004',
                'position' => 'Warehouse Supervisor',
                'role' => SystemRole::Warehouse,
                'is_active' => true,
                'must_change_password' => false,
                'all_warehouses' => false,
                'warehouses' => [$whJkt->id],
            ],
            [
                'name' => 'Siti Rahma',
                'email' => 'sales@titanium-erp.test',
                'phone' => '08111000005',
                'position' => 'B2B Sales Executive',
                'role' => SystemRole::Sales,
                'is_active' => true,
                'must_change_password' => false,
                'all_warehouses' => true,
                'warehouses' => [],
            ],
            [
                'name' => 'Hendra Gunawan',
                'email' => 'finance@titanium-erp.test',
                'phone' => '08111000006',
                'position' => 'Finance & AR/AP Officer',
                'role' => SystemRole::Finance,
                'is_active' => true,
                'must_change_password' => false,
                'all_warehouses' => true,
                'warehouses' => [],
            ],
            [
                'name' => 'Nadia Putri',
                'email' => 'newstaff@titanium-erp.test',
                'phone' => '08111000007',
                'position' => 'Junior Sales Executive',
                'role' => SystemRole::Sales,
                'is_active' => true,
                'must_change_password' => true,
                'all_warehouses' => true,
                'warehouses' => [],
            ],
            [
                'name' => 'Fajar Hidayat',
                'email' => 'inactive@titanium-erp.test',
                'phone' => '08111000008',
                'position' => 'Former Warehouse Staff',
                'role' => SystemRole::Warehouse,
                'is_active' => false,
                'must_change_password' => false,
                'all_warehouses' => false,
                'warehouses' => [$whSby->id],
            ],
        ];

        $users = [];

        foreach ($definitions as $def) {
            $user = User::factory()->create([
                'name' => $def['name'],
                'email' => $def['email'],
                'phone' => $def['phone'],
                'position' => $def['position'],
                'password' => 'password',
                'is_active' => $def['is_active'],
                'must_change_password' => $def['must_change_password'],
                'has_all_warehouse_access' => $def['all_warehouses'],
                'email_verified_at' => now(),
            ]);

            $user->syncRoles([$def['role']->value]);
            $user->warehouses()->sync($def['warehouses']);

            $users[$def['email']] = $user;
        }

        return [
            'users' => $users,
            'warehouses' => ['jkt' => $whJkt, 'sby' => $whSby],
        ];
    }

    public function test_demo_mode_disabled_allows_normal_mutations_on_demo_emails(): void
    {
        ['users' => $users] = $this->seedDemoAccounts();
        config(['demo.enabled' => false]);

        $admin = $users['admin@titanium-erp.test'];
        $sales = $users['sales@titanium-erp.test'];
        $manager = $users['manager@titanium-erp.test'];

        $this->assertFalse(DemoMode::isEnabled());
        $this->assertSame([], DemoMode::loginAccounts());
        $this->assertFalse(DemoMode::isProtectedEmail('admin@titanium-erp.test'));
        $this->assertFalse(DemoMode::isProtectedUser($sales));
        $this->assertFalse(DemoMode::isProtectedUser(null));

        $this->actingAs($admin)
            ->post(route('admin.users.reset-password', $sales), [
                'password' => 'TempReset123!',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $sales->refresh();
        $this->assertTrue($sales->must_change_password);
        $this->assertTrue(Hash::check('TempReset123!', $sales->password));

        $this->actingAs($admin)
            ->patch(route('admin.users.toggle-status', $sales))
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($sales->fresh()->is_active);

        $this->flushSession();
        $this->actingAs($manager)
            ->put(route('password.update'), [
                'current_password' => 'password',
                'password' => 'NewSecretPass123!',
                'password_confirmation' => 'NewSecretPass123!',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('NewSecretPass123!', $manager->fresh()->password));
    }

    public function test_demo_mode_blocks_identity_and_access_mutations_on_seeded_accounts_in_user_controller(): void
    {
        ['users' => $users, 'warehouses' => $warehouses] = $this->seedDemoAccounts();
        config(['demo.enabled' => true]);

        $admin = $users['admin@titanium-erp.test'];
        $manager = $users['manager@titanium-erp.test'];
        $warehouseUser = $users['warehouse@titanium-erp.test'];
        $sales = $users['sales@titanium-erp.test'];
        $newstaff = $users['newstaff@titanium-erp.test'];
        $inactive = $users['inactive@titanium-erp.test'];

        $this->assertTrue(DemoMode::isEnabled());
        $this->assertTrue(DemoMode::isProtectedEmail('  ADMIN@TITANIUM-ERP.TEST  '));
        $this->assertFalse(DemoMode::isProtectedEmail(null));
        $this->assertFalse(DemoMode::isProtectedEmail('   '));
        $this->assertSame(array_keys($users), config('demo.protected_emails'));
        $this->assertCount(8, DemoMode::loginAccounts());
        $this->assertSame(array_keys($users), array_column(DemoMode::loginAccounts(), 'email'));

        // Email change (with mixed case and whitespace)
        $this->actingAs($admin)
            ->putJson("/admin/users/{$manager->id}", [
                'name' => $manager->name,
                'email' => '  Manager.New@Titanium-Erp.test  ',
                'phone' => $manager->phone,
                'position' => $manager->position,
                'role' => SystemRole::OperationalManager->value,
                'has_all_warehouse_access' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email'])
            ->assertJsonPath('errors.email.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

        // Role change
        $this->actingAs($admin)
            ->putJson("/admin/users/{$manager->id}", [
                'name' => $manager->name,
                'email' => $manager->email,
                'phone' => $manager->phone,
                'position' => $manager->position,
                'role' => SystemRole::Sales->value,
                'has_all_warehouse_access' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['role'])
            ->assertJsonPath('errors.role.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

        // Warehouse scope change (all -> specific)
        $this->actingAs($admin)
            ->putJson("/admin/users/{$manager->id}", [
                'name' => $manager->name,
                'email' => $manager->email,
                'phone' => $manager->phone,
                'position' => $manager->position,
                'role' => SystemRole::OperationalManager->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$warehouses['jkt']->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['warehouse_ids'])
            ->assertJsonPath('errors.warehouse_ids.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

        // Assigned warehouse ID change (specific -> different specific)
        $this->actingAs($admin)
            ->putJson("/admin/users/{$warehouseUser->id}", [
                'name' => $warehouseUser->name,
                'email' => $warehouseUser->email,
                'phone' => $warehouseUser->phone,
                'position' => $warehouseUser->position,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$warehouses['sby']->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['warehouse_ids'])
            ->assertJsonPath('errors.warehouse_ids.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

        // Toggle status & reset password blocked across seeded accounts (including admin, newstaff, inactive)
        foreach ([$admin, $sales, $newstaff, $inactive] as $target) {
            $this->actingAs($admin)
                ->patchJson("/admin/users/{$target->id}/toggle-status")
                ->assertStatus(422)
                ->assertJsonValidationErrors(['status'])
                ->assertJsonPath('errors.status.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

            $this->actingAs($admin)
                ->postJson("/admin/users/{$target->id}/reset-password", [
                    'password' => 'TempReset123!',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['password'])
                ->assertJsonPath('errors.password.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);
        }

        // Assert zero mutations persisted
        $this->assertSame('manager@titanium-erp.test', $manager->fresh()->email);
        $this->assertSame(SystemRole::OperationalManager->value, $manager->fresh()->getRoleNames()->first());
        $this->assertTrue($manager->fresh()->has_all_warehouse_access);
        $this->assertSame([$warehouses['jkt']->id], $warehouseUser->fresh()->accessibleWarehouseIds());
        $this->assertTrue($sales->fresh()->is_active);
        $this->assertTrue($newstaff->fresh()->must_change_password);
        $this->assertFalse($inactive->fresh()->is_active);
        $this->assertTrue(Hash::check('password', $sales->fresh()->password));
    }

    public function test_demo_mode_allows_updating_non_identity_fields_on_seeded_account(): void
    {
        ['users' => $users, 'warehouses' => $warehouses] = $this->seedDemoAccounts();
        config(['demo.enabled' => true]);

        $admin = $users['admin@titanium-erp.test'];
        $manager = $users['manager@titanium-erp.test'];
        $warehouseUser = $users['warehouse@titanium-erp.test'];

        $this->actingAs($admin)
            ->putJson("/admin/users/{$manager->id}", [
                'name' => 'Dewi Kusuma (Updated)',
                'email' => '  MANAGER@TITANIUM-ERP.TEST  ',
                'phone' => '08119998888',
                'position' => 'VP Operations',
                'role' => SystemRole::OperationalManager->value,
                'has_all_warehouse_access' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'phone', 'position'])
            ->assertJsonPath('errors.name.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE)
            ->assertJsonPath('errors.phone.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE)
            ->assertJsonPath('errors.position.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

        $manager->refresh();
        $this->assertSame('Dewi Kusuma', $manager->name);
        $this->assertSame('08111000002', $manager->phone);
        $this->assertSame('Operational Manager', $manager->position);
        $this->assertSame('manager@titanium-erp.test', $manager->email);

        // Submitting identical values (case/whitespace-normalized email, trimmed phone/position) succeeds as a no-op
        $this->actingAs($admin)
            ->put("/admin/users/{$manager->id}", [
                'name' => '  '.$manager->name.'  ',
                'email' => '  MANAGER@TITANIUM-ERP.TEST  ',
                'phone' => '  '.$manager->phone.'  ',
                'position' => '  '.$manager->position.'  ',
                'role' => SystemRole::OperationalManager->value,
                'has_all_warehouse_access' => true,
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        // Trimmed nullable phone/position matching null also succeeds as a no-op
        $manager->forceFill(['phone' => null, 'position' => null])->save();
        $this->actingAs($admin)
            ->put("/admin/users/{$manager->id}", [
                'name' => $manager->name,
                'email' => $manager->email,
                'phone' => '   ',
                'position' => '',
                'role' => SystemRole::OperationalManager->value,
                'has_all_warehouse_access' => true,
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        // Same warehouse IDs in reversed order (with unchanged identity fields) remain allowed
        $warehouseUser->warehouses()->sync([$warehouses['jkt']->id, $warehouses['sby']->id]);

        $this->actingAs($admin)
            ->put("/admin/users/{$warehouseUser->id}", [
                'name' => $warehouseUser->name,
                'email' => $warehouseUser->email,
                'phone' => $warehouseUser->phone,
                'position' => $warehouseUser->position,
                'role' => SystemRole::Warehouse->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$warehouses['sby']->id, $warehouses['jkt']->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Andi Wijaya', $warehouseUser->fresh()->name);
    }

    public function test_demo_mode_blocks_self_password_and_email_changes_on_seeded_accounts(): void
    {
        ['users' => $users] = $this->seedDemoAccounts();
        config(['demo.enabled' => true]);

        $sales = $users['sales@titanium-erp.test'];

        $this->actingAs($sales)
            ->put('/settings/password', [
                'current_password' => 'password',
                'password' => 'NewSecretPass123!',
                'password_confirmation' => 'NewSecretPass123!',
            ])
            ->assertSessionHasErrors([
                'current_password' => DemoMode::PROTECTED_ACCOUNT_MESSAGE,
            ]);

        $this->assertTrue(Hash::check('password', $sales->fresh()->password));

        $this->actingAs($sales)
            ->patch('/settings/profile', [
                'name' => $sales->name,
                'email' => '  Sales.New@Titanium-Erp.test  ',
            ])
            ->assertSessionHasErrors([
                'email' => DemoMode::PROTECTED_ACCOUNT_MESSAGE,
            ]);

        $this->assertSame('sales@titanium-erp.test', $sales->fresh()->email);

        // Updating name on seeded account is also blocked in Demo Mode
        $this->actingAs($sales)
            ->patchJson('/settings/profile', [
                'name' => 'Siti Rahma (Demo)',
                'email' => '  SALES@TITANIUM-ERP.TEST  ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name'])
            ->assertJsonPath('errors.name.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

        $this->assertSame('Siti Rahma', $sales->fresh()->name);

        // Submitting identical name and normalized email succeeds as a no-op
        $this->actingAs($sales)
            ->patch('/settings/profile', [
                'name' => '  '.$sales->name.'  ',
                'email' => '  SALES@TITANIUM-ERP.TEST  ',
            ])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Siti Rahma', $sales->fresh()->name);
        $this->assertNotNull($sales->fresh()->email_verified_at);
    }

    public function test_demo_mode_blocks_smtp_password_reset_with_case_and_whitespace_evasion(): void
    {
        $this->seedDemoAccounts();
        config(['demo.enabled' => true]);
        Notification::fake();

        foreach (['  ADMIN@TITANIUM-ERP.TEST  ', '  INACTIVE@TITANIUM-ERP.TEST  '] as $email) {
            $this->post('/forgot-password', [
                'email' => $email,
            ])->assertSessionHasErrors([
                'email' => DemoMode::PROTECTED_ACCOUNT_MESSAGE,
            ]);

            $this->post('/reset-password', [
                'token' => 'fake-token',
                'email' => $email,
                'password' => 'NewSecretPass123!',
                'password_confirmation' => 'NewSecretPass123!',
            ])->assertSessionHasErrors([
                'email' => DemoMode::PROTECTED_ACCOUNT_MESSAGE,
            ]);
        }

        Notification::assertNothingSent();
    }

    public function test_demo_mode_allows_full_lifecycle_for_newly_created_non_demo_staff(): void
    {
        ['users' => $users, 'warehouses' => $warehouses] = $this->seedDemoAccounts();
        config(['demo.enabled' => true]);

        $admin = $users['admin@titanium-erp.test'];

        $this->actingAs($admin)
            ->post('/admin/users', [
                'name' => 'Visitor Staff',
                'email' => 'visitor@example.test',
                'phone' => '08123456789',
                'position' => 'Demo Tester',
                'role' => SystemRole::Sales->value,
                'password' => 'InitialPass123!',
                'has_all_warehouse_access' => true,
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $visitor = User::query()->where('email', 'visitor@example.test')->firstOrFail();

        $this->actingAs($admin)
            ->put("/admin/users/{$visitor->id}", [
                'name' => 'Visitor Staff',
                'email' => 'visitor@example.test',
                'phone' => '08123456789',
                'position' => 'Procurement Tester',
                'role' => SystemRole::Purchasing->value,
                'has_all_warehouse_access' => false,
                'warehouse_ids' => [$warehouses['jkt']->id],
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(SystemRole::Purchasing->value, $visitor->fresh()->getRoleNames()->first());
        $this->assertSame([$warehouses['jkt']->id], $visitor->fresh()->accessibleWarehouseIds());

        $this->actingAs($admin)
            ->post("/admin/users/{$visitor->id}/reset-password", [
                'password' => 'TempPass456!',
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('TempPass456!', $visitor->fresh()->password));
        $this->assertTrue($visitor->fresh()->must_change_password);

        $this->flushSession();
        $this->actingAs($visitor->fresh())
            ->put('/settings/password', [
                'current_password' => 'TempPass456!',
                'password' => 'VisitorOwnPass789!',
                'password_confirmation' => 'VisitorOwnPass789!',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('VisitorOwnPass789!', $visitor->fresh()->password));
        $this->assertFalse($visitor->fresh()->must_change_password);

        $this->flushSession();
        $this->actingAs($visitor->fresh())
            ->patch('/settings/profile', [
                'name' => 'Visitor Renamed',
                'email' => 'visitor.updated@example.test',
            ])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasNoErrors();

        $this->assertSame('visitor.updated@example.test', $visitor->fresh()->email);

        $this->flushSession();
        $this->actingAs($admin)
            ->patch("/admin/users/{$visitor->id}/toggle-status")
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($visitor->fresh()->is_active);
    }

    public function test_login_and_dashboard_do_not_expose_demo_metadata_when_disabled(): void
    {
        ['users' => $users] = $this->seedDemoAccounts();
        config(['demo.enabled' => false]);

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/Login')
                ->has('demoAccounts', 0)
                ->where('demo', ['enabled' => false])
                ->missing('demo.reset_time')
                ->missing('demo.reset_timezone')
            );

        $this->actingAs($users['admin@titanium-erp.test'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demo', ['enabled' => false])
                ->missing('demo.reset_time')
                ->missing('demo.reset_timezone')
            );
    }

    public function test_login_and_dashboard_expose_demo_metadata_when_enabled(): void
    {
        ['users' => $users] = $this->seedDemoAccounts();
        config([
            'demo.enabled' => true,
            'demo.reset_time' => '03:00',
            'demo.reset_timezone' => 'Asia/Jakarta',
        ]);

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('auth/Login')
                ->has('demoAccounts', 8)
                ->where('demo.enabled', true)
            );

        $this->actingAs($users['admin@titanium-erp.test'])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('demo', [
                    'enabled' => true,
                    'reset_time' => '03:00',
                    'reset_timezone' => 'Asia/Jakarta',
                ])
            );
    }
}
