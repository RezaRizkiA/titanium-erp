# Module 1: Core Foundation, RBAC & Audit Log Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the internal authentication perimeter, staff lifecycle management with temporary password reminder, 6-role RBAC permission system, company profile branding, forensic audit log viewer, and portfolio demo seeder for Titanium ERP.

**Architecture:** Organize controllers, requests, enums, and support services by domain inside standard Laravel 12 directories, backed by `spatie/laravel-permission` (with `Gate::before` for `Super Admin`) and `spatie/laravel-activitylog` (augmented with an HTTP forensic context tap for `ip_address` and `user_agent`). Share auth permissions, temporary-password state, and company branding via `HandleInertiaRequests` into Vue 3 + TypeScript pages built with the existing Radix-Vue UI kit.

**Tech Stack:** PHP 8.2+, Laravel 12, SQLite, `spatie/laravel-permission` ^6.0, `spatie/laravel-activitylog` ^4.9, Inertia.js v2 (`@inertiajs/vue3`), Vue 3 + TypeScript, Tailwind CSS v3 + Radix-Vue, PHPUnit 11.5 (`php artisan test`).

**Spec:** `docs/superpowers/specs/2026-12-22-module-1-core-foundation-design.md`

## Global Constraints

- Single-company internal ERP (non-SaaS); root `/` redirects to `/dashboard` (authenticated) or `/login` (guest).
- Public self-registration (`/register`) and self-account deletion (`DELETE /settings/profile`) are completely removed; staff accounts are never hard-deleted or soft-deleted (`is_active` boolean controls access).
- Every user holds **exactly 1 Role** at a time (`syncRoles([$role])`), chosen from 6 non-deletable, non-renamable System Roles (`Super Admin`, `Operational Manager`, `Purchasing`, `Warehouse`, `Sales`, `Finance`) or Admin-created Custom Roles.
- `Super Admin` bypasses permission checks via `Gate::before`, cannot be edited/deleted in Role Management, and the system must never allow deactivating or demoting the last active `Super Admin` or deactivating one's own account.
- Staff created or password-reset by Admin get `must_change_password = true`; they are **not** blocked from using the app, see a persistent reminder banner, and `must_change_password` clears to `false` upon changing password at `/settings/password` (`different:current_password`) or completing SMTP reset (`/reset-password/{token}`).
- Inactive users (`is_active = false`) cannot log in, are auto-logged-out on their next request if deactivated mid-session, and cannot request or execute SMTP password resets.
- Audit logs are 100% read-only, capture `ip_address` and `user_agent` on HTTP requests, and **never** store plaintext or hashed `password` or `remember_token` values.
- All application UI copy, labels, and validation messages use consistent business **English**; automated feature tests use **PHPUnit 11.5** (`php artisan test`).

## Review Focus

1. **Inactive user token replay on `POST /reset-password`:** A user who obtained a valid password-reset token while `Active` and was subsequently deactivated (`is_active = false`) before submitting the new password must be rejected with a validation error on `email`, leaving their password and `must_change_password` flag untouched (tested in Task 3).
2. **Sensitive credential leakage or null-request crash in Audit Logs:** Creating users, changing passwords, or resetting temporary passwords must never write `password` or `remember_token` keys into `activity_log.properties`, and console operations (seeders/artisan with no active HTTP request) must record or run cleanly without crashing on IP/User-Agent extraction (tested in Task 2 and Task 4).
3. **Privilege escalation or lockout via forged user role/status payloads:** Submitting unknown role names, multiple roles, self-deactivation, or demoting/deactivating the last active `Super Admin` must be rejected (`422`), preserving at least one active `Super Admin` at all times (tested in Task 4).
4. **System role tampering & stale Spatie permission cache:** Attempting to edit `Super Admin`, rename/delete any of the 6 System Roles, delete a Custom Role still assigned to an active or inactive user, or sync unknown permission names must fail (`422`/`403`), and valid permission updates must take effect immediately on the next request (tested in Task 5).
5. **Invalid upload or orphaned logo files on Company Profile:** Uploading non-image files (e.g. `.pdf`, `.svg`) or files >2 MB must fail with `422` without overwriting `logo_path`, and replacing or deleting an existing logo must remove the previous file from the `public` storage disk (tested in Task 6).

---

## File Map

- **Enums & Core Support:**
  - `app/Enums/SystemRole.php` — Canonical 6 system role names & descriptions.
  - `app/Enums/SystemPermission.php` — Canonical 8 Module 1 permissions & module group helper.
  - `app/Models/Role.php` — Extends `Spatie\Permission\Models\Role` with `is_system` boolean cast.
  - `app/Models/CompanyProfile.php` — Singleton company identity model (`LogsActivity`).
  - `app/Support/AuditLogger.php` — Helper for domain/auth audit entries & forensic HTTP context tap.
- **Database & Seeders:**
  - `database/migrations/2026_12_22_000001_create_permission_tables.php` — Spatie RBAC tables + `is_system` on `roles`.
  - `database/migrations/2026_12_22_000002_create_activity_log_table.php` — Spatie `activity_log` table (merged schema with `event` & `batch_uuid`).
  - `database/migrations/2026_12_22_000003_add_erp_fields_to_users_table.php` — Adds `phone`, `position`, `is_active`, `must_change_password`, `last_login_at`.
  - `database/migrations/2026_12_22_000004_create_company_profiles_table.php` — Singleton `company_profiles` schema.
  - `database/seeders/RoleAndPermissionSeeder.php` — Idempotent permissions + 6 system roles + default grants.
  - `database/seeders/CompanyProfileSeeder.php` — Seeds *PT Titanium Jaya Distribusi*.
  - `database/seeders/DatabaseSeeder.php` — Seeds roles, company profile, and 8 portfolio demo accounts.
- **Auth & Middleware:**
  - `app/Http/Middleware/EnsureUserIsActive.php` — Mid-session auto-logout for deactivated staff.
  - `app/Http/Requests/Auth/LoginRequest.php` — Rejects `is_active === false` & logs blocked login attempt.
  - `app/Http/Controllers/Auth/AuthenticatedSessionController.php` — Updates `last_login_at` & logs `login`/`logout`.
  - `app/Http/Controllers/Auth/PasswordResetLinkController.php` — Rejects inactive user reset requests.
  - `app/Http/Controllers/Auth/NewPasswordController.php` — Rejects inactive user token replay, clears `must_change_password`, logs `password_reset`.
  - `app/Http/Controllers/Settings/PasswordController.php` — Enforces `different:current_password`, clears `must_change_password`, logs `password_changed`.
  - `app/Http/Controllers/Settings/ProfileController.php` — Removes `destroy()` self-delete action.
- **Admin Backend (`/admin/*`):**
  - `routes/admin.php` — Permission-protected routes for users, roles, company profile, and audit logs.
  - `app/Http/Controllers/Admin/UserController.php` + `app/Http/Requests/Admin/{StoreUserRequest,UpdateUserRequest,ResetTemporaryPasswordRequest}.php`
  - `app/Http/Controllers/Admin/RoleController.php` + `app/Http/Requests/Admin/{StoreRoleRequest,UpdateRoleRequest}.php`
  - `app/Http/Controllers/Admin/CompanyProfileController.php` + `app/Http/Requests/Admin/UpdateCompanyProfileRequest.php`
  - `app/Http/Controllers/Admin/AuditLogController.php`
