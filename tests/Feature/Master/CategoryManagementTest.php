<?php

namespace Tests\Feature\Master;

use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class CategoryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_rbac_enforces_category_permissions_across_system_roles(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $existingCategory = Category::factory()->create([
            'code' => 'CAT-EXISTING',
            'name' => 'Existing Category',
        ]);

        foreach ([SystemRole::Purchasing, SystemRole::OperationalManager] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role->value);

            $suffix = $role === SystemRole::Purchasing ? 'PUR' : 'MGR';

            $this->actingAs($user)->get('/master/categories')->assertOk();

            $this->actingAs($user)->post('/master/categories', [
                'code' => "CAT-{$suffix}",
                'name' => "Category {$suffix}",
                'description' => 'Role permission check',
            ])->assertRedirect(route('master.categories.index'));

            $created = Category::query()->where('code', "CAT-{$suffix}")->firstOrFail();

            $this->actingAs($user)->put("/master/categories/{$created->id}", [
                'code' => "CAT-{$suffix}",
                'name' => "Updated Category {$suffix}",
                'description' => 'Updated check',
            ])->assertRedirect(route('master.categories.index'));

            $this->actingAs($user)->patch("/master/categories/{$created->id}/toggle-status")
                ->assertRedirect(route('master.categories.index'));
        }

        foreach ([SystemRole::Warehouse, SystemRole::Sales] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role->value);

            $this->actingAs($user)->get('/master/categories')->assertOk();
            $this->actingAs($user)->post('/master/categories', [
                'code' => 'CAT-DENY',
                'name' => 'Denied Category',
            ])->assertForbidden();
            $this->actingAs($user)->put("/master/categories/{$existingCategory->id}", [
                'code' => 'CAT-EXISTING',
                'name' => 'Blocked Update',
            ])->assertForbidden();
            $this->actingAs($user)->patch("/master/categories/{$existingCategory->id}/toggle-status")
                ->assertForbidden();
        }

        $finance = User::factory()->create(['is_active' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $this->actingAs($finance)->get('/master/categories')->assertForbidden();
        $this->actingAs($finance)->post('/master/categories', [
            'code' => 'CAT-FIN',
            'name' => 'Finance Category',
        ])->assertForbidden();
        $this->actingAs($finance)->put("/master/categories/{$existingCategory->id}", [
            'code' => 'CAT-EXISTING',
            'name' => 'Blocked Finance Update',
        ])->assertForbidden();
        $this->actingAs($finance)->patch("/master/categories/{$existingCategory->id}/toggle-status")
            ->assertForbidden();
    }

    public function test_create_update_and_toggle_category_with_normalization_ci_uniqueness_audit_log_and_no_delete(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        Activity::query()->delete();

        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.2.10',
                'HTTP_USER_AGENT' => 'TitaniumTest/2.0',
            ])
            ->post('/master/categories', [
                'code' => '  cat-elk  ',
                'name' => '  Electrical & Cables  ',
                'description' => '  Cables and wiring  ',
            ])
            ->assertRedirect(route('master.categories.index'))
            ->assertSessionHasNoErrors();

        $category = Category::query()->where('code', 'CAT-ELK')->firstOrFail();
        $this->assertSame('Electrical & Cables', $category->name);
        $this->assertSame('Cables and wiring', $category->description);
        $this->assertTrue($category->is_active);

        $createdLog = Activity::query()
            ->where('log_name', 'Category')
            ->where('event', 'created')
            ->where('subject_id', $category->id)
            ->firstOrFail();
        $this->assertSame('10.99.2.10', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumTest/2.0', $createdLog->properties->get('user_agent'));

        // Review Focus #1: Case-insensitive duplicate code with whitespace must fail 422
        $this->actingAs($purchasing)
            ->postJson('/master/categories', [
                'code' => ' cat-elk ',
                'name' => 'Another Name',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Review Focus #1: Case-insensitive duplicate category name must fail 422
        $this->actingAs($purchasing)
            ->postJson('/master/categories', [
                'code' => 'CAT-ELK-2',
                'name' => '  electrical & cables  ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $otherCategory = Category::factory()->create([
            'code' => 'CAT-FST',
            'name' => 'Industrial Fasteners',
        ]);

        // Updating while keeping own code and name (lowercase + spaces) succeeds
        $this->actingAs($purchasing)
            ->put("/master/categories/{$category->id}", [
                'code' => ' cat-elk ',
                'name' => ' electrical & cables ',
                'description' => 'Updated wiring category',
            ])
            ->assertRedirect(route('master.categories.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('CAT-ELK', $category->fresh()->code);
        $this->assertSame('electrical & cables', $category->fresh()->name);
        $this->assertSame('Updated wiring category', $category->fresh()->description);

        // Colliding with another category code fails 422
        $this->actingAs($purchasing)
            ->putJson("/master/categories/{$category->id}", [
                'code' => ' cat-fst ',
                'name' => 'electrical & cables',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Colliding with another category name fails 422
        $this->actingAs($purchasing)
            ->putJson("/master/categories/{$category->id}", [
                'code' => 'CAT-ELK',
                'name' => ' industrial fasteners ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $this->assertSame($otherCategory->id, Category::query()->where('code', 'CAT-FST')->value('id'));

        Activity::query()->delete();

        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.2.11',
                'HTTP_USER_AGENT' => 'TitaniumToggle/2.0',
            ])
            ->patch("/master/categories/{$category->id}/toggle-status")
            ->assertRedirect(route('master.categories.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($category->fresh()->is_active);

        $toggledLog = Activity::query()
            ->where('log_name', 'Category')
            ->where('event', 'updated')
            ->where('subject_id', $category->id)
            ->firstOrFail();
        $changes = $toggledLog->attribute_changes?->toArray() ?? [];
        $this->assertTrue($changes['old']['is_active'] ?? null);
        $this->assertFalse($changes['attributes']['is_active'] ?? null);
        $this->assertSame('10.99.2.11', $toggledLog->properties->get('ip_address'));
        $this->assertSame('TitaniumToggle/2.0', $toggledLog->properties->get('user_agent'));

        // Second toggle reactivates
        $this->actingAs($purchasing)
            ->patch("/master/categories/{$category->id}/toggle-status")
            ->assertRedirect(route('master.categories.index'))
            ->assertSessionHasNoErrors();

        $this->assertTrue($category->fresh()->is_active);

        // DELETE route must not exist even for Super Admin
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->delete("/master/categories/{$category->id}")
            ->assertStatus(405);
    }

    public function test_index_supports_ci_search_status_filter_and_15_per_page_pagination(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $electrical = Category::factory()->create([
            'code' => 'CAT-ELK',
            'name' => 'Electrical & Cables',
            'is_active' => true,
        ]);
        $inactiveCategory = Category::factory()->inactive()->create([
            'code' => 'CAT-PLB',
            'name' => 'Plumbing & Valves',
        ]);
        Category::factory()->count(14)->create([
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->get('/master/categories')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/categories/Index')
                ->has('categories.data', 15)
                ->where('categories.total', 16)
                ->where('categories.data.0.products_count', 0)
            );

        $this->actingAs($manager)
            ->get('/master/categories?page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/categories/Index')
                ->has('categories.data', 1)
                ->where('categories.total', 16)
            );

        $this->actingAs($manager)
            ->get('/master/categories?search=cat-elk')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/categories/Index')
                ->has('categories.data', 1)
                ->where('categories.data.0.id', $electrical->id)
            );

        $this->actingAs($manager)
            ->get('/master/categories?search=electrical')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/categories/Index')
                ->has('categories.data', 1)
                ->where('categories.data.0.id', $electrical->id)
            );

        $this->actingAs($manager)
            ->get('/master/categories?status=inactive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/categories/Index')
                ->has('categories.data', 1)
                ->where('categories.data.0.id', $inactiveCategory->id)
            );

        $this->actingAs($manager)
            ->get('/master/categories?status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/categories/Index')
                ->has('categories.data', 15)
                ->where('categories.total', 15)
            );
    }

    public function test_database_enforces_case_insensitive_unique_category_name(): void
    {
        Category::factory()->create([
            'code' => 'CAT-DB-1',
            'name' => 'Electrical & Cables',
        ]);

        $this->expectException(QueryException::class);

        DB::table('categories')->insert([
            'code' => 'CAT-DB-2',
            'name' => 'electrical & cables',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
