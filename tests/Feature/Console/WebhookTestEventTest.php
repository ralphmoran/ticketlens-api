<?php

namespace Tests\Feature\Console;

use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\WebhookResponseTooLarge;
use App\Services\WebhookUrlGuard;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

class WebhookTestEventTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    private Closure $receiver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(WebhookUrlGuard::class, new WebhookUrlGuard(fn () => ['93.184.216.34']));
        $this->receiver = fn () => Http::response('', 204);
        Http::fake(fn (Request $request) => ($this->receiver)($request));
    }

    private function proUser(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['tier' => 'pro']);
    }

    private function endpoint(User $user, array $attributes = []): WebhookEndpoint
    {
        return WebhookEndpoint::create($attributes + [
            'user_id' => $user->id,
            'url'     => 'https://hooks.example.com/tl',
            'secret'  => self::SECRET,
        ]);
    }

    private function sendTest(User $user, WebhookEndpoint $endpoint)
    {
        return $this->actingAs($user)->post("/console/webhooks/{$endpoint->id}/test");
    }

    public function test_sends_a_signed_fixed_payload_and_reports_success(): void
    {
        $user     = $this->proUser();
        $endpoint = $this->endpoint($user);

        $this->sendTest($user, $endpoint)->assertRedirect()->assertSessionHas('webhook_test_result', [
            'id' => $endpoint->id, 'ok' => true, 'message' => 'Test delivered: HTTP 204.',
        ]);

        Http::assertSent(function (Request $request) use ($endpoint) {
            $stamp = $request->header('TicketLens-Timestamp')[0] ?? '';

            return $request->url() === 'https://hooks.example.com/tl'
                && $request['event'] === 'webhook.test'
                && $request['data'] === ['endpoint_id' => $endpoint->id]
                && ($request->header('TicketLens-Signature')[0] ?? null) === 'sha256=' . hash_hmac('sha256', $stamp . '.' . $request->body(), self::SECRET);
        });
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $user->id, 'action' => 'webhook_endpoint.tested']);
    }

    public function test_reports_the_failure_reason_without_the_response_body(): void
    {
        $this->receiver = fn () => Http::response('internal secret', 500);
        $user           = $this->proUser();

        $this->sendTest($user, $this->endpoint($user))->assertSessionHas(
            'webhook_test_result',
            fn (array $result) => $result['ok'] === false && $result['message'] === 'Test failed: HTTP 500.',
        );
    }

    public function test_unexpected_errors_are_logged_without_their_message(): void
    {
        $this->receiver = fn () => throw new LogicException('https://hooks.example.com/tl?token=secret');
        Log::spy();
        $user     = $this->proUser();
        $endpoint = $this->endpoint($user);

        $this->sendTest($user, $endpoint);

        Log::shouldHaveReceived('warning')->once()->with(
            'Webhook send failed unexpectedly.',
            ['endpoint_id' => $endpoint->id, 'exception' => LogicException::class],
        );
    }

    public function test_never_changes_stored_delivery_state(): void
    {
        $user     = $this->proUser();
        $endpoint = $this->endpoint($user, ['failure_count' => 3]);
        $endpoint->recordAttemptFailure('timeout');

        foreach ([204, 500] as $status) {
            $this->receiver = fn () => Http::response('', $status);
            $this->sendTest($user, $endpoint);
        }

        $fresh = $endpoint->fresh();
        $this->assertSame(3, $fresh->failure_count);
        $this->assertSame('timeout', $fresh->last_failure_reason);
        $this->assertNull($fresh->last_delivered_at);
        $this->assertNull($fresh->disabled_at);
    }

    public function test_private_resolving_host_sends_nothing(): void
    {
        $this->app->instance(WebhookUrlGuard::class, new WebhookUrlGuard(fn () => ['10.0.0.5']));
        $user = $this->proUser();

        $this->sendTest($user, $this->endpoint($user))->assertSessionHas('webhook_test_result', fn (array $r) => $r['ok'] === false);

        Http::assertNothingSent();
    }

    public function test_another_users_endpoint_is_not_found(): void
    {
        $endpoint = $this->endpoint($this->proUser());

        $this->sendTest($this->proUser(), $endpoint)->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_free_and_suspended_users_send_nothing(): void
    {
        foreach ([['tier' => 'free'], ['suspended_at' => now()]] as $attributes) {
            $user = $this->proUser($attributes);
            $this->sendTest($user, $this->endpoint($user));
        }

        Http::assertNothingSent();
    }

    public function test_disabled_endpoint_is_refused(): void
    {
        $user = $this->proUser();

        $this->sendTest($user, $this->endpoint($user, ['disabled_at' => now()]))
            ->assertSessionHas('webhook_test_result', fn (array $r) => $r['ok'] === false);

        Http::assertNothingSent();
    }

    public function test_is_throttled_after_five_sends_a_minute(): void
    {
        $user     = $this->proUser();
        $endpoint = $this->endpoint($user);

        foreach (range(1, 5) as $i) {
            $this->sendTest($user, $endpoint)->assertRedirect();
        }

        $this->sendTest($user, $endpoint)->assertStatus(429);
        Http::assertSentCount(5);
    }

    public function test_card_props_carry_the_failure_label_and_the_result_flash(): void
    {
        $user     = $this->proUser();
        $endpoint = $this->endpoint($user);
        $endpoint->recordAttemptFailure('http_502');

        $this->actingAs($user)->withSession(['webhook_test_result' => ['id' => $endpoint->id, 'ok' => true, 'message' => 'x']])
            ->get('/console/api-keys')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('webhooks.0.last_failure', 'HTTP 502')
                ->where('flash.webhook_test_result.message', 'x')
                ->missing('webhooks.0.secret'));
    }

    public function test_re_enable_clears_the_failure_reason(): void
    {
        $this->receiver = fn (Request $request) => Http::response(['challenge' => $request['data']['challenge']]);
        $user           = $this->proUser();
        $endpoint       = $this->endpoint($user, ['disabled_at' => now()]);
        $endpoint->recordAttemptFailure('http_500');

        $this->actingAs($user)->post("/console/webhooks/{$endpoint->id}/enable");

        $this->assertNull($endpoint->fresh()->last_failure_reason);
    }

    public function test_handshake_reports_an_oversized_chunked_answer_instead_of_crashing(): void
    {
        $this->receiver = fn () => throw new WebhookResponseTooLarge();

        $this->actingAs($this->proUser())
            ->post('/console/webhooks', ['url' => 'https://big.example.com/x'])
            ->assertSessionHasErrors('url');

        $this->assertSame(0, WebhookEndpoint::count());
    }
}
