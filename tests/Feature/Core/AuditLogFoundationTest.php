<?php

namespace Tests\Feature\Core;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\User;
use App\Support\AuditLogger;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AuditLogFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_changes_log_dirty_fields_and_http_context_without_leaking_credentials(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor);

        $this->withServerVariables([
            'REMOTE_ADDR' => '10.20.30.40',
            'HTTP_USER_AGENT' => 'TitaniumTestBrowser/1.0',
        ])->get('/login');

        $staff = User::factory()->create([
            'name' => 'Old Name',
            'password' => Hash::make('TempPass123!'),
        ]);

        Activity::query()->delete();

        $staff->update([
            'name' => 'New Name',
            'password' => Hash::make('SecretNewPass456!'),
            'remember_token' => 'secret-remember-token',
        ]);

        $log = Activity::latest('id')->firstOrFail();
        $changes = $log->attribute_changes?->toArray() ?? [];
        $props = $log->properties?->toArray() ?? [];

        $this->assertSame('New Name', $changes['attributes']['name'] ?? null);
        $this->assertSame('Old Name', $changes['old']['name'] ?? null);
        $this->assertArrayNotHasKey('password', $changes['attributes'] ?? []);
        $this->assertArrayNotHasKey('password', $changes['old'] ?? []);
        $this->assertArrayNotHasKey('remember_token', $changes['attributes'] ?? []);
        $this->assertArrayNotHasKey('password', $props);
        $this->assertArrayNotHasKey('remember_token', $props);
        $this->assertSame('10.20.30.40', $props['ip_address'] ?? null);
        $this->assertSame('TitaniumTestBrowser/1.0', $props['user_agent'] ?? null);
    }

    public function test_audit_logger_handles_console_context_and_inertia_shares_rbac_auth_props(): void
    {
        AuditLogger::record('Auth', 'test_cli', 'CLI event');

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'Auth',
            'event' => 'test_cli',
            'description' => 'CLI event',
        ]);

        $this->seed(RoleAndPermissionSeeder::class);

        $manager = User::factory()->create([
            'must_change_password' => true,
        ]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $this->actingAs($manager)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('auth.user.must_change_password', true)
                ->where('auth.roles', [SystemRole::OperationalManager->value])
                ->where('auth.is_super_admin', false)
                ->where('auth.permissions', fn ($perms) => collect($perms)->contains(SystemPermission::UsersView->value))
            );
    }
}
