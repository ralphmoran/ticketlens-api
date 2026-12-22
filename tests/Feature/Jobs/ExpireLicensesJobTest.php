<?php

namespace Tests\Feature\Jobs;

use App\Enums\Permission;
use App\Jobs\ExpireLicensesJob;
use App\Models\Group;
use App\Models\License;
use App\Models\User;
use App\Services\LicenseIssuanceService;
use Database\Seeders\FeatureSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpireLicensesJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);
    }

    private function license(User $user, string $tier, ?\DateTimeInterface $expiresAt, array $extra = []): License
    {
        static $n = 0;

        return License::create(array_merge([
            'user_id' => $user->id, 'lemon_key_hash' => hash('sha256', 'exp-' . ++$n),
            'status' => 'active', 'tier' => $tier, 'seats' => 5, 'expires_at' => $expiresAt,
        ], $extra));
    }

    private function runJob(): void
    {
        app()->call([new ExpireLicensesJob, 'handle']);
    }

    /** @return array{User, User} manager and licenseless member on a team plan */
    private function team(?\DateTimeInterface $expiresAt): array
    {
        $manager = User::factory()->create(['tier' => 'team', 'permissions' => Permission::team() | Permission::teamManagerMask()]);
        $member = User::factory()->create(['tier' => 'team', 'permissions' => Permission::team() | Permission::teamLeadMask()]);
        Group::createForOwner($manager)->members()->attach($member->id);
        $this->license($manager, 'team', $expiresAt);

        return [$manager, $member];
    }

    public function test_an_ended_license_downgrades_the_holder_and_their_members(): void
    {
        [$manager, $member] = $this->team(now()->subMinute());

        $this->runJob();

        $this->assertSame(['free', 'free'], [$manager->fresh()->tier, $member->fresh()->tier]);
        $this->assertSame(0, $manager->fresh()->permissions & Permission::teamManagerMask());
        $this->assertSame('active', License::sole()->status);
    }

    public function test_a_running_license_keeps_members_and_the_lead_role(): void
    {
        [$manager, $member] = $this->team(now()->addDay());

        app(LicenseIssuanceService::class)->reconcile($manager);

        $this->assertSame('team', $member->fresh()->tier);
        $this->assertSame(Permission::teamLeadMask(), $member->fresh()->permissions & Permission::teamLeadMask());
    }

    public function test_another_running_license_still_counts(): void
    {
        $user = User::factory()->create(['tier' => 'team']);
        $this->license($user, 'team', now()->subMinute());
        $this->license($user, 'pro', null);

        $this->runJob();

        $this->assertSame('pro', $user->fresh()->tier);
    }

    public function test_an_addon_license_grants_no_paid_tier(): void
    {
        $user = User::factory()->create(['tier' => 'pro']);
        $this->license($user, 'pro', now()->subMinute());
        $this->license($user, 'pro', null, ['granted_by_owner_as_addon' => true]);

        $this->runJob();

        $this->assertSame('free', $user->fresh()->tier);
    }

    public function test_extending_the_date_restores_the_tier(): void
    {
        [$manager, $member] = $this->team(now()->subMinute());
        $this->runJob();
        $owner = User::factory()->create(['is_owner' => true, 'tier' => 'owner', 'permissions' => 0]);

        $this->actingAs($owner)->patch('/console/owner/licenses/' . License::sole()->id, ['expires_at' => now()->addMonth()->toDateString()]);

        $this->assertSame(['team', 'team'], [$manager->fresh()->tier, $member->fresh()->tier]);
    }

    public function test_the_platform_owner_is_never_changed(): void
    {
        $owner = User::factory()->create(['is_owner' => true, 'tier' => 'owner', 'permissions' => 0]);
        $this->license($owner, 'pro', now()->subMinute());

        $this->runJob();
        app(LicenseIssuanceService::class)->reconcile($owner);

        $this->assertSame(['owner', 0], [$owner->fresh()->tier, $owner->fresh()->permissions]);
    }

    public function test_the_job_runs_hourly(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->description, ExpireLicensesJob::class));

        $this->assertSame('0 * * * *', $event?->expression);
    }

    public function test_a_members_ended_team_license_stops_covering_the_team(): void
    {
        $manager = User::factory()->create(['tier' => 'free']);
        $payer = User::factory()->create(['tier' => 'free']);
        Group::createForOwner($manager)->members()->attach($payer->id);
        $license = $this->license($payer, 'team', now()->addDay());
        app(LicenseIssuanceService::class)->reconcile($payer);
        $this->assertSame(['team', 'team'], [$manager->fresh()->tier, $payer->fresh()->tier]);

        $license->update(['expires_at' => now()->subMinute()]);
        $this->runJob();

        $this->assertSame(['free', 'free'], [$manager->fresh()->tier, $payer->fresh()->tier]);
    }

    public function test_a_deleted_holders_ended_license_still_downgrades_their_team(): void
    {
        [$manager, $member] = $this->team(now()->subMinute());
        $manager->delete();

        $this->runJob();

        $this->assertSame('free', $member->fresh()->tier);
    }

    public function test_a_lapsed_team_lead_loses_access_and_regains_it_on_renewal(): void
    {
        [$manager, $member] = $this->team(now()->subMinute());
        $permissions = app(\App\Services\PermissionService::class);

        $this->runJob();
        $this->assertFalse($permissions->can($member->fresh(), Permission::teamLeadMask()));

        License::sole()->update(['expires_at' => now()->addMonth()]);
        app(LicenseIssuanceService::class)->reconcile($manager);
        $this->assertTrue($permissions->can($member->fresh(), Permission::teamLeadMask()));
    }

    public function test_a_free_lead_under_team_access_keeps_the_role(): void
    {
        $manager = User::factory()->create(['tier' => 'free']);
        $lead = User::factory()->create(['tier' => 'free', 'permissions' => Permission::teamLeadMask()]);
        Group::createForOwner($manager)->members()->attach($lead->id);
        $this->license($manager, 'free', null, ['granted_by_owner_as_addon' => true]);

        app(\App\Services\TierService::class)->syncUser($lead);

        $this->assertTrue(app(\App\Services\PermissionService::class)->can($lead->fresh(), Permission::teamLeadMask()));
    }

    public function test_removing_a_payer_whose_license_already_ended_downgrades_the_team(): void
    {
        $manager = User::factory()->create(['tier' => 'team']);
        $payer = User::factory()->create(['tier' => 'team']);
        $group = Group::createForOwner($manager);
        $group->members()->attach($payer->id);
        $this->license($payer, 'team', now()->subMinute());

        app(\App\Services\MembersService::class)->remove($manager, $group, $payer);

        $this->assertSame(['free', 'free'], [$manager->fresh()->tier, $payer->fresh()->tier]);
    }

    public function test_removing_an_ended_payer_reaches_a_deleted_managers_team(): void
    {
        $manager = User::factory()->create(['tier' => 'team']);
        $payer = User::factory()->create(['tier' => 'team']);
        $other = User::factory()->create(['tier' => 'team']);
        $group = Group::createForOwner($manager);
        $group->members()->attach([$payer->id, $other->id]);
        $this->license($payer, 'team', now()->subMinute());
        $manager->delete();

        app(\App\Services\MembersService::class)->remove($payer, $group->fresh(), $payer);

        $this->assertSame('free', $other->fresh()->tier);
    }
}
