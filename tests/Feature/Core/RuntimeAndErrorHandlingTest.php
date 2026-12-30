<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\CompanyProfile;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use PDO;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class RuntimeAndErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_caches_company_profile_and_profile_mutations_invalidate_cache(): void
    {
        Storage::fake('public');
        $this->seed(RoleAndPermissionSeeder::class);

        CompanyProfile::current();
        $cacheKey = HandleInertiaRequests::COMPANY_PROFILE_CACHE_KEY;
        Cache::forget($cacheKey);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->get('/login')->assertOk();

        $firstRequestQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $entry): bool => str_contains(strtolower((string) ($entry['query'] ?? '')), 'company_profiles'));

        $this->assertCount(1, $firstRequestQueries);
        $this->assertTrue(Cache::has($cacheKey));
        $this->assertIsArray(Cache::get($cacheKey));

        DB::flushQueryLog();

        $this->get('/login')->assertOk();

        $secondRequestQueries = collect(DB::getQueryLog())
            ->filter(static fn (array $entry): bool => str_contains(strtolower((string) ($entry['query'] ?? '')), 'company_profiles'));

        $this->assertCount(0, $secondRequestQueries);

        $superAdmin = User::factory()->create(['is_active' => true]);
        $superAdmin->assignRole(SystemRole::SuperAdmin->value);

        $logo = UploadedFile::fake()->image('brand-logo.png', 200, 200);

        $this->actingAs($superAdmin)
            ->post('/admin/company-profile', [
                'name' => 'PT Titanium Hardened Distribusi',
                'logo' => $logo,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertFalse(Cache::has($cacheKey));

        $updatedLogoPath = CompanyProfile::current()->fresh()->logo_path;
        $this->assertNotNull($updatedLogoPath);

        Auth::guard('web')->logout();
        $this->flushSession();

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('company.name', 'PT Titanium Hardened Distribusi')
                ->where('company.logo_url', Storage::disk('public')->url($updatedLogoPath))
            );

        $this->assertTrue(Cache::has($cacheKey));

        $this->actingAs($superAdmin)
            ->delete('/admin/company-profile/logo')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertFalse(Cache::has($cacheKey));

        Auth::guard('web')->logout();
        $this->flushSession();

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('company.name', 'PT Titanium Hardened Distribusi')
                ->where('company.logo_url', null)
            );
    }

    public function test_http_errors_render_inertia_error_component_preserve_headers_and_fall_back_gracefully(): void
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $sales = User::factory()->create(['is_active' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $this->actingAs($sales)
            ->get('/admin/company-profile')
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Error')
                ->where('status', 403)
            );

        $this->get('/definitely-missing-page-titanium-erp')
            ->assertNotFound()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Error')
                ->where('status', 404)
            );

        $jsonResponse = $this->getJson('/definitely-missing-page-titanium-erp');
        $jsonResponse->assertNotFound();
        $this->assertStringContainsString('application/json', (string) $jsonResponse->headers->get('Content-Type'));
        $jsonPayload = $jsonResponse->json();
        $this->assertIsArray($jsonPayload);
        $this->assertArrayNotHasKey('component', $jsonPayload);

        Route::middleware('web')->get('/_test/server-error', static function (): never {
            throw new RuntimeException('Simulated internal error');
        });

        Route::middleware('web')->get('/_test/rate-limited', static function (): never {
            throw new HttpException(429, 'Too many requests', null, [
                'Retry-After' => '42',
                'X-RateLimit-Limit' => '60',
                'X-RateLimit-Remaining' => '0',
            ]);
        });

        $originalDebug = config('app.debug');
        try {
            config(['app.debug' => false]);

            $this->get('/_test/server-error')
                ->assertStatus(500)
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Error')
                    ->where('status', 500)
                );
        } finally {
            config(['app.debug' => $originalDebug]);
        }

        $this->get('/_test/rate-limited')
            ->assertStatus(429)
            ->assertHeader('Retry-After', '42')
            ->assertHeader('X-RateLimit-Limit', '60')
            ->assertHeader('X-RateLimit-Remaining', '0')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Error')
                ->where('status', 429)
            );

        Schema::shouldReceive('hasTable')->with('users')->once()->andReturn(false);
        try {
            config(['app.debug' => false]);
            $healthResponse = $this->get('/up');
            $healthResponse->assertStatus(500);
            $this->assertStringNotContainsString('data-page=', (string) $healthResponse->getContent());
        } finally {
            config(['app.debug' => $originalDebug]);
        }

        Inertia::partialMock()
            ->shouldReceive('render')
            ->with('Error', ['status' => 429])
            ->once()
            ->andThrow(new RuntimeException('Inertia rendering failed'));

        $fallbackResponse = $this->get('/_test/rate-limited');
        $fallbackResponse->assertStatus(429);
        $fallbackResponse->assertHeader('Retry-After', '42');
        $fallbackResponse->assertHeader('X-RateLimit-Limit', '60');
        $fallbackResponse->assertHeader('X-RateLimit-Remaining', '0');

        $fallbackContent = (string) $fallbackResponse->getContent();
        $this->assertStringContainsString('429', $fallbackContent);
        $this->assertStringContainsString('Refresh Page', $fallbackContent);
        $this->assertStringNotContainsString('data-page=', $fallbackContent);
    }

    public function test_419_redirects_back_with_expired_page_flash_error(): void
    {
        // Use StartSession without HandleInertiaRequests to mirror VerifyCsrfToken
        // throwing before HandleInertiaRequests runs its 302 -> 303 conversion.
        Route::middleware([StartSession::class])
            ->match(['POST', 'PUT', 'PATCH', 'DELETE'], '/_test/token-mismatch', static function (): never {
                throw new TokenMismatchException('CSRF token mismatch.');
            });

        $this->from('/login')
            ->post('/_test/token-mismatch')
            ->assertStatus(302)
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'The page expired, please try again.');

        $this->from('/login')
            ->put('/_test/token-mismatch')
            ->assertStatus(302)
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'The page expired, please try again.');

        foreach (['put', 'patch', 'delete'] as $method) {
            $this->from('/login')
                ->withHeaders(['X-Inertia' => 'true'])
                ->{$method}('/_test/token-mismatch')
                ->assertStatus(303)
                ->assertRedirect('/login')
                ->assertSessionHas('error', 'The page expired, please try again.');
        }

        $this->from('/login')
            ->withHeaders(['X-Inertia' => 'true'])
            ->post('/_test/token-mismatch')
            ->assertStatus(302)
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'The page expired, please try again.');
    }

    public function test_pgsql_config_sets_pdo_timeout_and_statement_timeout(): void
    {
        $options = config('database.connections.pgsql.options');
        $this->assertIsArray($options);
        $this->assertSame(5, $options[PDO::ATTR_TIMEOUT] ?? null);
        $this->assertSame(15000, config('database.connections.pgsql.statement_timeout'));
        $this->assertSame(['statement_timeout' => 15000], config('database.connections.pgsql.server_options'));

        if (DB::getDriverName() === 'pgsql') {
            $row = DB::selectOne('SHOW statement_timeout');
            $this->assertSame('15s', $row->statement_timeout ?? null);
        }

        $hadEnv = array_key_exists('DB_STATEMENT_TIMEOUT', $_ENV);
        $hadServer = array_key_exists('DB_STATEMENT_TIMEOUT', $_SERVER);
        $prevEnv = $_ENV['DB_STATEMENT_TIMEOUT'] ?? null;
        $prevServer = $_SERVER['DB_STATEMENT_TIMEOUT'] ?? null;
        $prevGetenv = getenv('DB_STATEMENT_TIMEOUT');

        try {
            putenv('DB_STATEMENT_TIMEOUT=');
            $_ENV['DB_STATEMENT_TIMEOUT'] = '';
            $_SERVER['DB_STATEMENT_TIMEOUT'] = '';
            $emptyConfig = require config_path('database.php');
            $this->assertSame(15000, $emptyConfig['connections']['pgsql']['statement_timeout']);
            $this->assertSame(['statement_timeout' => 15000], $emptyConfig['connections']['pgsql']['server_options']);

            putenv('DB_STATEMENT_TIMEOUT=0');
            $_ENV['DB_STATEMENT_TIMEOUT'] = '0';
            $_SERVER['DB_STATEMENT_TIMEOUT'] = '0';
            $zeroConfig = require config_path('database.php');
            $this->assertSame(0, $zeroConfig['connections']['pgsql']['statement_timeout']);
            $this->assertSame([], $zeroConfig['connections']['pgsql']['server_options']);
        } finally {
            if ($prevGetenv === false) {
                putenv('DB_STATEMENT_TIMEOUT');
            } else {
                putenv('DB_STATEMENT_TIMEOUT='.$prevGetenv);
            }

            if ($hadEnv) {
                $_ENV['DB_STATEMENT_TIMEOUT'] = $prevEnv;
            } else {
                unset($_ENV['DB_STATEMENT_TIMEOUT']);
            }

            if ($hadServer) {
                $_SERVER['DB_STATEMENT_TIMEOUT'] = $prevServer;
            } else {
                unset($_SERVER['DB_STATEMENT_TIMEOUT']);
            }
        }
    }

    public function test_docker_runtime_config_sets_frankenphp_threads_and_php_limits(): void
    {
        $caddyfile = file_get_contents(base_path('docker/Caddyfile'));
        $this->assertIsString($caddyfile);
        $this->assertStringContainsString('num_threads {$FRANKENPHP_NUM_THREADS:4}', $caddyfile);
        $this->assertStringContainsString('max_threads {$FRANKENPHP_MAX_THREADS:8}', $caddyfile);
        $this->assertStringContainsString('X-Frame-Options "DENY"', $caddyfile);
        $this->assertStringContainsString('X-Content-Type-Options "nosniff"', $caddyfile);
        $this->assertStringContainsString('Referrer-Policy "strict-origin-when-cross-origin"', $caddyfile);
        $this->assertStringContainsString('Permissions-Policy "camera=(), microphone=(), geolocation=()"', $caddyfile);
        $this->assertStringContainsString('@build path /build/*', $caddyfile);
        $this->assertStringContainsString('php_server', $caddyfile);

        $phpIni = file_get_contents(base_path('docker/php.ini'));
        $this->assertIsString($phpIni);
        $this->assertStringContainsString('opcache.enable=1', $phpIni);
        $this->assertStringContainsString('opcache.validate_timestamps=0', $phpIni);
        $this->assertStringContainsString('opcache.memory_consumption=96', $phpIni);
        $this->assertStringContainsString('memory_limit=128M', $phpIni);
        $this->assertStringContainsString('max_execution_time=30', $phpIni);
        $this->assertStringContainsString('upload_max_filesize=8M', $phpIni);
        $this->assertStringContainsString('post_max_size=10M', $phpIni);
        $this->assertStringContainsString('expose_php=Off', $phpIni);
    }
}
