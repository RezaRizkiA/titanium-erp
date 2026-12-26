<?php

namespace Tests\Feature\Master;

use App\Enums\SystemRole;
use App\Models\Customer;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class CustomerManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_sales_cannot_set_or_overwrite_credit_terms_via_payload_spoofing(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $sales = User::factory()->create(['is_active' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        // Review Focus #4: Spoofed credit fields on POST must be forced to 0.00 / 0 (COD)
        $this->actingAs($sales)
            ->post('/master/customers', [
                'code' => '  cust-001  ',
                'name' => '  PT Maju Bersama  ',
                'contact_person' => 'Dewi Lestari',
                'email' => '  Buyer@Client.TEST  ',
                'phone' => '021-777888',
                'address' => 'Surabaya',
                'tax_id' => '02.345.678.9-001.000',
                'notes' => 'New prospect',
                'credit_limit' => '500000000',
                'payment_terms_days' => 30,
            ])
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        $customer = Customer::query()->where('code', 'CUST-001')->firstOrFail();
        $this->assertSame('PT Maju Bersama', $customer->name);
        $this->assertSame('buyer@client.test', $customer->email);
        $this->assertSame('0.00', $customer->credit_limit);
        $this->assertSame(0, $customer->payment_terms_days);

        // Review Focus #1: Case-insensitive duplicate code fails 422
        $this->actingAs($sales)
            ->postJson('/master/customers', [
                'code' => ' cust-001 ',
                'name' => 'Duplicate Customer',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);

        // Review Focus #4: Spoofed credit fields on PUT must NOT overwrite existing credit terms
        $creditCustomer = Customer::factory()->withCredit(250000000.00, 45)->create([
            'code' => 'CUST-CREDIT',
            'name' => 'PT Kredit Utama',
            'contact_person' => 'Old Contact',
        ]);

        $this->actingAs($sales)
            ->put("/master/customers/{$creditCustomer->id}", [
                'code' => 'CUST-CREDIT',
                'name' => 'PT Kredit Utama Updated',
                'contact_person' => 'New Contact',
                'email' => '  AP@Kredit.TEST  ',
                'phone' => '021-999000',
                'address' => 'Bandung',
                'tax_id' => '02.999.888.7-001.000',
                'notes' => 'Updated basic info only',
                'credit_limit' => '999999999',
                'payment_terms_days' => 90,
            ])
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        $creditCustomer->refresh();
        $this->assertSame('PT Kredit Utama Updated', $creditCustomer->name);
        $this->assertSame('New Contact', $creditCustomer->contact_person);
        $this->assertSame('ap@kredit.test', $creditCustomer->email);
        $this->assertSame('250000000.00', $creditCustomer->credit_limit);
        $this->assertSame(45, $creditCustomer->payment_terms_days);

        // Sales cannot call dedicated credit-terms endpoint
        $this->actingAs($sales)
            ->patch("/master/customers/{$creditCustomer->id}/credit-terms", [
                'credit_limit' => '100000000',
                'payment_terms_days' => 30,
            ])
            ->assertForbidden();

        // Sales can toggle status
        $this->actingAs($sales)
            ->patch("/master/customers/{$creditCustomer->id}/toggle-status")
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($creditCustomer->fresh()->is_active);
    }

    public function test_finance_can_manage_credit_terms_without_customers_update_and_emits_audit_event(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $finance = User::factory()->create(['is_active' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $customer = Customer::factory()->withCredit(50000000.00, 14)->create([
            'code' => 'CUST-FIN',
            'name' => 'PT Finance Review',
        ]);

        $this->actingAs($finance)->get('/master/customers')->assertOk();

        $this->actingAs($finance)
            ->post('/master/customers', [
                'code' => 'CUST-NOPE',
                'name' => 'Finance Cannot Create',
            ])
            ->assertForbidden();

        $this->actingAs($finance)
            ->put("/master/customers/{$customer->id}", [
                'code' => 'CUST-FIN',
                'name' => 'Finance Cannot Update Basic Profile',
            ])
            ->assertForbidden();

        $this->actingAs($finance)
            ->patch("/master/customers/{$customer->id}/toggle-status")
            ->assertForbidden();

        Activity::query()->delete();

        $this->actingAs($finance)
            ->withServerVariables([
                'REMOTE_ADDR' => '10.99.6.20',
                'HTTP_USER_AGENT' => 'TitaniumCredit/2.0',
            ])
            ->patch("/master/customers/{$customer->id}/credit-terms", [
                'credit_limit' => '150000000.50',
                'payment_terms_days' => 30,
            ])
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        $customer->refresh();
        $this->assertSame('150000000.50', $customer->credit_limit);
        $this->assertSame(30, $customer->payment_terms_days);

        $activities = Activity::query()
            ->where('log_name', 'Customer')
            ->where('subject_id', $customer->id)
            ->get();

        $this->assertCount(1, $activities);
        $creditLog = $activities->first();
        $this->assertSame('credit_terms_updated', $creditLog->event);

        $changes = $creditLog->attribute_changes?->toArray() ?? [];
        $this->assertSame('50000000.00', $changes['old']['credit_limit'] ?? null);
        $this->assertSame(14, $changes['old']['payment_terms_days'] ?? null);
        $this->assertSame('150000000.50', $changes['attributes']['credit_limit'] ?? null);
        $this->assertSame(30, $changes['attributes']['payment_terms_days'] ?? null);
        $this->assertSame('10.99.6.20', $creditLog->properties->get('ip_address'));
        $this->assertSame('TitaniumCredit/2.0', $creditLog->properties->get('user_agent'));
    }

    public function test_credit_terms_cross_field_validation_enforces_cod_or_credit_consistency(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $finance = User::factory()->create(['is_active' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $customer = Customer::factory()->cod()->create([
            'code' => 'CUST-CHECK',
        ]);

        // Review Focus #5: Valid COD (0, '0.00')
        $this->actingAs($finance)
            ->patch("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 0,
                'credit_limit' => '0.00',
            ])
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        // Valid Credit (365, '150000000.50')
        $this->actingAs($finance)
            ->patch("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 365,
                'credit_limit' => '150000000.50',
            ])
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        // Mismatched: (30, '0.00') -> 422 on credit_limit
        $this->actingAs($finance)
            ->patchJson("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 30,
                'credit_limit' => '0.00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit']);

        // Mismatched: (0, '500000') -> 422 on payment_terms_days
        $this->actingAs($finance)
            ->patchJson("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 0,
                'credit_limit' => '500000',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_terms_days']);

        // Boundary invalid: payment_terms_days = 366
        $this->actingAs($finance)
            ->patchJson("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 366,
                'credit_limit' => '500000',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_terms_days']);

        // Boundary invalid: payment_terms_days = -1
        $this->actingAs($finance)
            ->patchJson("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => -1,
                'credit_limit' => '0',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_terms_days']);

        // Boundary invalid: credit_limit = -100
        $this->actingAs($finance)
            ->patchJson("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 30,
                'credit_limit' => '-100',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit']);

        // Operational Manager on POST /master/customers: valid Credit
        $this->actingAs($manager)
            ->post('/master/customers', [
                'code' => 'CUST-MGR-CR',
                'name' => 'PT Manager Credit',
                'payment_terms_days' => 30,
                'credit_limit' => '100000000.00',
            ])
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        $mgrCredit = Customer::query()->where('code', 'CUST-MGR-CR')->firstOrFail();
        $this->assertSame(30, $mgrCredit->payment_terms_days);
        $this->assertSame('100000000.00', $mgrCredit->credit_limit);

        // Operational Manager on POST /master/customers: valid COD
        $this->actingAs($manager)
            ->post('/master/customers', [
                'code' => 'CUST-MGR-COD',
                'name' => 'PT Manager COD',
                'payment_terms_days' => 0,
                'credit_limit' => '0.00',
            ])
            ->assertRedirect(route('master.customers.index'))
            ->assertSessionHasNoErrors();

        $mgrCod = Customer::query()->where('code', 'CUST-MGR-COD')->firstOrFail();
        $this->assertSame(0, $mgrCod->payment_terms_days);
        $this->assertSame('0.00', $mgrCod->credit_limit);

        // Operational Manager on POST /master/customers: mismatched (30, '0.00') -> 422
        $this->actingAs($manager)
            ->postJson('/master/customers', [
                'code' => 'CUST-BAD-1',
                'name' => 'Bad Credit Combo 1',
                'payment_terms_days' => 30,
                'credit_limit' => '0.00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit']);

        // Operational Manager on POST /master/customers: mismatched (0, '500000') -> 422
        $this->actingAs($manager)
            ->postJson('/master/customers', [
                'code' => 'CUST-BAD-2',
                'name' => 'Bad Credit Combo 2',
                'payment_terms_days' => 0,
                'credit_limit' => '500000',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_terms_days']);

        // Sub-cent / >2 decimal precision or scientific notation must fail 422 (prevents PostgreSQL rounding 0.004 -> 0.00)
        $this->actingAs($finance)
            ->patchJson("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 30,
                'credit_limit' => '0.004',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit']);

        $this->actingAs($finance)
            ->patchJson("/master/customers/{$customer->id}/credit-terms", [
                'payment_terms_days' => 30,
                'credit_limit' => '1e5',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit']);

        $this->actingAs($manager)
            ->postJson('/master/customers', [
                'code' => 'CUST-BAD-DEC',
                'name' => 'Bad Decimal Combo',
                'payment_terms_days' => 30,
                'credit_limit' => '0.004',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credit_limit']);
    }

    public function test_rbac_search_status_pagination_and_no_delete_for_customers(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create(['is_active' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $purchasing = User::factory()->create(['is_active' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $warehouse = User::factory()->create(['is_active' => true]);
        $warehouse->assignRole(SystemRole::Warehouse->value);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $target = Customer::factory()->withCredit(75000000.00, 30)->create([
            'code' => 'CUST-BETA',
            'name' => 'PT Beta Konstruksi',
            'contact_person' => 'Siti Aminah',
            'email' => 'siti@beta-build.test',
            'is_active' => true,
        ]);
        $inactive = Customer::factory()->inactive()->create([
            'code' => 'CUST-ZETA',
            'name' => 'PT Zeta Inactive',
        ]);
        Customer::factory()->count(14)->create(['is_active' => true]);

        // Purchasing cannot access customers
        $this->actingAs($purchasing)->get('/master/customers')->assertForbidden();

        // Warehouse has read-only access
        $this->actingAs($warehouse)->get('/master/customers')->assertOk();
        $this->actingAs($warehouse)->post('/master/customers', [
            'code' => 'CUST-WH',
            'name' => 'Warehouse Denied',
        ])->assertForbidden();
        $this->actingAs($warehouse)->put("/master/customers/{$target->id}", [
            'code' => 'CUST-BETA',
            'name' => 'Warehouse Blocked Update',
        ])->assertForbidden();
        $this->actingAs($warehouse)->patch("/master/customers/{$target->id}/toggle-status")
            ->assertForbidden();
        $this->actingAs($warehouse)->patch("/master/customers/{$target->id}/credit-terms", [
            'credit_limit' => '0',
            'payment_terms_days' => 0,
        ])->assertForbidden();

        // DELETE route must not exist even for Super Admin
        $this->actingAs($superAdmin)
            ->delete("/master/customers/{$target->id}")
            ->assertStatus(405);

        // Pagination 15 per page
        $this->actingAs($manager)
            ->get('/master/customers')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/customers/Index')
                ->has('customers.data', 15)
                ->where('customers.total', 16)
            );

        $this->actingAs($manager)
            ->get('/master/customers?page=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/customers/Index')
                ->has('customers.data', 1)
                ->where('customers.total', 16)
            );

        foreach (['cust-beta', 'beta konstruksi', 'siti aminah', 'beta-build.test'] as $needle) {
            $this->actingAs($manager)
                ->get('/master/customers?search='.urlencode($needle))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('master/customers/Index')
                    ->has('customers.data', 1)
                    ->where('customers.data.0.id', $target->id)
                );
        }

        $this->actingAs($manager)
            ->get('/master/customers?status=inactive')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/customers/Index')
                ->has('customers.data', 1)
                ->where('customers.data.0.id', $inactive->id)
            );

        $this->actingAs($manager)
            ->get('/master/customers?status=active')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('master/customers/Index')
                ->has('customers.data', 15)
                ->where('customers.total', 15)
            );
    }
}
