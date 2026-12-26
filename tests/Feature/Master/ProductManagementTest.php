<?php

namespace Tests\Feature\Master;

use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\Uom;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ProductManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchasing_and_manager_can_create_update_and_toggle_products_with_uppercase_sku_and_audit(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $category = Category::factory()->create([
            'code' => 'CAT-ELK',
            'name' => 'Electrical & Cables',
            'is_active' => true,
        ]);
        $uom = Uom::factory()->create([
            'code' => 'ROLL',
            'name' => 'Roll',
            'is_active' => true,
        ]);

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $this->actingAs($purchasing)->get('/master/products')->assertOk();
        $this->actingAs($manager)->get('/master/products')->assertOk();

        Activity::query()->delete();

        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.5.10',
                'HTTP_USER_AGENT' => 'TitaniumTest/2.0',
            ])
            ->post('/master/products', [
                'sku' => '  elk-cbl-01  ',
                'name' => '  NYM Cable 3x1.5mm  ',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => '125000.50',
                'selling_price' => '150000.00',
                'min_stock' => 10,
                'description' => '  50m roll  ',
            ])
            ->assertRedirect(route('master.products.index'))
            ->assertSessionHasNoErrors();

        $product = Product::query()->where('sku', 'ELK-CBL-01')->firstOrFail();
        $this->assertSame('NYM Cable 3x1.5mm', $product->name);
        $this->assertSame($category->id, $product->category_id);
        $this->assertSame($uom->id, $product->uom_id);
        $this->assertSame('125000.50', $product->purchase_price);
        $this->assertSame('150000.00', $product->selling_price);
        $this->assertSame(10, $product->min_stock);
        $this->assertSame('50m roll', $product->description);
        $this->assertTrue($product->is_active);

        $createdLog = Activity::query()
            ->where('log_name', 'Product')
            ->where('event', 'created')
            ->where('subject_id', $product->id)
            ->firstOrFail();
        $this->assertSame('10.99.5.10', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumTest/2.0', $createdLog->properties->get('user_agent'));

        // Review Focus #1: Case-insensitive duplicate SKU with whitespace must fail 422
        $this->actingAs($manager)
            ->postJson('/master/products', [
                'sku' => ' elk-cbl-01 ',
                'name' => 'Duplicate Cable',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => 100000,
                'selling_price' => 120000,
                'min_stock' => 5,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);

        // Negative purchase_price, selling_price, and min_stock must fail 422
        $this->actingAs($purchasing)
            ->postJson('/master/products', [
                'sku' => 'ELK-NEG-01',
                'name' => 'Negative Values Product',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => -1,
                'selling_price' => -10,
                'min_stock' => -5,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase_price', 'selling_price', 'min_stock']);

        $otherProduct = Product::factory()->create([
            'sku' => 'ELK-CBL-02',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);

        // Updating while keeping own SKU (different case/whitespace) and selling_price < purchase_price is allowed
        $this->actingAs($manager)
            ->put("/master/products/{$product->id}", [
                'sku' => ' elk-cbl-01 ',
                'name' => 'NYM Cable 3x1.5mm Clearance',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => '200000.00',
                'selling_price' => '150000.00',
                'min_stock' => 12,
                'description' => 'Clearance promo',
            ])
            ->assertRedirect(route('master.products.index'))
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('ELK-CBL-01', $product->sku);
        $this->assertSame('200000.00', $product->purchase_price);
        $this->assertSame('150000.00', $product->selling_price);
        $this->assertSame(12, $product->min_stock);

        // Colliding with another product SKU on update must fail 422
        $this->actingAs($manager)
            ->putJson("/master/products/{$product->id}", [
                'sku' => ' elk-cbl-02 ',
                'name' => 'NYM Cable Collide',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => '200000.00',
                'selling_price' => '220000.00',
                'min_stock' => 12,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);

        // Negative values on update must fail 422
        $this->actingAs($manager)
            ->putJson("/master/products/{$otherProduct->id}", [
                'sku' => 'ELK-CBL-02',
                'name' => 'Negative Update',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => -0.01,
                'selling_price' => -50,
                'min_stock' => -1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase_price', 'selling_price', 'min_stock']);

        // Manager can create product as well
        $this->actingAs($manager)
            ->post('/master/products', [
                'sku' => 'ELK-MGR-01',
                'name' => 'Manager Created Cable',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => 50000,
                'selling_price' => 75000,
                'min_stock' => 5,
            ])
            ->assertRedirect(route('master.products.index'))
            ->assertSessionHasNoErrors();

        Activity::query()->delete();

        // Toggle status deactivates product and writes forensic audit log
        $this->actingAs($purchasing)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.5.11',
                'HTTP_USER_AGENT' => 'TitaniumToggle/2.0',
            ])
            ->patch("/master/products/{$product->id}/toggle-status")
            ->assertRedirect(route('master.products.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($product->fresh()->is_active);

        $toggledLog = Activity::query()
            ->where('log_name', 'Product')
            ->where('event', 'updated')
            ->where('subject_id', $product->id)
            ->firstOrFail();
        $changes = $toggledLog->attribute_changes?->toArray() ?? [];
        $this->assertTrue($changes['old']['is_active'] ?? null);
        $this->assertFalse($changes['attributes']['is_active'] ?? null);
        $this->assertSame('10.99.5.11', $toggledLog->properties->get('ip_address'));
        $this->assertSame('TitaniumToggle/2.0', $toggledLog->properties->get('user_agent'));

        // Second toggle reactivates
        $this->actingAs($manager)
            ->patch("/master/products/{$product->id}/toggle-status")
            ->assertRedirect(route('master.products.index'))
            ->assertSessionHasNoErrors();

        $this->assertTrue($product->fresh()->is_active);

        // DELETE route must not exist even for Super Admin
        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->delete("/master/products/{$product->id}")
            ->assertStatus(405);
    }

    public function test_create_requires_active_category_and_uom_while_update_preserves_legacy_inactive_relations(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $catA = Category::factory()->create(['code' => 'CAT-A', 'is_active' => true]);
        $uomA = Uom::factory()->create(['code' => 'UOMA', 'is_active' => true]);

        $catB = Category::factory()->inactive()->create(['code' => 'CAT-B']);
        $uomB = Uom::factory()->inactive()->create(['code' => 'UOMB']);

        $catActive = Category::factory()->create(['code' => 'CAT-ACT', 'is_active' => true]);
        $uomActive = Uom::factory()->create(['code' => 'UOMACT', 'is_active' => true]);

        // Creating product with inactive category fails 422
        $this->actingAs($purchasing)
            ->postJson('/master/products', [
                'sku' => 'SKU-INACT-CAT',
                'name' => 'Inactive Category Product',
                'category_id' => $catB->id,
                'uom_id' => $uomA->id,
                'purchase_price' => 10000,
                'selling_price' => 15000,
                'min_stock' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category_id']);

        // Creating product with inactive uom fails 422
        $this->actingAs($purchasing)
            ->postJson('/master/products', [
                'sku' => 'SKU-INACT-UOM',
                'name' => 'Inactive UoM Product',
                'category_id' => $catA->id,
                'uom_id' => $uomB->id,
                'purchase_price' => 10000,
                'selling_price' => 15000,
                'min_stock' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['uom_id']);

        // Create product with active catA and uomA, then deactivate both
        $product = Product::factory()->create([
            'sku' => 'SKU-LEGACY',
            'name' => 'Legacy Product',
            'category_id' => $catA->id,
            'uom_id' => $uomA->id,
            'purchase_price' => 10000,
            'selling_price' => 15000,
            'min_stock' => 5,
        ]);

        $catA->update(['is_active' => false]);
        $uomA->update(['is_active' => false]);

        // Review Focus #3: Updating name/price while keeping unchanged inactive catA & uomA succeeds 302
        $this->actingAs($purchasing)
            ->put("/master/products/{$product->id}", [
                'sku' => 'SKU-LEGACY',
                'name' => 'Legacy Product Updated',
                'category_id' => $catA->id,
                'uom_id' => $uomA->id,
                'purchase_price' => 11000,
                'selling_price' => 16500,
                'min_stock' => 8,
            ])
            ->assertRedirect(route('master.products.index'))
            ->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('Legacy Product Updated', $product->name);
        $this->assertSame($catA->id, $product->category_id);
        $this->assertSame($uomA->id, $product->uom_id);
        $this->assertSame('16500.00', $product->selling_price);

        // Switching to a DIFFERENT inactive category fails 422
        $this->actingAs($purchasing)
            ->putJson("/master/products/{$product->id}", [
                'sku' => 'SKU-LEGACY',
                'name' => 'Switch Inactive Cat',
                'category_id' => $catB->id,
                'uom_id' => $uomA->id,
                'purchase_price' => 11000,
                'selling_price' => 16500,
                'min_stock' => 8,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category_id']);

        // Switching to a DIFFERENT inactive uom fails 422
        $this->actingAs($purchasing)
            ->putJson("/master/products/{$product->id}", [
                'sku' => 'SKU-LEGACY',
                'name' => 'Switch Inactive UoM',
                'category_id' => $catA->id,
                'uom_id' => $uomB->id,
                'purchase_price' => 11000,
                'selling_price' => 16500,
                'min_stock' => 8,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['uom_id']);

        // Switching to active category and active uom succeeds 302
        $this->actingAs($purchasing)
            ->put("/master/products/{$product->id}", [
                'sku' => 'SKU-LEGACY',
                'name' => 'Migrated Product',
                'category_id' => $catActive->id,
                'uom_id' => $uomActive->id,
                'purchase_price' => 11000,
                'selling_price' => 16500,
                'min_stock' => 8,
            ])
            ->assertRedirect(route('master.products.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame($catActive->id, $product->fresh()->category_id);
        $this->assertSame($uomActive->id, $product->fresh()->uom_id);
    }

    public function test_index_filters_by_search_category_uom_and_status_and_exposes_products_count_on_catalog_masters(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $catElk = Category::factory()->create(['code' => 'CAT-ELK', 'name' => 'Electrical']);
        $catFst = Category::factory()->create(['code' => 'CAT-FST', 'name' => 'Fasteners']);
        $uomRoll = Uom::factory()->create(['code' => 'ROLL', 'name' => 'Roll']);
        $uomPcs = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $targetProduct = Product::factory()->create([
            'sku' => 'ELK-CBL-NYM315',
            'name' => 'Supreme Cable NYM 3x1.5',
            'category_id' => $catElk->id,
            'uom_id' => $uomRoll->id,
            'is_active' => true,
        ]);
        $inactiveProduct = Product::factory()->inactive()->create([
            'sku' => 'FST-BLT-M12',
            'name' => 'Legacy Hex Bolt M12',
            'category_id' => $catFst->id,
            'uom_id' => $uomPcs->id,
        ]);
        Product::factory()->count(14)->create([
            'category_id' => $catFst->id,
            'uom_id' => $uomPcs->id,
            'is_active' => true,
        ]);

        // Pagination: 15 per page, 16 total
        $this->actingAs($manager)
            ->get('/master/products')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 15)
                ->where('products.total', 16)
                ->has('categories', 2)
                ->has('uoms', 2)
            );

        $this->actingAs($manager)
            ->get('/master/products?page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 1)
                ->where('products.total', 16)
            );

        // Case-insensitive search by SKU
        $this->actingAs($manager)
            ->get('/master/products?search=elk-cbl-nym315')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 1)
                ->where('products.data.0.id', $targetProduct->id)
            );

        // Case-insensitive search by Name
        $this->actingAs($manager)
            ->get('/master/products?search=supreme cable')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 1)
                ->where('products.data.0.id', $targetProduct->id)
            );

        // Filter by category_id
        $this->actingAs($manager)
            ->get("/master/products?category_id={$catElk->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 1)
                ->where('products.data.0.id', $targetProduct->id)
            );

        // Filter by uom_id
        $this->actingAs($manager)
            ->get("/master/products?uom_id={$uomRoll->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 1)
                ->where('products.data.0.id', $targetProduct->id)
            );

        // Filter by status
        $this->actingAs($manager)
            ->get('/master/products?status=inactive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 1)
                ->where('products.data.0.id', $inactiveProduct->id)
            );

        $this->actingAs($manager)
            ->get('/master/products?status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/products/Index')
                ->has('products.data', 15)
                ->where('products.total', 15)
            );

        // Verify accurate products_count on /master/categories and /master/uoms
        $this->actingAs($manager)
            ->get('/master/categories')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/categories/Index')
                ->where('categories.data.0.code', 'CAT-ELK')
                ->where('categories.data.0.products_count', 1)
                ->where('categories.data.1.code', 'CAT-FST')
                ->where('categories.data.1.products_count', 15)
            );

        $this->actingAs($manager)
            ->get('/master/uoms')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/uoms/Index')
                ->where('uoms.data.0.code', 'PCS')
                ->where('uoms.data.0.products_count', 15)
                ->where('uoms.data.1.code', 'ROLL')
                ->where('uoms.data.1.products_count', 1)
            );

        // RBAC: Finance, Warehouse, and Sales can view (200) but cannot create/update/toggle (403)
        foreach ([SystemRole::Finance, SystemRole::Warehouse, SystemRole::Sales] as $role) {
            $viewer = User::factory()->create(['is_active' => true]);
            $viewer->assignRole($role->value);

            $this->actingAs($viewer)->get('/master/products')->assertOk();
            $this->actingAs($viewer)->post('/master/products', [
                'sku' => 'SKU-DENY',
                'name' => 'Denied Product',
                'category_id' => $catElk->id,
                'uom_id' => $uomRoll->id,
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'min_stock' => 1,
            ])->assertForbidden();
            $this->actingAs($viewer)->put("/master/products/{$targetProduct->id}", [
                'sku' => $targetProduct->sku,
                'name' => 'Blocked Update',
                'category_id' => $catElk->id,
                'uom_id' => $uomRoll->id,
                'purchase_price' => 1000,
                'selling_price' => 2000,
                'min_stock' => 1,
            ])->assertForbidden();
            $this->actingAs($viewer)->patch("/master/products/{$targetProduct->id}/toggle-status")
                ->assertForbidden();
        }
    }

    public function test_invalid_decimal_precision_and_out_of_range_foreign_keys_return_422(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $category = Category::factory()->create(['is_active' => true]);
        $uom = Uom::factory()->create(['is_active' => true]);
        $product = Product::factory()->create([
            'category_id' => $category->id,
            'uom_id' => $uom->id,
        ]);

        // >2 decimals / scientific notation rejected on store and update
        $this->actingAs($purchasing)
            ->postJson('/master/products', [
                'sku' => 'SKU-DEC-01',
                'name' => 'Bad Decimal Product',
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => '100.555',
                'selling_price' => '1e5',
                'min_stock' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase_price', 'selling_price']);

        $this->actingAs($purchasing)
            ->putJson("/master/products/{$product->id}", [
                'sku' => $product->sku,
                'name' => $product->name,
                'category_id' => $category->id,
                'uom_id' => $uom->id,
                'purchase_price' => '100.555',
                'selling_price' => '200.999',
                'min_stock' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['purchase_price', 'selling_price']);

        // Out-of-range bigint FK IDs return 422 instead of PostgreSQL 22003 500
        $this->actingAs($purchasing)
            ->postJson('/master/products', [
                'sku' => 'SKU-OVF-01',
                'name' => 'Overflow FK Product',
                'category_id' => '99999999999999999999',
                'uom_id' => '99999999999999999999',
                'purchase_price' => '1000.00',
                'selling_price' => '1500.00',
                'min_stock' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category_id', 'uom_id']);

        $this->actingAs($purchasing)
            ->putJson("/master/products/{$product->id}", [
                'sku' => $product->sku,
                'name' => $product->name,
                'category_id' => '99999999999999999999',
                'uom_id' => '99999999999999999999',
                'purchase_price' => '1000.00',
                'selling_price' => '1500.00',
                'min_stock' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category_id', 'uom_id']);
    }
}
