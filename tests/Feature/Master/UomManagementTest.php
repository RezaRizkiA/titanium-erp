<?php

namespace Tests\Feature\Master;

use App\Enums\SystemRole;
use App\Models\Uom;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class UomManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_rbac_enforces_uom_permissions_across_system_roles(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $existingUom = Uom::factory()->create([
            'code' => 'EXIST',
            'name' => 'Existing Unit',
        ]);

        foreach ([SystemRole::Purchasing, SystemRole::OperationalManager] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role->value);

            $suffix = $role === SystemRole::Purchasing ? 'PUR' : 'MGR';

            $this->actingAs($user)->get('/master/uoms')->assertOk();

            $this->actingAs($user)->post('/master/uoms', [
                'code' => "U{$suffix}",
                'name' => "Unit {$suffix}",
            ])->assertRedirect(route('master.uoms.index'));

            $created = Uom::query()->where('code', "U{$suffix}")->firstOrFail();

            $this->actingAs($user)->put("/master/uoms/{$created->id}", [
                'code' => "U{$suffix}",
                'name' => "Updated Unit {$suffix}",
            ])->assertRedirect(route('master.uoms.index'));

            $this->actingAs($user)->patch("/master/uoms/{$created->id}/toggle-status")
                ->assertRedirect(route('master.uoms.index'));
        }

        foreach ([SystemRole::Warehouse, SystemRole::Sales] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role->value);

            $this->actingAs($user)->get('/master/uoms')->assertOk();
            $this->actingAs($user)->post('/master/uoms', [
                'code' => 'DENY',
                'name' => 'Denied Unit',
            ])->assertForbidden();
            $this->actingAs($user)->put("/master/uoms/{$existingUom->id}", [
                'code' => 'EXIST',
                'name' => 'Blocked Update',
            ])->assertForbidden();
            $this->actingAs($user)->patch("/master/uoms/{$existingUom->id}/toggle-status")
                ->assertForbidden();
        }

        $finance = User::factory()->create(['is_active' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $this->actingAs($finance)->get('/master/uoms')->assertForbidden();
        $this->actingAs($finance)->post('/master/uoms', [
            'code' => 'FIN',
            'name' => 'Finance Unit',
        ])->assertForbidden();
        $this->actingAs($finance)->put("/master/uoms/{$existingUom->id}", [
            'code' => 'EXIST',
            'name' => 'Blocked Finance Update',
        ])->assertForbidden();
        $this->actingAs($finance)->patch("/master/uoms/{$existingUom->id}/toggle-status")
            ->assertForbidden();
    }

    public function test_create_update_and_toggle_uom_with_uppercase_normalization_audit_log_and_no_delete(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        Activity::query()->delete();

        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.3.10',
                'HTTP_USER_AGENT' => 'TitaniumTest/2.0',
            ])
            ->post('/master/uoms', [
                'code' => '  pcs  ',
                'name' => '  Pieces  ',
            ])
            ->assertRedirect(route('master.uoms.index'))
            ->assertSessionHasNoErrors();

        $uom = Uom::query()->where('code', 'PCS')->firstOrFail();
        $this->assertSame('Pieces', $uom->name);
        $this->assertTrue($uom->is_active);

        $createdLog = Activity::query()
            ->where('log_name', 'Uom')
            ->where('event', 'created')
            ->where('subject_id', $uom->id)
            ->firstOrFail();
        $this->assertSame('10.99.3.10', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumTest/2.0', $createdLog->properties->get('user_agent'));

        // Review Focus #1: Case-insensitive duplicate code with whitespace must fail 422
        $this->actingAs($purchasing)
            ->postJson('/master/uoms', [
                'code' => ' pcs ',
                'name' => 'Duplicate',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $otherUom = Uom::factory()->create([
            'code' => 'BOX',
            'name' => 'Box',
        ]);

        // Updating while keeping own code (lowercase + spaces) succeeds
        $this->actingAs($purchasing)
            ->put("/master/uoms/{$uom->id}", [
                'code' => ' pcs ',
                'name' => 'Piece',
            ])
            ->assertRedirect(route('master.uoms.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('PCS', $uom->fresh()->code);
        $this->assertSame('Piece', $uom->fresh()->name);

        // Colliding with another UoM code fails 422
        $this->actingAs($purchasing)
            ->putJson("/master/uoms/{$uom->id}", [
                'code' => ' box ',
                'name' => 'Piece',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        $this->assertSame($otherUom->id, Uom::query()->where('code', 'BOX')->value('id'));

        Activity::query()->delete();

        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.3.11',
                'HTTP_USER_AGENT' => 'TitaniumToggle/2.0',
            ])
            ->patch("/master/uoms/{$uom->id}/toggle-status")
            ->assertRedirect(route('master.uoms.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($uom->fresh()->is_active);

        $toggledLog = Activity::query()
            ->where('log_name', 'Uom')
            ->where('event', 'updated')
            ->where('subject_id', $uom->id)
            ->firstOrFail();
        $changes = $toggledLog->attribute_changes?->toArray() ?? [];
        $this->assertTrue($changes['old']['is_active'] ?? null);
        $this->assertFalse($changes['attributes']['is_active'] ?? null);
        $this->assertSame('10.99.3.11', $toggledLog->properties->get('ip_address'));
        $this->assertSame('TitaniumToggle/2.0', $toggledLog->properties->get('user_agent'));

        // Second toggle reactivates
        $this->actingAs($purchasing)
            ->patch("/master/uoms/{$uom->id}/toggle-status")
            ->assertRedirect(route('master.uoms.index'))
            ->assertSessionHasNoErrors();

        $this->assertTrue($uom->fresh()->is_active);

        // DELETE route must not exist even for Super Admin
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->delete("/master/uoms/{$uom->id}")
            ->assertStatus(405);
    }

    public function test_index_supports_ci_search_status_filter_and_15_per_page_pagination(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $pieces = Uom::factory()->create([
            'code' => 'PCS',
            'name' => 'Pieces',
            'is_active' => true,
        ]);
        $inactiveUom = Uom::factory()->inactive()->create([
            'code' => 'DRUM',
            'name' => 'Drum Container',
        ]);
        Uom::factory()->count(14)->create([
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->get('/master/uoms')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/uoms/Index')
                ->has('uoms.data', 15)
                ->where('uoms.total', 16)
                ->where('uoms.data.0.products_count', 0)
            );

        $this->actingAs($manager)
            ->get('/master/uoms?page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/uoms/Index')
                ->has('uoms.data', 1)
                ->where('uoms.total', 16)
            );

        $this->actingAs($manager)
            ->get('/master/uoms?search=pcs')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/uoms/Index')
                ->has('uoms.data', 1)
                ->where('uoms.data.0.id', $pieces->id)
            );

        $this->actingAs($manager)
            ->get('/master/uoms?search=pieces')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/uoms/Index')
                ->has('uoms.data', 1)
                ->where('uoms.data.0.id', $pieces->id)
            );

        $this->actingAs($manager)
            ->get('/master/uoms?status=inactive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/uoms/Index')
                ->has('uoms.data', 1)
                ->where('uoms.data.0.id', $inactiveUom->id)
            );

        $this->actingAs($manager)
            ->get('/master/uoms?status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/uoms/Index')
                ->has('uoms.data', 15)
                ->where('uoms.total', 15)
            );
    }
}
