<?php

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

Broadcast::routes(['middleware' => ['web', 'auth', 'verified', 'throttle:20,1']]);

// M4: per-email counter supplements the route-level IP throttle (throttle:5,1).
// Different IPs submitting the same email address are collectively capped at 5/min.
RateLimiter::for('login-by-email', function ($r) {
    $email = $r->input('email');
    $key = $email ? 'login-by-email:' . strtolower($email) : 'login-by-email-ip:' . $r->ip();
    return Limit::perMinute(5)->by($key);
});

// Caps registration attempts per email across all IPs (distributed attack mitigation).
RateLimiter::for('register-by-email', function ($r) {
    $email = $r->input('email');
    $key = $email ? 'register-email:' . strtolower($email) : 'register-email-ip:' . $r->ip();
    return Limit::perHour(10)->by($key);
});

// Caps reset-link requests per email across all IPs — prevents inbox flooding and token churn.
RateLimiter::for('reset-by-email', function ($r) {
    $email = $r->input('email');
    $key = $email ? 'reset-email:' . strtolower($email) : 'reset-email-ip:' . $r->ip();
    return Limit::perHour(3)->by($key);
});

// The form is public and sends real mail: cap per IP, per email, and globally per day.
RateLimiter::for('enterprise-contact', fn ($r) => [
    Limit::perMinute(5)->by('enterprise-contact-ip:' . $r->ip()),
    Limit::perHour(3)->by('enterprise-contact-email:' . strtolower((string) $r->input('email', $r->ip()))),
    Limit::perDay(200)->by('enterprise-contact-global'),
]);

Route::get('/', fn () => response()->file(public_path('landing.html')));
Route::post('/contact/enterprise', \App\Http\Controllers\Web\EnterpriseContactController::class)
    ->middleware('throttle:enterprise-contact');
Route::get('/inertia-test', fn () => inertia('Test'));

// LemonSqueezy webhook (public, HMAC-verified inside controller)
Route::post('/webhooks/lemonsqueezy', [\App\Http\Controllers\Console\LemonSqueezyWebhookController::class, 'handle']);

// Public triage share page — no auth, token scoped to 24h TTL
Route::get('/s/{token}', \App\Http\Controllers\Web\TriageSharePageController::class)
    ->name('triage.share')
    ->middleware('throttle:30,1');

