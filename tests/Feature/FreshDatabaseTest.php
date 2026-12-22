<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\CliToken;
use App\Models\Feature;
use App\Models\User;
use App\Services\TeamAccessService;
use App\Services\TierService;
use Database\Seeders\BriefTemplateSeeder;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A database that has only been migrated, as after scripts/deploy.sh.
 * Nothing here may call a seeder before asserting reference rows exist.
 */
class FreshDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private const SYSTEM_SLUGS = ['code-review', 'full', 'quick'];

    private const MIGRATION = 'migrations/2026_12_22_000001_seed_reference_data.php';

    public function test_every_permission_has_its_feature_row(): void
    {
        $rows = Feature::pluck('bit_value')->sort()->values()->all();

        $this->assertSame(array_column(Permission::cases(), 'value'), $rows);
    }

    public function test_tier_permissions_match_the_enum_presets(): void
    {
        foreach (Permission::tierPresets() as $tier => $preset) {
            $this->assertSame($preset, app(TierService::class)->permissionsForTier($tier), $tier);
        }
    }

    public function test_registration_grants_the_free_permissions(): void
    {
        $this->post('/console/register', [
            'name'                  => 'New User',
            'email'                 => 'new@example.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect(route('verification.notice'));

        $this->assertSame(Permission::free(), User::where('email', 'new@example.com')->firstOrFail()->permissions);
    }

    public function test_owner_can_grant_team_access(): void
    {
        $owner     = User::factory()->create(['is_owner' => true, 'tier' => 'owner']);
        $recipient = User::factory()->create(['tier' => 'pro']);

        app(TeamAccessService::class)->grant($owner, $recipient, 5);

        $this->assertSame(2, DB::table('user_feature_grants')->where('user_id', $recipient->id)->count());
    }

    public function test_templates_api_serves_the_system_templates(): void
    {
        $plaintext = 'tl_' . str_repeat('c', 40);
        CliToken::create([
            'user_id'    => User::factory()->create()->id,
            'name'       => 'CLI Token',
            'token_hash' => CliToken::hashToken($plaintext),
        ]);

        $response = $this->withToken($plaintext)->getJson('/v1/templates')->assertOk();

        $this->assertSame(self::SYSTEM_SLUGS, collect($response->json())->pluck('slug')->sort()->values()->all());
    }

    public function test_reseeding_keeps_owner_tier_and_label_edits(): void
    {
        $this->seed(FeatureSeeder::class);
        $feature = Feature::where('name', 'schedules')->firstOrFail();
        DB::table('tier_features')->where(['tier' => 'pro', 'feature_id' => $feature->id])->delete();
        $feature->update(['label' => 'Renamed']);

        $this->seed(FeatureSeeder::class);

        $this->assertDatabaseMissing('tier_features', ['tier' => 'pro', 'feature_id' => $feature->id]);
        $this->assertSame('Renamed', $feature->fresh()->label);
    }

    public function test_reseeding_restores_a_missing_feature_with_its_tiers(): void
    {
        $this->seed(FeatureSeeder::class);
        Feature::where('name', 'recall')->delete();

        $this->seed(FeatureSeeder::class);

        $recall = Feature::where('name', 'recall')->firstOrFail();
        $this->assertSame(
            ['enterprise', 'team'],
            DB::table('tier_features')->where('feature_id', $recall->id)->orderBy('tier')->pluck('tier')->all(),
        );
    }

    public function test_reseeding_templates_never_duplicates_them(): void
    {
        $this->seed(BriefTemplateSeeder::class);
        $this->seed(BriefTemplateSeeder::class);

        $this->assertSame(3, DB::table('brief_templates')->where('is_system', true)->count());
    }

    public function test_reseeding_keeps_owner_edits_to_system_templates(): void
    {
        DB::table('brief_templates')->where('slug', 'full')->update(['name' => 'Renamed']);

        $this->seed(BriefTemplateSeeder::class);

        $this->assertSame('Renamed', DB::table('brief_templates')->where('slug', 'full')->value('name'));
    }

    public function test_owner_template_with_a_system_slug_is_left_alone(): void
    {
        DB::table('brief_templates')->where('slug', 'quick')->delete();
        DB::table('brief_templates')->insert([
            'slug' => 'quick', 'name' => 'Mine', 'sections' => '{}', 'is_system' => false,
        ]);

        $this->seed(BriefTemplateSeeder::class);

        $this->assertSame(
            ['Mine', 'Quick Scan'],
            DB::table('brief_templates')->where('slug', 'quick')->orderBy('name')->pluck('name')->all(),
        );
    }

    public function test_migration_leaves_existing_user_permissions_alone(): void
    {
        $user = User::factory()->create(['tier' => 'pro', 'permissions' => 5]);
        Feature::query()->delete();

        (require database_path(self::MIGRATION))->up();

        $this->assertSame(5, $user->fresh()->permissions);
    }

    public function test_migration_drops_cached_tier_permissions(): void
    {
        foreach (array_keys(Permission::tierPresets()) as $tier) {
            Cache::put("tier_permissions:{$tier}", 0, 300);
        }

        (require database_path(self::MIGRATION))->up();

        foreach (array_keys(Permission::tierPresets()) as $tier) {
            $this->assertFalse(Cache::has("tier_permissions:{$tier}"), $tier);
        }
    }
}
