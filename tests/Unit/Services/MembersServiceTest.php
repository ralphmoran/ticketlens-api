<?php

namespace Tests\Unit\Services;

use App\Exceptions\SeatLimitReached;
use App\Models\Group;
use App\Models\License;
use App\Models\User;
use App\Services\MembersService;
use App\Services\TeamAccessService;
use Database\Seeders\FeatureSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class MembersServiceTest extends TestCase
{
    use RefreshDatabase;

    private MembersService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->service = app(MembersService::class);
    }

    private function makeManagerWithSeats(int $seats): User
    {
        $manager = User::factory()->create(['tier' => 'team', 'permissions' => 511]);
        $group   = Group::create(['name' => 'T', 'owner_id' => $manager->id]);
        $group->members()->attach($manager->id);

        License::create([
            'user_id' => $manager->id,
            'lemon_key_hash' => hash('sha256', "m-{$manager->id}-" . uniqid()),
            'status' => 'active', 'tier' => 'team', 'seats' => $seats,
        ]);

        return $manager->fresh();
    }

    public function test_invite_creates_user_when_email_not_registered(): void
    {
        $manager = $this->makeManagerWithSeats(5);

        $user = $this->service->invite($manager, 'new@example.com', 'New Member');

        $this->assertDatabaseHas('users', ['email' => 'new@example.com', 'name' => 'New Member']);
        $this->assertTrue($manager->ownedGroup->members()->where('users.id', $user->id)->exists());
    }

    public function test_invite_derives_name_from_email_when_omitted(): void
    {
        $manager = $this->makeManagerWithSeats(5);

        $user = $this->service->invite($manager, 'jdoe@example.com');

        $this->assertSame('jdoe', $user->name);
    }

    public function test_invite_dispatches_password_reset_notification(): void
    {
        $manager = $this->makeManagerWithSeats(5);

        $user = $this->service->invite($manager, 'invited@example.com');

        Notification::assertSentTo($user, ResetPassword::class);
    }

    public function test_invite_only_invites_an_existing_account(): void
    {
        $manager = $this->makeManagerWithSeats(5);
        $existing = User::factory()->create(['email' => 'already@example.com']);

        $user = $this->service->invite($manager, 'already@example.com');

        $this->assertSame($existing->id, $user->id);
        $this->assertFalse($manager->ownedGroup->members()->where('users.id', $existing->id)->exists());
        $this->assertSame(1, $manager->ownedGroup->invitations()->count());
    }

    public function test_reinviting_a_plain_existing_user_into_a_team_never_makes_them_a_group_owner(): void
    {
        // Regression lock for backlog #11's tier-restore fix: an ordinary existing
        // user (no license of their own) being re-invited into a team-tier group
        // must land as a plain member — never bootstrapped into owning a group.
        $manager = $this->makeManagerWithSeats(5);
        $existing = User::factory()->create(['email' => 'already@example.com']);

        $this->service->invite($manager, 'already@example.com');
        $this->service->accept($manager->ownedGroup->invitations()->sole(), $existing);

        $fresh = $existing->fresh();
        $this->assertSame('team', $fresh->tier);
        $this->assertSame(\App\Enums\Permission::team(), $fresh->permissions);
        $this->assertNull($fresh->ownedGroup);
    }

    public function test_invite_throws_SeatLimitReached_when_at_capacity(): void
    {
        $manager = $this->makeManagerWithSeats(2);
        // Seats used: manager(1) + 1 extra = 2; license.seats = 2 → at limit.
        $group = $manager->ownedGroup;
        $group->members()->attach(User::factory()->create()->id);

        $this->expectException(SeatLimitReached::class);
        $this->service->invite($manager, 'over@example.com');
    }

    public function test_SeatLimitReached_returns_409_status(): void
    {
        $e = new SeatLimitReached(5);

        $this->assertSame(409, $e->getStatusCode());
    }

    public function test_invited_user_has_unusable_random_password(): void
    {
        $manager = $this->makeManagerWithSeats(5);

        $user = $this->service->invite($manager, 'secure@example.com');

        // Password is hashed; raw cannot be known. But we can assert that a
        // subsequent login with an empty or common password fails.
        $this->assertFalse(\Illuminate\Support\Facades\Hash::check('', $user->fresh()->password));
        $this->assertFalse(\Illuminate\Support\Facades\Hash::check('password', $user->fresh()->password));
    }

    public function test_invite_writes_audit_log(): void
    {
        $manager = $this->makeManagerWithSeats(5);

        $this->service->invite($manager, 'audit@example.com');

        $user = User::where('email', 'audit@example.com')->first();
        $this->assertDatabaseHas('audit_logs', [
            'actor_id'       => $manager->id,
            'target_user_id' => $user->id,
            'action'         => 'team.member_invited',
        ]);
    }

    public function test_invite_inherits_manager_tier(): void
    {
        $manager = $this->makeManagerWithSeats(5);

        $user = $this->service->invite($manager, 'same-tier@example.com');

        $this->assertSame($manager->tier, $user->tier);
    }

    public function test_real_team_manager_invitee_still_gets_team_permissions(): void
    {
        // Regression lock: a real Team-tier manager's invitee must keep
        // getting the full Permission::team() set, unchanged from before.
        $manager = $this->makeManagerWithSeats(5);

        $user = $this->service->invite($manager, 'team-invitee@example.com');

        $this->assertSame(\App\Enums\Permission::team(), $user->permissions);
    }

    public function test_pro_manager_with_team_access_invitee_gets_pro_permissions_not_team(): void
    {
        // A Free/Pro client granted Team Access must never leak the full
        // Team feature set to their invitees — only their own tier's features.
        $this->seed(FeatureSeeder::class);
        $owner = User::factory()->create(['is_owner' => true]);
        $manager = User::factory()->create(['tier' => 'pro', 'permissions' => \App\Enums\Permission::pro()]);
        app(TeamAccessService::class)->grant($owner, $manager, 3);

        $user = $this->service->invite($manager->fresh(), 'pro-invitee@example.com');

        $this->assertSame(\App\Enums\Permission::pro(), $user->permissions);
        $this->assertSame(0, $user->permissions & \App\Enums\Permission::teamManagerMask(), 'invitee must never get manager bits');
    }

    public function test_invite_sets_invited_at_for_new_user(): void
    {
        $manager = $this->makeManagerWithSeats(5);

        $user = $this->service->invite($manager, 'fresh@example.com');

        $this->assertNotNull($user->invited_at);
        $this->assertNull($user->activated_at);
    }

    public function test_invite_does_not_overwrite_invited_at_for_existing_user(): void
    {
        $manager = $this->makeManagerWithSeats(5);
        $existing = User::factory()->create(['email' => 'already@example.com', 'activated_at' => now()->subDays(30)]);

        $user = $this->service->invite($manager, 'already@example.com');

        $this->assertNull($user->invited_at);
        $this->assertNotNull($user->activated_at);
    }

    public function test_resend_sends_password_reset_link(): void
    {
        $manager = $this->makeManagerWithSeats(5);
        $target  = $this->service->invite($manager, 'pending@example.com');
        $this->travel(61)->seconds(); // clear invite()'s own reset-link throttle window
        Notification::fake();

        $this->service->resend($manager, $target, $manager->ownedGroup);

        Notification::assertSentTo($target, ResetPassword::class);
    }

    public function test_resend_returns_broker_status(): void
    {
        $manager = $this->makeManagerWithSeats(5);
        $target  = $this->service->invite($manager, 'pending@example.com');
        $this->travel(61)->seconds();

        $status = $this->service->resend($manager, $target, $manager->ownedGroup);

        $this->assertSame(\Illuminate\Support\Facades\Password::RESET_LINK_SENT, $status);
    }

    public function test_resend_writes_audit_log(): void
    {
        $manager = $this->makeManagerWithSeats(5);
        $target  = $this->service->invite($manager, 'pending@example.com');
        $this->travel(61)->seconds();

        $this->service->resend($manager, $target, $manager->ownedGroup);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id'       => $manager->id,
            'target_user_id' => $target->id,
            'action'         => 'team.invite_resent',
        ]);
    }

    public function test_resend_returns_throttled_status_when_rate_limited(): void
    {
        $manager = $this->makeManagerWithSeats(5);
        // invite() already sent a reset link seconds ago — resending immediately
        // must hit Laravel's throttle window, not silently appear to succeed.
        $target = $this->service->invite($manager, 'pending@example.com');

        $status = $this->service->resend($manager, $target, $manager->ownedGroup);

        $this->assertSame(\Illuminate\Support\Facades\Password::RESET_THROTTLED, $status);
    }

    public function test_seat_cap_uses_the_addon_license_not_whichever_is_latest(): void
    {
        // A Pro manager can hold two active licenses at once: their real Pro
        // license (seats=1, from an earlier purchase) and the Team Access
        // addon license (seats=3, granted afterward). The seat cap must key
        // off the addon license, not an arbitrary "latest row" pick.
        $this->seed(FeatureSeeder::class);
        $owner = User::factory()->create(['is_owner' => true]);
        $manager = User::factory()->create(['tier' => 'pro']);
        License::create([
            'user_id' => $manager->id,
            'lemon_key_hash' => hash('sha256', 'real-pro-key'),
            'status' => 'active', 'tier' => 'pro', 'seats' => 1,
        ]);
        app(TeamAccessService::class)->grant($owner, $manager->fresh(), 3);
        $manager = $manager->fresh();

        // seats=3: manager(1) + 1 invite should succeed, a 3rd invite should not.
        $this->service->invite($manager, 'first@example.com');
        $this->service->invite($manager, 'second@example.com');

        $this->expectException(SeatLimitReached::class);
        $this->service->invite($manager, 'third@example.com');
    }
}
