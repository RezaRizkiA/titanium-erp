<?php

namespace Tests\Feature\Master;

use App\Enums\SystemRole;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SupplierManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_rbac_enforces_supplier_permissions_across_system_roles(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $existingSupplier = Supplier::factory()->create([
            'code' => 'SUP-EXISTING',
            'name' => 'PT Existing Supplier',
        ]);

        foreach ([SystemRole::Purchasing, SystemRole::OperationalManager] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role->value);

            $suffix = $role === SystemRole::Purchasing ? 'PUR' : 'MGR';

            $this->actingAs($user)->get('/master/suppliers')->assertOk();

            $this->actingAs($user)->post('/master/suppliers', [
                'code' => "SUP-{$suffix}",
                'name' => "PT Supplier {$suffix}",
                'contact_person' => 'Budi Santoso',
                'email' => "orders-{$suffix}@vendor.test",
                'phone' => '021-5550101',
                'address' => 'Jakarta Industrial Estate',
                'tax_id' => '01.234.567.8-001.000',
                'payment_terms_days' => 30,
                'notes' => 'Primary supplier',
            ])->assertRedirect(route('master.suppliers.index'));

            $created = Supplier::query()->where('code', "SUP-{$suffix}")->firstOrFail();

            $this->actingAs($user)->put("/master/suppliers/{$created->id}", [
                'code' => "SUP-{$suffix}",
                'name' => "PT Supplier {$suffix} Updated",
                'payment_terms_days' => 45,
            ])->assertRedirect(route('master.suppliers.index'));

            $this->actingAs($user)->patch("/master/suppliers/{$created->id}/toggle-status")
                ->assertRedirect(route('master.suppliers.index'));
        }

        foreach ([SystemRole::Warehouse, SystemRole::Finance] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role->value);

            $this->actingAs($user)->get('/master/suppliers')->assertOk();
            $this->actingAs($user)->post('/master/suppliers', [
                'code' => 'SUP-DENY',
                'name' => 'Denied Supplier',
                'payment_terms_days' => 0,
            ])->assertForbidden();
            $this->actingAs($user)->put("/master/suppliers/{$existingSupplier->id}", [
                'code' => 'SUP-EXISTING',
                'name' => 'Blocked Update',
                'payment_terms_days' => 0,
            ])->assertForbidden();
            $this->actingAs($user)->patch("/master/suppliers/{$existingSupplier->id}/toggle-status")
                ->assertForbidden();
        }

        $sales = User::factory()->create(['is_active' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $this->actingAs($sales)->get('/master/suppliers')->assertForbidden();
        $this->actingAs($sales)->post('/master/suppliers', [
            'code' => 'SUP-SALES',
            'name' => 'Sales Denied Supplier',
            'payment_terms_days' => 0,
        ])->assertForbidden();
        $this->actingAs($sales)->put("/master/suppliers/{$existingSupplier->id}", [
            'code' => 'SUP-EXISTING',
            'name' => 'Blocked Sales Update',
            'payment_terms_days' => 0,
        ])->assertForbidden();
        $this->actingAs($sales)->patch("/master/suppliers/{$existingSupplier->id}/toggle-status")
            ->assertForbidden();
    }

    public function test_create_update_and_toggle_supplier_with_normalization_terms_bounds_audit_and_no_delete(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        Activity::query()->delete();

        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.6.10',
                'HTTP_USER_AGENT' => 'TitaniumSupplier/2.0',
            ])
            ->post('/master/suppliers', [
                'code' => '  sup-001  ',
                'name' => '  PT Kabel Nusantara  ',
                'contact_person' => '  Rina Kusuma  ',
                'email' => '  Orders@Vendor.TEST  ',
                'phone' => '  021-889900  ',
                'address' => '  Jl. Industri Raya No. 1  ',
                'tax_id' => '  01.111.222.3-004.000  ',
                'payment_terms_days' => 30,
                'notes' => '  Preferred cable vendor  ',
            ])
            ->assertRedirect(route('master.suppliers.index'))
            ->assertSessionHasNoErrors();

        $supplier = Supplier::query()->where('code', 'SUP-001')->firstOrFail();
        $this->assertSame('PT Kabel Nusantara', $supplier->name);
        $this->assertSame('Rina Kusuma', $supplier->contact_person);
        $this->assertSame('orders@vendor.test', $supplier->email);
        $this->assertSame('021-889900', $supplier->phone);
        $this->assertSame('Jl. Industri Raya No. 1', $supplier->address);
        $this->assertSame('01.111.222.3-004.000', $supplier->tax_id);
        $this->assertSame(30, $supplier->payment_terms_days);
        $this->assertSame('Preferred cable vendor', $supplier->notes);
        $this->assertTrue($supplier->is_active);

        $createdLog = Activity::query()
            ->where('log_name', 'Supplier')
            ->where('event', 'created')
            ->where('subject_id', $supplier->id)
            ->firstOrFail();
        $this->assertSame('10.99.6.10', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumSupplier/2.0', $createdLog->properties->get('user_agent'));

        // Review Focus #1: Case-insensitive duplicate code with whitespace must fail 422
        $this->actingAs($purchasing)
            ->postJson('/master/suppliers', [
                'code' => ' sup-001 ',
                'name' => 'Duplicate Supplier',
                'payment_terms_days' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Payment terms bounds: 0 and 365 accepted; -1 and 366 rejected with 422
        $this->actingAs($purchasing)
            ->post('/master/suppliers', [
                'code' => 'SUP-COD',
                'name' => 'PT Cash Vendor',
                'payment_terms_days' => 0,
            ])
            ->assertRedirect(route('master.suppliers.index'))
            ->assertSessionHasNoErrors();

        $this->actingAs($purchasing)
            ->post('/master/suppliers', [
                'code' => 'SUP-365',
                'name' => 'PT Annual Terms Vendor',
                'payment_terms_days' => 365,
            ])
            ->assertRedirect(route('master.suppliers.index'))
            ->assertSessionHasNoErrors();

        $this->actingAs($purchasing)
            ->postJson('/master/suppliers', [
                'code' => 'SUP-NEG',
                'name' => 'Negative Terms Vendor',
                'payment_terms_days' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_terms_days']);

        $this->actingAs($purchasing)
            ->postJson('/master/suppliers', [
                'code' => 'SUP-OVER',
                'name' => 'Over Terms Vendor',
                'payment_terms_days' => 366,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_terms_days']);

        $otherSupplier = Supplier::query()->where('code', 'SUP-COD')->firstOrFail();

        // Update keeping own code (different case/whitespace) and normalizing email to lowercase succeeds
        $this->actingAs($purchasing)
            ->put("/master/suppliers/{$supplier->id}", [
                'code' => ' sup-001 ',
                'name' => 'PT Kabel Nusantara Jaya',
                'email' => '  Billing@Vendor.TEST  ',
                'payment_terms_days' => 14,
            ])
            ->assertRedirect(route('master.suppliers.index'))
            ->assertSessionHasNoErrors();

        $supplier->refresh();
        $this->assertSame('SUP-001', $supplier->code);
        $this->assertSame('billing@vendor.test', $supplier->email);
        $this->assertSame(14, $supplier->payment_terms_days);

        // Colliding with another supplier code fails 422
        $this->actingAs($purchasing)
            ->putJson("/master/suppliers/{$supplier->id}", [
                'code' => ' sup-cod ',
                'name' => 'Collision Supplier',
                'payment_terms_days' => 14,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->assertNotSame($otherSupplier->id, $supplier->id);

        Activity::query()->delete();

        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.6.11',
                'HTTP_USER_AGENT' => 'TitaniumToggle/2.0',
            ])
            ->patch("/master/suppliers/{$supplier->id}/toggle-status")
            ->assertRedirect(route('master.suppliers.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($supplier->fresh()->is_active);

        $toggledLog = Activity::query()
            ->where('log_name', 'Supplier')
            ->where('event', 'updated')
            ->where('subject_id', $supplier->id)
            ->firstOrFail();
        $changes = $toggledLog->attribute_changes?->toArray() ?? [];
        $this->assertTrue($changes['old']['is_active'] ?? null);
        $this->assertFalse($changes['attributes']['is_active'] ?? null);
        $this->assertSame('10.99.6.11', $toggledLog->properties->get('ip_address'));
        $this->assertSame('TitaniumToggle/2.0', $toggledLog->properties->get('user_agent'));

        // DELETE route must not exist even for Super Admin
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->delete("/master/suppliers/{$supplier->id}")
            ->assertStatus(405);
    }

    public function test_index_supports_search_across_code_name_contact_email_status_filter_and_pagination(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $target = Supplier::factory()->create([
            'code' => 'SUP-ALPHA',
            'name' => 'PT Alpha Distribusi',
            'contact_person' => 'Hendra Wijaya',
            'email' => 'hendra@alpha-supply.test',
            'is_active' => true,
        ]);
        $inactive = Supplier::factory()->inactive()->create([
            'code' => 'SUP-OMEGA',
            'name' => 'PT Omega Dormant',
        ]);
        Supplier::factory()->count(14)->create(['is_active' => true]);

        $this->actingAs($manager)
            ->get('/master/suppliers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/suppliers/Index')
                ->has('suppliers.data', 15)
                ->where('suppliers.total', 16)
            );

        $this->actingAs($manager)
            ->get('/master/suppliers?page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/suppliers/Index')
                ->has('suppliers.data', 1)
                ->where('suppliers.total', 16)
            );

        foreach (['sup-alpha', 'alpha distribusi', 'hendra wijaya', 'alpha-supply.test'] as $needle) {
            $this->actingAs($manager)
                ->get('/master/suppliers?search='.urlencode($needle))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('master/suppliers/Index')
                    ->has('suppliers.data', 1)
                    ->where('suppliers.data.0.id', $target->id)
                );
        }

        $this->actingAs($manager)
            ->get('/master/suppliers?status=inactive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/suppliers/Index')
                ->has('suppliers.data', 1)
                ->where('suppliers.data.0.id', $inactive->id)
            );

        $this->actingAs($manager)
            ->get('/master/suppliers?status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/suppliers/Index')
                ->has('suppliers.data', 15)
                ->where('suppliers.total', 15)
            );
    }
}
