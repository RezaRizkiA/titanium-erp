<?php

namespace Tests\Feature\Core;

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
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PortfolioDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_is_idempotent_and_creates_company_and_eight_demo_accounts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('users', [
            'email' => 'admin@titanium-erp.test',
        ]);

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, CompanyProfile::query()->count());

        $company = CompanyProfile::current();
        $this->assertSame('PT Titanium Jaya Distribusi', $company->name);
        $this->assertSame('IDR', $company->currency_code);
        $this->assertNotEmpty($company->tax_id);
        $this->assertNotEmpty($company->email);
        $this->assertNotEmpty($company->phone);
        $this->assertNotEmpty($company->address);

        $this->assertSame(6, Role::query()->count());
        $this->assertSame(count(SystemPermission::cases()), Permission::query()->count());
        $this->assertSame(8, User::query()->count());

        $expectedAccounts = [
            ['email' => 'admin@titanium-erp.test', 'role' => SystemRole::SuperAdmin->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'manager@titanium-erp.test', 'role' => SystemRole::OperationalManager->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'purchasing@titanium-erp.test', 'role' => SystemRole::Purchasing->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'warehouse@titanium-erp.test', 'role' => SystemRole::Warehouse->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'sales@titanium-erp.test', 'role' => SystemRole::Sales->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'finance@titanium-erp.test', 'role' => SystemRole::Finance->value, 'is_active' => true, 'must_change_password' => false],
            ['email' => 'newstaff@titanium-erp.test', 'role' => SystemRole::Sales->value, 'is_active' => true, 'must_change_password' => true],
            ['email' => 'inactive@titanium-erp.test', 'role' => SystemRole::Warehouse->value, 'is_active' => false, 'must_change_password' => false],
        ];

        foreach ($expectedAccounts as $expected) {
            $user = User::query()->where('email', $expected['email'])->firstOrFail();

            $this->assertSame([$expected['role']], $user->getRoleNames()->values()->all());
            $this->assertSame($expected['is_active'], $user->is_active);
            $this->assertSame($expected['must_change_password'], $user->must_change_password);
            $this->assertNotNull($user->email_verified_at);
            $this->assertTrue(Hash::check('password', $user->password));
        }
    }

    public function test_database_seeder_seeds_module_2_master_data_and_warehouse_scoping_idempotently(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(3, Warehouse::query()->count());
        $this->assertSame(2, Warehouse::query()->where('is_active', true)->count());
        $this->assertSame(1, Warehouse::query()->where('is_active', false)->count());
        $this->assertSame(
            ['WH-JKT-01', 'WH-SBY-01'],
            Warehouse::query()->where('is_active', true)->orderBy('code')->pluck('code')->all(),
        );
        $this->assertSame(
            ['WH-BDG-01'],
            Warehouse::query()->where('is_active', false)->pluck('code')->all(),
        );

        $this->assertSame(5, Category::query()->count());
        $this->assertSame(4, Category::query()->where('is_active', true)->count());
        $this->assertSame(1, Category::query()->where('is_active', false)->count());
        $this->assertEqualsCanonicalizing(
            ['CAT-ELK', 'CAT-FST', 'CAT-LUB', 'CAT-PPE', 'CAT-PLB'],
            Category::query()->pluck('code')->all(),
        );
        $this->assertFalse(Category::query()->where('code', 'CAT-PLB')->firstOrFail()->is_active);

        $this->assertSame(5, Uom::query()->count());
        $this->assertSame(5, Uom::query()->where('is_active', true)->count());
        $this->assertEqualsCanonicalizing(
            ['PCS', 'BOX', 'DRUM', 'ROLL', 'SET'],
            Uom::query()->pluck('code')->all(),
        );

        $this->assertSame(10, Product::query()->count());
        $this->assertSame(9, Product::query()->where('is_active', true)->count());
        $this->assertSame(1, Product::query()->where('is_active', false)->count());

        $this->assertSame(4, Supplier::query()->count());
        $this->assertSame(3, Supplier::query()->where('is_active', true)->count());
        $this->assertSame(1, Supplier::query()->where('is_active', false)->count());

        $customers = Customer::query()->get();
        $this->assertCount(5, $customers);
        $this->assertSame(4, $customers->where('is_active', true)->count());
        $this->assertSame(1, $customers->where('is_active', false)->count());
        $this->assertTrue(
            $customers->contains(fn (Customer $customer): bool => $customer->payment_terms_days === 0 && (float) $customer->credit_limit === 0.0),
        );
        $this->assertTrue(
            $customers->contains(fn (Customer $customer): bool => $customer->payment_terms_days > 0 && (float) $customer->credit_limit > 0.0),
        );
        foreach ($customers as $customer) {
            $this->assertSame(
                $customer->payment_terms_days === 0,
                (float) $customer->credit_limit === 0.0,
                "Customer {$customer->code} violates COD/credit consistency.",
            );
        }

        $warehouseStaff = User::query()->where('email', 'warehouse@titanium-erp.test')->firstOrFail();
        $this->assertFalse($warehouseStaff->has_all_warehouse_access);
        $this->assertSame(['WH-JKT-01'], $warehouseStaff->warehouses()->pluck('code')->all());

        $inactiveStaff = User::query()->where('email', 'inactive@titanium-erp.test')->firstOrFail();
        $this->assertFalse($inactiveStaff->has_all_warehouse_access);
        $this->assertSame(['WH-SBY-01'], $inactiveStaff->warehouses()->pluck('code')->all());

        $globalAccessEmails = [
            'admin@titanium-erp.test',
            'manager@titanium-erp.test',
            'purchasing@titanium-erp.test',
            'sales@titanium-erp.test',
            'finance@titanium-erp.test',
            'newstaff@titanium-erp.test',
        ];
        foreach ($globalAccessEmails as $email) {
            $user = User::query()->where('email', $email)->firstOrFail();
            $this->assertTrue($user->has_all_warehouse_access, "Expected {$email} to have all warehouse access.");
            $this->assertSame(0, $user->warehouses()->count(), "Expected {$email} to have no explicit warehouse pivots.");
        }
    }
}
