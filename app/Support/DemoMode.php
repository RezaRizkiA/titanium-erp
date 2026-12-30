<?php

namespace App\Support;

use App\Models\User;

class DemoMode
{
    public const PROTECTED_ACCOUNT_MESSAGE = 'This action is disabled for seeded demo accounts in Demo Mode. You may create a new staff account to test this feature.';

    public const SYSTEM_ROLE_LOCKED_MESSAGE = 'System role permissions cannot be modified in Demo Mode. You may create a custom role to test RBAC changes.';

    public const COMPANY_PROFILE_LOCKED_MESSAGE = 'Company profile cannot be modified in Demo Mode.';

    public const PROTECTED_MASTER_CODE_MESSAGE = 'The code for this seeded master record cannot be changed in Demo Mode. You may create a new record to test renaming or deactivation.';

    public const PROTECTED_MASTER_DEACTIVATE_MESSAGE = 'Seeded active master records cannot be deactivated in Demo Mode. You may toggle inactive seeds or newly created records.';

    public const RESET_FLAG_MAX_AGE_SECONDS = 300;

    public static function isEnabled(): bool
    {
        return (bool) config('demo.enabled', false);
    }

    public static function resetFlagPath(): string
    {
        return storage_path('framework/runtime/demo-resetting.json');
    }

    public static function resetLockPath(): string
    {
        return storage_path('framework/runtime/demo-reset.lock');
    }

    public static function isResetInProgress(int $maxAgeSeconds = self::RESET_FLAG_MAX_AGE_SECONDS): bool
    {
        $path = self::resetFlagPath();
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return false;
        }

        $startedAt = null;
        $raw = @file_get_contents($path);

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            if (is_array($decoded) && isset($decoded['started_at']) && is_numeric($decoded['started_at'])) {
                $startedAt = (int) $decoded['started_at'];
            }
        }

        if ($startedAt === null) {
            $mtime = @filemtime($path);

            if ($mtime === false) {
                return false;
            }

            $startedAt = $mtime;
        }

        return (time() - $startedAt) < $maxAgeSeconds;
    }

    public static function isProtectedEmail(?string $email): bool
    {
        if (! self::isEnabled() || $email === null) {
            return false;
        }

        $normalized = self::normalizeEmail($email);

        if ($normalized === '') {
            return false;
        }

        $protectedEmails = array_map(
            static fn (mixed $item): string => self::normalizeEmail((string) $item),
            (array) config('demo.protected_emails', []),
        );

        return in_array($normalized, $protectedEmails, true);
    }

    public static function isProtectedUser(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return self::isProtectedEmail($user->email);
    }

    /**
     * @return list<array{label: string, role: string, email: string, password: string, note: string}>
     */
    public static function loginAccounts(): array
    {
        if (! self::isEnabled()) {
            return [];
        }

        return array_values((array) config('demo.accounts', []));
    }

    public static function isProtectedMasterCode(string $entity, ?string $code): bool
    {
        if (! self::isEnabled() || $code === null) {
            return false;
        }

        $normalized = self::normalizeCode($code);

        if ($normalized === '') {
            return false;
        }

        $protectedCodes = array_map(
            static fn (mixed $item): string => self::normalizeCode((string) $item),
            (array) config("demo.protected_master_codes.{$entity}", []),
        );

        return in_array($normalized, $protectedCodes, true);
    }

    public static function quotaLimit(string $entity): ?int
    {
        if (! self::isEnabled()) {
            return null;
        }

        $limit = config("demo.quotas.{$entity}");

        if (! is_numeric($limit)) {
            return null;
        }

        $intLimit = (int) $limit;

        return $intLimit > 0 ? $intLimit : null;
    }

    public static function lastActiveMessage(string $entityLabel): string
    {
        return "At least one active {$entityLabel} must remain in Demo Mode.";
    }

    public static function quotaExceededMessage(string $entityPlural, int $limit): string
    {
        return "Demo Mode allows a maximum of {$limit} {$entityPlural}.";
    }

    public static function guardMessage(): string
    {
        return self::PROTECTED_ACCOUNT_MESSAGE;
    }

    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private static function normalizeCode(string $code): string
    {
        return mb_strtoupper(trim($code));
    }
}
