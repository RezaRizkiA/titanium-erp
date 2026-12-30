<?php

namespace Tests\Feature\Core;

use App\Enums\StockOpnameType;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Providers\AppServiceProvider;
use App\Support\DemoMode;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DemoSurgicalGuardrailsTest extends TestCase
{
    use RefreshDatabase;

    private function createSuperAdmin(string $email = 'super@example.test'): User
    {
        $user = User::factory()->create([
            'name' => 'Super Tester',
            'email' => $email,
            'is_active' => true,
            'has_all_warehouse_access' => true,
            'email_verified_at' => now(),
        ]);
        $user->syncRoles([SystemRole::SuperAdmin->value]);

        return $user;
    }

    /**
     * @return array<string, User>
     */
    private function seedDemoUsers(Warehouse $whJkt, Warehouse $whSby): array
    {
        $definitions = [
            ['name' => 'Budi Santoso', 'email' => 'admin@titanium-erp.test', 'phone' => '08111000001', 'position' => 'System Administrator', 'role' => SystemRole::SuperAdmin, 'is_active' => true, 'all' => true, 'warehouses' => []],
            ['name' => 'Dewi Kusuma', 'email' => 'manager@titanium-erp.test', 'phone' => '08111000002', 'position' => 'Operational Manager', 'role' => SystemRole::OperationalManager, 'is_active' => true, 'all' => true, 'warehouses' => []],
            ['name' => 'Rizky Pratama', 'email' => 'purchasing@titanium-erp.test', 'phone' => '08111000003', 'position' => 'Purchasing Lead', 'role' => SystemRole::Purchasing, 'is_active' => true, 'all' => true, 'warehouses' => []],
            ['name' => 'Andi Wijaya', 'email' => 'warehouse@titanium-erp.test', 'phone' => '08111000004', 'position' => 'Warehouse Supervisor', 'role' => SystemRole::Warehouse, 'is_active' => true, 'all' => false, 'warehouses' => [$whJkt->id]],
            ['name' => 'Siti Rahma', 'email' => 'sales@titanium-erp.test', 'phone' => '08111000005', 'position' => 'B2B Sales Executive', 'role' => SystemRole::Sales, 'is_active' => true, 'all' => true, 'warehouses' => []],
            ['name' => 'Hendra Gunawan', 'email' => 'finance@titanium-erp.test', 'phone' => '08111000006', 'position' => 'Finance & AR/AP Officer', 'role' => SystemRole::Finance, 'is_active' => true, 'all' => true, 'warehouses' => []],
            ['name' => 'Nadia Putri', 'email' => 'newstaff@titanium-erp.test', 'phone' => '08111000007', 'position' => 'Junior Sales Executive', 'role' => SystemRole::Sales, 'is_active' => true, 'all' => true, 'warehouses' => []],
            ['name' => 'Fajar Hidayat', 'email' => 'inactive@titanium-erp.test', 'phone' => '08111000008', 'position' => 'Former Warehouse Staff', 'role' => SystemRole::Warehouse, 'is_active' => false, 'all' => false, 'warehouses' => [$whSby->id]],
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
                'has_all_warehouse_access' => $def['all'],
                'email_verified_at' => now(),
            ]);
            $user->syncRoles([$def['role']->value]);
            $user->warehouses()->sync($def['warehouses']);
            $users[$def['email']] = $user;
        }

        return $users;
    }

    public function test_demo_mode_blocks_system_role_permission_edits_while_custom_roles_remain_editable(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        config(['demo.enabled' => true]);

        $superAdmin = $this->createSuperAdmin();

        $editableSystemRoles = [
            SystemRole::OperationalManager,
            SystemRole::Purchasing,
            SystemRole::Warehouse,
            SystemRole::Sales,
            SystemRole::Finance,
        ];

        foreach ($editableSystemRoles as $roleEnum) {
            $role = Role::query()->where('name', $roleEnum->value)->firstOrFail();
            $originalPermissions = $role->permissions()->pluck('name')->sort()->values()->all();

            $this->actingAs($superAdmin)
                ->putJson(route('admin.roles.update', $role), [
                    'name' => $role->name,
                    'permissions' => [SystemPermission::UsersView->value],
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['permissions']);

            $this->assertSame(
                $originalPermissions,
                $role->fresh()->permissions()->pluck('name')->sort()->values()->all(),
            );
        }

        $this->actingAs($superAdmin)
            ->post(route('admin.roles.store'), [
                'name' => 'Demo Custom Auditor',
                'permissions' => [SystemPermission::UsersView->value],
            ])
            ->assertRedirect(route('admin.roles.index'))
            ->assertSessionHasNoErrors();

        $customRole = Role::query()->where('name', 'Demo Custom Auditor')->firstOrFail();

        $this->actingAs($superAdmin)
            ->put(route('admin.roles.update', $customRole), [
                'name' => 'Demo Custom Auditor Updated',
                'permissions' => [
                    SystemPermission::UsersView->value,
                    SystemPermission::RolesView->value,
                ],
            ])
            ->assertRedirect(route('admin.roles.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Demo Custom Auditor Updated', $customRole->fresh()->name);
        $this->assertEqualsCanonicalizing(
            [SystemPermission::UsersView->value, SystemPermission::RolesView->value],
            $customRole->fresh()->permissions()->pluck('name')->all(),
        );

        $this->actingAs($superAdmin)
            ->delete(route('admin.roles.destroy', $customRole))
            ->assertRedirect(route('admin.roles.index'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('roles', ['id' => $customRole->id]);
    }

    public function test_demo_mode_blocks_company_profile_update_and_logo_delete(): void
    {
        Storage::fake('public');
        $this->seed(RoleAndPermissionSeeder::class);
        config(['demo.enabled' => true]);

        $superAdmin = $this->createSuperAdmin();
        $profile = CompanyProfile::current();
        $existingLogo = 'company-logos/seeded-logo.png';
        Storage::disk('public')->put($existingLogo, 'fake-image-content');
        $profile->update(['logo_path' => $existingLogo]);

        $this->actingAs($superAdmin)
            ->get(route('admin.company-profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/company-profile/Edit')
                ->where('demo.enabled', true)
            );

        $this->actingAs($superAdmin)
            ->postJson(route('admin.company-profile.update'), [
                'name' => 'Defaced Company Name',
                'logo' => UploadedFile::fake()->image('new-logo.png', 200, 200),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $this->assertSame('PT Titanium Jaya Distribusi', $profile->fresh()->name);
        $this->assertSame($existingLogo, $profile->fresh()->logo_path);
        $this->assertSame([$existingLogo], Storage::disk('public')->allFiles('company-logos'));

        $this->actingAs($superAdmin)
            ->deleteJson(route('admin.company-profile.destroy-logo'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['logo']);

        $this->assertSame($existingLogo, $profile->fresh()->logo_path);
        Storage::disk('public')->assertExists($existingLogo);
    }

    public function test_demo_mode_locks_profile_fields_on_seeded_users_while_allowing_new_users(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'is_active' => true]);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'is_active' => true]);
        $users = $this->seedDemoUsers($whJkt, $whSby);

        config(['demo.enabled' => true]);

        $admin = $users['admin@titanium-erp.test'];

        foreach ($users as $target) {
            $roleName = $target->getRoleNames()->first();
            $basePayload = [
                'name' => $target->name,
                'email' => $target->email,
                'phone' => $target->phone,
                'position' => $target->position,
                'role' => $roleName,
                'has_all_warehouse_access' => $target->hasAllWarehouseAccess(),
                'warehouse_ids' => $target->hasAllWarehouseAccess() ? [] : $target->accessibleWarehouseIds(),
            ];

            $this->flushSession();
            $this->actingAs($admin)
                ->putJson(route('admin.users.update', $target), [
                    ...$basePayload,
                    'name' => 'Tampered Name',
                    'phone' => '08999999999',
                    'position' => 'Tampered Role',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['name', 'phone', 'position'])
                ->assertJsonPath('errors.name.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE)
                ->assertJsonPath('errors.phone.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE)
                ->assertJsonPath('errors.position.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);

            // Submitting identical values succeeds as a no-op
            $this->actingAs($admin)
                ->put(route('admin.users.update', $target), [
                    ...$basePayload,
                    'email' => '  '.mb_strtoupper($target->email).'  ',
                ])
                ->assertRedirect(route('admin.users.index'))
                ->assertSessionHasNoErrors();

            // Settings profile name change blocked on active seeded user; inactive user is logged out (401)
            $this->flushSession();
            $profileResponse = $this->actingAs($target)
                ->patchJson(route('profile.update'), [
                    'name' => 'Self Renamed Demo',
                    'email' => $target->email,
                ]);

            if ($target->is_active) {
                $profileResponse
                    ->assertStatus(422)
                    ->assertJsonValidationErrors(['name'])
                    ->assertJsonPath('errors.name.0', DemoMode::PROTECTED_ACCOUNT_MESSAGE);
            } else {
                $profileResponse->assertRedirect(route('login'));
            }

            $this->assertSame($target->name, $target->fresh()->name);
        }

        // Newly created non-demo user remains fully editable
        $this->flushSession();
        $this->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Visitor User',
                'email' => 'visitor@example.test',
                'phone' => '08123456789',
                'position' => 'Tester',
                'role' => SystemRole::Sales->value,
                'password' => 'VisitorPass123!',
                'has_all_warehouse_access' => true,
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $visitor = User::query()->where('email', 'visitor@example.test')->firstOrFail();

        $this->actingAs($admin)
            ->put(route('admin.users.update', $visitor), [
                'name' => 'Visitor Renamed',
                'email' => 'visitor@example.test',
                'phone' => '08129998888',
                'position' => 'Senior Tester',
                'role' => SystemRole::Sales->value,
                'has_all_warehouse_access' => true,
            ])
            ->assertRedirect(route('admin.users.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Visitor Renamed', $visitor->fresh()->name);
        $this->assertSame('08129998888', $visitor->fresh()->phone);
        $this->assertSame('Senior Tester', $visitor->fresh()->position);

        $this->flushSession();
        $this->actingAs($visitor->fresh())
            ->patch(route('profile.update'), [
                'name' => 'Visitor Self Updated',
                'email' => 'visitor@example.test',
            ])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Visitor Self Updated', $visitor->fresh()->name);
    }

    public function test_demo_mode_freezes_active_seed_codes_blocks_deactivation_allows_inactive_seed_and_preserves_non_demo(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $superAdmin = $this->createSuperAdmin();
        config(['demo.enabled' => true]);

        $whJkt = Warehouse::query()->where('code', 'WH-JKT-01')->firstOrFail();
        $whBdg = Warehouse::query()->where('code', 'WH-BDG-01')->firstOrFail();
        $catElk = Category::query()->where('code', 'CAT-ELK')->firstOrFail();
        $catPlb = Category::query()->where('code', 'CAT-PLB')->firstOrFail();
        $uomPcs = Uom::query()->where('code', 'PCS')->firstOrFail();
        $prodElk = Product::query()->where('sku', 'ELK-CBL-NYM315')->firstOrFail();
        $prodPlb = Product::query()->where('sku', 'PLB-VLV-BRS25')->firstOrFail();
        $sup001 = Supplier::query()->where('code', 'SUP-001')->firstOrFail();
        $sup004 = Supplier::query()->where('code', 'SUP-004')->firstOrFail();
        $cust001 = Customer::query()->where('code', 'CUST-001')->firstOrFail();
        $cust005 = Customer::query()->where('code', 'CUST-005')->firstOrFail();

        $this->assertTrue(DemoMode::isProtectedMasterCode('warehouses', '  wh-jkt-01  '));
        $this->assertFalse(DemoMode::isProtectedMasterCode('warehouses', 'WH-BDG-01'));
        $this->assertFalse(DemoMode::isProtectedMasterCode('categories', 'CAT-PLB'));
        $this->assertFalse(DemoMode::isProtectedMasterCode('products', 'PLB-VLV-BRS25'));
        $this->assertFalse(DemoMode::isProtectedMasterCode('suppliers', 'SUP-004'));
        $this->assertFalse(DemoMode::isProtectedMasterCode('customers', 'CUST-005'));

        // Active seeds: code/sku rename blocked (prevents rename-then-deactivate), deactivation blocked
        $this->actingAs($superAdmin)
            ->putJson(route('master.warehouses.update', $whJkt), ['code' => 'WH-RENAMED', 'name' => $whJkt->name])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
        $this->actingAs($superAdmin)
            ->patchJson(route('master.warehouses.toggle-status', $whJkt))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($superAdmin)
            ->putJson(route('master.categories.update', $catElk), ['code' => 'CAT-REN', 'name' => $catElk->name])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
        $this->actingAs($superAdmin)
            ->patchJson(route('master.categories.toggle-status', $catElk))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($superAdmin)
            ->putJson(route('master.uoms.update', $uomPcs), ['code' => 'UNIT', 'name' => $uomPcs->name])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
        $this->actingAs($superAdmin)
            ->patchJson(route('master.uoms.toggle-status', $uomPcs))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($superAdmin)
            ->putJson(route('master.products.update', $prodElk), [
                'sku' => 'SKU-RENAMED',
                'name' => $prodElk->name,
                'category_id' => $prodElk->category_id,
                'uom_id' => $prodElk->uom_id,
                'purchase_price' => '685000.00',
                'selling_price' => '815000.00',
                'min_stock' => $prodElk->min_stock,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);
        $this->actingAs($superAdmin)
            ->patchJson(route('master.products.toggle-status', $prodElk))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($superAdmin)
            ->putJson(route('master.suppliers.update', $sup001), [
                'code' => 'SUP-REN',
                'name' => $sup001->name,
                'payment_terms_days' => 30,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
        $this->actingAs($superAdmin)
            ->patchJson(route('master.suppliers.toggle-status', $sup001))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($superAdmin)
            ->putJson(route('master.customers.update', $cust001), [
                'code' => 'CUST-REN',
                'name' => $cust001->name,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
        $this->actingAs($superAdmin)
            ->patchJson(route('master.customers.toggle-status', $cust001))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Updating non-code field on active seed still succeeds
        $this->actingAs($superAdmin)
            ->put(route('master.warehouses.update', $whJkt), [
                'code' => 'wh-jkt-01',
                'name' => 'Jakarta Central Warehouse (Demo Note)',
            ])
            ->assertRedirect(route('master.warehouses.index'))
            ->assertSessionHasNoErrors();
        $this->assertSame('Jakarta Central Warehouse (Demo Note)', $whJkt->fresh()->name);

        // Inactive seeds remain toggleable (activate -> deactivate)
        foreach ([
            ['route' => 'master.warehouses.toggle-status', 'model' => $whBdg],
            ['route' => 'master.categories.toggle-status', 'model' => $catPlb],
            ['route' => 'master.products.toggle-status', 'model' => $prodPlb],
            ['route' => 'master.suppliers.toggle-status', 'model' => $sup004],
            ['route' => 'master.customers.toggle-status', 'model' => $cust005],
        ] as $entry) {
            $this->actingAs($superAdmin)
                ->patch(route($entry['route'], $entry['model']))
                ->assertSessionHasNoErrors();
            $this->assertTrue($entry['model']->fresh()->is_active);

            $this->actingAs($superAdmin)
                ->patch(route($entry['route'], $entry['model']))
                ->assertSessionHasNoErrors();
            $this->assertFalse($entry['model']->fresh()->is_active);
        }

        // Newly created warehouse can be renamed and toggled
        $customWh = Warehouse::factory()->create(['code' => 'WH-TEST-01', 'is_active' => true]);
        $this->actingAs($superAdmin)
            ->put(route('master.warehouses.update', $customWh), ['code' => 'WH-TEST-02', 'name' => 'Custom WH'])
            ->assertSessionHasNoErrors();
        $this->assertSame('WH-TEST-02', $customWh->fresh()->code);

        $this->actingAs($superAdmin)
            ->patch(route('master.warehouses.toggle-status', $customWh))
            ->assertSessionHasNoErrors();
        $this->assertFalse($customWh->fresh()->is_active);

        // Non-demo still allows deactivating active seeded records
        config(['demo.enabled' => false]);
        $this->assertFalse(DemoMode::isProtectedMasterCode('warehouses', 'WH-JKT-01'));
        $this->actingAs($superAdmin)
            ->patch(route('master.warehouses.toggle-status', $whJkt))
            ->assertSessionHasNoErrors();
        $this->assertFalse($whJkt->fresh()->is_active);
    }

    public function test_demo_mode_blocks_deactivating_last_active_master_record(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $superAdmin = $this->createSuperAdmin();

        $warehouse = Warehouse::factory()->create(['code' => 'WH-ONLY-01', 'is_active' => true]);
        $category = Category::factory()->create(['code' => 'CAT-ONLY', 'is_active' => true]);
        $uom = Uom::factory()->create(['code' => 'UNT', 'is_active' => true]);
        $product = Product::factory()->create([
            'sku' => 'PROD-ONLY-01',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);
        $supplier = Supplier::factory()->create(['code' => 'SUP-ONLY-01', 'is_active' => true]);
        $customer = Customer::factory()->create(['code' => 'CUST-ONLY-01', 'is_active' => true]);

        config(['demo.enabled' => true]);

        foreach ([
            ['route' => 'master.warehouses.toggle-status', 'model' => $warehouse],
            ['route' => 'master.categories.toggle-status', 'model' => $category],
            ['route' => 'master.uoms.toggle-status', 'model' => $uom],
            ['route' => 'master.products.toggle-status', 'model' => $product],
            ['route' => 'master.suppliers.toggle-status', 'model' => $supplier],
            ['route' => 'master.customers.toggle-status', 'model' => $customer],
        ] as $entry) {
            $this->actingAs($superAdmin)
                ->patchJson(route($entry['route'], $entry['model']))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['status']);

            $this->assertTrue($entry['model']->fresh()->is_active);
        }

        // Non-demo allows deactivating the single active record
        config(['demo.enabled' => false]);

        $this->actingAs($superAdmin)
            ->patch(route('master.warehouses.toggle-status', $warehouse))
            ->assertSessionHasNoErrors();
        $this->assertFalse($warehouse->fresh()->is_active);
    }

    public function test_smtp_timeout_defaults_to_15_and_demo_mode_forces_log_mailer(): void
    {
        $this->assertSame(15, config('mail.mailers.smtp.timeout'));

        config([
            'demo.enabled' => true,
            'mail.default' => 'smtp',
        ]);

        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('log', config('mail.default'));

        config([
            'demo.enabled' => false,
            'mail.default' => 'array',
        ]);

        (new AppServiceProvider($this->app))->boot();

        $this->assertSame('array', config('mail.default'));
    }

    public function test_transactional_requests_reject_more_than_100_line_items(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $superAdmin = $this->createSuperAdmin();

        $whA = Warehouse::factory()->create(['is_active' => true]);
        $whB = Warehouse::factory()->create(['is_active' => true]);
        $category = Category::factory()->create(['is_active' => true]);
        $uom = Uom::factory()->create(['is_active' => true]);
        $product = Product::factory()->create(['category_id' => $category->id, 'uom_id' => $uom->id, 'is_active' => true]);
        $supplier = Supplier::factory()->create(['is_active' => true]);
        $customer = Customer::factory()->create(['is_active' => true]);

        $poItems = array_fill(0, 101, [
            'product_id' => $product->id,
            'ordered_qty' => 1,
            'unit_price' => '1000.00',
        ]);

        $this->actingAs($superAdmin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('procurement.purchase-orders.store'), [
                'supplier_id' => $supplier->id,
                'warehouse_id' => $whA->id,
                'order_date' => '2026-12-30',
                'tax_rate' => '11',
                'items' => $poItems,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $this->actingAs($superAdmin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('sales.sales-orders.store'), [
                'customer_id' => $customer->id,
                'warehouse_id' => $whA->id,
                'order_date' => '2026-12-30',
                'tax_rate' => '11',
                'items' => $poItems,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $transferItems = array_fill(0, 101, [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $this->actingAs($superAdmin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('inventory.transfers.store'), [
                'source_warehouse_id' => $whA->id,
                'destination_warehouse_id' => $whB->id,
                'items' => $transferItems,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $opnameItems = array_fill(0, 101, [
            'product_id' => $product->id,
            'counted_qty' => 1,
        ]);

        $this->actingAs($superAdmin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('inventory.stock-opnames.store'), [
                'warehouse_id' => $whA->id,
                'type' => StockOpnameType::PeriodicCount->value,
                'counted_at' => '2026-12-30',
                'items' => $opnameItems,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $grItems = array_fill(0, 101, [
            'purchase_order_item_id' => 1,
            'quantity' => 1,
        ]);

        $this->actingAs($superAdmin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('procurement.goods-receipts.store'), [
                'purchase_order_id' => 1,
                'received_date' => '2026-12-30',
                'items' => $grItems,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        $doItems = array_fill(0, 101, [
            'sales_order_item_id' => 1,
            'quantity' => 1,
        ]);

        $this->actingAs($superAdmin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('sales.delivery-orders.store'), [
                'sales_order_id' => 1,
                'delivery_date' => '2026-12-30',
                'items' => $doItems,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);
    }

    public function test_demo_mode_enforces_warehouse_and_product_creation_quotas(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $superAdmin = $this->createSuperAdmin();

        $category = Category::factory()->create(['is_active' => true]);
        $uom = Uom::factory()->create(['is_active' => true]);

        Warehouse::factory()->count(15)->create(['is_active' => true]);
        Product::factory()->count(200)->create([
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'is_active' => true,
        ]);

        config(['demo.enabled' => true]);

        $this->assertSame(15, DemoMode::quotaLimit('warehouses'));
        $this->assertSame(200, DemoMode::quotaLimit('products'));

        $this->actingAs($superAdmin)
            ->postJson(route('master.warehouses.store'), [
                'code' => 'WH-QUOTA-16',
                'name' => 'Overflow Warehouse',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->assertSame(15, Warehouse::query()->count());

        $this->actingAs($superAdmin)
            ->postJson(route('master.products.store'), [
                'sku' => 'PRD-QUOTA-201',
                'name' => 'Overflow Product',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => '1000.00',
                'selling_price' => '1500.00',
                'min_stock' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);

        $this->assertSame(200, Product::query()->count());

        // Non-demo lifts quotas
        config(['demo.enabled' => false]);
        $this->assertNull(DemoMode::quotaLimit('warehouses'));
        $this->assertNull(DemoMode::quotaLimit('products'));

        $this->actingAs($superAdmin)
            ->post(route('master.warehouses.store'), [
                'code' => 'WH-QUOTA-16',
                'name' => 'Overflow Warehouse',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(16, Warehouse::query()->count());

        $this->actingAs($superAdmin)
            ->post(route('master.products.store'), [
                'sku' => 'PRD-QUOTA-201',
                'name' => 'Overflow Product',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => '1000.00',
                'selling_price' => '1500.00',
                'min_stock' => 1,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(201, Product::query()->count());
    }

    public function test_audit_log_users_dropdown_is_bounded_to_200_causers(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $superAdmin = $this->createSuperAdmin();

        $causers = User::factory()->count(205)->create(['is_active' => true]);
        $nonCauser = User::factory()->create(['name' => 'ZZZ Non Causer', 'is_active' => true]);

        $now = now();
        $rows = $causers->map(fn (User $user, int $index): array => [
            'log_name' => 'Auth',
            'description' => "Test event {$index}",
            'causer_type' => User::class,
            'causer_id' => $user->id,
            'event' => 'login',
            'properties' => '[]',
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        Activity::query()->insert($rows);

        $this->actingAs($superAdmin)
            ->get(route('admin.audit-logs.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/audit-logs/Index')
                ->has('users', 200)
                ->where('users', function ($users) use ($nonCauser): bool {
                    $ids = collect($users)->pluck('id')->all();

                    return ! in_array($nonCauser->id, $ids, true);
                })
            );
    }
}
