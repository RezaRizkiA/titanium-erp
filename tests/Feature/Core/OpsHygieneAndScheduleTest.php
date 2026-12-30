<?php

namespace Tests\Feature\Core;

use Illuminate\Console\Scheduling\Schedule as ConsoleSchedule;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

class OpsHygieneAndScheduleTest extends TestCase
{
    public function test_activitylog_clean_is_scheduled_only_when_opted_in_and_not_in_demo_mode(): void
    {
        $this->assertFalse(config('activitylog.auto_clean_enabled'));

        // Default: auto_clean_enabled = false, demo.enabled = false
        config([
            'activitylog.auto_clean_enabled' => false,
            'demo.enabled' => false,
            'demo.reset_timezone' => 'Asia/Jakarta',
        ]);
        Schedule::swap(new ConsoleSchedule);
        require base_path('routes/console.php');

        $defaultEvents = collect(Schedule::events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'activitylog:clean'));
        $this->assertCount(0, $defaultEvents);

        // Demo mode: auto_clean_enabled = true, demo.enabled = true
        config([
            'activitylog.auto_clean_enabled' => true,
            'demo.enabled' => true,
            'demo.reset_timezone' => 'Asia/Jakarta',
        ]);
        Schedule::swap(new ConsoleSchedule);
        require base_path('routes/console.php');

