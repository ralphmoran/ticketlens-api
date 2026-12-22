<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DevSeeder;
use Database\Seeders\DevSnapshotSeeder;
use Database\Seeders\OwnerRecoverySeeder;
use Database\Seeders\SimulateAccountsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Accounts with a publicly known password exist only where the environment is
 * explicitly local or testing. Every other name, including unset-looking or
 * misspelt ones, must be refused before anything is written.
 */
class DefaultAccountsGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // SimulateAccountsSeeder writes a token file; keep it out of the real storage/.
        $this->storage = sys_get_temp_dir() . '/tl-guard-' . bin2hex(random_bytes(6));
        File::makeDirectory($this->storage . '/app', 0700, true);
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public static function nonLocalEnvironments(): array
    {
        return [
            'production'  => ['production'],
            'staging'     => ['staging'],
            'prod'        => ['prod'],
            'capitalised' => ['Local'],
            'empty'       => [''],
        ];
    }

    public static function localEnvironments(): array
    {
        return ['local' => ['local'], 'testing' => ['testing']];
    }

    public static function devSeeders(): array
    {
        $cases = [];

        foreach ([DevSeeder::class, SimulateAccountsSeeder::class] as $seeder) {
            foreach (self::nonLocalEnvironments() as $name => [$environment]) {
                $cases[class_basename($seeder) . " in {$name}"] = [$seeder, $environment];
            }
        }

        return $cases;
    }

    #[DataProvider('devSeeders')]
    public function test_dev_seeders_refuse_outside_local_and_write_nothing(string $seeder, string $environment): void
    {
        $this->useEnvironment($environment);
        // FeatureSeeder writes through updateOrInsert, so an emptied table shows any write.
        DB::table('tier_features')->delete();

        $this->assertThrows(fn () => $this->seed($seeder), \RuntimeException::class, 'local and testing');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('tier_features', 0);
    }

    #[DataProvider('localEnvironments')]
    public function test_dev_seeders_run_in_local_and_testing(string $environment): void
    {
        $this->useEnvironment($environment);

        $this->seed(DevSeeder::class);
        $this->seed(SimulateAccountsSeeder::class);
        $this->seed(DevSnapshotSeeder::class);

        $this->assertGreaterThan(0, DB::table('triage_snapshots')->count());
        $this->assertDatabaseHas('users', ['email' => 'free@test.local']);
        $this->assertDatabaseHas('users', ['email' => 'free@sim-1.local']);
    }

    #[DataProvider('nonLocalEnvironments')]
    public function test_snapshot_seeder_refuses_outside_local_and_deletes_nothing(string $environment): void
    {
        $this->useEnvironment($environment);
        DB::table('usage_logs')->insert([
            'user_id'     => User::factory()->create()->id,
            'action'      => 'triage_push',
            'tokens_used' => 1,
            'created_at'  => now(),
        ]);

        $this->assertThrows(fn () => $this->seed(DevSnapshotSeeder::class), \RuntimeException::class, 'local and testing');

        $this->assertDatabaseCount('usage_logs', 1);
    }

    #[DataProvider('nonLocalEnvironments')]
    public function test_owner_seeder_refuses_default_credentials_outside_local(string $environment): void
    {
        $this->useEnvironment($environment);
        $this->useDefaultOwnerCredentials();

        $this->assertThrows(fn () => $this->seed(OwnerRecoverySeeder::class), \RuntimeException::class, 'OWNER_PASSWORD');

        $this->assertDatabaseCount('users', 0);
    }

    #[DataProvider('localEnvironments')]
    public function test_owner_seeder_accepts_default_credentials_in_local_and_testing(string $environment): void
    {
        $this->useEnvironment($environment);
        $this->useDefaultOwnerCredentials();

        $this->seed(OwnerRecoverySeeder::class);

        $this->assertDatabaseHas('users', ['email' => OwnerRecoverySeeder::DEFAULT_EMAIL, 'is_owner' => true]);
    }

    /** The reset deletes data, so real owner credentials do not unlock it either. */
    #[DataProvider('nonLocalEnvironments')]
    public function test_reset_refuses_outside_local_and_wipes_nothing(string $environment): void
    {
        $this->useEnvironment($environment);
        config(['owner.email' => 'boss@example.com', 'owner.password' => 'a-long-secret']);
        $owner = User::factory()->create(['is_owner' => true, 'password' => 'the-real-one']);
        User::factory()->count(3)->create();

        // No --force: an unexpected confirmation question would fail the test.
        $this->artisan('db:reset-to-owner')
            ->expectsOutputToContain('local and testing')
            ->assertFailed();

        $this->assertDatabaseCount('users', 4);
        $this->assertTrue(Hash::check('the-real-one', $owner->fresh()->password));
    }

    #[DataProvider('localEnvironments')]
    public function test_reset_runs_in_local_and_testing(string $environment): void
    {
        $this->useEnvironment($environment);
        User::factory()->count(3)->create();

        $this->artisan('db:reset-to-owner', ['--force' => true])->assertSuccessful();

        $this->assertDatabaseCount('users', 1);
    }

    public static function ownersBeforeReset(): array
    {
        return ['no owner' => [null], 'stale owner row' => ['stale'], 'soft-deleted owner' => ['trashed']];
    }

    /** The command runs the seeder with models guarded, unlike db:seed. */
    #[DataProvider('ownersBeforeReset')]
    public function test_reset_always_ends_with_a_complete_owner(?string $ownerBefore): void
    {
        config(['owner.email' => 'boss@example.com', 'owner.password' => 'a-long-secret']);
        User::factory()->count(2)->create();

        if ($ownerBefore !== null) {
            User::factory()->unverified()->create(['is_owner' => true, 'tier' => 'free', 'permissions' => 7, 'email' => 'boss@example.com']);
        }

        if ($ownerBefore === 'trashed') {
            // Model events forbid this, so only direct SQL can leave such a row.
            DB::table('users')->where('is_owner', true)->update(['deleted_at' => now()]);
        }

        $this->artisan('db:reset-to-owner', ['--force' => true])->assertSuccessful();

        $owner = User::sole();
        $this->assertTrue($owner->is_owner);
        $this->assertSame('boss@example.com', $owner->email);
        $this->assertSame('owner', $owner->tier);
        $this->assertSame(0, $owner->permissions);
        $this->assertNotNull($owner->email_verified_at);
        $this->assertTrue(Hash::check('a-long-secret', $owner->password));
    }

    /** artisan's --env changes the detected environment, never the configured one. */
    #[DataProvider('localEnvironments')]
    public function test_the_env_flag_does_not_unlock_default_accounts(string $flag): void
    {
        $this->useEnvironment('production');
        $this->app->detectEnvironment(fn () => $flag);
        $this->useDefaultOwnerCredentials();

        foreach ([DevSeeder::class, DevSnapshotSeeder::class, SimulateAccountsSeeder::class, OwnerRecoverySeeder::class] as $seeder) {
            $this->assertThrows(fn () => $this->seed($seeder), \RuntimeException::class, 'local and testing');
        }

        $this->artisan('db:reset-to-owner', ['--force' => true])->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    private function useEnvironment(string $environment): void
    {
        config(['app.env' => $environment]);
    }

    private function useDefaultOwnerCredentials(): void
    {
        config([
            'owner.email'    => OwnerRecoverySeeder::DEFAULT_EMAIL,
            'owner.password' => OwnerRecoverySeeder::DEFAULT_PASSWORD,
        ]);
    }
}
