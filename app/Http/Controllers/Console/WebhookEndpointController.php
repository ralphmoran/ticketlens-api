<?php

namespace App\Http\Controllers\Console;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\AuditService;
use App\Services\WebhookFailureReason;
use App\Services\WebhookSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class WebhookEndpointController extends Controller
{
    public function __construct(
        private readonly WebhookSender $sender,
        private readonly AuditService $audit,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['url' => ['required', 'string', 'max:2048']]);

        if ($user->webhookEndpoints()->count() >= WebhookEndpoint::MAX_PER_USER) {
            throw ValidationException::withMessages(['url' => $this->capMessage()]);
        }

        $secret = 'whsec_' . Str::random(40);

        $this->verifyOwnership($data['url'], $secret);

        // Row lock serialises concurrent creates so the endpoint cap cannot be raced.
        $endpoint = DB::transaction(function () use ($user, $data, $secret) {
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($user->webhookEndpoints()->count() >= WebhookEndpoint::MAX_PER_USER) {
                throw ValidationException::withMessages(['url' => $this->capMessage()]);
            }

            return $user->webhookEndpoints()->create(['url' => $data['url'], 'secret' => $secret]);
        });

        $this->audit->logFromRequest($request, 'webhook_endpoint.created', null, null, null, ['endpoint_id' => $endpoint->id]);

        // Flash the signing secret once; it is only ever shown here.
        return redirect()->back()->with('webhook_secret_generated', $secret);
    }

    public function enable(Request $request, int $id): RedirectResponse
    {
        $endpoint = $request->user()->webhookEndpoints()->findOrFail($id);

        // Ownership is proven again: the domain may have changed hands while the endpoint was disabled.
        $this->verifyOwnership($endpoint->url, $endpoint->secret, 'enable');
        $endpoint->reEnable();

        $this->audit->logFromRequest($request, 'webhook_endpoint.enabled', null, null, null, ['endpoint_id' => $id]);

        return redirect()->back()->with('success', 'Webhook endpoint re-enabled.');
    }

    /** One signed `webhook.test` send. Reports the outcome and leaves delivery state untouched. */
    public function test(Request $request, int $id): RedirectResponse
    {
        $endpoint = $request->user()->webhookEndpoints()->findOrFail($id);

        // A disabled endpoint's domain may have changed hands: only Re-enable, which re-verifies, may reach it.
        [$ok, $message] = match (true) {
            ! $endpoint->ownerEntitled()    => [false, 'Webhooks are not available for this account.'],
            $endpoint->disabled_at !== null => [false, 'Re-enable this endpoint before sending a test.'],
            default                         => $this->sendTestEvent($request, $endpoint),
        };

        return redirect()->back()->with('webhook_test_result', ['id' => $endpoint->id, 'ok' => $ok, 'message' => $message]);
    }

    /** @return array{bool, string} */
    private function sendTestEvent(Request $request, WebhookEndpoint $endpoint): array
    {
        try {
            $response = $this->sender->send($endpoint->url, $endpoint->secret, 'webhook.test', (string) Str::uuid(), ['endpoint_id' => $endpoint->id]);
            $ok       = $response->successful();
            $code     = WebhookFailureReason::fromStatus($response->status());
        } catch (Throwable $e) {
            $ok   = false;
            $code = WebhookFailureReason::fromThrowable($e);

            if ($code === 'error') {
                // Class only: an exception message can carry the URL and its query tokens.
                Log::warning('Webhook send failed unexpectedly.', ['endpoint_id' => $endpoint->id, 'exception' => $e::class]);
            }
        }

        $this->audit->logFromRequest($request, 'webhook_endpoint.tested', null, null, null, ['endpoint_id' => $endpoint->id, 'result' => $code]);

        $label = WebhookFailureReason::label($code);

        return [$ok, $ok ? "Test delivered: {$label}." : "Test failed: {$label}."];
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $endpoint = $request->user()->webhookEndpoints()->findOrFail($id);
        $endpoint->delete();

        $this->audit->logFromRequest($request, 'webhook_endpoint.deleted', null, null, null, ['endpoint_id' => $id]);

        return redirect()->back()->with('success', 'Webhook endpoint deleted.');
    }

    /**
     * Handshake: the receiver must echo a random challenge from a signed `webhook.verify` event,
     * so an account cannot aim deliveries at a third party that never agreed to receive them.
     */
    private function verifyOwnership(string $url, string $secret, string $errorKey = 'url'): void
    {
        $challenge = Str::random(40);

        try {
            $response = $this->sender->send($url, $secret, 'webhook.verify', (string) Str::uuid(), ['challenge' => $challenge]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$errorKey => $e->getMessage()]);
        } catch (ConnectionException|RequestException|RuntimeException $e) {
            // RuntimeException covers Guzzle transfer errors and an oversized answer with no declared length.
            Log::info('Webhook handshake failed.', ['exception' => $e::class]);
            throw ValidationException::withMessages([$errorKey => 'Could not reach the endpoint to verify it.']);
        }

        if (! $response->successful() || ! hash_equals($challenge, (string) $response->json('challenge'))) {
            throw ValidationException::withMessages([
                $errorKey => 'The endpoint must answer 2xx with JSON {"challenge": "<the challenge it received>"}.',
            ]);
        }
    }

    private function capMessage(): string
    {
        return 'You can have at most ' . WebhookEndpoint::MAX_PER_USER . ' webhook endpoints. Delete one first.';
    }
}
