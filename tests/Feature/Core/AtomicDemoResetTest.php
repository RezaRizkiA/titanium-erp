<?php

namespace Tests\Feature\Core;

use App\Support\DemoMode;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AtomicDemoResetTest extends TestCase
{
    use RefreshDatabase;

    private string $flagPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->flagPath = storage_path('framework/runtime/demo-resetting.json');
    }

    protected function tearDown(): void
    {
        DB::disableQueryLog();
        @unlink($this->flagPath);

        parent::tearDown();
    }

    private function writeResetFlag(int $startedAt, int $pid = 12345): void
    {
        File::ensureDirectoryExists(dirname($this->flagPath));
        file_put_contents(
            $this->flagPath,
            json_encode(['started_at' => $startedAt, 'pid' => $pid], JSON_THROW_ON_ERROR),
        );
        clearstatcache(true, $this->flagPath);
    }

    public function test_fresh_demo_reset_flag_returns_503_with_zero_db_queries(): void
    {
        $this->writeResetFlag(time());

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->get('/login');

        $queries = DB::getQueryLog();

        $response->assertStatus(503);
        $response->assertHeader('Retry-After', '15');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertSee('Daily demo reset is in progress', false);
        $this->assertCount(0, $queries);

        DB::flushQueryLog();
        $jsonResponse = $this->getJson('/login');
        $jsonQueries = DB::getQueryLog();

        $jsonResponse->assertStatus(503);
        $jsonResponse->assertHeader('Retry-After', '15');
        $jsonResponse->assertJson(['message' => 'Daily demo reset is in progress. Please retry shortly.']);
        $this->assertCount(0, $jsonQueries);

        $inertiaResponse = $this->get('/login', [
            'Accept' => 'application/json',
            'X-Inertia' => 'true',
        ]);
        $inertiaResponse->assertStatus(503);
        $inertiaResponse->assertHeader('Retry-After', '15');
        $inertiaResponse->assertSee('Daily demo reset is in progress', false);
    }

    public function test_stale_demo_reset_flag_does_not_block_login(): void
    {
        $this->writeResetFlag(time() - 301);

        $this->assertFalse(DemoMode::isResetInProgress());
        $this->get('/login')->assertOk();

        File::put($this->flagPath, 'not-valid-json');
        touch($this->flagPath, time());
        clearstatcache(true, $this->flagPath);
        $this->assertTrue(DemoMode::isResetInProgress());

        touch($this->flagPath, time() - 301);
        clearstatcache(true, $this->flagPath);
        $this->assertFalse(DemoMode::isResetInProgress());
        $this->get('/login')->assertOk();
    }

    public function test_health_endpoint_rejects_active_reset_flag_and_missing_core_tables(): void
    {
        $this->get('/up')->assertOk();

        $this->writeResetFlag(time());
        DB::flushQueryLog();
        DB::enableQueryLog();

        $resetResponse = $this->get('/up');
        $queriesDuringReset = DB::getQueryLog();

        $resetResponse->assertStatus(500);
        $this->assertCount(0, $queriesDuringReset);

        @unlink($this->flagPath);
        clearstatcache(true, $this->flagPath);

        Schema::shouldReceive('hasTable')->with('users')->twice()->andReturn(false, true);
        Schema::shouldReceive('hasTable')->with('company_profiles')->once()->andReturn(false);

        $this->get('/up')->assertStatus(500);
        $this->get('/up')->assertStatus(500);
    }

    public function test_scheduled_demo_reset_uses_file_cache_mutex_without_overlapping(): void
    {
        config([
            'demo.enabled' => true,
            'demo.reset_time' => '03:00',
            'demo.reset_timezone' => 'Asia/Jakarta',
        ]);

        Schedule::swap(new ConsoleSchedule);
        require base_path('routes/console.php');

        $event = collect(Schedule::events())
            ->first(static fn ($candidate): bool => str_contains((string) $candidate->command, 'demo:reset'));

        $this->assertNotNull($event);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertInstanceOf(CacheEventMutex::class, $event->mutex);
        $this->assertSame('file', $event->mutex->store);
    }

    public function test_production_compose_and_entrypoint_configure_shared_runtime_volume_and_scheduler_memory(): void
    {
        $compose = File::get(base_path('docker-compose.prod.yml'));
        $entrypoint = File::get(base_path('docker/entrypoint.sh'));

        $this->assertMatchesRegularExpression('/^volumes:\R(?:[ ]{2}[^\r\n]+\R)*?[ ]{2}titanium_erp_runtime:/m', $compose);

        $this->assertSame(1, preg_match('/^  app:\R(.*?)(?=^  \S|\z)/ms', $compose, $appMatch));
        $this->assertStringContainsString('titanium_erp_runtime:/app/storage/framework/runtime', $appMatch[1]);

        $this->assertSame(1, preg_match('/^  scheduler:\R(.*?)(?=^  \S|\z)/ms', $compose, $schedulerMatch));
        $this->assertStringContainsString('titanium_erp_runtime:/app/storage/framework/runtime', $schedulerMatch[1]);
        $this->assertMatchesRegularExpression('/^\s*mem_limit:\s*384m\s*$/m', $schedulerMatch[1]);

        $this->assertStringContainsString('/app/storage/framework/runtime', $entrypoint);
        $this->assertStringContainsString('/app/storage/framework/runtime/demo-resetting.json', $entrypoint);
        $this->assertMatchesRegularExpression('/>=\s*300/', $entrypoint);
    }
}
