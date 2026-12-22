<?php

namespace App\Services;

use App\Mail\LicenseIssuedMail;
use App\Models\Group;
use App\Models\License;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Issues license keys directly from the Owner Console.
 *
 * Key format: "TL-" + UUID v4. Raw key is returned ONCE and never persisted
 * or logged. Only the SHA-256 hash is stored in licenses.lemon_key_hash.
 *
 * ValidateLicenseKey middleware looks keys up by the same SHA-256 hash.
 */
class LicenseIssuanceService
{
    private const DEFAULT_SEATS  = ['free' => 1, 'pro' => 1, 'team' => 5, 'enterprise' => 25];
    private const VALID_TIERS    = ['pro', 'team', 'enterprise'];
    private const KEY_PREFIX     = 'TL-';
    private const TIER_PRIORITY  = ['enterprise' => 3, 'team' => 2, 'pro' => 1, 'free' => 0];

    public function __construct(
        private readonly AuditService $audit,
        private readonly TierService $tiers,
    ) {}

    /**
     * @return array{raw_key: string, license: License}
     */
    public function issue(
        User $owner,
        User $recipient,
        string $tier,
        ?Carbon $expiresAt = null,
        ?int $seats = null,
        bool $sendEmail = true,
    ): array {
        $this->assertValidTier($tier);

        $rawKey = $this->generateRawKey();
        $hash   = hash('sha256', $rawKey);

        $license = DB::transaction(function () use ($owner, $recipient, $tier, $expiresAt, $seats, $hash) {
            $license = License::create([
                'user_id'           => $recipient->id,
                'issued_by_user_id' => $owner->id,
                'lemon_key_hash'    => $hash,
                'status'            => 'active',
                'tier'              => $tier,
                'seats'             => $seats ?? self::DEFAULT_SEATS[$tier],
                'expires_at'        => $expiresAt,
            ]);

            // Invariant: every Team-tier license has exactly one manager at issuance time.
            if (in_array($tier, TierService::TEAM_TIERS, true) && ! $recipient->is_owner) {
                Group::createForOwner($recipient);
            }

            $this->reconcile($recipient);

            return $license;
        });

        // Audit log includes ONLY the last 8 hex of the hash — never the raw key.
        $this->audit->log(
            actor: $owner,
            action: 'license.issued',
            target: $recipient,
            metadata: [
                'license_id' => $license->id,
                'tier'       => $tier,
                'seats'      => $license->seats,
                'hash_tail'  => substr($hash, -8),
                'emailed'    => $sendEmail,
            ],
        );

        if ($sendEmail) {
            Mail::to($recipient->email)->queue(new LicenseIssuedMail(
                rawKey:    $rawKey,
                tier:      $tier,
                seats:     $license->seats,
                expiresAt: $expiresAt,
            ));
        }

        return ['raw_key' => $rawKey, 'license' => $license];
    }

    /**
     * Soft revoke — sets status='cancelled', then reconciles tier/permissions to what
     * the user's remaining licenses and team still provide.
     * Never deletes the license row (audit trail).
     */
    public function revoke(User $owner, License $license): void
    {
        if ($license->status === 'cancelled') {
            return;
        }

        $licenseId    = $license->id;
        $lemonKeyHash = $license->lemon_key_hash;

        $downgradedUser = DB::transaction(function () use ($licenseId): ?User {
            $lockedLicense = License::lockForUpdate()->findOrFail($licenseId);

            if ($lockedLicense->status === 'cancelled') {
                return null;
            }

            $lockedLicense->update(['status' => 'cancelled']);

            // Trashed users still hold licenses; revoking must work after an owner deletes the client.
            $user = User::withTrashed()->lockForUpdate()->findOrFail($lockedLicense->user_id);
            $this->reconcile($user);

            return $user;
        });

        if ($downgradedUser === null) {
            return;
        }

        $this->audit->log(
            actor: $owner,
            action: 'license.revoked',
            target: $downgradedUser,
            metadata: [
                'license_id' => $licenseId,
                'hash_tail'  => substr($lemonKeyHash, -8),
            ],
        );
    }

    /**
     * The one place license state becomes `users.tier` and permissions. Tier is the
     * higher of the user's own licenses and what their team provides. The platform
     * owner is never touched.
     *
     * The whole team is recomputed, manager first, when this user manages it or has
     * ever held a team license. Otherwise only the user is, so a manager's hand-set
     * tier survives an ordinary member joining.
     */
    public function reconcile(User $user): void
    {
        DB::transaction(function () use ($user): void {
            $teams = $user->groups()->get()
                ->when(! $this->everHeldTeamLicense($user->id), fn ($groups) => $groups->where('owner_id', $user->id));

            $teams->each(fn (Group $team) => $this->reconcileTeam($team));

            // A member of a team left untouched above, or of none at all.
            if (! $teams->contains(fn (Group $team) => $team->members()->whereKey($user->id)->exists())) {
                $this->applyEntitledTier($user);
                return;
            }

            $user->refresh();
        });
    }

    private function reconcileTeam(Group $team): void
    {
        // Manager first: members without a paying colleague inherit the manager's tier.
        $team->members()->get()
            ->sortByDesc(fn (User $member) => $member->id === $team->owner_id)
            ->each(fn (User $member) => $this->applyEntitledTier($member));
    }

    /** True when a license of theirs, running or ended, may have set their team's tier. */
    public function everHeldTeamLicense(int $userId): bool
    {
        return License::where('user_id', $userId)
            ->purchased()
            ->whereIn('tier', TierService::TEAM_TIERS)
            ->exists();
    }

    /** True when this user's own license is one that covers their team. */
    public function holdsTeamLicense(int $userId): bool
    {
        return in_array($this->highestActiveTier([$userId]), TierService::TEAM_TIERS, true);
    }

    private function applyEntitledTier(User $user): void
    {
        if ($user->is_owner) {
            return;
        }

        $tier  = $this->highestActiveTier([$user->id]);
        $group = $user->team();

        if ($group !== null) {
            $tier = $this->higherTier($tier, $this->teamTierFor($user, $group));
        }

        $user->tier = $tier;
        $this->tiers->syncUser($user);
    }

    private function teamTierFor(User $user, Group $group): string
    {
        $paidByMember = $this->highestActiveTier($group->members()->pluck('users.id')->all());

        if (in_array($paidByMember, TierService::TEAM_TIERS, true)) {
            return $paidByMember;
        }

        // A manager's own stored tier must not justify itself, or it could never lapse.
        return $group->owner_id === $user->id ? 'free' : ($group->owner?->tier ?? 'free');
    }

    /**
     * Highest tier across these users' active purchased licenses.
     *
     * @param list<int> $userIds
     */
    private function highestActiveTier(array $userIds): string
    {
        return License::whereIn('user_id', $userIds)
            ->purchased()
            ->active()
            ->pluck('tier')
            ->reduce(fn (string $best, string $tier) => $this->higherTier($best, $tier), 'free');
    }

    private function higherTier(string $a, string $b): string
    {
        return (self::TIER_PRIORITY[$b] ?? 0) > (self::TIER_PRIORITY[$a] ?? 0) ? $b : $a;
    }

    private function generateRawKey(): string
    {
        // Str::uuid() returns a cryptographically random v4 UUID (128 bits).
        return self::KEY_PREFIX . Str::uuid()->toString();
    }

    private function assertValidTier(string $tier): void
    {
        if (! in_array($tier, self::VALID_TIERS, true)) {
            throw new \InvalidArgumentException("Cannot issue license for tier '{$tier}'. Valid: " . implode(', ', self::VALID_TIERS));
        }
    }
}