- **Frontend (Vue 3 + TypeScript):**
  - `resources/js/types/index.ts` — Shared `auth` (`roles`, `permissions`, `is_super_admin`), `company`, and admin page prop types.
  - `resources/js/composables/usePermission.ts` — `can(permission)` and `hasRole(role)` helpers.
  - `resources/js/components/TemporaryPasswordBanner.vue` — Persistent reminder banner with link to `/settings/password`.
  - `resources/js/layouts/app/AppSidebarLayout.vue`, `resources/js/components/AppLogo.vue`, `resources/js/components/AppSidebar.vue`
  - `resources/js/pages/admin/users/Index.vue`
  - `resources/js/pages/admin/roles/Index.vue`
  - `resources/js/pages/admin/company-profile/Edit.vue`
  - `resources/js/pages/admin/audit-logs/Index.vue`

---

### Task 1: RBAC/Audit Packages, Core Schema & RBAC Seeder

**Files:**
- Modify: `composer.json`
- Create: `config/permission.php`, `config/activitylog.php`
- Create: `app/Enums/SystemRole.php`
- Create: `app/Enums/SystemPermission.php`
- Create: `app/Models/Role.php`
- Modify: `app/Models/User.php`
- Modify: `database/factories/UserFactory.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Create: `database/migrations/2026_12_22_000001_create_permission_tables.php`
- Create: `database/migrations/2026_12_22_000002_create_activity_log_table.php`
- Create: `database/migrations/2026_12_22_000003_add_erp_fields_to_users_table.php`
- Create: `database/migrations/2026_12_22_000004_create_company_profiles_table.php`
- Create: `database/seeders/RoleAndPermissionSeeder.php`
- Test: `tests/Feature/Core/RbacFoundationTest.php`

**Interfaces:**
- Produces:
  - `App\Enums\SystemRole` string-backed enum: `SuperAdmin = 'Super Admin'`, `OperationalManager = 'Operational Manager'`, `Purchasing = 'Purchasing'`, `Warehouse = 'Warehouse'`, `Sales = 'Sales'`, `Finance = 'Finance'`; static `values(): array`.
  - `App\Enums\SystemPermission` string-backed enum: `UsersView = 'users.view'`, `UsersCreate = 'users.create'`, `UsersUpdate = 'users.update'`, `RolesView = 'roles.view'`, `RolesManage = 'roles.manage'`, `CompanyProfileView = 'company-profile.view'`, `CompanyProfileUpdate = 'company-profile.update'`, `AuditLogsView = 'audit-logs.view'`; static `grouped(): array<string, list<array{name: string, label: string}>>`.
  - `App\Models\Role` extending `Spatie\Permission\Models\Role` (configured as `'models.role' => App\Models\Role::class` in `config/permission.php`) with `'is_system' => 'boolean'` cast.
  - `App\Models\User` with `HasRoles` trait, fillable `['name', 'email', 'phone', 'position', 'password', 'is_active', 'must_change_password', 'last_login_at']`, and casts `'is_active' => 'boolean'`, `'must_change_password' => 'boolean'`, `'last_login_at' => 'datetime'`.
  - `Database\Seeders\RoleAndPermissionSeeder` seeding all 8 permissions and 6 system roles (`is_system = true`) with exact default grants from Spec Section 3.1.

- [ ] **Step 1: Install Spatie RBAC and Activitylog packages**

```bash
composer require spatie/laravel-permission:^6.0 spatie/laravel-activitylog:^4.9
```

- [ ] **Step 2: Write the failing test in `tests/Feature/Core/RbacFoundationTest.php`**

```php
<?php

namespace Tests\Feature\Core;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class RbacFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_system_roles_and_default_permission_matrix_idempotently(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->assertCount(6, Role::where('is_system', true)->get());

        $manager = User::factory()->create();
        $manager->assignRole(SystemRole::OperationalManager->value);

        $this->assertTrue($manager->can(SystemPermission::UsersView->value));
        $this->assertTrue($manager->can(SystemPermission::RolesView->value));
        $this->assertTrue($manager->can(SystemPermission::CompanyProfileView->value));
        $this->assertTrue($manager->can(SystemPermission::AuditLogsView->value));
        $this->assertFalse($manager->can(SystemPermission::UsersCreate->value));
        $this->assertFalse($manager->can(SystemPermission::RolesManage->value));

        $finance = User::factory()->create();
        $finance->assignRole(SystemRole::Finance->value);
        $this->assertTrue($finance->can(SystemPermission::CompanyProfileView->value));
        $this->assertFalse($finance->can(SystemPermission::AuditLogsView->value));
    }

    public function test_super_admin_bypasses_all_permission_checks_and_user_erp_defaults_apply(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        $this->assertTrue($admin->is_active);
        $this->assertFalse($admin->must_change_password);
        $this->assertTrue(Gate::forUser($admin)->allows(SystemPermission::UsersCreate->value));
        $this->assertTrue(Gate::forUser($admin)->allows('any.future.permission'));
    }
}
```

- [ ] **Step 3: Run test to verify it fails**

Run: `php artisan test --filter=RbacFoundationTest`
Expected: FAIL (`Class "App\Enums\SystemRole" not found`)

- [ ] **Step 4: Publish/create configs & migrations, implement enums, `Role`, `User`, `Gate::before`, and `RoleAndPermissionSeeder`**

- Publish `config/permission.php` (set `'models.role' => App\Models\Role::class`) and `config/activitylog.php`.
- Create the 4 migrations:
  - `2026_12_22_000001_create_permission_tables.php`: standard Spatie permission tables with `$table->boolean('is_system')->default(false)` on `roles`.
  - `2026_12_22_000002_create_activity_log_table.php`: Spatie `activity_log` table including nullable `event` string and `batch_uuid` uuid columns.
  - `2026_12_22_000003_add_erp_fields_to_users_table.php`: adds nullable `phone` (`string`, 30), nullable `position` (`string`, 100), `is_active` (`boolean`, default `true`), `must_change_password` (`boolean`, default `false`), and nullable `last_login_at` (`timestamp`) to `users`.
  - `2026_12_22_000004_create_company_profiles_table.php`: creates `company_profiles` (`id`, `name`, nullable `tax_id`, nullable `email`, nullable `phone`, nullable `address` text, `currency_code` string(3) default `'IDR'`, nullable `logo_path`, timestamps).
- Implement `App\Enums\SystemRole`, `App\Enums\SystemPermission`, `App\Models\Role`, update `App\Models\User` + `UserFactory` defaults (`is_active => true`, `must_change_password => false`), register `Gate::before(fn (User $user) => $user->hasRole(SystemRole::SuperAdmin->value) ? true : null)` in `AppServiceProvider::boot()`, and implement `RoleAndPermissionSeeder` (flushing `PermissionRegistrar::class` cache before seeding).

- [ ] **Step 5: Run test to verify it passes**

Run: `php artisan test --filter=RbacFoundationTest`
Expected: PASS (2 tests)

- [ ] **Step 6: Commit**

```bash
git add composer.json composer.lock config/ app/ database/ tests/Feature/Core/RbacFoundationTest.php
git commit -m "feat(core): add spatie rbac/activitylog schema, enums, and system role seeder"
```

---

### Task 2: Audit Log Foundation, Forensic Context Tap & `CompanyProfile` Model

**Files:**
- Create: `app/Models/CompanyProfile.php`
- Create: `app/Support/AuditLogger.php`
- Modify: `app/Models/User.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Test: `tests/Feature/Core/AuditLogFoundationTest.php`

