<?php

namespace Database\Seeders;

use App\Services\TierService;
use Illuminate\Database\Seeder;

/**
 * Every row the app cannot work without. No secrets, safe to re-run.
 * The owner account is separate: see OwnerRecoverySeeder.
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        (new FeatureSeeder)->run();
        (new BriefTemplateSeeder)->run();

        TierService::forgetCachedPermissions();
    }
}