        $demoEvents = collect(Schedule::events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'activitylog:clean'));
        $this->assertCount(0, $demoEvents);

        // Production opt-in: auto_clean_enabled = true, demo.enabled = false
        config([
            'activitylog.auto_clean_enabled' => true,
            'demo.enabled' => false,
            'demo.reset_timezone' => 'Asia/Jakarta',
        ]);
        Schedule::swap(new ConsoleSchedule);
        require base_path('routes/console.php');

        $enabledEvents = collect(Schedule::events())
            ->filter(static fn ($event): bool => str_contains((string) $event->command, 'activitylog:clean --force'));
        $this->assertCount(1, $enabledEvents);

        $event = $enabledEvents->first();
        $this->assertNotNull($event);
        $this->assertSame('0 4 * * 0', $event->expression);
        $this->assertSame('Asia/Jakarta', $event->timezone);
    }

    public function test_production_env_example_sets_queue_audit_and_statement_timeout_defaults(): void
    {
        $path = base_path('.env.production.example');
        $this->assertFileExists($path);

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);

        $entries = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $trimmed, 2);
            $entries[trim($key)] = trim($value);
        }

        $this->assertSame('sync', $entries['QUEUE_CONNECTION'] ?? null);
        $this->assertSame('false', $entries['AUDIT_LOG_CLEAN_ENABLED'] ?? null);
        $this->assertSame('15000', $entries['DB_STATEMENT_TIMEOUT'] ?? null);
        $this->assertSame('stderr', $entries['LOG_CHANNEL'] ?? null);
        $this->assertSame('false', $entries['APP_DEBUG'] ?? null);
    }

    public function test_logging_config_respects_log_emergency_path_and_stderr_fallback(): void
    {
        $keys = ['LOG_EMERGENCY_PATH', 'LOG_CHANNEL'];
        $snapshot = [];

        foreach ($keys as $key) {
            $snapshot[$key] = [
                'had_env' => array_key_exists($key, $_ENV),
                'had_server' => array_key_exists($key, $_SERVER),
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
                'getenv' => getenv($key),
            ];
        }

        $setEnv = static function (string $key, ?string $value): void {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);

                return;
            }

            putenv($key.'='.$value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        };

        try {
            $setEnv('LOG_EMERGENCY_PATH', '/tmp/titanium-emergency.log');
            $setEnv('LOG_CHANNEL', 'stderr');
            $explicitConfig = require config_path('logging.php');
            $this->assertSame('/tmp/titanium-emergency.log', $explicitConfig['channels']['emergency']['path'] ?? null);

            $setEnv('LOG_EMERGENCY_PATH', null);
            $setEnv('LOG_CHANNEL', 'stderr');
            $stderrUnsetConfig = require config_path('logging.php');
            $this->assertSame('php://stderr', $stderrUnsetConfig['channels']['emergency']['path'] ?? null);

            $setEnv('LOG_EMERGENCY_PATH', '');
            $setEnv('LOG_CHANNEL', 'stderr');
            $stderrEmptyConfig = require config_path('logging.php');
            $this->assertSame('php://stderr', $stderrEmptyConfig['channels']['emergency']['path'] ?? null);

            $setEnv('LOG_EMERGENCY_PATH', null);
            $setEnv('LOG_CHANNEL', 'stack');
            $stackUnsetConfig = require config_path('logging.php');
            $this->assertSame(storage_path('logs/laravel.log'), $stackUnsetConfig['channels']['emergency']['path'] ?? null);

            $setEnv('LOG_EMERGENCY_PATH', '');
            $setEnv('LOG_CHANNEL', 'single');
            $singleEmptyConfig = require config_path('logging.php');
            $this->assertSame(storage_path('logs/laravel.log'), $singleEmptyConfig['channels']['emergency']['path'] ?? null);
        } finally {
            foreach ($snapshot as $key => $state) {
                if ($state['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$state['getenv']);
                }

                if ($state['had_env']) {
                    $_ENV[$key] = $state['env'];
                } else {
                    unset($_ENV[$key]);
                }

                if ($state['had_server']) {
                    $_SERVER[$key] = $state['server'];
                } else {
                    unset($_SERVER[$key]);
                }
            }
        }
    }

    public function test_backup_restore_scripts_and_runbook_exist_are_executable_and_pass_syntax_check(): void
    {
        $backupScript = base_path('scripts/backup-db.sh');
        $restoreScript = base_path('scripts/restore-db.sh');
        $runbook = base_path('docs/deployment/backup-and-restore.md');

        $this->assertFileExists($backupScript);
        $this->assertFileExists($restoreScript);
        $this->assertFileExists($runbook);

        $this->assertTrue(is_executable($backupScript), 'scripts/backup-db.sh must be executable.');
        $this->assertTrue(is_executable($restoreScript), 'scripts/restore-db.sh must be executable.');

        $backupSyntax = Process::run(['bash', '-n', $backupScript]);
        $this->assertTrue($backupSyntax->successful(), $backupSyntax->errorOutput());

        $restoreSyntax = Process::run(['bash', '-n', $restoreScript]);
        $this->assertTrue($restoreSyntax->successful(), $restoreSyntax->errorOutput());
    }

    public function test_restore_script_uses_atomic_pg_restore_flags_and_validates_sha256_filename(): void
    {
        $restoreScript = base_path('scripts/restore-db.sh');
        $content = file_get_contents($restoreScript);
        $this->assertIsString($content);

        $this->assertStringContainsString(
            'pg_restore --exit-on-error --no-owner --no-privileges -U "$DB_USERNAME" -d "$VERIFY_DB"',
            $content,
        );
        $this->assertStringContainsString(
            'pg_restore --clean --if-exists --single-transaction --exit-on-error --no-owner --no-privileges -U "$DB_USERNAME" -d "$DB_DATABASE"',
            $content,
        );

        $tmpDir = sys_get_temp_dir().'/titanium-restore-test-'.bin2hex(random_bytes(6));
        File::makeDirectory($tmpDir.'/bin', 0700, true);

        try {
            $composeFile = $tmpDir.'/docker-compose.yml';
            $dumpFile = $tmpDir.'/titanium_erp_20261230T000000Z.dump';
            $checksumFile = $dumpFile.'.sha256';
            $argsLog = $tmpDir.'/docker-args.log';
            $stubDocker = $tmpDir.'/bin/docker';

            file_put_contents($composeFile, "services: {}\n");
            file_put_contents($dumpFile, "dummy-dump-content\n");
            $hash = hash_file('sha256', $dumpFile);
            $this->assertIsString($hash);

            file_put_contents($stubDocker, <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "${STUB_DOCKER_LOG}"
if [[ "$*" == *"to_regclass('public."* ]]; then
    printf 't\n'
fi
exit 0
SH);
            chmod($stubDocker, 0700);

            $env = [
                'PATH' => $tmpDir.'/bin:'.(getenv('PATH') ?: '/usr/bin:/bin'),
                'COMPOSE_FILE' => $composeFile,
                'DB_DATABASE' => 'titanium_erp',
                'DB_USERNAME' => 'titanium_erp',
                'STUB_DOCKER_LOG' => $argsLog,
            ];

            // Mismatched text-mode filename must be rejected before invoking docker.
            file_put_contents($checksumFile, "{$hash}  other_backup.dump\n");
            $mismatchText = Process::env($env)->run(['bash', $restoreScript, $dumpFile, '--confirm']);
            $this->assertFalse($mismatchText->successful());
            $this->assertStringContainsString('does not match dump filename', $mismatchText->errorOutput());
            $this->assertFileDoesNotExist($argsLog);

            // Mismatched binary-mode filename must be rejected before invoking docker.
            file_put_contents($checksumFile, "{$hash} *other_backup.dump\n");
            $mismatchBinary = Process::env($env)->run(['bash', $restoreScript, $dumpFile, '--confirm']);
            $this->assertFalse($mismatchBinary->successful());
            $this->assertStringContainsString('does not match dump filename', $mismatchBinary->errorOutput());
            $this->assertFileDoesNotExist($argsLog);

            // Multiple entries must be rejected.
            file_put_contents(
                $checksumFile,
                "{$hash}  ".basename($dumpFile)."\n{$hash}  extra.dump\n",
            );
            $multipleEntries = Process::env($env)->run(['bash', $restoreScript, $dumpFile, '--confirm']);
            $this->assertFalse($multipleEntries->successful());
            $this->assertStringContainsString('must contain exactly one entry', $multipleEntries->errorOutput());
            $this->assertFileDoesNotExist($argsLog);

            // Invalid entry format must be rejected.
            file_put_contents($checksumFile, "not-a-valid-sha256-line\n");
            $invalidFormat = Process::env($env)->run(['bash', $restoreScript, $dumpFile, '--confirm']);
            $this->assertFalse($invalidFormat->successful());
            $this->assertStringContainsString('invalid SHA-256 entry', $invalidFormat->errorOutput());
            $this->assertFileDoesNotExist($argsLog);

            // Valid binary-mode entry succeeds and passes atomic pg_restore flags on --confirm.
            file_put_contents($checksumFile, "{$hash} *".basename($dumpFile)."\n");
            $validConfirm = Process::env($env)->run(['bash', $restoreScript, $dumpFile, '--confirm']);
            $this->assertTrue($validConfirm->successful(), $validConfirm->errorOutput());
            $confirmLog = file_get_contents($argsLog);
            $this->assertIsString($confirmLog);
            $this->assertStringContainsString(
                'pg_restore --clean --if-exists --single-transaction --exit-on-error --no-owner --no-privileges',
                $confirmLog,
            );

            // Valid text-mode entry succeeds and passes --exit-on-error on --verify-only.
            @unlink($argsLog);
            file_put_contents($checksumFile, "{$hash}  ".basename($dumpFile)."\n");
            $validVerify = Process::env($env)->run(['bash', $restoreScript, $dumpFile, '--verify-only']);
            $this->assertTrue($validVerify->successful(), $validVerify->errorOutput());
            $verifyLog = file_get_contents($argsLog);
            $this->assertIsString($verifyLog);
            $this->assertStringContainsString(
                'pg_restore --exit-on-error --no-owner --no-privileges',
                $verifyLog,
            );
        } finally {
            File::deleteDirectory($tmpDir);
        }
    }
}
