<?php

namespace App\Support;

use App\Models\User;

class DemoMode
{
    public const PROTECTED_ACCOUNT_MESSAGE = 'This action is disabled for seeded demo accounts in Demo Mode. You may create a new staff account to test this feature.';

    public static function isEnabled(): bool
    {
        return (bool) config('demo.enabled', false);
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

    public static function guardMessage(): string
    {
        return self::PROTECTED_ACCOUNT_MESSAGE;
    }

    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
