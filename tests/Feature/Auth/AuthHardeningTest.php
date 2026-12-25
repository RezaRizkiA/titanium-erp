<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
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
        $this->post('/register', [
            'name' => 'A',
            'email' => 'a@b.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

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
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'Auth',
            'event' => 'login_blocked_inactive',
        ]);

        $active = User::factory()->create(['is_active' => true]);
        $this->post('/login', ['email' => $active->email, 'password' => 'password'])
            ->assertRedirect('/dashboard');
        $this->assertNotNull($active->fresh()->last_login_at);
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'Auth',
            'event' => 'login',
        ]);

        $active->update(['is_active' => false]);
        Auth::forgetGuards();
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

        // Allowed to login, access dashboard, logout, and relogin with same temp password
        $this->post('/login', ['email' => $staff->email, 'password' => 'TempPass123!'])
            ->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk();
        $this->post('/logout');
        $this->assertTrue(Activity::where('log_name', 'Auth')->where('event', 'logout')->exists());

        $this->post('/login', ['email' => $staff->email, 'password' => 'TempPass123!'])
            ->assertRedirect('/dashboard');

        // Reject reusing current temporary password
        $this->actingAs($staff)->put('/settings/password', [
            'current_password' => 'TempPass123!',
            'password' => 'TempPass123!',
            'password_confirmation' => 'TempPass123!',
        ])->assertSessionHasErrors('password');
        $this->assertTrue($staff->fresh()->must_change_password);

        // Valid password change clears flag and logs Auth/password_changed
        $this->actingAs($staff)->put('/settings/password', [
            'current_password' => 'TempPass123!',
            'password' => 'PersonalPass999!',
            'password_confirmation' => 'PersonalPass999!',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($staff->fresh()->must_change_password);
        $this->assertTrue(Activity::where('log_name', 'Auth')->where('event', 'password_changed')->exists());

        // Valid SMTP password reset also clears must_change_password and logs Auth/password_reset
        $resetUser = User::factory()->create([
            'is_active' => true,
            'must_change_password' => true,
        ]);
        $token = Password::createToken($resetUser);

        $this->post('/logout');
        $this->post('/reset-password', [
            'token' => $token,
            'email' => $resetUser->email,
            'password' => 'ResetPass999!',
            'password_confirmation' => 'ResetPass999!',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($resetUser->fresh()->must_change_password);
        $this->assertTrue(Activity::where('log_name', 'Auth')->where('event', 'password_reset')->exists());
    }

    public function test_auth_and_password_reset_lookup_emails_case_insensitively(): void
    {
        Notification::fake();

        $active = User::factory()->create([
            'email' => 'alice.auth@titanium-erp.test',
            'is_active' => true,
        ]);

        $this->post('/login', [
            'email' => '  ALICE.AUTH@TITANIUM-ERP.TEST  ',
            'password' => 'password',
        ])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($active);
        $this->post('/logout');

        $inactive = User::factory()->create([
            'email' => 'inactive.case@titanium-erp.test',
            'is_active' => false,
        ]);

        Activity::query()->delete();

        $this->post('/login', [
            'email' => 'INACTIVE.CASE@TITANIUM-ERP.TEST',
            'password' => 'password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'Auth',
            'event' => 'login_blocked_inactive',
            'subject_id' => $inactive->id,
        ]);

        $this->post('/forgot-password', [
            'email' => 'INACTIVE.CASE@TITANIUM-ERP.TEST',
        ])->assertSessionHasErrors('email');
        Notification::assertNothingSent();

        $resetUser = User::factory()->create([
            'email' => 'reset.case@titanium-erp.test',
            'is_active' => true,
            'must_change_password' => true,
        ]);

        $this->post('/forgot-password', [
            'email' => 'RESET.CASE@TITANIUM-ERP.TEST',
        ])->assertSessionHasNoErrors();
        Notification::assertSentTo($resetUser, ResetPassword::class);

        $token = Password::createToken($resetUser);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'RESET.CASE@TITANIUM-ERP.TEST',
            'password' => 'CaseResetPass123!',
            'password_confirmation' => 'CaseResetPass123!',
        ])->assertSessionHasNoErrors();

        $resetUser->refresh();
        $this->assertTrue(Hash::check('CaseResetPass123!', $resetUser->password));
        $this->assertFalse($resetUser->must_change_password);

        $replayUser = User::factory()->create([
            'email' => 'replay.case@titanium-erp.test',
            'is_active' => true,
            'must_change_password' => true,
        ]);
        $replayToken = Password::createToken($replayUser);
        $replayUser->update(['is_active' => false]);

        $this->post('/reset-password', [
            'token' => $replayToken,
            'email' => 'REPLAY.CASE@TITANIUM-ERP.TEST',
            'password' => 'ReplayBlocked123!',
            'password_confirmation' => 'ReplayBlocked123!',
        ])->assertSessionHasErrors('email');

        $replayUser->refresh();
        $this->assertFalse(Hash::check('ReplayBlocked123!', $replayUser->password));
        $this->assertTrue($replayUser->must_change_password);
    }

    public function test_blocked_inactive_login_does_not_attribute_causer_to_target_account(): void
    {
        $inactive = User::factory()->create(['is_active' => false]);

        Activity::query()->delete();

        $this->post('/login', [
            'email' => $inactive->email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');
        $this->assertGuest();

        $log = Activity::query()
            ->where('log_name', 'Auth')
            ->where('event', 'login_blocked_inactive')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(User::class, $log->subject_type);
        $this->assertSame($inactive->id, $log->subject_id);
        $this->assertNull($log->causer_id);
        $this->assertNull($log->causer_type);
        $this->assertNotEmpty($log->properties['ip_address'] ?? null);
    }
}
