<?php

namespace App\Services;

use App\Enums\Permission;
use App\Exceptions\SeatLimitReached;
use App\Models\Group;
use App\Models\GroupInvitation;
use App\Models\License;
use App\Models\User;
use App\Notifications\TeamInvitation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Team membership: invite, accept, remove.
 *
 * A new email gets an account at once, and the password-reset email is the
 * invitation. An existing account is only invited: nothing on it changes until
 * its holder accepts.
 *
 * Seat-limit enforcement is at service layer (bypass-proof). UI advisory
 * check is in Admin/Members.vue.
 */
class MembersService
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly LicenseIssuanceService $licenses,
        private readonly SseEventService $events,
    ) {}

    public function invite(User $manager, string $email, ?string $name = null): User
    {
        $group    = $manager->ownedGroup;
        $existing = User::withTrashed()->where('email', $email)->first();

        if ($existing?->trashed() || $existing?->is_owner) {
            throw ValidationException::withMessages(['email' => 'This email cannot be invited.']);
        }

        if ($existing !== null && $group->members()->where('users.id', $existing->id)->exists()) {
            return $existing;
        }

        $write = function () use ($manager, $group, $email, $name, $existing): array {
            // Every membership change locks the group first, so seat counts cannot race
            // and the transactions cannot deadlock each other.
            Group::whereKey($group->id)->lockForUpdate()->first();
            $this->assertFreeSeat($group, $manager);

            $user       = $existing ?? $this->createMember($group, $email, $name);
            $invitation = $existing === null ? null : GroupInvitation::updateOrCreate(
                ['group_id' => $group->id, 'user_id' => $existing->id],
                ['expires_at' => now()->addDays(GroupInvitation::VALID_DAYS)],
            );

            $this->audit->log(
                actor: $manager,
                action: 'team.member_invited',
                target: $user,
                metadata: ['group_id' => $group->id, 'email' => $email],
            );

            return [$user, $invitation];
        };

        try {
            [$user, $invitation] = DB::transaction($write, attempts: 3);
        } catch (UniqueConstraintViolationException $e) {
            // Another request created this account after the lookup: start over and treat it as existing.
            if ($existing !== null || ! User::withTrashed()->where('email', $email)->exists()) {
                throw $e;
            }

            return $this->invite($manager, $email, $name);
        }

        // Mail goes out after the commit, so a slow server never holds the seat lock.
        $invitation === null
            ? Password::broker()->sendResetLink(['email' => $user->email])
            : $user->notify(new TeamInvitation($invitation, $manager->email));

        return $user;
    }

    /** Joins the invited account to the team. The caller checks the invitation is theirs and open. */
    public function accept(GroupInvitation $invitation, User $user): void
    {
        $group = DB::transaction(function () use ($invitation, $user): Group {
            $group = Group::lockForUpdate()->findOrFail($invitation->group_id);

            // Serialises two accepts by one person into different teams.
            User::whereKey($user->id)->lockForUpdate()->first();

            // One team per person: User::team() assumes it.
            if ($user->groups()->exists() || $user->isTeamManager()) {
                throw ValidationException::withMessages(['invitation' => 'You already belong to a team, or own one.']);
            }

            try {
                $this->assertFreeSeat($group, $group->owner);
            } catch (SeatLimitReached) {
                throw ValidationException::withMessages(['invitation' => 'This team has no free seat. Ask its manager.']);
            }

            // Single use, also when two requests race.
            abort_unless(GroupInvitation::whereKey($invitation->id)->delete() === 1, 404);

            $group->members()->attach($user->id);
            $this->licenses->reconcile($user);

            $this->audit->log(
                actor: $user,
                action: 'team.invitation_accepted',
                target: $user,
                metadata: ['group_id' => $group->id],
            );

            return $group;
        }, attempts: 3);

        $this->events->membersChanged($group->id);
    }

    /** Removes a member and drops whatever the team gave them. The caller checks membership. */
    public function remove(User $actor, Group $group, User $user, ?string $ipAddress = null): void
    {
        DB::transaction(function () use ($group, $user): void {
            Group::whereKey($group->id)->lockForUpdate()->first();
            $group->members()->detach($user->id);
            // Locked so a concurrent license change for this user cannot be lost.
            $locked = User::lockForUpdate()->findOrFail($user->id);
            // Clear the lead bit so a re-invited member does not inherit it.
            $locked->permissions &= ~Permission::teamLeadMask();
            $locked->save();

            // Their own team license gets them a team of their own, and no longer covers this one.
            if ($this->licenses->holdsTeamLicense($locked->id)) {
                Group::createForOwner($locked);
            }

            $this->licenses->reconcile($locked);

            // Even an ended license may be what the team they leave still runs on.
            $owner = $group->owner()->withTrashed()->first();
            if ($owner !== null && $this->licenses->everHeldTeamLicense($locked->id)) {
                $this->licenses->reconcile($owner);
            }
        }, attempts: 3);

        $this->audit->log(
            actor: $actor,
            action: 'team.member_removed',
            target: $user,
            metadata: ['group_id' => $group->id, 'group_name' => $group->name],
            ipAddress: $ipAddress,
        );

        // After the commit, so a page reloading on the event sees the new roster.
        $this->events->membersChanged($group->id);
    }

    private function assertFreeSeat(Group $group, ?User $manager): void
    {
        $seats = $manager === null ? 0 : (License::seatLicenseFor($manager)?->seats ?? 0);

        if ($group->members()->lockForUpdate()->count() >= $seats) {
            throw new SeatLimitReached($seats);
        }
    }

    private function createMember(Group $group, string $email, ?string $name): User
    {
        $user = User::create([
            'name'     => $name ?: explode('@', $email)[0],
            'email'    => $email,
            'password' => Str::random(64), // unusable — forces reset flow
        ]);
        // Not mass-assignable. The invite link goes to this address, so using it
        // proves ownership and the email is pre-verified.
        $user->email_verified_at = now();
        $user->invited_at        = now();
        $user->save();

        $group->members()->attach($user->id);
        $this->licenses->reconcile($user);

        return $user;
    }

    /**
     * Re-sends the invite/activation email to a pending member. Assumes the
     * caller has already verified $target belongs to $group and is still
     * pending (invited_at set, activated_at null) — this method does not
     * re-check either, matching MembersController's other member actions
     * (destroy/promote), which enforce tenant scope and state at the
     * controller layer. $group is passed in rather than re-derived via
     * $manager->ownedGroup since the controller already resolved it for its
     * own tenant check.
     */
    public function resend(User $manager, User $target, Group $group): string
    {
        $status = Password::broker()->sendResetLink(['email' => $target->email]);

        $this->audit->log(
            actor: $manager,
            action: 'team.invite_resent',
            target: $target,
            metadata: ['group_id' => $group->id, 'status' => $status],
        );

        return $status;
    }
}
