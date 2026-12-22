<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\Feature;
use App\Models\Group;
use App\Models\User;
use App\Services\PermissionService;
use App\Services\TeamAccessService;
use App\Services\TierService;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Team-manager bits follow the group owner's tier; role features are never tier features. */
class TeamRoleSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);
    }

    private function groupOwner(string $tier, int $permissions = 0): User
    {
        $user = User::factory()->create(['tier' => $tier, 'permissions' => $permissions]);
        Group::createForOwner($user);

        return $user;
    }

    private function managerBits(User $user): int
    {
        return $user->fresh()->permissions & Permission::teamManagerMask();
    }

    public static function tiers(): array
    {
        $managerBits = Permission::teamManagerMask();

        return [
            'free'       => ['free', 0],
            'pro'        => ['pro', 0],
            'team'       => ['team', $managerBits],
            'enterprise' => ['enterprise', $managerBits],
        ];
    }

    #[DataProvider('tiers')]
    public function test_sync_user_sets_manager_bits_by_tier(string $tier, int $expected): void
    {
        $user = $this->groupOwner($tier, Permission::teamManagerMask());

        app(TierService::class)->syncUser($user);

        $this->assertSame($expected, $this->managerBits($user));
    }

    #[DataProvider('tiers')]
    public function test_bulk_sync_sets_manager_bits_by_tier(string $tier, int $expected): void
    {
        $user = $this->groupOwner($tier, Permission::teamManagerMask());

        app(TierService::class)->syncAllForTier($tier);

        $this->assertSame($expected, $this->managerBits($user));
    }

    public function test_grant_based_manager_access_lasts_exactly_as_long_as_the_grant(): void
    {
        $owner  = User::factory()->create(['is_owner' => true]);
        $client = User::factory()->create(['tier' => 'pro', 'permissions' => Permission::pro()]);
        app(TeamAccessService::class)->grant($owner, $client, 3, now()->addDay());
        app(TierService::class)->syncUser($client);

        $this->actingAs($client->fresh())->get('/console/admin/members')->assertOk();

        $this->travel(2)->days();
        app()->call([new \App\Jobs\RevokeExpiredGrantsJob, 'handle']);

        $this->assertSame(0, app(PermissionService::class)->effective($client->fresh()) & Permission::teamManagerMask());
        $this->actingAs($client->fresh())->get('/console/admin/members')->assertRedirect('/console/dashboard');
    }

    public static function roleFeatures(): array
    {
        return [
            'manage members' => ['team_manage_members'],
            'manage seats'   => ['team_manage_seats'],
            'view health'    => ['team_view_health'],
        ];
    }

    #[DataProvider('roleFeatures')]
    public function test_role_features_cannot_be_added_to_a_tier(string $name): void
    {
        $owner   = User::factory()->create(['is_owner' => true]);
        $feature = Feature::where('name', $name)->firstOrFail();

        $this->actingAs($owner)
            ->post('/console/owner/tiers/pro/features', ['feature_id' => $feature->id])
            ->assertStatus(422);

        $this->assertSame(0, DB::table('tier_features')->where('feature_id', $feature->id)->count());
    }

    public function test_tier_matrix_lists_every_feature_except_role_features(): void
    {
        $owner    = User::factory()->create(['is_owner' => true]);
        $expected = Feature::whereNotIn('name', array_column(self::roleFeatures(), 0))->orderBy('sort_order')->pluck('name')->all();

        $this->actingAs($owner)->get('/console/owner/tiers')->assertInertia(
            fn ($page) => $page->where('features', fn ($features) => collect($features)->pluck('name')->all() === $expected),
        );
    }

    public function test_a_stored_tier_row_never_grants_manager_bits(): void
    {
        $feature = Feature::where('name', 'team_manage_members')->firstOrFail();
        DB::table('tier_features')->insert(['tier' => 'pro', 'feature_id' => $feature->id]);
        $user = $this->groupOwner('pro');

        app(TierService::class)->syncUser($user);

        $this->assertSame(0, $this->managerBits($user));
    }

    public static function promotions(): array
    {
        $managerBits = Permission::teamManagerMask();

        return [
            'team member'       => ['team', 302, $managerBits],
            'enterprise member' => ['enterprise', 302, $managerBits],
            'free member'       => ['free', 422, 0],
            'pro member'        => ['pro', 422, 0],
        ];
    }

    #[DataProvider('promotions')]
    public function test_manager_role_moves_only_to_a_member_on_a_team_tier(string $tier, int $status, int $bits): void
    {
        $manager = $this->groupOwner('team', Permission::team() | Permission::teamManagerMask());
        $member  = User::factory()->create(['tier' => $tier, 'permissions' => 0]);
        $group   = $manager->fresh()->ownedGroup;
        $group->members()->attach($member->id);

        $this->actingAs($manager->fresh())
            ->post("/console/admin/members/{$member->id}/promote")
            ->assertStatus($status);

        $this->assertSame($bits, $this->managerBits($member));
        $this->assertSame($bits === 0 ? $manager->id : $member->id, $group->fresh()->owner_id);
    }
}