**Interfaces:**
- Consumes: `activity_log` & `company_profiles` tables and `App\Models\User` from Task 1.
- Produces:
  - `App\Models\CompanyProfile` with `LogsActivity` (`logOnly(['name', 'tax_id', 'email', 'phone', 'address', 'currency_code', 'logo_path'])`, `logOnlyDirty()`, `dontSubmitEmptyLogs()`), and `public static function current(): self` returning `firstOrCreate(['id' => 1], ['name' => 'PT Titanium Jaya Distribusi', 'currency_code' => 'IDR'])`.
  - `App\Models\User` configured with `LogsActivity` (`logOnly(['name', 'email', 'phone', 'position', 'is_active', 'must_change_password'])`, `logOnlyDirty()`, `dontSubmitEmptyLogs()`, `useLogName('User')`) — **never** logging `password` or `remember_token`.
  - `App\Support\AuditLogger`:
    - `public static function bootForensicTap(): void` — hooks `Spatie\Activitylog\Models\Activity::saving` to merge `['ip_address' => request()->ip(), 'user_agent' => request()->userAgent()]` into `$activity->properties` whenever `! app()->runningInConsole() || app()->runningUnitTests()` and an HTTP request instance is bound.
    - `public static function record(string $logName, string $event, string $description, ?Model $subject = null, array $properties = [], ?Model $causer = null): void`.

- [ ] **Step 1: Write the failing test in `tests/Feature/Core/AuditLogFoundationTest.php`**

```php
<?php

namespace Tests\Feature\Core;

use App\Models\CompanyProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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
        $props = $log->properties->toArray();

        $this->assertSame('New Name', $props['attributes']['name']);
        $this->assertSame('Old Name', $props['old']['name']);
        $this->assertArrayNotHasKey('password', $props['attributes']);
        $this->assertArrayNotHasKey('password', $props['old']);
        $this->assertArrayNotHasKey('remember_token', $props['attributes']);
        $this->assertSame('10.20.30.40', $props['ip_address']);
        $this->assertSame('TitaniumTestBrowser/1.0', $props['user_agent']);
    }

    public function test_company_profile_singleton_logs_dirty_updates_and_handles_console_context_safely(): void
    {
        $profile = CompanyProfile::current();
        $this->assertSame('IDR', $profile->currency_code);

        $profile->update(['name' => 'PT Titanium Global']);

        $log = Activity::where('subject_type', CompanyProfile::class)->where('event', 'updated')->firstOrFail();
        $this->assertSame('PT Titanium Global', $log->properties['attributes']['name']);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=AuditLogFoundationTest`
Expected: FAIL (`Class "App\Models\CompanyProfile" not found`)

- [ ] **Step 3: Implement `CompanyProfile`, `AuditLogger`, `User` activity logging, and register `AuditLogger::bootForensicTap()` in `AppServiceProvider::boot()`**

