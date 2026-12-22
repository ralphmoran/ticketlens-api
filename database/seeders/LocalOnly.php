<?php

namespace Database\Seeders;

/**
 * Publicly known passwords, throwaway data and destructive resets belong only
 * where the environment is explicitly local or testing. Any other name is refused, including staging,
 * empty and misspelt ones.
 */
final class LocalOnly
{
    public static function allowed(): bool
    {
        // Configured value on purpose: artisan's --env flag overrides app()->environment().
        return in_array(config('app.env'), ['local', 'testing'], true);
    }

    /** For seeders that have no safe use anywhere else. */
    public static function assertAllowed(): void
    {
        if (! self::allowed()) {
            throw new \RuntimeException('Dev seeders run only in local and testing environments.');
        }
    }
}
