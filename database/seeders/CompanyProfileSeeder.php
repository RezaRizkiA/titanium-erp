<?php

namespace Database\Seeders;

use App\Models\CompanyProfile;
use Illuminate\Database\Seeder;

class CompanyProfileSeeder extends Seeder
{
    public function run(): void
    {
        $profile = CompanyProfile::current();

        $profile->update([
            'name' => 'PT Titanium Jaya Distribusi',
            'tax_id' => '01.234.567.8-901.000',
            'email' => 'info@titanium-erp.test',
            'phone' => '021-5550199',
            'address' => 'Jl. Raya Industri Pulogadung Kav. 12, Jakarta Timur 13920',
            'currency_code' => 'IDR',
        ]);
    }
}
