<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\CompanyProfile;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class CompanyProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_profile_singleton_logs_dirty_updates(): void
    {
        $profile = CompanyProfile::current();

        $this->assertSame(1, $profile->id);
        $this->assertSame('PT Titanium Jaya Distribusi', $profile->name);
        $this->assertSame('IDR', $profile->currency_code);

        Activity::query()->delete();

        $profile->update([
            'name' => 'PT Titanium Nusantara',
        ]);

        $log = Activity::query()
            ->where('log_name', 'CompanyProfile')
            ->where('subject_type', CompanyProfile::class)
            ->where('subject_id', $profile->id)
            ->where('event', 'updated')
            ->firstOrFail();

        $changes = $log->attribute_changes?->toArray() ?? [];

        $this->assertSame('PT Titanium Jaya Distribusi', $changes['old']['name'] ?? null);
        $this->assertSame('PT Titanium Nusantara', $changes['attributes']['name'] ?? null);
    }

    public function test_finance_can_view_only_while_super_admin_can_update_profile_and_manage_logo_cleanly(): void
    {
        Storage::fake('public');
        $this->seed(RoleAndPermissionSeeder::class);

        $finance = User::factory()->create(['is_active' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $sales = User::factory()->create(['is_active' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($finance)
            ->get('/admin/company-profile')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/company-profile/Edit')
                ->where('canUpdate', false)
                ->has('profile')
            );

        $this->actingAs($finance)
            ->post('/admin/company-profile', [
                'name' => 'Unauthorized Company Update',
            ])
            ->assertForbidden();

        $this->actingAs($finance)
            ->delete('/admin/company-profile/logo')
            ->assertForbidden();

        $this->actingAs($sales)
            ->get('/admin/company-profile')
            ->assertForbidden();

        $firstLogo = UploadedFile::fake()->image('logo1.png', 200, 200);

        $this->actingAs($superAdmin)
            ->post('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'tax_id' => '01.234.567.8-901.000',
                'email' => 'info@titanium-erp.test',
                'phone' => '021-5550199',
                'address' => 'Kawasan Industri Pulogadung, Jakarta Timur',
                'currency_code' => 'USD',
                'logo' => $firstLogo,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $profile = CompanyProfile::current()->fresh();

        $this->assertSame('PT Titanium Jaya Distribusi', $profile->name);
        $this->assertSame('01.234.567.8-901.000', $profile->tax_id);
        $this->assertSame('info@titanium-erp.test', $profile->email);
        $this->assertSame('021-5550199', $profile->phone);
        $this->assertSame('Kawasan Industri Pulogadung, Jakarta Timur', $profile->address);
        $this->assertSame('IDR', $profile->currency_code);
        $this->assertNotNull($profile->logo_path);

        $firstLogoPath = $profile->logo_path;
        Storage::disk('public')->assertExists($firstLogoPath);

        $this->actingAs($superAdmin)
            ->get('/admin/company-profile')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/company-profile/Edit')
                ->where('canUpdate', true)
                ->where('company.name', 'PT Titanium Jaya Distribusi')
                ->where('company.currency_code', 'IDR')
                ->where('company.logo_url', Storage::disk('public')->url($firstLogoPath))
            );

        $invalidPdf = UploadedFile::fake()->create('document.pdf', 100, 'application/pdf');

        $this->actingAs($superAdmin)
            ->postJson('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'logo' => $invalidPdf,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('logo');

        $this->assertSame($firstLogoPath, CompanyProfile::current()->fresh()->logo_path);
        Storage::disk('public')->assertExists($firstLogoPath);

        $oversizedPng = UploadedFile::fake()->create('oversized.png', 2049, 'image/png');

        $this->actingAs($superAdmin)
            ->postJson('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'logo' => $oversizedPng,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('logo');

        $this->assertSame($firstLogoPath, CompanyProfile::current()->fresh()->logo_path);
        Storage::disk('public')->assertExists($firstLogoPath);

        $secondLogo = UploadedFile::fake()->image('logo2.webp', 200, 200);

        $this->actingAs($superAdmin)
            ->post('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'logo' => $secondLogo,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $secondLogoPath = CompanyProfile::current()->fresh()->logo_path;

        $this->assertNotNull($secondLogoPath);
        $this->assertNotSame($firstLogoPath, $secondLogoPath);
        Storage::disk('public')->assertMissing($firstLogoPath);
        Storage::disk('public')->assertExists($secondLogoPath);

        $this->actingAs($superAdmin)
            ->delete('/admin/company-profile/logo')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNull(CompanyProfile::current()->fresh()->logo_path);
        Storage::disk('public')->assertMissing($secondLogoPath);
    }
}
