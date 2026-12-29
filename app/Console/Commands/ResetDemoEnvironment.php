<?php

namespace App\Console\Commands;

use App\Support\DemoMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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

        $lockPath = storage_path('framework/demo-reset.lock');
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
        $cacheLock = null;
        $cacheLockAcquired = false;

        try {
            if (DB::getDriverName() === 'pgsql') {
                $result = DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS locked', ['titanium:demo-reset']);
                $pgLockAcquired = (bool) ($result->locked ?? false);

                if (! $pgLockAcquired) {
                    $this->warn('Another demo:reset process is already running.');

                    return self::FAILURE;
                }
            }

            $cacheLock = Cache::lock('titanium:demo-reset', 300);
            $cacheLockAcquired = $cacheLock->get();

            if (! $cacheLockAcquired) {
                $this->warn('Another demo:reset process is already running.');

                return self::FAILURE;
            }

            if (Storage::disk('public')->deleteDirectory('company-logos') === false) {
                $this->error('Failed to clear uploaded company logos directory.');

                return self::FAILURE;
            }

            $exitCode = Artisan::call('migrate:fresh', [
                '--force' => true,
                '--seed' => true,
            ]);

            if ($exitCode !== self::SUCCESS) {
                $this->error('Failed to migrate and seed the demo database.');

                return self::FAILURE;
            }

            if (Artisan::call('permission:cache-reset') !== self::SUCCESS) {
                $this->error('Failed to reset permission cache.');

                return self::FAILURE;
            }

            if (Artisan::call('cache:clear') !== self::SUCCESS) {
                $this->error('Failed to clear application cache.');

                return self::FAILURE;
            }

            $this->info('Demo environment reset completed at '.now()->toIso8601String().'.');

            return self::SUCCESS;
        } finally {
            if ($cacheLockAcquired && $cacheLock !== null) {
                try {
                    $cacheLock->release();
                } catch (\Throwable) {
                }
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