Route::prefix('console')->name('console.')->group(function () {
    // Auth (guest only)
    Route::middleware('guest')->group(function () {
        Route::get('/login', [\App\Http\Controllers\Console\AuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [\App\Http\Controllers\Console\AuthController::class, 'login'])->middleware('throttle:5,1', 'throttle:login-by-email');
        Route::post('/register', [\App\Http\Controllers\Console\AuthController::class, 'register'])->name('register')->middleware('throttle:3,1', 'throttle:register-by-email');
    });

    Route::post('/logout', [\App\Http\Controllers\Console\AuthController::class, 'logout'])
        ->name('logout')
        ->middleware('auth');

    // Idle-warning modal pings this to slide the session lifetime; the request itself is the refresh.
    Route::post('/session/keepalive', fn () => response()->noContent())
        ->name('session.keepalive')
        ->middleware(['auth', 'throttle:30,1']);

    // Suspended account page (public — user is logged out before redirect)
    Route::get('/suspended', fn () => inertia('Console/Suspended'))->name('suspended');

    // Slack OAuth callback — intentionally public: Slack redirects here from a different
    // domain (ngrok / production), so no session cookie is present. Auth context is
    // carried in the encrypted `state` parameter instead.
    Route::get('/slack/callback', [\App\Http\Controllers\Console\SlackOAuthController::class, 'callback'])
        ->name('slack.callback');

    // OAuth popup close page — public, same-origin as the opener (ticketlens.test).
    // The callback (on ngrok) redirects here so window.close() works cross-origin.
    Route::get('/oauth-close', function () {
        $integration = request()->string('integration')->value();
        $status      = request()->string('status')->value();
        $message     = request()->string('message')->value();
        return response()->view('oauth-popup', [
            'success'     => $status === 'success',
            'integration' => $integration,
            'message'     => $message ?: null,
        ]);
    })->name('oauth.close');

    // Console root → redirect to dashboard
    Route::get('/', fn () => redirect()->route('console.dashboard'))->name('index');

    // CLI browser login — user must be authenticated and verified to grant CLI access
    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/auth/cli',        [\App\Http\Controllers\Console\CliAuthController::class, 'show'])->name('auth.cli.show');
        Route::post('/auth/cli',       [\App\Http\Controllers\Console\CliAuthController::class, 'authorize'])->name('auth.cli.authorize');
        Route::get('/auth/cli/switch', [\App\Http\Controllers\Console\CliAuthController::class, 'switchAccount'])->name('auth.cli.switch');
    });

    // Authenticated console routes
    Route::middleware(['auth', 'verified'])->group(function () {
        // Stop impersonation — lives OUTSIDE the `owner` sub-group because during
        // impersonation the session is authed as the target (non-owner). The controller
        // checks the `impersonator_id` session key to authorise.
        Route::delete('/impersonate', [\App\Http\Controllers\Owner\ImpersonationController::class, 'destroy'])
            ->name('impersonate.stop');

        // Public API keys (Pro/Team to create; owners bypass the tier check)
        Route::get('/api-keys', [\App\Http\Controllers\Console\ApiKeyController::class, 'index'])->name('api-keys');
        Route::post('/api-keys', [\App\Http\Controllers\Console\ApiKeyController::class, 'store'])->name('api-keys.store')->middleware(['license.tier:pro', 'throttle:10,1']);
        Route::delete('/api-keys/{id}', [\App\Http\Controllers\Console\ApiKeyController::class, 'destroy'])->name('api-keys.destroy')->middleware('throttle:10,1');
        Route::post('/webhooks', [\App\Http\Controllers\Console\WebhookEndpointController::class, 'store'])->name('webhooks.store')->middleware(['license.tier:pro', 'throttle:10,1']);
        Route::post('/webhooks/{id}/enable', [\App\Http\Controllers\Console\WebhookEndpointController::class, 'enable'])->name('webhooks.enable')->middleware(['license.tier:pro', 'throttle:10,1']);
        Route::post('/webhooks/{id}/test', [\App\Http\Controllers\Console\WebhookEndpointController::class, 'test'])->name('webhooks.test')->middleware(['license.tier:pro', 'throttle:5,1,webhook-test']);
        Route::delete('/webhooks/{id}', [\App\Http\Controllers\Console\WebhookEndpointController::class, 'destroy'])->name('webhooks.destroy')->middleware('throttle:10,1');

        // Dashboard — landing page after login
        Route::get('/dashboard', [\App\Http\Controllers\Console\DashboardController::class, 'index'])->name('dashboard');

        // Analytics — accessible to all authenticated users (Free shows teaser)
        Route::get('/analytics', [\App\Http\Controllers\Console\AnalyticsController::class, 'index'])->name('analytics');

        // Account — accessible to all authenticated users
        Route::get('/account', [\App\Http\Controllers\Console\AccountController::class, 'index'])->name('account');
        Route::patch('/account', [\App\Http\Controllers\Console\AccountController::class, 'update'])->name('account.update')->middleware('throttle:10,1');
        Route::patch('/account/password', [\App\Http\Controllers\Console\AccountController::class, 'updatePassword'])->name('account.password.update')->middleware('throttle:10,1');
        Route::post('/account/cli-token', [\App\Http\Controllers\Console\AccountController::class, 'generateCliToken'])->name('account.cli-token.generate');
        Route::delete('/account/cli-token', [\App\Http\Controllers\Console\AccountController::class, 'revokeCliToken'])->name('account.cli-token.revoke');
        Route::post('/account/avatar', [\App\Http\Controllers\Console\AccountController::class, 'updateAvatar'])->name('account.avatar.update')->middleware('throttle:10,1');
        Route::delete('/account/avatar', [\App\Http\Controllers\Console\AccountController::class, 'destroyAvatar'])->name('account.avatar.destroy')->middleware('throttle:10,1');

        // Behavior — per-user Console preferences (idle-warning timing, modal tone), all tiers
        Route::get('/behavior', [\App\Http\Controllers\Console\BehaviorController::class, 'index'])->name('behavior');
        Route::patch('/behavior', [\App\Http\Controllers\Console\BehaviorController::class, 'update'])->name('behavior.update')->middleware('throttle:10,1');

        // Connections — tracker profile management, all tiers
        $connCtrl = \App\Http\Controllers\Console\ConnectionsController::class;
        Route::get('/connections',                     [$connCtrl, 'index'])->name('connections');
        Route::post('/connections',                    [$connCtrl, 'store'])->name('connections.store');
        Route::put('/connections/{trackerProfile}',    [$connCtrl, 'update'])->name('connections.update');
        Route::delete('/connections/{trackerProfile}', [$connCtrl, 'destroy'])->name('connections.destroy');

        // Upgrade page — shown when permission is denied
        Route::get('/upgrade', [\App\Http\Controllers\Console\UpgradeController::class, 'index'])->name('upgrade');

        // Notification bell — every authenticated user; NotificationService scopes what each sees.
        Route::get('/notifications', [\App\Http\Controllers\Console\NotificationsController::class, 'index'])->name('notifications');

        // Workflow modules (permission-gated)
        Route::middleware('permission:Schedules')->group(function () {
            $ctrl = \App\Http\Controllers\Console\SchedulesController::class;
            Route::get('/schedules',                    [$ctrl, 'index'])->name('schedules');
            Route::post('/schedules',                   [$ctrl, 'store']);
            Route::patch('/schedules/{schedule}',       [$ctrl, 'update']);
            Route::patch('/schedules/{schedule}/toggle',[$ctrl, 'toggle']);
            Route::delete('/schedules/{schedule}',      [$ctrl, 'destroy']);
        });
        Route::get('/digest-history', [\App\Http\Controllers\Console\DigestsController::class, 'index'])
            ->middleware('permission:Digests')->name('digest-history');
        Route::get('/summarize', [\App\Http\Controllers\Console\SummarizeController::class, 'index'])
            ->middleware('permission:Summarize')->name('summarize');
        Route::get('/export', [\App\Http\Controllers\Console\ExportController::class, 'index'])
            ->middleware('permission:Export')->name('export');

        // Dev Attention Queue (Team tier)
        Route::get('/queue', [\App\Http\Controllers\Console\QueueController::class, 'index'])
            ->middleware('permission:AttentionQueue')->name('queue');
        Route::patch('/queue/sort-preference', [\App\Http\Controllers\Console\QueueController::class, 'updateSortPreference'])
            ->middleware('permission:AttentionQueue')->name('queue.sort-preference');

        // Team management
        Route::get('/team', [\App\Http\Controllers\Console\TeamController::class, 'index'])
            ->middleware('permission:MultiAccount')->name('team');

        // Admin — team-lead routes (leads + managers)
        Route::prefix('admin')->name('admin.')->middleware('team.lead')->group(function () {
            Route::get('/team-health',            [\App\Http\Controllers\Console\Admin\TeamHealthController::class,            'index'])->name('team-health');
            Route::get('/stats',                  [\App\Http\Controllers\Console\Admin\StatsController::class,                  'index'])->name('stats');
            Route::get('/compliance-analytics',   [\App\Http\Controllers\Console\Admin\ComplianceAnalyticsController::class,   'index'])->name('compliance-analytics');
        });

        // Recall — any user with the Recall permission (Pro feature-grant, owner-assigned tier default, or owner god-mode).
        // Verify is manager-only — see the team.manager group below.
        Route::prefix('admin')->name('admin.')->middleware('permission:Recall')->group(function () {
            Route::get('/recall', [\App\Http\Controllers\Console\Admin\RecallController::class, 'index'])->name('recall');
            Route::get('/recall/{note}/attachments/{attachment}', [\App\Http\Controllers\Console\Admin\RecallController::class, 'downloadAttachment'])->name('recall.attachments.download');
            Route::get('/recall/{note}/attachments/{attachment}/preview', [\App\Http\Controllers\Console\Admin\RecallController::class, 'previewText'])->name('recall.attachments.preview');
        });

        // AI providers — any user with Summarize permission (Pro tier, owner grant, or owner god-mode)
        Route::prefix('admin')->name('admin.')->middleware('permission:Summarize')->group(function () {
            Route::get('/ai',                      [\App\Http\Controllers\Console\Admin\AiController::class, 'index'])->name('ai');
            Route::get('/ai-providers',            [\App\Http\Controllers\Api\AiProviderController::class, 'index'])->name('ai-providers.index');
            Route::post('/ai-providers',           [\App\Http\Controllers\Api\AiProviderController::class, 'store'])->name('ai-providers.store');
            Route::put('/ai-providers/{id}',       [\App\Http\Controllers\Api\AiProviderController::class, 'update'])->name('ai-providers.update');
            Route::delete('/ai-providers/{id}',    [\App\Http\Controllers\Api\AiProviderController::class, 'destroy'])->name('ai-providers.destroy');
            Route::post('/ai-providers/{id}/test', [\App\Http\Controllers\Api\AiProviderController::class, 'test'])->name('ai-providers.test')->middleware('throttle:ai-test');

            // Personal role -> provider assignment (dynamic registry). Read of the
            // shared pool is included via this page's Inertia props (AiProviderRoleController@index),
            // not a separate JSON endpoint — write access to the pool itself is manager-only, below.
            Route::get('/ai-roles',                            [\App\Http\Controllers\Console\Admin\AiProviderRoleController::class, 'index'])->name('ai-roles');
            Route::get('/ai-provider-roles',                   [\App\Http\Controllers\Api\AiProviderRoleController::class, 'index'])->name('ai-provider-roles.index');
            Route::post('/ai-provider-roles',                  [\App\Http\Controllers\Api\AiProviderRoleController::class, 'store'])->name('ai-provider-roles.store');
            Route::put('/ai-provider-roles/{id}',              [\App\Http\Controllers\Api\AiProviderRoleController::class, 'update'])->name('ai-provider-roles.update');
            Route::delete('/ai-provider-roles/{id}',           [\App\Http\Controllers\Api\AiProviderRoleController::class, 'destroy'])->name('ai-provider-roles.destroy');
            Route::put('/ai-provider-roles/{id}/providers',    [\App\Http\Controllers\Api\AiProviderRoleController::class, 'syncProviders'])->name('ai-provider-roles.sync');
            Route::post('/ai-provider-roles/{id}/generate-prompt', [\App\Http\Controllers\Api\AiProviderRoleController::class, 'generatePrompt'])->name('ai-provider-roles.generate-prompt')->middleware('throttle:ai-test');
        });

        // Admin — manager-only routes
        Route::prefix('admin')->name('admin.')->middleware('team.manager')->group(function () {
            Route::get('/members',                  [\App\Http\Controllers\Console\Admin\MembersController::class, 'index'])->name('members.index');
            Route::post('/members',                 [\App\Http\Controllers\Console\Admin\MembersController::class, 'store'])->name('members.store');
            Route::delete('/members/{user}',        [\App\Http\Controllers\Console\Admin\MembersController::class, 'destroy'])->name('members.destroy');
            Route::post('/members/{user}/promote',  [\App\Http\Controllers\Console\Admin\MembersController::class, 'promote'])->name('members.promote');
            Route::post('/members/{user}/role',     [\App\Http\Controllers\Console\Admin\MembersController::class, 'assignRole'])->name('members.role');
            Route::post('/members/{user}/resend-invite', [\App\Http\Controllers\Console\Admin\MembersController::class, 'resendInvite'])->name('members.resend-invite')->middleware('throttle:10,1');
            Route::get('/seats',                    [\App\Http\Controllers\Console\Admin\SeatsController::class, 'index'])->name('seats.index');
            Route::get('/process-metrics',          [\App\Http\Controllers\Console\Admin\ProcessMetricsController::class, 'index'])->name('process-metrics');
            Route::get('/integrations',             [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'index'])->name('integrations');
            Route::get('/integrations/channels',    [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'channels'])->name('integrations.channels');
            Route::post('/integrations/channel',    [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'saveChannel'])->name('integrations.channel');
            Route::post('/integrations/test',       [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'sendTest'])->name('integrations.test');

            // Group-shared AI provider registry — write access is manager-only;
            // any team member can read/select from it via the ai-roles page above.
            Route::get('/ai-pool',                       [\App\Http\Controllers\Console\Admin\AiProviderPoolController::class, 'index'])->name('ai-pool');
            Route::get('/ai-provider-pools',              [\App\Http\Controllers\Api\AiProviderPoolController::class, 'index'])->name('ai-provider-pools.index');
            Route::post('/ai-provider-pools',             [\App\Http\Controllers\Api\AiProviderPoolController::class, 'store'])->name('ai-provider-pools.store');
            Route::put('/ai-provider-pools/{id}',         [\App\Http\Controllers\Api\AiProviderPoolController::class, 'update'])->name('ai-provider-pools.update');
            Route::delete('/ai-provider-pools/{id}',      [\App\Http\Controllers\Api\AiProviderPoolController::class, 'destroy'])->name('ai-provider-pools.destroy');
            Route::post('/ai-provider-pools/{id}/test',   [\App\Http\Controllers\Api\AiProviderPoolController::class, 'test'])->name('ai-provider-pools.test')->middleware('throttle:ai-test');
            Route::delete('/integrations',          [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'disconnect'])->name('integrations.disconnect');
            Route::get('/alerts',                         [\App\Http\Controllers\Console\Admin\AlertsController::class, 'index'])->name('alerts');
            Route::patch('/alerts/needs-response',        [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveNeedsResponse'])->name('alerts.needs-response');
            Route::patch('/alerts/aging',                 [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveAging'])->name('alerts.aging');
            Route::patch('/alerts/compliance-gap',        [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveComplianceGap'])->name('alerts.compliance-gap');
            Route::get('/alerts/members',                 [\App\Http\Controllers\Console\Admin\AlertsController::class, 'fetchMembers'])->name('alerts.members');
            Route::get('/alerts/channels',                [\App\Http\Controllers\Console\Admin\AlertsController::class, 'fetchChannels'])->name('alerts.channels');
            Route::patch('/alerts/channel',               [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveChannelAlert'])->name('alerts.channel');
            Route::post('/alerts/{alertType}/test',       [\App\Http\Controllers\Console\Admin\AlertsController::class, 'testAlert'])->name('alerts.type.test')->where('alertType', 'needs-response|aging|compliance-gap');
            Route::post('/alerts/rules',                                        [\App\Http\Controllers\Console\Admin\AlertsController::class, 'storeRule'])->name('alerts.rules.store');
            Route::patch('/alerts/rules/{rule}',                                [\App\Http\Controllers\Console\Admin\AlertsController::class, 'toggleRule'])->name('alerts.rules.toggle');
            Route::delete('/alerts/rules/{rule}',                               [\App\Http\Controllers\Console\Admin\AlertsController::class, 'destroyRule'])->name('alerts.rules.destroy');
            Route::post('/alerts/rules/{rule}/test',                            [\App\Http\Controllers\Console\Admin\AlertsController::class, 'testRule'])->name('alerts.rules.test');
            Route::post('/alerts/digest-schedules',                             [\App\Http\Controllers\Console\Admin\AlertsController::class, 'storeDigestSchedule'])->name('alerts.digest-schedules.store');
            Route::patch('/alerts/digest-schedules/{digestSchedule}',           [\App\Http\Controllers\Console\Admin\AlertsController::class, 'toggleDigestSchedule'])->name('alerts.digest-schedules.toggle');
            Route::delete('/alerts/digest-schedules/{digestSchedule}',          [\App\Http\Controllers\Console\Admin\AlertsController::class, 'destroyDigestSchedule'])->name('alerts.digest-schedules.destroy');
            Route::post('/alerts/digest-schedules/{digestSchedule}/test',       [\App\Http\Controllers\Console\Admin\AlertsController::class, 'testDigestSchedule'])->name('alerts.digest-schedules.test');
            Route::get('/digests',                                               [\App\Http\Controllers\Console\Admin\DigestsController::class, 'index'])->name('digests');

            // Jira config — manager shares non-secret Jira settings with their team
            Route::get('/jira',    [\App\Http\Controllers\Console\Admin\JiraController::class, 'index'])->name('jira.index');
            Route::put('/jira',    [\App\Http\Controllers\Console\Admin\JiraController::class, 'update'])->name('jira.update');
            Route::delete('/jira',      [\App\Http\Controllers\Console\Admin\JiraController::class, 'destroy'])->name('jira.destroy');
            Route::post('/jira/test',   [\App\Http\Controllers\Console\Admin\JiraController::class, 'test'])->name('jira.test')->middleware('throttle:5,1');

            // Workflow Rules — manager-only (also tier-gated in controller for Pro+ enforcement)
            Route::get('/rules',                 [\App\Http\Controllers\Console\Admin\RulesController::class, 'index'])->name('rules.index');
            Route::post('/rules/stale',          [\App\Http\Controllers\Console\Admin\RulesController::class, 'saveStale'])->name('rules.stale.save');
            Route::patch('/rules/stale/toggle',  [\App\Http\Controllers\Console\Admin\RulesController::class, 'toggleStale'])->name('rules.stale.toggle');
            Route::delete('/rules/stale',        [\App\Http\Controllers\Console\Admin\RulesController::class, 'destroyStale'])->name('rules.stale.destroy');
            Route::post('/rules/custom',         [\App\Http\Controllers\Console\Admin\RulesController::class, 'saveCustom'])->name('rules.custom.save');
            Route::patch('/rules/custom/toggle', [\App\Http\Controllers\Console\Admin\RulesController::class, 'toggleCustom'])->name('rules.custom.toggle');
            Route::delete('/rules/custom',       [\App\Http\Controllers\Console\Admin\RulesController::class, 'destroyCustom'])->name('rules.custom.destroy');

            // Recall bulk actions — static paths registered before /recall/{note} so
            // "bulk" is never swallowed by that route's model-binding segment.
            Route::post('/recall/bulk-verify', [\App\Http\Controllers\Console\Admin\RecallController::class, 'bulkVerify'])->name('recall.bulk-verify')->middleware('permission:Recall');
            Route::delete('/recall/bulk', [\App\Http\Controllers\Console\Admin\RecallController::class, 'bulkDestroy'])->name('recall.bulk-destroy')->middleware('permission:Recall');
            Route::delete('/recall/bulk-matching', [\App\Http\Controllers\Console\Admin\RecallController::class, 'bulkDestroyMatching'])->name('recall.bulk-destroy-matching')->middleware('permission:Recall');

            // Recall verify — manager-only trust-promotion action, ALSO requires Recall
            // entitlement itself (team.manager alone doesn't imply it — Recall is a
            // per-user grant/tier, so a manager can legitimately lack it).
            Route::post('/recall/{note}/verify', [\App\Http\Controllers\Console\Admin\RecallController::class, 'verify'])->name('recall.verify')->middleware('permission:Recall');
            Route::delete('/recall/{note}', [\App\Http\Controllers\Console\Admin\RecallController::class, 'destroy'])->name('recall.destroy')->middleware('permission:Recall');
            Route::put('/recall/settings', [\App\Http\Controllers\Console\Admin\RecallController::class, 'updateSettings'])->name('recall.settings.update')->middleware('permission:Recall');
        });

        // Brief templates — read for all auth users; mutations require team.manager (owner bypasses)
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::get('/templates', [\App\Http\Controllers\Console\Admin\BriefTemplatesController::class, 'index'])->name('templates.index');
        });
        Route::prefix('admin')->name('admin.')->middleware('team.manager')->group(function () {
            Route::post('/templates',                   [\App\Http\Controllers\Console\Admin\BriefTemplatesController::class, 'store'])->name('templates.store');
            Route::put('/templates/{briefTemplate}',    [\App\Http\Controllers\Console\Admin\BriefTemplatesController::class, 'update'])->name('templates.update');
            Route::delete('/templates/{briefTemplate}', [\App\Http\Controllers\Console\Admin\BriefTemplatesController::class, 'destroy'])->name('templates.destroy');
        });

        // Slack OAuth redirect — requires auth to know who's initiating the flow
        Route::get('/slack/redirect', [\App\Http\Controllers\Console\SlackOAuthController::class, 'redirect'])
            ->name('slack.redirect');

        // Owner-only panel
        Route::prefix('owner')->name('owner.')->middleware('owner')->group(function () {
            Route::get('/dashboard', [\App\Http\Controllers\Owner\DashboardController::class, 'index'])->name('dashboard');

            // Client management — /create must be before {user} to avoid model-binding collision
            Route::get('/clients',        [\App\Http\Controllers\Owner\ClientController::class, 'index'])->name('clients.index');
            Route::get('/clients/create', [\App\Http\Controllers\Owner\ClientController::class, 'create'])->name('clients.create');
            Route::post('/clients',       [\App\Http\Controllers\Owner\ClientController::class, 'store'])->name('clients.store');
            Route::get('/clients/{user}', [\App\Http\Controllers\Owner\ClientController::class, 'show'])->name('clients.show');
            Route::patch('/clients/{user}', [\App\Http\Controllers\Owner\ClientController::class, 'update'])->name('clients.update');
            Route::post('/clients/{user}/suspend', [\App\Http\Controllers\Owner\ClientController::class, 'suspend'])->name('clients.suspend');
            Route::post('/clients/{user}/restore', [\App\Http\Controllers\Owner\ClientController::class, 'restore'])->name('clients.restore');
            Route::delete('/clients/{user}', [\App\Http\Controllers\Owner\ClientController::class, 'destroy'])->name('clients.destroy');

            // Team management
            Route::get('/teams',                                    [\App\Http\Controllers\Owner\TeamController::class, 'index'])->name('teams.index');
            Route::get('/teams/{group}',                            [\App\Http\Controllers\Owner\TeamController::class, 'show'])->name('teams.show');
            Route::delete('/teams/{group}/members/{user}',          [\App\Http\Controllers\Owner\TeamController::class, 'removeMember'])->name('teams.members.destroy');

            // Platform insights — usage trends, popular commands, ROI per account
            Route::get('/insights', [\App\Http\Controllers\Owner\InsightsController::class, 'index'])->name('insights');

            // Client health — cross-client KPI dashboard
            Route::get('/health', [\App\Http\Controllers\Owner\ClientHealthController::class, 'index'])->name('health');

            // Revenue dashboard (MRR, tier breakdown, recent license events)
            Route::get('/revenue', [\App\Http\Controllers\Owner\RevenueController::class, 'index'])->name('revenue');

            // License issuance — Owner generates keys directly + optionally emails
            Route::get('/licenses',                 [\App\Http\Controllers\Owner\LicenseController::class, 'index'])->name('licenses.index');
            Route::get('/licenses/create',          [\App\Http\Controllers\Owner\LicenseController::class, 'create'])->name('licenses.create');
            Route::post('/licenses',                [\App\Http\Controllers\Owner\LicenseController::class, 'store'])->name('licenses.store');
            Route::get('/licenses/{license}/created', [\App\Http\Controllers\Owner\LicenseController::class, 'created'])->name('licenses.created');
            Route::patch('/licenses/{license}',     [\App\Http\Controllers\Owner\LicenseController::class, 'update'])->name('licenses.update');
            Route::delete('/licenses/{license}',    [\App\Http\Controllers\Owner\LicenseController::class, 'destroy'])->name('licenses.destroy');

            // Audit log
            Route::get('/audit', [\App\Http\Controllers\Owner\AuditController::class, 'index'])->name('audit.index');

            // Opt-in error/diagnostic reports (49e) — anonymous, no group scope
            Route::get('/error-reports', [\App\Http\Controllers\Owner\ErrorReportController::class, 'index'])->name('error-reports.index');

            // Client activity — recent CLI usage across all clients from usage_logs
            Route::get('/activity', [\App\Http\Controllers\Owner\ActivityController::class, 'index'])->name('activity');

            // Tier→feature matrix
            Route::get('/tiers', [\App\Http\Controllers\Owner\TierController::class, 'index'])->name('tiers.index');
            Route::post('/tiers/{tier}/features', [\App\Http\Controllers\Owner\TierController::class, 'addFeature'])->name('tiers.features.add');
            Route::delete('/tiers/{tier}/features/{feature}', [\App\Http\Controllers\Owner\TierController::class, 'removeFeature'])->name('tiers.features.remove');

            // Feature grants
            Route::post('/clients/{user}/grants', [\App\Http\Controllers\Owner\GrantController::class, 'store'])->name('grants.store');
            Route::delete('/clients/{user}/grants/{grant}', [\App\Http\Controllers\Owner\GrantController::class, 'destroy'])->name('grants.destroy');

            // Team Access — owner grants Free/Pro clients a Group + invite-ability
            Route::post('/clients/{user}/team-access', [\App\Http\Controllers\Owner\TeamAccessController::class, 'store'])->name('team-access.store');
            Route::delete('/clients/{user}/team-access', [\App\Http\Controllers\Owner\TeamAccessController::class, 'destroy'])->name('team-access.destroy');

            // Impersonation — start only (stop lives outside this group, see above)
            Route::post('/impersonate/{user}', [\App\Http\Controllers\Owner\ImpersonationController::class, 'store'])->name('impersonate.start');

            // AI Settings — owner has their own provider keys like any user
            Route::get('/ai', [\App\Http\Controllers\Console\Admin\AiController::class, 'index'])->name('ai');
            // Integrations — owner manages Slack on behalf of any group via ?group_id=X
            Route::get('/integrations',          [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'index'])->name('integrations');
            Route::get('/integrations/channels', [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'channels'])->name('integrations.channels');
            Route::post('/integrations/channel', [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'saveChannel'])->name('integrations.channel');
            Route::post('/integrations/test',    [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'sendTest'])->name('integrations.test');
            Route::delete('/integrations',       [\App\Http\Controllers\Console\Admin\IntegrationsController::class, 'disconnect'])->name('integrations.disconnect');
            // Alert settings — owner manages on behalf of any group via ?group_id=X
            Route::get('/alerts',                         [\App\Http\Controllers\Console\Admin\AlertsController::class, 'index'])->name('alerts');
            Route::patch('/alerts/needs-response',        [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveNeedsResponse'])->name('alerts.needs-response');
            Route::patch('/alerts/aging',                 [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveAging'])->name('alerts.aging');
            Route::patch('/alerts/compliance-gap',        [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveComplianceGap'])->name('alerts.compliance-gap');
            Route::get('/alerts/members',                 [\App\Http\Controllers\Console\Admin\AlertsController::class, 'fetchMembers'])->name('alerts.members');
            Route::get('/alerts/channels',                [\App\Http\Controllers\Console\Admin\AlertsController::class, 'fetchChannels'])->name('alerts.channels');
            Route::patch('/alerts/channel',               [\App\Http\Controllers\Console\Admin\AlertsController::class, 'saveChannelAlert'])->name('alerts.channel');
            Route::post('/alerts/{alertType}/test',       [\App\Http\Controllers\Console\Admin\AlertsController::class, 'testAlert'])->name('alerts.type.test')->where('alertType', 'needs-response|aging|compliance-gap');
            Route::post('/alerts/rules',                                        [\App\Http\Controllers\Console\Admin\AlertsController::class, 'storeRule'])->name('alerts.rules.store');
            Route::patch('/alerts/rules/{rule}',                                [\App\Http\Controllers\Console\Admin\AlertsController::class, 'toggleRule'])->name('alerts.rules.toggle');
            Route::delete('/alerts/rules/{rule}',                               [\App\Http\Controllers\Console\Admin\AlertsController::class, 'destroyRule'])->name('alerts.rules.destroy');
            Route::post('/alerts/rules/{rule}/test',                            [\App\Http\Controllers\Console\Admin\AlertsController::class, 'testRule'])->name('alerts.rules.test');
            Route::post('/alerts/digest-schedules',                             [\App\Http\Controllers\Console\Admin\AlertsController::class, 'storeDigestSchedule'])->name('alerts.digest-schedules.store');
            Route::patch('/alerts/digest-schedules/{digestSchedule}',           [\App\Http\Controllers\Console\Admin\AlertsController::class, 'toggleDigestSchedule'])->name('alerts.digest-schedules.toggle');
            Route::delete('/alerts/digest-schedules/{digestSchedule}',          [\App\Http\Controllers\Console\Admin\AlertsController::class, 'destroyDigestSchedule'])->name('alerts.digest-schedules.destroy');
            Route::post('/alerts/digest-schedules/{digestSchedule}/test',       [\App\Http\Controllers\Console\Admin\AlertsController::class, 'testDigestSchedule'])->name('alerts.digest-schedules.test');
            Route::get('/digests',                                               [\App\Http\Controllers\Console\Admin\DigestsController::class, 'index'])->name('digests');
        });
    });
});

// Password reset — must carry bare Laravel name (password.reset) because the ResetPassword
// notification hardcodes that name when building the invite link. Lives outside the
// console.name() group so no prefix is prepended.
// GET has no guest middleware: authenticated users may open an invite link and see a warning.
// POST keeps guest: submission while authenticated is blocked (session fixation prevention).
Route::get('/console/reset-password/{token}', [\App\Http\Controllers\Console\PasswordResetController::class, 'show'])
    ->name('password.reset');
Route::post('/console/reset-password', [\App\Http\Controllers\Console\PasswordResetController::class, 'reset'])
    ->name('password.update')
    ->middleware('guest', 'throttle:5,1');

// Self-serve forgot-password — guest-only, throttled to prevent abuse.
// Response is always identical regardless of whether the email exists (OWASP enumeration prevention).
// IP throttle + per-email cap together prevent distributed inbox flooding.
// GET renders the login page with initialTab='forgot' — deep-linkable from emails/help docs/401 pages.
Route::get('/console/forgot-password', fn () => inertia('Auth/Login', ['initialTab' => 'forgot']))
    ->name('password.request.form')
    ->middleware('guest');
Route::post('/console/forgot-password', [\App\Http\Controllers\Console\ForgotPasswordController::class, 'send'])
    ->name('password.request')
    ->middleware('guest', 'throttle:5,1', 'throttle:reset-by-email');

// Email verification — routes must carry bare Laravel names (verification.notice/verify/send)
// because EnsureEmailIsVerified middleware hardcodes those exact names.
// They live outside the console. name() group so no prefix is prepended.
Route::prefix('console')->middleware('auth')->group(function () {
    Route::get('/verify-email', [\App\Http\Controllers\Console\EmailVerificationController::class, 'notice'])
        ->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [\App\Http\Controllers\Console\EmailVerificationController::class, 'verify'])
        ->middleware('signed')
        ->name('verification.verify');
    Route::post('/email/verification-notification', [\App\Http\Controllers\Console\EmailVerificationController::class, 'send'])
        ->middleware('throttle:6,1')
        ->name('verification.send');
});
