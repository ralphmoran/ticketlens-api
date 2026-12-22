<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RateLimiterRegistrationTest extends TestCase
{
    private const IP = '127.0.0.1';

    /** @return string[] one "attempts/seconds/key" entry per limit */
    private function limits(string $name, Request $request): array
    {
        $limiter = RateLimiter::limiter($name);
        $this->assertNotNull($limiter, "rate limiter [$name] is not registered");

        return array_map(
            fn ($limit) => "{$limit->maxAttempts}/{$limit->decaySeconds}/{$limit->key}",
            Arr::wrap($limiter($request)),
        );
    }

    private function request(array $input = [], ?string $token = null): Request
    {
        $request = Request::create('/', 'POST', $input);
        if ($token !== null) {
            $request->headers->set('Authorization', "Bearer $token");
        }

        return $request;
    }

    public function test_ip_keyed_limits_are_unchanged(): void
    {
        foreach (['health' => 60, 'api-global' => 120, 'license-act' => 10, 'error-reports' => 10] as $name => $max) {
            $this->assertSame(["$max/60/" . self::IP], $this->limits($name, $this->request(token: 'tok')), $name);
        }
    }

    public function test_token_keyed_limits_are_unchanged(): void
    {
        $expected = [
            'summarize' => 10, 'schedule' => 5, 'digest' => 20, 'consensus' => 10, 'ai-test' => 5,
            'triage' => 30, 'recall' => 30, 'team-config' => 30, 'recall-settings' => 30, 'profiles' => 30,
        ];

        foreach ($expected as $name => $max) {
            $this->assertSame(["$max/60/tok"], $this->limits($name, $this->request(token: 'tok')), $name);
            $this->assertSame(["$max/60/" . self::IP], $this->limits($name, $this->request()), $name);
        }
    }

    public function test_public_api_limit_follows_the_key_owner(): void
    {
        $this->assertSame(['60/60/public-api:' . self::IP], $this->limits('public-api', $this->request()));

        foreach ([['free', false, 60], ['team', false, 120], ['free', true, 120]] as [$tier, $owner, $max]) {
            $request = $this->request();
            $request->attributes->set('api_key', (object) ['id' => 7, 'user' => (object) ['tier' => $tier, 'is_owner' => $owner]]);

            $this->assertSame(["$max/60/public-api:7"], $this->limits('public-api', $request), "$tier owner=$owner");
        }
    }

    public function test_email_keyed_limits_are_unchanged(): void
    {
        $with = $this->request(['email' => 'A@Example.com']);
        $without = $this->request();

        $this->assertSame(['5/60/login-by-email:a@example.com'], $this->limits('login-by-email', $with));
        $this->assertSame(['5/60/login-by-email-ip:' . self::IP], $this->limits('login-by-email', $without));
        $this->assertSame(['10/3600/register-email:a@example.com'], $this->limits('register-by-email', $with));
        $this->assertSame(['10/3600/register-email-ip:' . self::IP], $this->limits('register-by-email', $without));
        $this->assertSame(['3/3600/reset-email:a@example.com'], $this->limits('reset-by-email', $with));
        $this->assertSame(['3/3600/reset-email-ip:' . self::IP], $this->limits('reset-by-email', $without));
        $this->assertSame(
            ['5/60/enterprise-contact-ip:' . self::IP, '3/3600/enterprise-contact-email:a@example.com', '200/86400/enterprise-contact-global'],
            $this->limits('enterprise-contact', $with),
        );
    }

    public function test_every_named_throttle_is_registered_when_routes_are_cached(): void
    {
        $path = sys_get_temp_dir() . '/tl-routes-' . getmypid() . '.php';
        $_ENV['APP_ROUTES_CACHE'] = $_SERVER['APP_ROUTES_CACHE'] = $path;

        try {
            $this->artisan('route:cache')->assertSuccessful();
            $this->refreshApplication();
            $this->assertTrue($this->app->routesAreCached(), 'the app must boot from the cached routes');

            $names = [];
            foreach (Route::getRoutes() as $route) {
                foreach ($route->gatherMiddleware() as $middleware) {
                    if (is_string($middleware) && preg_match('/^throttle:(?!\d)([^,]+)$/', $middleware, $m)) {
                        $names[$m[1]] = true;
                    }
                }
            }

            $this->assertCount(19, $names);
            foreach (array_keys($names) as $name) {
                $this->assertNotNull(RateLimiter::limiter($name), "rate limiter [$name] is lost under route:cache");
            }
            $this->getJson('/v1/health')->assertOk();
        } finally {
            unset($_ENV['APP_ROUTES_CACHE'], $_SERVER['APP_ROUTES_CACHE']);
            @unlink($path);
        }
    }
}
