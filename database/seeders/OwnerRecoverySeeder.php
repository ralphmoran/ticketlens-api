<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Break-glass seeder: ensures the platform owner account always exists.
 *
 * Safe to re-run: it creates the owner, or resets the existing row (soft-deleted
 * included) to the configured values. Reads config/owner.php, not env(), so it
 * works under config:cache.
 *
 * Run: php artisan db:seed --class=OwnerRecoverySeeder
 */
class OwnerRecoverySeeder extends Seeder
{
    /** Public defaults; config/owner.php uses them, only local and testing accept them. */
    public const DEFAULT_EMAIL    = 'owner@test.local';
    public const DEFAULT_PASSWORD = 'password';

    public function run(): void
    {
        if (! LocalOnly::allowed()) {
            $this->assertRealCredentials((string) config('owner.email'), (string) config('owner.password'));
        }

        // forceFill: db:reset-to-owner runs this guarded, which would drop is_owner and tier.
        $owner = User::withTrashed()->firstOrNew(['is_owner' => true]);
        $owner->forceFill([
            'name'              => config('owner.name'),
            'email'             => config('owner.email'),
            'password'          => config('owner.password'),
            'tier'              => 'owner',
            'permissions'       => 0,
            'is_owner'          => true,
            'email_verified_at' => now(),
            'deleted_at'        => null,
        ])->save();

        $action = $owner->wasRecentlyCreated ? 'created' : 'verified';

        $this->command?->info(sprintf('  Owner account %s: %s', $action, $owner->email));
    }

    /** The config defaults are public, so only local and testing may be seeded with them. */
    private function assertRealCredentials(string $email, #[\SensitiveParameter] string $password): void
    {
        if (in_array(trim($email), ['', self::DEFAULT_EMAIL], true) || in_array(trim($password), ['', self::DEFAULT_PASSWORD], true)) {
            throw new \RuntimeException('Set OWNER_EMAIL and OWNER_PASSWORD to real values before seeding outside local and testing.');
        }
    }
}
