<?php

namespace Tests\Feature\Console;

use App\Enums\Permission;
use App\Models\User;
use Database\Seeders\FeatureSeeder;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'test-secret';
    private const WEBHOOK_URL    = '/webhooks/lemonsqueezy';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.lemonsqueezy.signing_secret' => self::WEBHOOK_SECRET]);
        // tier_features must be populated for TierService::permissionsForTier() —
        // RefreshDatabase's ephemeral SQLite starts empty, unlike the real dev DB.
        $this->seed(FeatureSeeder::class);
    }

    /** LemonSqueezy sends the bare hex HMAC-SHA256 digest in X-Signature. */
    private function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, self::WEBHOOK_SECRET);
    }

    private function postSigned(array $data): \Illuminate\Testing\TestResponse
    {
        $payload = json_encode($data);

        return $this->postJson(self::WEBHOOK_URL, $data, [
            'X-Signature' => $this->sign($payload),
        ]);
    }

    public function test_webhook_rejects_invalid_signature(): void
    {
        $response = $this->postJson(self::WEBHOOK_URL, ['meta' => ['event_name' => 'subscription_created']], [
            'X-Signature' => 'sha256=invalidsignature',
        ]);

        $response->assertStatus(403);
    }

    public function test_webhook_accepts_the_bare_hex_digest_lemonsqueezy_sends(): void
    {
        $data = ['meta' => ['event_name' => 'order_created']];

        $this->postJson(self::WEBHOOK_URL, $data, ['X-Signature' => $this->sign(json_encode($data))])
            ->assertStatus(200);
    }

    public function test_webhook_still_accepts_a_sha256_prefixed_digest(): void
    {
        $data = ['meta' => ['event_name' => 'order_created']];

        $this->postJson(self::WEBHOOK_URL, $data, ['X-Signature' => 'sha256=' . $this->sign(json_encode($data))])
            ->assertStatus(200);
    }

    public function test_webhook_rejects_everything_when_no_secret_is_configured(): void
    {
        config(['services.lemonsqueezy.signing_secret' => null]);
        $data = ['meta' => ['event_name' => 'order_created']];

        $this->postJson(self::WEBHOOK_URL, $data, ['X-Signature' => $this->sign(json_encode($data))])
            ->assertStatus(403);
    }

    public function test_webhook_rejects_missing_signature(): void
    {
        $response = $this->postJson(self::WEBHOOK_URL, ['meta' => ['event_name' => 'subscription_created']]);

        $response->assertStatus(403);
    }

    public function test_webhook_ignores_non_subscription_events(): void
    {
        $response = $this->postSigned([
            'meta' => ['event_name' => 'order_created'],
        ]);

        $response->assertStatus(200);
    }

    public function test_webhook_activates_pro_subscription(): void
    {
        $user = User::factory()->create(['tier' => 'free', 'permissions' => 64]);

        $data = [
            'meta' => [
                'event_name'  => 'subscription_created',
                'custom_data' => ['user_id' => $user->id],
            ],
            'data' => [
                'attributes' => [
                    'product_name' => 'TicketLens Pro',
                    'user_email'   => $user->email,
                    'identifier'   => 'test-license-key-123',
                ],
            ],
        ];

        $response = $this->postSigned($data);

        $response->assertStatus(200);
        $this->assertDatabaseHas('users', [
            'id'   => $user->id,
            'tier' => 'pro',
        ]);
        $this->assertSame(Permission::pro(), $user->fresh()->permissions, 'permissions bitmask must match the pro tier preset exactly');
    }

    public function test_webhook_deactivates_subscription(): void
    {
        $user = User::factory()->create(['tier' => 'pro', 'permissions' => 71]);

        $data = [
            'meta' => [
                'event_name'  => 'subscription_cancelled',
                'custom_data' => ['user_id' => $user->id],
            ],
            'data' => [
                'attributes' => [
                    'user_email' => $user->email,
                ],
            ],
        ];

        $response = $this->postSigned($data);

        $response->assertStatus(200);
        $this->assertDatabaseHas('users', [
            'id'   => $user->id,
            'tier' => 'free',
        ]);
        $this->assertSame(Permission::free(), $user->fresh()->permissions, 'permissions bitmask must match the free tier preset exactly');
    }

    // --- Owner-target protection ---
    //   The webhook is HMAC-verified but unauthenticated. A replayed valid event
    //   pointing at the owner row would otherwise overwrite the owner sentinel
    //   tier='owner' / permissions=0 with the tier values from the payload.
    //   Owner permissions come from the is_owner flag, not from tier — the
    //   webhook must skip these mutations.

    public function test_webhook_does_not_mutate_owner_on_subscription_created(): void
    {
        $owner = User::factory()->create(['is_owner' => true, 'tier' => 'owner', 'permissions' => 0]);

        $response = $this->postSigned([
            'meta' => [
                'event_name'  => 'subscription_created',
                'custom_data' => ['user_id' => $owner->id],
            ],
            'data' => [
                'attributes' => [
                    'user_email'   => $owner->email,
                    'product_name' => 'Pro',
                    'identifier'   => 'lemon-key-fake',
                ],
            ],
        ]);

        $response->assertStatus(200);
        $fresh = $owner->fresh();
        $this->assertSame('owner', $fresh->tier, 'Owner sentinel tier must not be overwritten by webhook.');
        $this->assertSame(0, $fresh->permissions, 'Owner permissions sentinel must not be overwritten by webhook.');
    }

    public function test_webhook_rejects_user_id_email_mismatch(): void
    {
        $user  = User::factory()->create(['tier' => 'free', 'email' => 'real@example.com']);
        $other = User::factory()->create(['tier' => 'free', 'email' => 'other@example.com']);

        $data = [
            'meta' => [
                'event_name'  => 'subscription_created',
                'custom_data' => ['user_id' => $user->id],
            ],
            'data' => [
                'attributes' => [
                    'product_name' => 'TicketLens Pro',
                    'user_email'   => $other->email, // mismatch
                    'identifier'   => 'lemon-key-xyz',
                ],
            ],
        ];

        $this->postSigned($data)->assertStatus(200);

        // User tier must not have changed — mismatch was rejected.
        $this->assertDatabaseHas('users', ['id' => $user->id, 'tier' => 'free']);
    }

    public function test_webhook_unknown_product_name_does_not_activate_subscription(): void
    {
        $user = User::factory()->create(['tier' => 'free', 'permissions' => 0]);

        Log::shouldReceive('warning')
            ->once()
            ->with('LemonSqueezy webhook: unknown product', \Mockery::type('array'));

        $this->postSigned([
            'meta' => [
                'event_name'  => 'subscription_created',
                'custom_data' => ['user_id' => $user->id],
            ],
            'data' => [
                'attributes' => [
                    'user_email'   => $user->email,
                    'product_name' => 'Starter Plan',
                    'identifier'   => 'lemon-key-fake',
                ],
            ],
        ])->assertStatus(200);

        // Tier must be unchanged — unknown product must not silently activate Pro.
        $this->assertSame('free', $user->fresh()->tier);
        $this->assertSame(0, $user->fresh()->permissions);
    }

    public function test_webhook_reflects_an_owner_customized_tier_feature_set_not_the_hardcoded_preset(): void
    {
        // The owner turns Team Health view on for Team via console/owner/tiers
        // (tier_features), dynamically diverging from the hardcoded
        // Permission::team() composite. TeamViewHealth (1024) is explicitly
        // documented as manager-assigned, never a tier preset default — unlike
        // Recall, which is now baked into team() itself and can't demonstrate
        // this divergence anymore.
        $teamViewHealth = \App\Models\Feature::where('name', 'team_view_health')->firstOrFail();
        \Illuminate\Support\Facades\DB::table('tier_features')->insert(['tier' => 'team', 'feature_id' => $teamViewHealth->id]);

        $user = User::factory()->create(['tier' => 'free', 'permissions' => 64]);

        $this->postSigned([
            'meta' => ['event_name' => 'subscription_created', 'custom_data' => ['user_id' => $user->id]],
            'data' => ['attributes' => ['product_name' => 'TicketLens Team', 'user_email' => $user->email, 'identifier' => 'lemon-key-team']],
        ])->assertStatus(200);

        $fresh = $user->fresh();
        $this->assertSame('team', $fresh->tier);
        $this->assertNotSame(
            0,
            $fresh->permissions & Permission::TeamViewHealth->value,
            'a subscription activation must reflect the owner\'s dynamic tier_features customization, not silently revert to the hardcoded Permission::team() composite',
        );
    }

    public function test_webhook_does_not_mutate_owner_on_subscription_cancelled(): void
    {
        $owner = User::factory()->create(['is_owner' => true, 'tier' => 'owner', 'permissions' => 0]);

        $response = $this->postSigned([
            'meta' => [
                'event_name'  => 'subscription_cancelled',
                'custom_data' => ['user_id' => $owner->id],
            ],
            'data' => ['attributes' => ['user_email' => $owner->email]],
        ]);

        $response->assertStatus(200);
        $fresh = $owner->fresh();
        $this->assertSame('owner', $fresh->tier);
        $this->assertSame(0, $fresh->permissions);
    }

    // --- Team-manager bits follow the subscription tier ---

    private function teamGroupOwner(): User
    {
        $user = User::factory()->create(['tier' => 'team', 'permissions' => Permission::team() | Permission::teamManagerMask()]);
        \App\Models\Group::createForOwner($user);

        return $user;
    }

    private function sendSubscriptionEvent(User $user, string $event, string $product = ''): void
    {
        $this->postSigned([
            'meta' => ['event_name' => $event, 'custom_data' => ['user_id' => $user->id]],
            'data' => ['attributes' => ['user_email' => $user->email, 'product_name' => $product, 'identifier' => 'key-1']],
        ])->assertOk();
    }

    public static function endingEvents(): array
    {
        return [
            'cancelled'         => ['subscription_cancelled', ''],
            'expired'           => ['subscription_expired', ''],
            'moved down a tier' => ['subscription_updated', 'TicketLens Pro'],
        ];
    }

    #[DataProvider('endingEvents')]
    public function test_leaving_the_team_tier_removes_manager_bits(string $event, string $product): void
    {
        $user = $this->teamGroupOwner();

        $this->sendSubscriptionEvent($user, $event, $product);

        $this->assertSame(0, $user->fresh()->permissions & Permission::teamManagerMask());
    }

    public function test_resubscribing_to_team_restores_manager_bits_to_the_group_owner(): void
    {
        $user = $this->teamGroupOwner();

        $this->sendSubscriptionEvent($user, 'subscription_cancelled');
        $this->sendSubscriptionEvent($user, 'subscription_created', 'TicketLens Team');

        $this->assertSame(Permission::teamManagerMask(), $user->fresh()->permissions & Permission::teamManagerMask());
    }
}
