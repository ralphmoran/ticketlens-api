<?php

namespace Database\Seeders;

use App\Enums\Permission;
use App\Models\Feature;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the features table and default tier→feature mappings.
 *
 * Bit values match app/Enums/Permission.php; its presets decide the tiers.
 * Insert-only: rows the Owner Panel has changed are never touched. Tier rows
 * are added only for a feature this run creates.
 *
 * Migration 2026_12_22_000001 runs it, so fresh databases need no seeding.
 * A new feature needs a new migration that calls ReferenceDataSeeder.
 * Migrations run this code, so it must work on the schema of 2026_12_22.
 * It never updates users; such a migration must backfill their bits itself.
 */
class FeatureSeeder extends Seeder
{
    private const FEATURES = [
        ['name' => 'schedules',        'bit_value' => 1,   'label' => 'Schedules',         'description' => 'Automated ticket fetch schedules', 'sort_order' => 10],
        ['name' => 'digests',          'bit_value' => 2,   'label' => 'Digests',            'description' => 'Email digest delivery',            'sort_order' => 20],
        ['name' => 'summarize',        'bit_value' => 4,   'label' => 'Summarize',          'description' => 'AI ticket summarization',          'sort_order' => 30],
        ['name' => 'compliance',       'bit_value' => 8,   'label' => 'Compliance',         'description' => 'Compliance export and audit',      'sort_order' => 40],
        ['name' => 'export',           'bit_value' => 16,  'label' => 'Export',             'description' => 'CSV / JSON export',                'sort_order' => 50],
        ['name' => 'multi_account',    'bit_value' => 32,  'label' => 'Multi-Account',      'description' => 'Team seat management',             'sort_order' => 60],
        ['name' => 'savings_analytics','bit_value' => 64,  'label' => 'Savings Analytics',  'description' => 'Token savings dashboard',          'sort_order' => 70],
        ['name' => 'team_manage_members', 'bit_value' => 128, 'label' => 'Team: Manage Members', 'description' => 'Invite and remove team members', 'sort_order' => 80],
        ['name' => 'team_manage_seats',   'bit_value' => 256,  'label' => 'Team: Manage Seats',   'description' => 'Allocate and rotate team seats',                        'sort_order' => 90],
        ['name' => 'workflow_rules',    'bit_value' => 2048, 'label' => 'Workflow Rules',          'description' => 'Stale status detection and workflow automation rules',  'sort_order' => 75],
        ['name' => 'attention_queue',   'bit_value' => 512,  'label' => 'Attention Queue',         'description' => 'Team dev attention queue in Console',                   'sort_order' => 85],
        ['name' => 'team_view_health',  'bit_value' => 1024, 'label' => 'Team: View Health',       'description' => 'Team lead health dashboard (manager-assigned, not a tier preset)', 'sort_order' => 95],
        ['name' => 'recall',            'bit_value' => 4096, 'label' => 'Recall',                  'description' => 'Team knowledge notes — captured, synced, and surfaced back into ticket briefs (owner-assigned per tier or per client, not a tier preset default)', 'sort_order' => 100],
    ];

    public function run(): void
    {
        $existing = Feature::pluck('name')->all();
        $missing  = array_filter(self::FEATURES, fn (array $data) => ! in_array($data['name'], $existing, true));

        // One transaction: a feature left without tier rows would never be repaired.
        DB::transaction(function () use ($missing): void {
            foreach ($missing as $data) {
                $this->createWithTiers($data);
            }
        });

        $this->command?->info('  Features added: ' . count($missing));
    }

    private function createWithTiers(array $data): void
    {
        $feature = Feature::create($data);

        foreach (Permission::tierPresets() as $tier => $preset) {
            if ($preset & $feature->bit_value) {
                DB::table('tier_features')->insertOrIgnore([
                    'tier'       => $tier,
                    'feature_id' => $feature->id,
                ]);
            }
        }
    }
}
