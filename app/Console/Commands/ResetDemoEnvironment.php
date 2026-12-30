<?php

namespace App\Console\Commands;

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\DemoMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ResetDemoEnvironment extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'demo:reset';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reset uploaded demo assets and rebuild seeded database state when demo mode is enabled';

    public function handle(): int
    {
        if (! DemoMode::isEnabled()) {
            $this->error('Demo mode is disabled. Refusing to execute demo:reset.');

            return self::FAILURE;
        }

        $lockPath = DemoMode::resetLockPath();
        File::ensureDirectoryExists(dirname($lockPath));

        $lockHandle = fopen($lockPath, 'c+');

        if ($lockHandle === false || ! flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if (is_resource($lockHandle)) {
                fclose($lockHandle);
            }

            $this->warn('Another demo:reset process is already running.');

            return self::FAILURE;
        }

        $pgLockAcquired = false;
        $flagWritten = false;

        try {
            if (DB::getDriverName() === 'pgsql') {
                $result = DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS locked', ['titanium:demo-reset']);
                $pgLockAcquired = (bool) ($result->locked ?? false);

                if (! $pgLockAcquired) {
                    $this->warn('Another demo:reset process is already running.');

                    return self::FAILURE;
                }
            }

            $flagPath = DemoMode::resetFlagPath();
            File::ensureDirectoryExists(dirname($flagPath));
            $tempFlagPath = $flagPath.'.'.getmypid().'.tmp';
            $payload = json_encode([
                'started_at' => time(),
                'pid' => getmypid(),
            ], JSON_THROW_ON_ERROR);

            if (file_put_contents($tempFlagPath, $payload, LOCK_EX) === false || ! rename($tempFlagPath, $flagPath)) {
                @unlink($tempFlagPath);
                throw new \RuntimeException('Failed to write demo reset flag.');
            }

            $flagWritten = true;
            clearstatcache(true, $flagPath);

            if (Storage::disk('public')->deleteDirectory('company-logos') === false) {
                Log::critical('demo:reset failed', [
                    'reason' => 'Failed to clear uploaded company logos directory.',
                    'pid' => getmypid(),
                ]);
                $this->error('Failed to clear uploaded company logos directory.');

                return self::FAILURE;
            }

            $exitCode = Artisan::call('migrate:fresh', [
                '--force' => true,
                '--seed' => true,
            ]);

            if ($exitCode !== self::SUCCESS) {
                Log::critical('demo:reset failed', [
                    'reason' => 'Failed to migrate and seed the demo database.',
                    'exit_code' => $exitCode,
                    'pid' => getmypid(),
                ]);
                $this->error('Failed to migrate and seed the demo database.');

                return self::FAILURE;
            }

            $permissionExitCode = Artisan::call('permission:cache-reset');

            if ($permissionExitCode !== self::SUCCESS) {
                Log::critical('demo:reset failed', [
                    'reason' => 'Failed to reset permission cache.',
                    'exit_code' => $permissionExitCode,
                    'pid' => getmypid(),
                ]);
                $this->error('Failed to reset permission cache.');

                return self::FAILURE;
            }

            $cacheExitCode = Artisan::call('cache:clear');

            if ($cacheExitCode !== self::SUCCESS) {
                Log::critical('demo:reset failed', [
                    'reason' => 'Failed to clear application cache.',
                    'exit_code' => $cacheExitCode,
                    'pid' => getmypid(),
                ]);
                $this->error('Failed to clear application cache.');

                return self::FAILURE;
            }

            Cache::forget(HandleInertiaRequests::COMPANY_PROFILE_CACHE_KEY);

            $this->info('Demo environment reset completed at '.now()->toIso8601String().'.');

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            Log::critical('demo:reset failed', [
                'exception' => $exception->getMessage(),
                'pid' => getmypid(),
            ]);
            $this->error('Demo reset failed: '.$exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($flagWritten) {
                $flagPath = DemoMode::resetFlagPath();
                @unlink($flagPath);
                clearstatcache(true, $flagPath);
            }

            if ($pgLockAcquired) {
                try {
                    DB::selectOne('SELECT pg_advisory_unlock(hashtext(?))', ['titanium:demo-reset']);
                } catch (\Throwable) {
                }
            }

            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }
}
