<?php

namespace App\Console\Commands;

use App\Support\DemoMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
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

        $lock = Cache::lock('titanium:demo-reset', 300);

        if (! $lock->get()) {
            $this->warn('Another demo:reset process is already running.');

            return self::FAILURE;
        }

        try {
            Storage::disk('public')->deleteDirectory('company-logos');

            $exitCode = Artisan::call('migrate:fresh', [
                '--force' => true,
                '--seed' => true,
            ]);

            if ($exitCode !== self::SUCCESS) {
                $this->error('Failed to migrate and seed the demo database.');

                return self::FAILURE;
            }

            Artisan::call('permission:cache-reset');
            Artisan::call('cache:clear');

            $this->info('Demo environment reset completed at '.now()->toIso8601String().'.');

            return self::SUCCESS;
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }
    }
}
