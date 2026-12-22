<?php

namespace Tests\Feature\Console;

use App\Enums\Permission;
use App\Models\Group;
use App\Models\GroupInvitation;
use App\Models\License;
use App\Models\User;
use App\Notifications\TeamInvitation;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);
        Notification::fake();
    }

    private function manager(int $seats = 5): User
    {
        $manager = User::factory()->create(['tier' => 'team', 'permissions' => Permission::team() | Permission::teamManagerMask()]);
        Group::createForOwner($manager);
        License::create([
            'user_id' => $manager->id, 'lemon_key_hash' => hash('sha256', "m-{$manager->id}"),
            'status' => 'active', 'tier' => 'team', 'seats' => $seats,
        ]);

        return $manager->fresh();
    }

    private function invite(User $manager, string $email): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($manager)->post('/console/admin/members', ['email' => $email]);
    }

    private function pending(User $manager, User $invitee): GroupInvitation
    {
        $this->invite($manager, $invitee->email)->assertSessionHasNoErrors();

        return GroupInvitation::where('user_id', $invitee->id)->sole();
    }

    private function accept(User $as, GroupInvitation $invitation): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as)->post("/console/invitations/{$invitation->id}/accept");
    }

    public function test_inviting_an_existing_account_changes_nothing_until_accepted(): void
    {
        $invitee = User::factory()->create(['tier' => 'free', 'permissions' => Permission::free()]);
        $manager = $this->manager();

        $this->pending($manager, $invitee);

        $fresh = $invitee->fresh();
        $this->assertSame(['free', Permission::free(), 0], [$fresh->tier, $fresh->permissions, $fresh->groups()->count()]);
        Notification::assertSentTo($invitee, TeamInvitation::class);
    }

    public function test_an_account_created_mid_invite_is_invited_instead_of_failing(): void
    {
        $manager = $this->manager();
        $created = false;
        // Another request commits the same email between the lookup and the insert.
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$created): void {
            if (! $created && str_contains($query->sql, '"email" = ?')) {
                $created = true;
                User::factory()->create(['email' => 'race@example.com']);
            }
        });

        app(\App\Services\MembersService::class)->invite($manager, 'race@example.com');

        $this->assertSame(1, User::where('email', 'race@example.com')->count());
        $this->assertSame(1, GroupInvitation::count());
    }

    public function test_accepting_joins_the_team_once(): void
    {
        $invitee = User::factory()->create(['tier' => 'free']);
        $manager = $this->manager();
        $invitation = $this->pending($manager, $invitee);

        $this->actingAs($invitee)->get("/console/invitations/{$invitation->id}")->assertOk();
        $this->accept($invitee, $invitation)->assertRedirect('/console/dashboard');

        $this->assertSame('team', $invitee->fresh()->tier);
        $this->assertTrue($manager->ownedGroup->members()->where('users.id', $invitee->id)->exists());
        $this->accept($invitee, $invitation)->assertNotFound();
    }

    public function test_only_the_invited_account_can_see_or_accept(): void
    {
        $invitation = $this->pending($this->manager(), User::factory()->create());
        $other = User::factory()->create();

        $this->actingAs($other)->get("/console/invitations/{$invitation->id}")->assertNotFound();
        $this->accept($other, $invitation)->assertNotFound();
        $this->assertSame(0, $other->fresh()->groups()->count());
    }

    public function test_an_expired_invitation_cannot_be_accepted(): void
    {
        $invitee = User::factory()->create();
        $invitation = $this->pending($this->manager(), $invitee);

        $this->travel(8)->days();

        $this->accept($invitee, $invitation)->assertNotFound();
        $this->assertSame(0, $invitee->fresh()->groups()->count());
    }

    public function test_accepting_rechecks_the_seat_limit(): void
    {
        $invitee = User::factory()->create();
        $manager = $this->manager(seats: 2);
        $invitation = $this->pending($manager, $invitee);
        $manager->ownedGroup->members()->attach(User::factory()->create()->id);

        $this->accept($invitee, $invitation)->assertSessionHasErrors('invitation');

        $this->assertSame(0, $invitee->fresh()->groups()->count());
    }

    public function test_an_account_already_in_a_team_cannot_accept_another(): void
    {
        $invitee = User::factory()->create();
        $invitation = $this->pending($this->manager(), $invitee);
        $this->manager()->ownedGroup->members()->attach($invitee->id);

        $this->accept($invitee, $invitation)->assertSessionHasErrors('invitation');

        $this->assertSame(1, $invitee->fresh()->groups()->count());
    }

    public function test_the_platform_owner_and_deleted_accounts_cannot_be_invited(): void
    {
        $owner = User::factory()->create(['is_owner' => true, 'tier' => 'owner', 'permissions' => 0]);
        $deleted = User::factory()->create();
        $deleted->delete();
        $manager = $this->manager();

        $this->invite($manager, $owner->email)->assertSessionHasErrors('email');
        $this->invite($manager, $deleted->email)->assertSessionHasErrors('email');

        $this->assertSame(['owner', 0], [$owner->fresh()->tier, $owner->fresh()->permissions]);
        $this->assertSame(0, GroupInvitation::count());
    }

    public function test_a_manager_sees_and_cancels_only_their_own_invitations(): void
    {
        $manager = $this->manager();
        $invitee = User::factory()->create(['name' => 'Private Name']);
        $invitation = $this->pending($manager, $invitee);

        $this->actingAs($manager)->get('/console/admin/members')->assertInertia(fn ($page) => $page
            ->where('invitations', [['id' => $invitation->id, 'email' => $invitee->email]]));
        $this->actingAs($this->manager())->delete("/console/admin/members/invitations/{$invitation->id}")->assertNotFound();
        $this->actingAs($manager)->delete("/console/admin/members/invitations/{$invitation->id}")->assertRedirect();

        $this->assertSame(0, GroupInvitation::count());
    }

    public function test_removal_takes_back_the_plan_a_leaving_license_holder_shared(): void
    {
        $manager = User::factory()->create(['tier' => 'free']);
        $group = Group::createForOwner($manager);
        $payer = User::factory()->create(['tier' => 'team']);
        $group->members()->attach($payer->id);
        License::create(['user_id' => $payer->id, 'lemon_key_hash' => hash('sha256', 'payer'), 'status' => 'active', 'tier' => 'team', 'seats' => 5]);
        app(\App\Services\LicenseIssuanceService::class)->reconcile($manager);
        $this->assertSame('team', $manager->fresh()->tier);

        app(\App\Services\MembersService::class)->remove($manager, $group, $payer);

        $this->assertSame('free', $manager->fresh()->tier);
        $this->assertSame('team', $payer->fresh()->tier);
        $this->assertNotNull($payer->fresh()->ownedGroup);
    }

    public function test_the_invitation_mail_names_the_inviter_by_email_only(): void
    {
        $invitee = User::factory()->create();
        $manager = $this->manager();
        $manager->update(['name' => '[click](https://example.test)']);
        $invitation = $this->pending($manager, $invitee);

        $mail = (new TeamInvitation($invitation, $manager->email))->toMail($invitee);

        $this->assertStringEndsWith("/console/invitations/{$invitation->id}", $mail->actionUrl);
        $this->assertStringNotContainsString('click](', implode(' ', $mail->introLines));
    }
}
