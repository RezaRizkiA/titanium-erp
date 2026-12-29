<?php

namespace Tests\Feature\Core;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemoResetCommandTest extends TestCase
{
    private string $tempPublicDiskPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempPublicDiskPath = sys_get_temp_dir().'/titanium_demo_reset_test_'.uniqid('', true);
        (new Filesystem)->ensureDirectoryExists($this->tempPublicDiskPath);

        Storage::set('public', Storage::createLocalDriver([
            'driver' => 'local',
            'root' => $this->tempPublicDiskPath,
        ]));
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk('public');
        (new Filesystem)->deleteDirectory($this->tempPublicDiskPath);

        parent::tearDown();
    }

    public function test_demo_reset_refuses_to_run_when_demo_mode_is_disabled(): void
    {
        config(['demo.enabled' => false]);
        Storage::disk('public')->put('company-logos/custom.png', 'img');

        $this->artisan('demo:reset')
            ->assertExitCode(Command::FAILURE);

        $this->assertTrue(Storage::disk('public')->exists('company-logos/custom.png'));
    }

    public function test_demo_reset_exits_safely_when_lock_is_already_held(): void
    {
        config(['demo.enabled' => true]);
        Storage::disk('public')->put('company-logos/custom.png', 'img');

        $lock = Cache::lock('titanium:demo-reset', 300);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('demo:reset')
                ->assertExitCode(Command::FAILURE);

            $this->assertTrue(Storage::disk('public')->exists('company-logos/custom.png'));
        } finally {
            $lock->release();
        }
    }

    public function test_demo_reset_clears_uploaded_logos_and_rebuilds_seed_data_when_enabled(): void
    {
        config(['demo.enabled' => true]);
        Storage::disk('public')->put('company-logos/custom.png', 'img');

        try {
            $this->artisan('demo:reset')
                ->assertExitCode(Command::SUCCESS);

            $this->assertFalse(Storage::disk('public')->exists('company-logos/custom.png'));
            $this->assertTrue(
                User::query()->where('email', 'admin@titanium-erp.test')->exists(),
            );

            $lock = Cache::lock('titanium:demo-reset', 10);
            $this->assertTrue($lock->get());
            $lock->release();
        } finally {
            Artisan::call('migrate:fresh', ['--force' => true]);
            RefreshDatabaseState::$migrated = false;
        }
    }

    public function test_scheduler_registers_demo_reset_only_when_demo_mode_is_enabled(): void
    {
        config(['demo.enabled' => false]);
        Schedule::swap(new ConsoleSchedule);
        require base_path('routes/console.php');

        $disabledEvents = collect(Schedule::events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'demo:reset'));
        $this->assertCount(0, $disabledEvents);

        config([
            'demo.enabled' => true,
            'demo.reset_time' => '03:00',
            'demo.reset_timezone' => 'Asia/Jakarta',
        ]);
        Schedule::swap(new ConsoleSchedule);
        require base_path('routes/console.php');

        $enabledEvent = collect(Schedule::events())
            ->first(static fn ($event): bool => str_contains((string) $event->command, 'demo:reset'));

        $this->assertNotNull($enabledEvent);
        $this->assertSame('0 3 * * *', $enabledEvent->expression);
        $this->assertSame('Asia/Jakarta', $enabledEvent->timezone);
        $this->assertTrue($enabledEvent->withoutOverlapping);
    }
}
