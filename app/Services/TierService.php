<?php

namespace App\Services;

use App\Enums\Permission;
use App\Models\Feature;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TierService
{
    /** Team plans: they carry team-manager bits, and a member's license covers the team. */
    public const TEAM_TIERS = ['team', 'enterprise'];

    /**
     * Compute the permissions bitmask for a tier from the tier_features table.
     */
    public function permissionsForTier(string $tier): int
    {
        return Cache::remember(self::cacheKey($tier), 300, function () use ($tier): int {
            $bits = DB::table('tier_features')
                ->join('features', 'features.id', '=', 'tier_features.feature_id')
                ->where('tier_features.tier', $tier)
                ->pluck('features.bit_value');

            // Manager bits come from group ownership, never from a tier's feature rows.
            return $bits->reduce(fn (int $carry, int $bit) => $carry | $bit, 0) & ~Permission::teamManagerMask();
        });
    }

    /** For callers that change tier_features outside syncAllForTier(). */
    public static function forgetCachedPermissions(): void
    {
        foreach (array_keys(Permission::tierPresets()) as $tier) {
            Cache::forget(self::cacheKey($tier));
        }
    }

    private static function cacheKey(string $tier): string
    {
        return "tier_permissions:{$tier}";
    }

    /**
     * Set a user's permissions to their tier's current preset.
     * Wrapped in a transaction — caller should not wrap again.
     *
     * Owner accounts are skipped: their permissions are granted by `is_owner=true`
     * (god mode in PermissionService) and must never be coupled to tier mutations.
     *
     * Group owners on a manager tier additionally get teamManagerMask() OR'd in;
     * rank-and-file seats don't. Lower-tier group owners rely on feature grants,
     * so their access ends with the grant.
     */
    public function syncUser(User $user): void
    {
        if ($user->is_owner) {
            return;
        }

        DB::transaction(function () use ($user): void {
            $permissions = $this->permissionsForTier($user->tier);

            if ($user->ownedGroup()->exists()) {
                $permissions |= $this->managerMask($user->tier);
            }

            // The lead role is assigned per person, so re-syncs keep it. PermissionService
            // decides whether it currently grants anything.
            $user->permissions = $permissions | ($user->permissions & Permission::teamLeadMask());
            $user->save();
        });
    }

    /**
     * Bulk-sync all users on a given tier after the tier's feature set changes.
     * Owner rows are excluded — see syncUser().
     *
     * Split into two updates so group owners on a manager tier keep their bits —
     * a single flat UPDATE would strip them whenever an owner edits that tier.
     */
    public function syncAllForTier(string $tier): void
    {
        // Flush stale cache before recomputing — this method is called after tier_features
        // change, so the cached bitmask must not be used.
        Cache::forget(self::cacheKey($tier));
        $permissions       = $this->permissionsForTier($tier);
        $managerPermissions = $permissions | $this->managerMask($tier);

        // Keeps each person's lead bit, which no tier defines.
        $keepingLead = fn (int $bits) => DB::raw(sprintf('(permissions & %d) | %d', Permission::teamLeadMask(), $bits));

        DB::transaction(function () use ($tier, $permissions, $managerPermissions, $keepingLead): void {
            User::where('tier', $tier)
                ->where('is_owner', false)
                ->whereDoesntHave('ownedGroup')
                ->update(['permissions' => $keepingLead($permissions)]);

            User::where('tier', $tier)
                ->where('is_owner', false)
                ->whereHas('ownedGroup')
                ->update(['permissions' => $keepingLead($managerPermissions)]);
        });
    }

    /** Manager bits a group owner on this tier may hold. */
    public function managerMask(string $tier): int
    {
        return in_array($tier, self::TEAM_TIERS, true) ? Permission::teamManagerMask() : 0;
    }
}
