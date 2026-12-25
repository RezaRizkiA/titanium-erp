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
use Mockery;
use RuntimeException;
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

        $invalidSvg = UploadedFile::fake()->createWithContent('malicious.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');

        $this->actingAs($superAdmin)
            ->postJson('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'logo' => $invalidSvg,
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

    public function test_failed_logo_store_preserves_existing_logo_and_returns_validation_error(): void
    {
        Storage::fake('public');
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $existingLogoPath = 'company-logos/existing-logo.png';
        $fakeDisk = Storage::disk('public');
        $fakeDisk->put($existingLogoPath, 'existing-image-bytes');

        CompanyProfile::current()->update([
            'logo_path' => $existingLogoPath,
        ]);

        $failingDisk = Mockery::mock($fakeDisk)->makePartial();
        $failingDisk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::set('public', $failingDisk);

        $newLogo = UploadedFile::fake()->image('new-logo.png', 200, 200);

        $this->actingAs($superAdmin)
            ->postJson('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'logo' => $newLogo,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('logo');

        $this->assertSame($existingLogoPath, CompanyProfile::current()->fresh()->logo_path);
        $fakeDisk->assertExists($existingLogoPath);
    }

    public function test_failed_database_update_cleans_up_newly_uploaded_logo_and_preserves_previous_logo(): void
    {
        Storage::fake('public');
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $existingLogoPath = 'company-logos/existing-logo.png';
        Storage::disk('public')->put($existingLogoPath, 'existing-image-bytes');

        CompanyProfile::current()->update([
            'logo_path' => $existingLogoPath,
        ]);

        $shouldFail = true;
        CompanyProfile::updating(function () use (&$shouldFail): void {
            if ($shouldFail) {
                $shouldFail = false;

                throw new RuntimeException('Simulated DB update failure');
            }
        });

        $candidateLogo = UploadedFile::fake()->image('orphan-candidate.png', 200, 200);

        $this->actingAs($superAdmin)
            ->post('/admin/company-profile', [
                'name' => 'Should Fail Update',
                'logo' => $candidateLogo,
            ])
            ->assertStatus(500);

        $profile = CompanyProfile::current()->fresh();

        $this->assertSame($existingLogoPath, $profile->logo_path);
        $this->assertSame('PT Titanium Jaya Distribusi', $profile->name);
        Storage::disk('public')->assertExists($existingLogoPath);
        $this->assertSame([$existingLogoPath], Storage::disk('public')->files('company-logos'));
    }

    public function test_failed_post_update_audit_event_rolls_back_logo_path_and_cleans_up_new_logo(): void
    {
        Storage::fake('public');
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $existingLogoPath = 'company-logos/existing-logo.png';
        Storage::disk('public')->put($existingLogoPath, 'existing-image-bytes');

        CompanyProfile::current()->update([
            'logo_path' => $existingLogoPath,
        ]);

        $shouldFail = true;
        CompanyProfile::updated(function () use (&$shouldFail): void {
            if ($shouldFail) {
                $shouldFail = false;

                throw new RuntimeException('Simulated post-update audit failure');
            }
        });

        $candidateLogo = UploadedFile::fake()->image('post-update-orphan.png', 200, 200);

        $this->actingAs($superAdmin)
            ->post('/admin/company-profile', [
                'name' => 'Should Roll Back Update',
                'logo' => $candidateLogo,
            ])
            ->assertStatus(500);

        $profile = CompanyProfile::current()->fresh();

        $this->assertSame($existingLogoPath, $profile->logo_path);
        $this->assertSame('PT Titanium Jaya Distribusi', $profile->name);
        Storage::disk('public')->assertExists($existingLogoPath);
        $this->assertSame([$existingLogoPath], Storage::disk('public')->files('company-logos'));
    }
}
