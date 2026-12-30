<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Models\CompanyProfile;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHeadersAndRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_local_login_returns_security_headers_and_matching_csp_nonce(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertHeader('X-Frame-Options', 'DENY');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');

        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertIsString($csp);
        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
        $this->assertStringContainsString('https://fonts.bunny.net', $csp);
        $this->assertStringContainsString("base-uri 'self'", $csp);
        $this->assertStringContainsString("form-action 'self'", $csp);

        $this->assertSame(1, preg_match("/script-src 'self' 'nonce-([^']+)'/", $csp, $matches));
        $nonce = $matches[1];
        $this->assertNotSame('', $nonce);

        $content = $response->getContent();
        $this->assertIsString($content);
        $this->assertSame(
            1,
            preg_match('/<script\b[^>]*\bnonce="'.preg_quote($nonce, '/').'"[^>]*>.*?Ziggy/s', $content),
            'Expected @routes script tag to include the CSP nonce matching the Content-Security-Policy header.',
        );
    }

    public function test_local_environment_omits_csp_while_keeping_non_csp_security_headers(): void
    {
        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'local';

            $response = $this->get('/login');

            $response->assertOk();
            $response->assertHeader('X-Frame-Options', 'DENY');
            $response->assertHeader('X-Content-Type-Options', 'nosniff');
            $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
            $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
            $response->assertHeaderMissing('Content-Security-Policy');

            $content = $response->getContent();
            $this->assertIsString($content);
            $this->assertSame(0, preg_match('/<script\b[^>]*\bnonce="[^"]*"[^>]*>.*?Ziggy/s', $content));
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_auth_sensitive_routes_return_429_on_sixth_request_per_minute(): void
    {
        Notification::fake();

        $forgotUser = User::factory()->create(['email' => 'forgot-limit@titanium-erp.test', 'is_active' => true]);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNotSame(429, $this->post('/forgot-password', ['email' => $forgotUser->email])->getStatusCode());
        }
        $this->post('/forgot-password', ['email' => $forgotUser->email])->assertStatus(429);

        $resetUser = User::factory()->create(['email' => 'reset-limit@titanium-erp.test', 'is_active' => true]);
        $token = Password::createToken($resetUser);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNotSame(429, $this->post('/reset-password', [
                'token' => $i === 1 ? 'invalid-token' : $token,
                'email' => $resetUser->email,
                'password' => 'WrongPass123!',
                'password_confirmation' => 'Mismatch123!',
            ])->getStatusCode());
        }
        $this->post('/reset-password', [
            'token' => $token,
            'email' => $resetUser->email,
            'password' => 'WrongPass123!',
            'password_confirmation' => 'Mismatch123!',
        ])->assertStatus(429);

        $confirmUser = User::factory()->create(['is_active' => true]);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNotSame(429, $this->actingAs($confirmUser)->post("/confirm-password?email=bypass{$i}@titanium-erp.test", [
                'email' => "body-bypass{$i}@titanium-erp.test",
                'password' => 'wrong-password',
            ])->getStatusCode());
        }
        $this->actingAs($confirmUser)->post('/confirm-password?email=bypass6@titanium-erp.test', [
            'email' => 'body-bypass6@titanium-erp.test',
            'password' => 'wrong-password',
        ])->assertStatus(429);

        $passwordUser = User::factory()->create(['is_active' => true]);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNotSame(429, $this->actingAs($passwordUser)->put("/settings/password?email=bypass{$i}@titanium-erp.test", [
                'email' => "body-bypass{$i}@titanium-erp.test",
                'current_password' => 'wrong-password',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ])->getStatusCode());
        }
        $this->actingAs($passwordUser)->put('/settings/password?email=bypass6@titanium-erp.test', [
            'email' => 'body-bypass6@titanium-erp.test',
            'current_password' => 'wrong-password',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertStatus(429);
    }

    public function test_erp_writes_rate_limiter_enforces_60_per_minute_normally_and_30_in_demo_mode(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $normalUser = User::factory()->create(['is_active' => true]);
        $normalUser->assignRole(SystemRole::SuperAdmin->value);

        config(['demo.enabled' => false]);
        for ($i = 1; $i <= 60; $i++) {
            $this->actingAs($normalUser)->postJson('/master/categories', [])->assertUnprocessable();
        }
        $this->actingAs($normalUser)->postJson('/master/categories', [])->assertStatus(429);

        $demoUser = User::factory()->create(['is_active' => true]);
        $demoUser->assignRole(SystemRole::SuperAdmin->value);

        config(['demo.enabled' => true]);
        for ($i = 1; $i <= 30; $i++) {
            $this->actingAs($demoUser)->postJson('/master/categories', [])->assertUnprocessable();
        }
        $this->actingAs($demoUser)->postJson('/master/categories', [])->assertStatus(429);

        $mutatingMethods = ['POST', 'PUT', 'PATCH', 'DELETE'];
        $coveredPrefixes = ['admin/', 'master/', 'inventory/', 'procurement/', 'sales/'];
        $coveredNames = ['profile.update', 'password.update'];

        foreach (app('router')->getRoutes() as $route) {
            $isMutating = array_intersect($route->methods(), $mutatingMethods) !== [];
            if (! $isMutating) {
                continue;
            }

            $uri = ltrim($route->uri(), '/');
            $name = (string) $route->getName();
            $matchesPrefix = false;
            foreach ($coveredPrefixes as $prefix) {
                if (str_starts_with($uri, $prefix)) {
                    $matchesPrefix = true;
                    break;
                }
            }

            if ($matchesPrefix || in_array($name, $coveredNames, true)) {
                $this->assertContains(
                    'throttle:erp-writes',
                    $route->gatherMiddleware(),
                    "Expected mutating route [{$name}] ({$uri}) to include throttle:erp-writes middleware.",
                );
            }
        }
    }

    public function test_company_logo_exceeding_2048x2048_dimensions_is_rejected_with_422(): void
    {
        Storage::fake('public');
        $this->seed(RoleAndPermissionSeeder::class);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $wideLogo = UploadedFile::fake()->image('wide-logo.png', 2049, 100);
        $this->actingAs($superAdmin)
            ->postJson('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'logo' => $wideLogo,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('logo');

        $tallLogo = UploadedFile::fake()->image('tall-logo.png', 100, 2049);
        $this->actingAs($superAdmin)
            ->postJson('/admin/company-profile', [
                'name' => 'PT Titanium Jaya Distribusi',
                'logo' => $tallLogo,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('logo');

        $this->assertNull(CompanyProfile::current()->fresh()->logo_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_production_env_example_and_nginx_template_pin_trusted_proxies_and_forwarded_for(): void
    {
        $envExample = file_get_contents(base_path('.env.production.example'));
        $this->assertIsString($envExample);
        $this->assertStringContainsString('TRUSTED_PROXIES=127.0.0.1,172.16.0.0/12', $envExample);
        $this->assertStringNotContainsString('TRUSTED_PROXIES=*', $envExample);

        $nginxConf = file_get_contents(base_path('docs/deployment/nginx-erp.rezarizkiakbar.my.id.conf'));
        $this->assertIsString($nginxConf);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-For $remote_addr;', $nginxConf);
        $this->assertStringNotContainsString('$proxy_add_x_forwarded_for', $nginxConf);
        $this->assertStringContainsString('proxy_set_header X-Forwarded-Host $host;', $nginxConf);
    }
}
