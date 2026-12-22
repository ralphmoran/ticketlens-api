<?php

namespace App\Providers;

use App\Models\BriefTemplate;
use App\Models\CustomAlertRule;
use App\Models\SlackDigestSchedule;
use App\Policies\BriefTemplatePolicy;
use App\Policies\CustomAlertRulePolicy;
use App\Policies\DigestSchedulePolicy;
use App\Services\LicenseTokenSigner;
use App\Services\SlackService;
use App\Support\LicenseSkipGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SlackService::class, fn () => new SlackService(
            clientId:     (string) config('services.slack.client_id'),
            clientSecret: (string) config('services.slack.client_secret'),
            redirectUri:  (string) config('services.slack.redirect_uri'),
        ));

        $this->app->singleton(LicenseTokenSigner::class, fn () => new LicenseTokenSigner(
            config('services.license_signing.kid'),
            config('services.license_signing.secret_key'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        LicenseSkipGuard::assertSafe((string) config('app.env'), (bool) config('ticketlens.skip_license'));

        Gate::policy(BriefTemplate::class, BriefTemplatePolicy::class);
        Gate::policy(CustomAlertRule::class, CustomAlertRulePolicy::class);
        Gate::policy(SlackDigestSchedule::class, DigestSchedulePolicy::class);

        $this->registerApiRateLimiters();
        $this->registerWebRateLimiters();
    }

    /**
     * Named limiters live here, not in route files: `route:cache` skips those files.
     */
    private function registerApiRateLimiters(): void
    {
        $perMinuteByIp = ['health' => 60, 'api-global' => 120, 'license-act' => 10, 'error-reports' => 10];
        foreach ($perMinuteByIp as $name => $max) {
            RateLimiter::for($name, fn (Request $r) => Limit::perMinute($max)->by($r->ip()));
        }

        $perMinuteByToken = [
            'summarize' => 10, 'schedule' => 5, 'digest' => 20, 'consensus' => 10, 'ai-test' => 5,
            'triage' => 30, 'recall' => 30, 'team-config' => 30, 'recall-settings' => 30, 'profiles' => 30,
        ];
        foreach ($perMinuteByToken as $name => $max) {
            RateLimiter::for($name, fn (Request $r) => Limit::perMinute($max)->by($r->bearerToken() ?: $r->ip()));
        }

        // Public API: quota is per key, not per IP, and scales with the owner's tier.
        RateLimiter::for('public-api', function (Request $r) {
            $key  = $r->attributes->get('api_key');
            $user = $key?->user;

            return Limit::perMinute($user?->is_owner || $user?->tier === 'team' ? 120 : 60)
                ->by('public-api:' . ($key?->id ?? $r->ip()));
        });
    }

    private function registerWebRateLimiters(): void
    {
        // M4: per-email counter supplements the route-level IP throttle (throttle:5,1).
        // Different IPs submitting the same email address are collectively capped at 5/min.
        RateLimiter::for('login-by-email', function (Request $r) {
            $email = $r->input('email');
            $key = $email ? 'login-by-email:' . strtolower($email) : 'login-by-email-ip:' . $r->ip();

            return Limit::perMinute(5)->by($key);
        });

        // Caps registration attempts per email across all IPs (distributed attack mitigation).
        RateLimiter::for('register-by-email', function (Request $r) {
            $email = $r->input('email');
            $key = $email ? 'register-email:' . strtolower($email) : 'register-email-ip:' . $r->ip();

            return Limit::perHour(10)->by($key);
        });

        // Caps reset-link requests per email across all IPs — prevents inbox flooding and token churn.
        RateLimiter::for('reset-by-email', function (Request $r) {
            $email = $r->input('email');
            $key = $email ? 'reset-email:' . strtolower($email) : 'reset-email-ip:' . $r->ip();

            return Limit::perHour(3)->by($key);
        });

        // The contact form is public and sends real mail: cap per IP, per email, and globally per day.
        RateLimiter::for('enterprise-contact', fn (Request $r) => [
            Limit::perMinute(5)->by('enterprise-contact-ip:' . $r->ip()),
            Limit::perHour(3)->by('enterprise-contact-email:' . strtolower((string) $r->input('email', $r->ip()))),
            Limit::perDay(200)->by('enterprise-contact-global'),
        ]);
    }
}
