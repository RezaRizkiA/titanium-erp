<?php

namespace Tests\Feature\Core;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\CompanyProfile;
use App\Models\Role;
use App\Models\User;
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
}
