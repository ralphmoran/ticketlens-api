<?php

namespace App\Jobs;

use App\Models\License;
use App\Models\User;
use App\Services\AuditService;
use App\Services\LicenseIssuanceService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Downgrades holders of licenses past their end date. License rows are left
 * untouched, so extending the date restores access.
 */
class ExpireLicensesJob implements ShouldQueue
{
    use Queueable;

    public function handle(LicenseIssuanceService $licenses, AuditService $audit): void
    {
        $lapsed = License::query()
            ->where('status', 'active')
            ->purchased()
            ->where('expires_at', '<=', now())
            ->select('user_id');

        // eachById: reconciling changes `tier`, which would skip rows under offset paging.
        // Deleted accounts too: their license may still be covering a team.
        User::withTrashed()
            ->whereIn('id', $lapsed)
            ->where('tier', '!=', 'free')
            ->eachById(function (User $user) use ($licenses, $audit): void {
                $before = $user->tier;
                $licenses->reconcile($user);

                if ($user->tier !== $before) {
                    $audit->log(actor: null, action: 'license.lapsed', target: $user, oldValue: $before, newValue: $user->tier);
                }
            });
    }
}
