<?php

namespace Database\Seeders;

use App\Enums\SystemRole;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RoleAndPermissionSeeder::class,
            CompanyProfileSeeder::class,
        ]);

        $demoAccounts = [
            [
                'name' => 'Budi Santoso',
                'email' => 'admin@titanium-erp.test',
                'phone' => '08111000001',
                'position' => 'System Administrator',
                'role' => SystemRole::SuperAdmin,
                'is_active' => true,
                'must_change_password' => false,
            ],
            [
                'name' => 'Dewi Kusuma',
                'email' => 'manager@titanium-erp.test',
                'phone' => '08111000002',
                'position' => 'Operational Manager',
                'role' => SystemRole::OperationalManager,
                'is_active' => true,
                'must_change_password' => false,
            ],
            [
                'name' => 'Rizky Pratama',
                'email' => 'purchasing@titanium-erp.test',
                'phone' => '08111000003',
                'position' => 'Purchasing Lead',
                'role' => SystemRole::Purchasing,
                'is_active' => true,
                'must_change_password' => false,
            ],
            [
                'name' => 'Andi Wijaya',
                'email' => 'warehouse@titanium-erp.test',
                'phone' => '08111000004',
                'position' => 'Warehouse Supervisor',
                'role' => SystemRole::Warehouse,
                'is_active' => true,
                'must_change_password' => false,
            ],
            [
                'name' => 'Siti Rahma',
                'email' => 'sales@titanium-erp.test',
                'phone' => '08111000005',
                'position' => 'B2B Sales Executive',
                'role' => SystemRole::Sales,
                'is_active' => true,
                'must_change_password' => false,
            ],
            [
                'name' => 'Hendra Gunawan',
                'email' => 'finance@titanium-erp.test',
                'phone' => '08111000006',
                'position' => 'Finance & AR/AP Officer',
                'role' => SystemRole::Finance,
                'is_active' => true,
                'must_change_password' => false,
            ],
            [
                'name' => 'Nadia Putri',
                'email' => 'newstaff@titanium-erp.test',
                'phone' => '08111000007',
                'position' => 'Junior Sales Executive',
                'role' => SystemRole::Sales,
                'is_active' => true,
                'must_change_password' => true,
            ],
            [
                'name' => 'Fajar Hidayat',
                'email' => 'inactive@titanium-erp.test',
                'phone' => '08111000008',
                'position' => 'Former Warehouse Staff',
                'role' => SystemRole::Warehouse,
                'is_active' => false,
                'must_change_password' => false,
            ],
        ];

        foreach ($demoAccounts as $account) {
            $user = User::query()->updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => $account['name'],
                    'phone' => $account['phone'],
                    'position' => $account['position'],
                    'password' => 'password',
                    'is_active' => $account['is_active'],
                    'must_change_password' => $account['must_change_password'],
                ],
            );

            if ($user->email_verified_at === null) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $user->syncRoles([$account['role']->value]);
        }

        $this->call(MasterDataSeeder::class);
        $this->call(InventorySeeder::class);
        $this->call(ProcurementSeeder::class);
        $this->call(SalesSeeder::class);
    }
}