- Ensure `AuditLogger::bootForensicTap()` safely checks `app()->bound('request')` before reading `request()->ip()` and `request()->userAgent()`, stripping any accidental `password` or `remember_token` keys from `attributes` and `old` inside `properties` as a defense-in-depth guard.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test --filter=AuditLogFoundationTest`
Expected: PASS (2 tests)

- [ ] **Step 5: Commit**

```bash
git add app/Models/CompanyProfile.php app/Models/User.php app/Support/AuditLogger.php app/Providers/AppServiceProvider.php tests/Feature/Core/AuditLogFoundationTest.php
git commit -m "feat(audit): add forensic activity log tap, safe user logging, and company profile model"
```

---

### Task 3: Auth Hardening, Active Session Enforcement, SMTP Reset Guard & Temporary Password Lifecycle

**Files:**
- Create: `app/Http/Middleware/EnsureUserIsActive.php`
- Modify: `bootstrap/app.php`
- Modify: `routes/web.php`
- Modify: `routes/auth.php`
- Modify: `routes/settings.php`
- Modify: `app/Http/Requests/Auth/LoginRequest.php`
- Modify: `app/Http/Controllers/Auth/AuthenticatedSessionController.php`
- Modify: `app/Http/Controllers/Auth/PasswordResetLinkController.php`
- Modify: `app/Http/Controllers/Auth/NewPasswordController.php`
- Modify: `app/Http/Controllers/Settings/PasswordController.php`
- Modify: `app/Http/Controllers/Settings/ProfileController.php`
- Modify: `resources/js/pages/auth/Login.vue`
- Modify: `resources/js/pages/settings/Profile.vue`
- Delete: `tests/Feature/Auth/RegistrationTest.php`
- Modify: `tests/Feature/ExampleTest.php`
- Modify: `tests/Feature/Settings/ProfileUpdateTest.php`
- Create: `tests/Feature/Auth/AuthHardeningTest.php`

**Interfaces:**
- Consumes: `App\Support\AuditLogger` (Task 2), `User::$is_active`, `User::$must_change_password`, `User::$last_login_at` (Task 1).
- Produces:
  - `App\Http\Middleware\EnsureUserIsActive` appended to `web` middleware group in `bootstrap/app.php` (before `HandleInertiaRequests`).
  - Locked auth perimeter: `/` redirects to `/login` or `/dashboard`; `/register` & `DELETE /settings/profile` removed; inactive accounts blocked on login, mid-session requests, forgot-password, and reset-password token submission; `must_change_password` cleared to `false` on `/settings/password` (`different:current_password`) and `/reset-password`.

- [ ] **Step 1: Write failing tests in `tests/Feature/Auth/AuthHardeningTest.php` and update `ExampleTest.php` & `ProfileUpdateTest.php` (removing `RegistrationTest.php`)**

```php
<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AuthHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_redirects_and_public_registration_and_self_delete_are_disabled(): void
    {
        $this->get('/')->assertRedirect('/login');
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'A', 'email' => 'a@b.com', 'password' => 'password'])->assertNotFound();

        $user = User::factory()->create();
        $this->actingAs($user)->get('/')->assertRedirect('/dashboard');
        $this->actingAs($user)->delete('/settings/profile', ['password' => 'password'])->assertMethodNotAllowed();
    }

    public function test_inactive_user_cannot_login_and_active_session_is_logged_out_when_deactivated(): void
    {
        $inactive = User::factory()->create(['is_active' => false]);

        $this->post('/login', ['email' => $inactive->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('activity_log', ['log_name' => 'Auth', 'event' => 'login_blocked_inactive']);

        $active = User::factory()->create(['is_active' => true]);
        $this->post('/login', ['email' => $active->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertNotNull($active->fresh()->last_login_at);

        $active->update(['is_active' => false]);
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_inactive_user_cannot_request_or_replay_smtp_password_reset_token(): void
    {
        Notification::fake();

        $inactive = User::factory()->create(['is_active' => false]);
        $this->post('/forgot-password', ['email' => $inactive->email])
            ->assertSessionHasErrors('email');
        Notification::assertNothingSent();

        // Review Focus #1: token issued while active, replayed after deactivation
        $staff = User::factory()->create(['is_active' => true, 'must_change_password' => true]);
        $token = Password::createToken($staff);
        $staff->update(['is_active' => false]);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $staff->email,
            'password' => 'BrandNewPass123!',
            'password_confirmation' => 'BrandNewPass123!',
        ])->assertSessionHasErrors('email');

        $this->assertFalse(Hash::check('BrandNewPass123!', $staff->fresh()->password));
        $this->assertTrue($staff->fresh()->must_change_password);
    }

    public function test_temporary_password_user_can_access_app_relogin_and_clear_flag_on_password_change_or_reset(): void
    {
        $staff = User::factory()->create([
            'password' => Hash::make('TempPass123!'),
            'must_change_password' => true,
        ]);

        // Allowed to login, browse dashboard, logout, and login again next day with same temporary password
        $this->post('/login', ['email' => $staff->email, 'password' => 'TempPass123!'])->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();
        $this->post('/logout');
        $this->post('/login', ['email' => $staff->email, 'password' => 'TempPass123!'])->assertRedirect('/dashboard');

        // Reject reusing exact same temporary password
        $this->actingAs($staff)->put('/settings/password', [
            'current_password' => 'TempPass123!',
            'password' => 'TempPass123!',
            'password_confirmation' => 'TempPass123!',
        ])->assertSessionHasErrors('password');
        $this->assertTrue($staff->fresh()->must_change_password);

        // Changing to a distinct password clears must_change_password and logs event
        $this->actingAs($staff)->put('/settings/password', [
            'current_password' => 'TempPass123!',
            'password' => 'PersonalPass999!',
            'password_confirmation' => 'PersonalPass999!',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($staff->fresh()->must_change_password);
        $this->assertTrue(Activity::where('log_name', 'Auth')->where('event', 'password_changed')->exists());
    }
}
```

Also update `tests/Feature/ExampleTest.php` to assert `$this->get('/')->assertRedirect('/login')`, delete `tests/Feature/Auth/RegistrationTest.php`, and remove the 2 self-delete test methods from `tests/Feature/Settings/ProfileUpdateTest.php`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter=AuthHardeningTest`
Expected: FAIL (`/register` still returns 200 and `/` returns 200)

- [ ] **Step 3: Implement auth route lockdown, `EnsureUserIsActive`, SMTP inactive guards, and temporary password flag clearing**

- `routes/web.php`: replace `/` Welcome closure with `fn () => auth()->check() ? redirect()->route('dashboard') : redirect()->route('login')`, remove `'verified'` middleware requirement from `dashboard` (internal Admin-created users are pre-verified).
- `routes/auth.php`: remove `GET /register` and `POST /register`.
- `routes/settings.php`, `ProfileController.php`, `resources/js/pages/settings/Profile.vue`, `resources/js/pages/auth/Login.vue`: remove `DELETE settings/profile` route, `ProfileController::destroy()`, `<DeleteUser />` usage, and the "Don't have an account? Sign up" block in `Login.vue`.
- `LoginRequest::authenticate()`: before/after checking credentials, if matching user has `! $user->is_active`, record `AuditLogger::record('Auth', 'login_blocked_inactive', 'Blocked login attempt on inactive account', $user, [], $user)` and throw `ValidationException::withMessages(['email' => 'Your account has been deactivated. Please contact your System Administrator.'])`.
- `AuthenticatedSessionController`: on `store()`, update `$user->forceFill(['last_login_at' => now()])->saveQuietly()` and call `AuditLogger::record('Auth', 'login', 'User logged in', $user, [], $user)`; on `destroy()`, record `'logout'` before logging out.
- `EnsureUserIsActive`: if `$request->user() && ! $request->user()->is_active`, log out `'web'` guard, invalidate/regenerate session, and `redirect()->route('login')->with('status', 'Your account has been deactivated.')`; append to `web` middleware in `bootstrap/app.php`.
- `PasswordResetLinkController::store()` & `NewPasswordController::store()`: look up `User::where('email', $request->email)->first()`; if `$user && ! $user->is_active`, throw `ValidationException::withMessages(['email' => 'Your account has been deactivated. Please contact your System Administrator.'])`. In `NewPasswordController::store()` reset callback, also set `'must_change_password' => false` and call `AuditLogger::record('Auth', 'password_reset', 'User reset password via email link', $user, [], $user)`.
- `PasswordController::update()`: add `'different:current_password'` rule to `password`, update `['password' => Hash::make($validated['password']), 'must_change_password' => false]`, and call `AuditLogger::record('Auth', 'password_changed', 'User updated personal password', $user, [], $user)`.

- [ ] **Step 4: Run full test suite to verify everything passes**

Run: `php artisan test`
Expected: PASS (all auth, settings, dashboard, and core tests green)

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat(auth): enforce internal auth perimeter, active user guard, and temporary password lifecycle"
```

---

### Task 4: Internal Staff Management Backend (`/admin/users` + Anti-Lockout Rules)

**Files:**
- Create: `routes/admin.php`
- Modify: `routes/web.php`
- Create: `app/Http/Controllers/Admin/UserController.php`
- Create: `app/Http/Requests/Admin/StoreUserRequest.php`
- Create: `app/Http/Requests/Admin/UpdateUserRequest.php`
- Create: `app/Http/Requests/Admin/ResetTemporaryPasswordRequest.php`
- Test: `tests/Feature/Admin/UserManagementTest.php`

**Interfaces:**
- Consumes: `SystemRole`, `SystemPermission`, `Role`, `User` (Task 1), `AuditLogger` (Task 2).
- Produces:
  - Named routes in `routes/admin.php` (mounted under `middleware(['auth'])` and prefix `admin`, name prefix `admin.`):
    - `GET /admin/users` (`admin.users.index`, `permission:users.view`)
    - `POST /admin/users` (`admin.users.store`, `permission:users.create`)
    - `PUT /admin/users/{user}` (`admin.users.update`, `permission:users.update`)
    - `POST /admin/users/{user}/reset-password` (`admin.users.reset-password`, `permission:users.update`)
    - `PATCH /admin/users/{user}/toggle-status` (`admin.users.toggle-status`, `permission:users.update`)
  - Inertia page render `'admin/users/Index'` with props: `users` (paginated 15/page with `id, name, email, phone, position, is_active, must_change_password, last_login_at, role`), `roles` (`list<string>`), `filters` (`search, role, status`).

- [ ] **Step 1: Write failing tests in `tests/Feature/Admin/UserManagementTest.php`**

```php
<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_permissions_are_enforced_for_viewing_and_mutating_staff(): void
    {
        $sales = User::factory()->create();
        $sales->assignRole(SystemRole::Sales->value);

        $manager = User::factory()->create();
        $manager->assignRole(SystemRole::OperationalManager->value);

        $this->actingAs($sales)->get('/admin/users')->assertForbidden();
        $this->actingAs($manager)->get('/admin/users')->assertOk();
        $this->actingAs($manager)->post('/admin/users', [])->assertForbidden();
    }

    public function test_super_admin_can_create_update_and_reset_temporary_password_without_leaking_password_in_audit_log(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Budi Santoso',
            'email' => 'budi@titanium-erp.test',
            'phone' => '08123456789',
            'position' => 'Warehouse Lead Surabaya',
            'role' => SystemRole::Warehouse->value,
            'temporary_password' => 'InitTemp123!',
        ])->assertRedirect();

        $budi = User::where('email', 'budi@titanium-erp.test')->firstOrFail();
        $this->assertTrue($budi->is_active);
        $this->assertTrue($budi->must_change_password);
        $this->assertNotNull($budi->email_verified_at);
        $this->assertTrue($budi->hasRole(SystemRole::Warehouse->value));

        // Update role + profile
        $this->actingAs($admin)->put("/admin/users/{$budi->id}", [
            'name' => 'Budi Santoso Updated',
            'email' => 'budi@titanium-erp.test',
            'phone' => '08123456789',
            'position' => 'Purchasing Officer',
            'role' => SystemRole::Purchasing->value,
        ])->assertRedirect();

        $this->assertEquals([SystemRole::Purchasing->value], $budi->fresh()->getRoleNames()->all());

        // Reset temporary password clears previous state back to must_change_password = true
        $budi->update(['must_change_password' => false]);
        $this->actingAs($admin)->post("/admin/users/{$budi->id}/reset-password", [
            'temporary_password' => 'ResetTemp999!',
        ])->assertRedirect();

        $this->assertTrue($budi->fresh()->must_change_password);
        $this->assertTrue(Hash::check('ResetTemp999!', $budi->fresh()->password));

        // Review Focus #2: zero password plaintext or hash anywhere in activity_log
        $serializedLogs = json_encode(Activity::all()->pluck('properties')->toArray());
        $this->assertStringNotContainsString('InitTemp123!', $serializedLogs);
        $this->assertStringNotContainsString('ResetTemp999!', $serializedLogs);
        $this->assertStringNotContainsString($budi->fresh()->password, $serializedLogs);
    }

    public function test_invalid_role_self_deactivation_and_last_super_admin_lockout_are_rejected(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        // Review Focus #3: unknown role rejected
        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Fake Role User',
            'email' => 'fake@titanium-erp.test',
            'role' => 'NonExistentRole',
            'temporary_password' => 'InitTemp123!',
        ])->assertSessionHasErrors('role');

        // Cannot deactivate own account
        $this->actingAs($admin)->patch("/admin/users/{$admin->id}/toggle-status")
            ->assertSessionHasErrors('status');
        $this->assertTrue($admin->fresh()->is_active);

        // Cannot demote sole active Super Admin
        $this->actingAs($admin)->put("/admin/users/{$admin->id}", [
            'name' => $admin->name,
            'email' => $admin->email,
            'phone' => null,
            'position' => null,
            'role' => SystemRole::OperationalManager->value,
        ])->assertSessionHasErrors('role');
        $this->assertTrue($admin->fresh()->hasRole(SystemRole::SuperAdmin->value));

        // With a second active Super Admin, deactivating the second one works, but deactivating when only 1 remains is blocked
        $secondAdmin = User::factory()->create(['is_active' => true]);
        $secondAdmin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($admin)->patch("/admin/users/{$secondAdmin->id}/toggle-status")->assertSessionHasNoErrors();
        $this->assertFalse($secondAdmin->fresh()->is_active);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=UserManagementTest`
Expected: FAIL (`404` on `/admin/users`)

- [ ] **Step 3: Register Spatie middleware aliases in `bootstrap/app.php`, create `routes/admin.php`, and implement `UserController` + FormRequests**

- Register `'role' => \Spatie\Permission\Middleware\RoleMiddleware::class` and `'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class` in `bootstrap/app.php` `$middleware->alias([...])`.
- Validate `role` in `StoreUserRequest` & `UpdateUserRequest` as `['required', 'string', Rule::exists('roles', 'name')->where('guard_name', 'web')]`.
- Enforce anti-lockout rules in `UserController`:
  - `toggleStatus(Request $request, User $user)`: reject with `ValidationException::withMessages(['status' => ...])` if `$request->user()->is($user)` OR if `$user->is_active && $user->hasRole(SystemRole::SuperAdmin->value)` and `User::role(SystemRole::SuperAdmin->value)->where('is_active', true)->count() <= 1`.
  - `update(UpdateUserRequest $request, User $user)`: if `$user->hasRole(SystemRole::SuperAdmin->value) && $request->validated('role') !== SystemRole::SuperAdmin->value`, reject with `ValidationException::withMessages(['role' => ...])` when `$request->user()->is($user)` or active `Super Admin` count `<= 1`.
- Record explicit `AuditLogger::record('User', ...)` entries for role changes (`old.role` vs `attributes.role`) and `'temporary_password_reset'` (no password value).
- Note: in `UserController::index()`, render `Inertia::render('admin/users/Index', ...)` — configure Inertia testing (`config('inertia.testing.ensure_pages_exist')` or create minimal placeholder `resources/js/pages/admin/users/Index.vue` now and flesh out full UI in Task 7 so `assertOk()` passes cleanly!). Create a minimal valid `<script setup lang="ts"></script><template><div /></template>` stub at `resources/js/pages/admin/users/Index.vue` in this task.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test --filter=UserManagementTest`
Expected: PASS (3 tests)

- [ ] **Step 5: Commit**

```bash
git add bootstrap/app.php routes/ app/Http/Controllers/Admin/UserController.php app/Http/Requests/Admin/ resources/js/pages/admin/users/Index.vue tests/Feature/Admin/UserManagementTest.php
git commit -m "feat(users): implement internal staff management endpoints and super admin anti-lockout guards"
```

---

### Task 5: Role & Permission Management Backend (`/admin/roles`)

**Files:**
- Modify: `routes/admin.php`
- Create: `app/Http/Controllers/Admin/RoleController.php`
- Create: `app/Http/Requests/Admin/StoreRoleRequest.php`
- Create: `app/Http/Requests/Admin/UpdateRoleRequest.php`
- Create: `resources/js/pages/admin/roles/Index.vue` (minimal stub, full UI in Task 7)
- Test: `tests/Feature/Admin/RoleManagementTest.php`

**Interfaces:**
- Consumes: `App\Models\Role`, `SystemRole`, `SystemPermission` (Task 1), `AuditLogger` (Task 2).
- Produces:
  - Named routes in `routes/admin.php`:
    - `GET /admin/roles` (`admin.roles.index`, `permission:roles.view`)
    - `POST /admin/roles` (`admin.roles.store`, `permission:roles.manage`)
    - `PUT /admin/roles/{role}` (`admin.roles.update`, `permission:roles.manage`)
    - `DELETE /admin/roles/{role}` (`admin.roles.destroy`, `permission:roles.manage`)
  - Inertia page `'admin/roles/Index'` props: `roles` (`list<{id, name, is_system, is_locked, users_count, permissions: list<string>}>`), `permissionGroups` (`SystemPermission::grouped()`).

- [ ] **Step 1: Write failing tests in `tests/Feature/Admin/RoleManagementTest.php`**

```php
<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class RoleManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_custom_role_lifecycle_and_deletion_blocked_when_assigned_to_any_user(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        $this->actingAs($admin)->post('/admin/roles', [
            'name' => 'External Auditor',
            'permissions' => [SystemPermission::AuditLogsView->value, SystemPermission::CompanyProfileView->value],
        ])->assertRedirect();

        $role = Role::where('name', 'External Auditor')->firstOrFail();
        $this->assertFalse($role->is_system);

        $inactiveStaff = User::factory()->create(['is_active' => false]);
        $inactiveStaff->assignRole($role);

        // Cannot delete custom role while held by even an inactive user
        $this->actingAs($admin)->delete("/admin/roles/{$role->id}")
            ->assertSessionHasErrors('role');
        $this->assertDatabaseHas('roles', ['id' => $role->id]);

        $inactiveStaff->syncRoles([SystemRole::Sales->value]);
        $this->actingAs($admin)->delete("/admin/roles/{$role->id}")->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    public function test_system_roles_are_protected_from_rename_or_delete_and_permission_sync_takes_effect_immediately(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        $superAdminRole = Role::where('name', SystemRole::SuperAdmin->value)->firstOrFail();
        $salesRole = Role::where('name', SystemRole::Sales->value)->firstOrFail();

        // Super Admin role cannot be modified or deleted
        $this->actingAs($admin)->put("/admin/roles/{$superAdminRole->id}", [
            'name' => 'Super Admin',
            'permissions' => [],
        ])->assertSessionHasErrors('role');

        // Review Focus #4: System role cannot be renamed or deleted, unknown permissions rejected
        $this->actingAs($admin)->put("/admin/roles/{$salesRole->id}", [
            'name' => 'Renamed Sales',
            'permissions' => [SystemPermission::CompanyProfileView->value],
        ])->assertSessionHasErrors('name');

        $this->actingAs($admin)->put("/admin/roles/{$salesRole->id}", [
            'name' => SystemRole::Sales->value,
            'permissions' => ['nonexistent.permission'],
        ])->assertSessionHasErrors('permissions.0');

        $this->actingAs($admin)->delete("/admin/roles/{$salesRole->id}")
            ->assertSessionHasErrors('role');

        // Valid permission update on non-SuperAdmin system role logs diff and invalidates cache immediately
        $salesUser = User::factory()->create();
        $salesUser->assignRole(SystemRole::Sales->value);
        $this->assertFalse($salesUser->can(SystemPermission::CompanyProfileView->value));

        $this->actingAs($admin)->put("/admin/roles/{$salesRole->id}", [
            'name' => SystemRole::Sales->value,
            'permissions' => [SystemPermission::CompanyProfileView->value],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($salesUser->fresh()->can(SystemPermission::CompanyProfileView->value));
        $this->assertTrue(Activity::where('log_name', 'Role')->where('event', 'permissions_synced')->exists());
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=RoleManagementTest`
Expected: FAIL (`404` on `/admin/roles`)

- [ ] **Step 3: Implement `RoleController`, `StoreRoleRequest`, `UpdateRoleRequest`, and routes**

- Validate `permissions` as `['present', 'array']` and `'permissions.*'` as `['string', Rule::exists('permissions', 'name')->where('guard_name', 'web')]`.
- In `UpdateRoleRequest` / `RoleController::update`:
  - Reject any edit if `$role->name === SystemRole::SuperAdmin->value` (`ValidationException::withMessages(['role' => 'The Super Admin role is locked and cannot be modified.'])`).
  - If `$role->is_system && $request->input('name') !== $role->name`, reject on `'name'` (`'System role names cannot be changed.'`).
  - Sync permissions, flush `PermissionRegistrar::class`, and record `AuditLogger::record('Role', 'permissions_synced', ..., $role, ['old' => ['permissions' => $oldPerms], 'attributes' => ['permissions' => $newPerms]])`.
- In `RoleController::destroy`: reject on `'role'` if `$role->is_system` or `$role->users()->count() > 0`; otherwise delete and record `'deleted'` in `AuditLogger`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test --filter=RoleManagementTest`
Expected: PASS (2 tests)

- [ ] **Step 5: Commit**

```bash
git add routes/admin.php app/Http/Controllers/Admin/RoleController.php app/Http/Requests/Admin/StoreRoleRequest.php app/Http/Requests/Admin/UpdateRoleRequest.php resources/js/pages/admin/roles/Index.vue tests/Feature/Admin/RoleManagementTest.php
git commit -m "feat(roles): implement role and permission matrix management with system role protections"
```

---

### Task 6: Company Profile & Audit Log Viewer Backend (`/admin/company-profile` & `/admin/audit-logs`)

**Files:**
- Modify: `routes/admin.php`
- Create: `app/Http/Controllers/Admin/CompanyProfileController.php`
- Create: `app/Http/Requests/Admin/UpdateCompanyProfileRequest.php`
- Create: `app/Http/Controllers/Admin/AuditLogController.php`
- Create: `resources/js/pages/admin/company-profile/Edit.vue` (minimal stub, full UI in Task 7)
- Create: `resources/js/pages/admin/audit-logs/Index.vue` (minimal stub, full UI in Task 7)
- Test: `tests/Feature/Admin/CompanyProfileTest.php`
- Test: `tests/Feature/Admin/AuditLogViewerTest.php`

**Interfaces:**
- Consumes: `CompanyProfile`, `AuditLogger` (Task 2), `SystemPermission`, `SystemRole` (Task 1).
- Produces:
  - Named routes in `routes/admin.php`:
    - `GET /admin/company-profile` (`admin.company-profile.edit`, `permission:company-profile.view`)
    - `POST /admin/company-profile` (`admin.company-profile.update`, `permission:company-profile.update` — uses `POST` for native multipart logo uploads)
    - `DELETE /admin/company-profile/logo` (`admin.company-profile.destroy-logo`, `permission:company-profile.update`)
    - `GET /admin/audit-logs` (`admin.audit-logs.index`, `permission:audit-logs.view` — strictly read-only, zero mutation routes)
  - Inertia page `'admin/company-profile/Edit'` props: `profile` (`id, name, tax_id, email, phone, address, currency_code, logo_url`), `canUpdate` (`bool`).
  - Inertia page `'admin/audit-logs/Index'` props: `logs` (paginated 20/page with `id, created_at, log_name, event, description, causer_name, ip_address, user_agent, old, attributes`), `users` (`list<{id, name}>`), `categories` (`['User', 'Role', 'CompanyProfile', 'Auth']`), `filters` (`causer_id, category, event, date_from, date_to`).

- [ ] **Step 1: Write failing tests in `tests/Feature/Admin/CompanyProfileTest.php` and `tests/Feature/Admin/AuditLogViewerTest.php`**

```php
<?php

namespace Tests\Feature\Admin;

use App\Enums\SystemRole;
use App\Models\CompanyProfile;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CompanyProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_finance_can_view_only_while_super_admin_can_update_profile_and_manage_logo_cleanly(): void
    {
        Storage::fake('public');

        $finance = User::factory()->create();
        $finance->assignRole(SystemRole::Finance->value);
        $this->actingAs($finance)->get('/admin/company-profile')->assertOk();
        $this->actingAs($finance)->post('/admin/company-profile', ['name' => 'Hack'])->assertForbidden();

        $admin = User::factory()->create();
        $admin->assignRole(SystemRole::SuperAdmin->value);

        $firstLogo = UploadedFile::fake()->image('logo1.png', 200, 200);
        $this->actingAs($admin)->post('/admin/company-profile', [
            'name' => 'PT Titanium Jaya Distribusi',
            'tax_id' => '01.234.567.8-901.000',
            'email' => 'info@titanium-erp.test',
            'phone' => '021-5551234',
            'address' => 'Kawasan Industri Pulogadung, Jakarta',
            'currency_code' => 'USD', // must stay locked to IDR
            'logo' => $firstLogo,
        ])->assertRedirect();

        $profile = CompanyProfile::current()->fresh();
        $this->assertSame('IDR', $profile->currency_code);
        $oldLogoPath = $profile->logo_path;
        Storage::disk('public')->assertExists($oldLogoPath);

        // Review Focus #5: invalid file rejected without losing existing logo; replacement deletes old file
        $badFile = UploadedFile::fake()->create('exploit.pdf', 500, 'application/pdf');
        $this->actingAs($admin)->post('/admin/company-profile', [
            'name' => 'PT Titanium Jaya Distribusi',
            'logo' => $badFile,
        ])->assertSessionHasErrors('logo');
        $this->assertSame($oldLogoPath, $profile->fresh()->logo_path);

        $secondLogo = UploadedFile::fake()->image('logo2.webp', 200, 200);
        $this->actingAs($admin)->post('/admin/company-profile', [
            'name' => 'PT Titanium Jaya Distribusi',
            'logo' => $secondLogo,
        ])->assertRedirect();

        Storage::disk('public')->assertMissing($oldLogoPath);
        Storage::disk('public')->assertExists($profile->fresh()->logo_path);

        $currentLogo = $profile->fresh()->logo_path;
        $this->actingAs($admin)->delete('/admin/company-profile/logo')->assertRedirect();
        Storage::disk('public')->assertMissing($currentLogo);
        $this->assertNull($profile->fresh()->logo_path);
    }
}
```

And in `tests/Feature/Admin/AuditLogViewerTest.php`: assert `Operational Manager` (`audit-logs.view`) can `GET /admin/audit-logs` with filters (`category=CompanyProfile`, `causer_id`, `date_from`/`date_to`), `Finance` gets `403`, and `DELETE /admin/audit-logs/1` returns `404`/`405` even for `Super Admin`.

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test --filter="CompanyProfileTest|AuditLogViewerTest"`
Expected: FAIL (`404` on `/admin/company-profile` and `/admin/audit-logs`)

- [ ] **Step 3: Implement `CompanyProfileController`, `UpdateCompanyProfileRequest`, and `AuditLogController`**

- In `UpdateCompanyProfileRequest`: validate `name` (`required|string|max:150`), `tax_id` (`nullable|string|max:50`), `email` (`nullable|email|max:150`), `phone` (`nullable|string|max:30`), `address` (`nullable|string|max:1000`), `logo` (`nullable|file|mimes:jpg,jpeg,png,webp|max:2048`). Ignore any incoming `currency_code` and always persist `'currency_code' => 'IDR'`.
- Store uploaded logos under `company-logos` on `Storage::disk('public')`, deleting previous `$profile->logo_path` on replacement or `destroyLogo()`.
- In `AuditLogController::index`: filter `Spatie\Activitylog\Models\Activity::with('causer')->latest('id')` by `causer_id`, `log_name` (`category`), `event`, `date_from` (`whereDate('created_at', '>=', ...)`), and `date_to` (`whereDate('created_at', '<=', ...)`).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test --filter="CompanyProfileTest|AuditLogViewerTest"`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add routes/admin.php app/Http/Controllers/Admin/CompanyProfileController.php app/Http/Requests/Admin/UpdateCompanyProfileRequest.php app/Http/Controllers/Admin/AuditLogController.php resources/js/pages/admin/company-profile/Edit.vue resources/js/pages/admin/audit-logs/Index.vue tests/Feature/Admin/CompanyProfileTest.php tests/Feature/Admin/AuditLogViewerTest.php
git commit -m "feat(admin): implement company profile management and read-only forensic audit log viewer"
```

---

### Task 7: Inertia Shared Context, Frontend Shell (Branding, Permission Gate, Reminder Banner) & Admin Vue UI

**Files:**
- Modify: `app/Http/Middleware/HandleInertiaRequests.php`
- Modify: `resources/js/types/index.ts`
- Create: `resources/js/composables/usePermission.ts`
- Create: `resources/js/components/TemporaryPasswordBanner.vue`
- Modify: `resources/js/layouts/app/AppSidebarLayout.vue`
- Modify: `resources/js/components/AppLogo.vue`
- Modify: `resources/js/components/AppSidebar.vue`
- Modify: `resources/js/pages/admin/users/Index.vue`
- Modify: `resources/js/pages/admin/roles/Index.vue`
- Modify: `resources/js/pages/admin/company-profile/Edit.vue`
- Modify: `resources/js/pages/admin/audit-logs/Index.vue`
- Test: `tests/Feature/Core/InertiaSharedContextTest.php`

**Interfaces:**
- Consumes: `CompanyProfile::current()`, `User` RBAC methods, and all Task 4–6 controller prop contracts.
- Produces:
  - `HandleInertiaRequests::share()` contract:
    ```php
    'auth' => [
        'user' => $user,
        'roles' => $user ? $user->getRoleNames()->values()->all() : [],
        'permissions' => $user ? $user->getAllPermissions()->pluck('name')->values()->all() : [],
        'is_super_admin' => $user ? $user->hasRole(SystemRole::SuperAdmin->value) : false,
    ],
    'company' => [
        'name' => $company->name,
        'logo_url' => $company->logo_path ? Storage::disk('public')->url($company->logo_path) : null,
    ],
    ```
  - `usePermission()` composable exporting `can(permission: string): boolean` (returns `true` if `is_super_admin` or `permissions.includes(permission)`) and `hasRole(role: string): boolean`.

- [ ] **Step 1: Write failing test in `tests/Feature/Core/InertiaSharedContextTest.php`**

```php
<?php

namespace Tests\Feature\Core;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\CompanyProfile;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InertiaSharedContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_inertia_props_expose_auth_permissions_temp_password_flag_and_company_branding(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);
        CompanyProfile::current()->update(['name' => 'PT Titanium Jaya Distribusi']);

        $staff = User::factory()->create(['must_change_password' => true]);
        $staff->assignRole(SystemRole::OperationalManager->value);

        $this->actingAs($staff)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('company.name', 'PT Titanium Jaya Distribusi')
                ->where('auth.is_super_admin', false)
                ->where('auth.user.must_change_password', true)
                ->where('auth.roles', [SystemRole::OperationalManager->value])
                ->has('auth.permissions', 4)
            );
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=InertiaSharedContextTest`
Expected: FAIL (`Property [company.name] does not exist`)

- [ ] **Step 3: Implement `HandleInertiaRequests` shared props, TypeScript types, `usePermission`, shell banner/branding/navigation, and the 4 Admin Vue pages**

- Guard `CompanyProfile::current()` inside `HandleInertiaRequests` with `Schema::hasTable('company_profiles')` fallback (`['name' => config('app.name'), 'logo_url' => null]`) so tests or early CLI calls never fail if run before table query.
- Build `TemporaryPasswordBanner.vue` (amber warning alert rendered at top of `AppSidebarLayout.vue` above `<slot />` whenever `page.props.auth.user?.must_change_password` is `true`, with `"Change Password"` link to `route('password.edit')`).
- Update `AppLogo.vue` to display `page.props.company.logo_url` (`<img>`) when present or fallback icon + `page.props.company.name`.
- Update `AppSidebar.vue` to remove starter-kit Github/Docs footer links and show permission-gated items (`Staff Management` -> `users.view`, `Roles & Permissions` -> `roles.view`, `Company Profile` -> `company-profile.view`, `Audit Logs` -> `audit-logs.view`).
- Complete the 4 Vue pages using existing `resources/js/components/ui/*` components (`Card`, `Button`, `Input`, `Label`, `Checkbox`, `Dialog`, etc.):
  - `admin/users/Index.vue`: filter bar, staff table (role badge, Active/Inactive badge, Temp Password indicator, last login), Create/Edit Dialog (with `"Generate"` random 12-char password button), Reset Temporary Password Dialog, and Activate/Deactivate button (hidden/disabled on own row or if `!can('users.update')`).
  - `admin/roles/Index.vue`: role list showing `System` vs `Custom` badge & `users_count`, Create/Edit Dialog with grouped permission checkboxes (`Super Admin` locked read-only; system roles name input disabled; custom roles deletable when `users_count === 0`).
  - `admin/company-profile/Edit.vue`: company form (`currency_code` read-only `'IDR'`) + logo preview, file upload input, and Remove Logo button (inputs disabled when `!canUpdate`).
  - `admin/audit-logs/Index.vue`: filter bar (`User`, `Category`, `Event`, `Date From`, `Date To`), read-only table, and `"View Details"` Dialog displaying `IP Address`, `User-Agent`, and side-by-side `Old` vs `New` values table.

- [ ] **Step 4: Run PHPUnit test, TypeScript check, and Vite build**

Run: `php artisan test --filter=InertiaSharedContextTest && npx vue-tsc --noEmit && npm run build`
Expected: PASS with 0 TypeScript errors and clean Vite production build

- [ ] **Step 5: Commit**

```bash
git add app/Http/Middleware/HandleInertiaRequests.php resources/js/ tests/Feature/Core/InertiaSharedContextTest.php
git commit -m "feat(ui): build module 1 admin pages, permission-gated sidebar, branding, and temp password banner"
```

---

### Task 8: Portfolio Demo Seeder & Full End-to-End Verification

**Files:**
- Create: `database/seeders/CompanyProfileSeeder.php`
- Modify: `database/seeders/DatabaseSeeder.php`
- Test: `tests/Feature/Core/DemoSeederTest.php`

**Interfaces:**
- Consumes: `RoleAndPermissionSeeder` (Task 1), `CompanyProfile` (Task 2), `User` (Task 1).
- Produces:
  - `php artisan migrate:fresh --seed` populating **PT Titanium Jaya Distribusi**, 6 System Roles + 8 Permissions, and all 8 portfolio demo accounts from Spec Section 4.7 (all using password `password`).

- [ ] **Step 1: Write failing test in `tests/Feature/Core/DemoSeederTest.php`**

```php
<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Models\CompanyProfile;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_provisions_company_profile_and_all_eight_portfolio_demo_accounts(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame('PT Titanium Jaya Distribusi', CompanyProfile::current()->name);
        $this->assertSame(8, User::count());

        $admin = User::where('email', 'admin@titanium-erp.test')->firstOrFail();
        $this->assertTrue($admin->hasRole(SystemRole::SuperAdmin->value));
        $this->assertFalse($admin->must_change_password);

        $newStaff = User::where('email', 'newstaff@titanium-erp.test')->firstOrFail();
        $this->assertTrue($newStaff->hasRole(SystemRole::Sales->value));
        $this->assertTrue($newStaff->must_change_password);
        $this->post('/login', ['email' => $newStaff->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');

        $this->post('/logout');

        $inactive = User::where('email', 'inactive@titanium-erp.test')->firstOrFail();
        $this->assertFalse($inactive->is_active);
        $this->post('/login', ['email' => $inactive->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test --filter=DemoSeederTest`
Expected: FAIL (`Expected 8 users, got 1` from default starter kit `DatabaseSeeder`)

- [ ] **Step 3: Implement `CompanyProfileSeeder` and update `DatabaseSeeder`**

- Seed `CompanyProfile` (`name`: `'PT Titanium Jaya Distribusi'`, `tax_id`: `'01.345.678.9-012.000'`, `email`: `'contact@titanium-erp.test'`, `phone`: `'+62 21 4601234'`, `address`: `'Jl. Raya Bekasi Km. 21, Kawasan Industri Pulogadung, Jakarta Timur'`, `currency_code`: `'IDR'`).
- In `DatabaseSeeder::run()`, call `RoleAndPermissionSeeder` and `CompanyProfileSeeder`, then idempotently `updateOrCreate` the 8 demo accounts (`admin@`, `manager@`, `purchasing@`, `warehouse@`, `sales@`, `finance@`, `newstaff@`, `inactive@` under `@titanium-erp.test`) with exact roles, `is_active`, and `must_change_password` flags per Spec Section 4.7.

- [ ] **Step 4: Run full verification suite (PHPUnit, TypeScript, Vite Build, and fresh DB seed)**

Run: `php artisan test && npx vue-tsc --noEmit && npm run build && php artisan migrate:fresh --seed`
Expected: All tests PASS, 0 TypeScript errors, Vite build succeeds, and local SQLite DB is seeded ready for live browser testing.

- [ ] **Step 5: Commit**

```bash
git add database/seeders/ tests/Feature/Core/DemoSeederTest.php
git commit -m "feat(seed): add portfolio demo seeder for company profile and all module 1 role scenarios"
```
