<?php

namespace Tests\Feature\Core;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HealthAndProxyTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_returns_ok_when_database_is_reachable(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_health_endpoint_fails_when_database_check_throws(): void
    {
        DB::shouldReceive('select')
            ->with('SELECT 1')
            ->once()
            ->andThrow(new \RuntimeException('db down'));

        $this->get('/up')->assertStatus(500);
    }

    public function test_untrusted_proxy_headers_are_ignored_when_proxies_config_is_null(): void
    {
        config(['trustedproxy.proxies' => null]);

        $this->withServerVariables([
            'REMOTE_ADDR' => '172.18.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->get('/login')->assertOk();

        $this->assertSame('172.18.0.1', request()->ip());
        $this->assertFalse(request()->isSecure());
    }

    public function test_trusted_proxy_forwards_client_ip_and_https_scheme(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $this->withServerVariables([
            'REMOTE_ADDR' => '172.18.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.50',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])->get('/login')->assertOk();

        $this->assertSame('203.0.113.50', request()->ip());
        $this->assertTrue(request()->isSecure());
    }

    public function test_force_https_scheme_applies_when_app_url_is_https(): void
    {
        config(['app.url' => 'https://erp.rezarizkiakbar.my.id']);

        (new AppServiceProvider($this->app))->boot();

        $this->assertTrue(str_starts_with(url('/login'), 'https://'));
    }
}
