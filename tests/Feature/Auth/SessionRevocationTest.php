<?php

namespace Tests\Feature\Auth;

use App\Enums\SystemRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tests\TestCase;

class SessionRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database']);
    }

    public function test_admin_reset_password_rotates_remember_token_and_deletes_only_target_user_sessions(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $oldToken = Str::random(60);
        $target = User::factory()->create([
            'is_active' => true,
            'remember_token' => $oldToken,
        ]);
        $otherUser = User::factory()->create(['is_active' => true]);

        $this->insertSessionRow('target-session-1', $target->id);
        $this->insertSessionRow('target-session-2', $target->id);
        $this->insertSessionRow('other-user-session', $otherUser->id);

        $response = $this->actingAs($superAdmin)->post(route('admin.users.reset-password', $target), [
            'password' => 'ResetTemp123!',
        ]);

        $response->assertRedirect(route('admin.users.index'));
        $response->assertSessionHasNoErrors();

        $target->refresh();
        $this->assertTrue(Hash::check('ResetTemp123!', $target->password));
        $this->assertTrue($target->must_change_password);
        $this->assertNotEmpty($target->remember_token);
        $this->assertNotSame($oldToken, $target->remember_token);

        $this->assertDatabaseMissing('sessions', ['id' => 'target-session-1']);
        $this->assertDatabaseMissing('sessions', ['id' => 'target-session-2']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-user-session', 'user_id' => $otherUser->id]);
    }

    public function test_self_password_change_evicts_other_sessions_rotates_remember_token_and_keeps_current_session_authenticated(): void
    {
        $sessionCookieName = (string) config('session.cookie');
        $oldToken = Str::random(60);
        $user = User::factory()->create([
            'password' => Hash::make('OldPass123!'),
            'must_change_password' => true,
            'remember_token' => $oldToken,
        ]);
        $otherUser = User::factory()->create(['is_active' => true]);

        $loginResponse = $this->post('/login', [
            'email' => $user->email,
            'password' => 'OldPass123!',
        ]);
        $loginResponse->assertRedirect('/dashboard');

        $loginCookie = $loginResponse->getCookie($sessionCookieName, decrypt: false);
        $currentSessionId = $loginResponse->getCookie($sessionCookieName)?->getValue();
        $this->assertNotNull($loginCookie);
        $this->assertNotEmpty($currentSessionId);
        $this->assertDatabaseHas('sessions', ['id' => $currentSessionId, 'user_id' => $user->id]);

        $this->insertSessionRow('other-device-session', $user->id);
        $this->insertSessionRow('other-user-session', $otherUser->id);

        Auth::forgetGuards();
        app('session')->forgetDrivers();

        $updateResponse = $this
            ->withUnencryptedCookie($loginCookie->getName(), $loginCookie->getValue())
            ->withHeader('Referer', url('/settings/password'))
            ->put('/settings/password', [
                'current_password' => 'OldPass123!',
                'password' => 'NewSecurePass123!',
                'password_confirmation' => 'NewSecurePass123!',
            ]);

        $updateResponse->assertRedirect('/settings/password');
        $updateResponse->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertTrue(Hash::check('NewSecurePass123!', $user->password));
        $this->assertFalse($user->must_change_password);
        $this->assertNotEmpty($user->remember_token);
        $this->assertNotSame($oldToken, $user->remember_token);

        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-user-session', 'user_id' => $otherUser->id]);
        $this->assertDatabaseMissing('sessions', ['id' => $currentSessionId]);

        $updatedCookie = $updateResponse->getCookie($sessionCookieName, decrypt: false);
        $newSessionId = $updateResponse->getCookie($sessionCookieName)?->getValue();
        $this->assertNotNull($updatedCookie);
        $this->assertNotEmpty($newSessionId);
        $this->assertNotSame($currentSessionId, $newSessionId);
        $this->assertDatabaseHas('sessions', ['id' => $newSessionId, 'user_id' => $user->id]);

        Auth::forgetGuards();
        app('session')->forgetDrivers();

        $this->withUnencryptedCookie($updatedCookie->getName(), $updatedCookie->getValue())
            ->get('/dashboard')
            ->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_smtp_password_reset_deletes_all_sessions_and_rotates_remember_token(): void
    {
        $oldToken = Str::random(60);
        $user = User::factory()->create([
            'is_active' => true,
            'must_change_password' => true,
            'remember_token' => $oldToken,
        ]);
        $otherUser = User::factory()->create(['is_active' => true]);

        $token = Password::createToken($user);

        $this->insertSessionRow('reset-user-session-1', $user->id);
        $this->insertSessionRow('reset-user-session-2', $user->id);
        $this->insertSessionRow('other-user-session', $otherUser->id);

        $response = $this->post('/reset-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'ResetSecurePass123!',
            'password_confirmation' => 'ResetSecurePass123!',
        ]);

        $response->assertRedirect(route('login'));
        $response->assertSessionHasNoErrors();

        $user->refresh();
        $this->assertTrue(Hash::check('ResetSecurePass123!', $user->password));
        $this->assertFalse($user->must_change_password);
        $this->assertNotEmpty($user->remember_token);
        $this->assertNotSame($oldToken, $user->remember_token);

        $this->assertDatabaseMissing('sessions', ['id' => 'reset-user-session-1']);
        $this->assertDatabaseMissing('sessions', ['id' => 'reset-user-session-2']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-user-session', 'user_id' => $otherUser->id]);
    }

    public function test_authenticate_session_middleware_is_registered_on_web_stack_before_ensure_user_is_active(): void
    {
        /** @var Kernel $kernel */
        $kernel = app(Kernel::class);
        $webMiddleware = $kernel->getMiddlewareGroups()['web'] ?? [];

        $authSessionIndex = array_search(AuthenticateSession::class, $webMiddleware, true);
        $ensureActiveIndex = array_search(EnsureUserIsActive::class, $webMiddleware, true);

        $this->assertNotFalse($authSessionIndex, 'AuthenticateSession middleware must be registered on the web stack.');
        $this->assertNotFalse($ensureActiveIndex, 'EnsureUserIsActive middleware must be registered on the web stack.');
        $this->assertLessThan($ensureActiveIndex, $authSessionIndex, 'AuthenticateSession must run before EnsureUserIsActive.');
    }

    private function insertSessionRow(string $id, int $userId): void
    {
        DB::table(config('session.table', 'sessions'))->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->getTimestamp(),
        ]);
    }
}
