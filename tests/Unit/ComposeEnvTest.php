<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Compose hands containers a hand-kept list of variables. This fails when a new env() read is
 * neither passed to the app container nor listed below as deliberately not passed.
 */
class ComposeEnvTest extends TestCase
{
    /** Seeding only: passed to a one-off `run` container, never to a long-lived one. */
    private const SEED_ONLY = '
        OWNER_EMAIL OWNER_NAME OWNER_PASSWORD
    ';

    /** Licence bypass for local development; production must never receive it. */
    private const NEVER = '
        TICKETLENS_SKIP_LICENSE
    ';

    /** Inactive driver, or no code reads the config key. */
    private const UNUSED = '
        ABLY_KEY ANTHROPIC_API_KEY AWS_ACCESS_KEY_ID AWS_BUCKET AWS_DEFAULT_REGION AWS_ENDPOINT
        AWS_SECRET_ACCESS_KEY AWS_URL AWS_USE_PATH_STYLE_ENDPOINT BEANSTALKD_QUEUE BEANSTALKD_QUEUE_HOST
        BEANSTALKD_QUEUE_RETRY_AFTER DB_CACHE_CONNECTION DB_CACHE_LOCK_CONNECTION DB_CACHE_LOCK_TABLE
        DB_CACHE_TABLE DB_FOREIGN_KEYS DB_QUEUE DB_QUEUE_CONNECTION DB_QUEUE_RETRY_AFTER DB_QUEUE_TABLE
        DB_SOCKET DB_SSLMODE DB_URL DYNAMODB_CACHE_TABLE DYNAMODB_ENDPOINT GROQ_API_KEY LEMONSQUEEZY_API_KEY
        LOG_PAPERTRAIL_HANDLER LOG_SLACK_EMOJI LOG_SLACK_USERNAME LOG_SLACK_WEBHOOK_URL MAIL_LOG_CHANNEL
        MAIL_SENDMAIL_PATH MEMCACHED_HOST MEMCACHED_PASSWORD MEMCACHED_PERSISTENT_ID MEMCACHED_PORT
        MEMCACHED_USERNAME MYSQL_ATTR_SSL_CA PAPERTRAIL_PORT PAPERTRAIL_URL POSTMARK_API_KEY
        PUSHER_APP_CLUSTER PUSHER_APP_ID PUSHER_APP_KEY PUSHER_APP_SECRET PUSHER_HOST PUSHER_PORT
        PUSHER_SCHEME RESEND_API_KEY SQS_PREFIX SQS_QUEUE SQS_SUFFIX
    ';

    /** The code default is right for production. */
    private const OPTIONAL = '
        APP_FAKER_LOCALE APP_FALLBACK_LOCALE APP_LOCALE APP_MAINTENANCE_DRIVER APP_MAINTENANCE_STORE
        APP_NAME APP_PREVIOUS_KEYS AUTH_GUARD AUTH_MODEL AUTH_PASSWORD_BROKER
        AUTH_PASSWORD_RESET_TOKEN_TABLE AUTH_PASSWORD_TIMEOUT BROADCAST_CONNECT_TIMEOUT BROADCAST_TIMEOUT
        CACHE_PREFIX DB_CHARSET DB_COLLATION FILESYSTEM_DISK INERTIA_ENCRYPT_HISTORY
        INERTIA_SSR_ENSURE_BUNDLE_EXISTS INERTIA_SSR_ENSURE_RUNTIME_EXISTS INERTIA_SSR_RUNTIME
        INERTIA_SSR_THROW_ON_ERROR INERTIA_SSR_URL LEMONSQUEEZY_VALIDATE_URL LOG_CHANNEL LOG_DAILY_DAYS
        LOG_DEPRECATIONS_CHANNEL LOG_DEPRECATIONS_TRACE LOG_LEVEL LOG_STACK LOG_STDERR_FORMATTER
        LOG_SYSLOG_FACILITY MAIL_EHLO_DOMAIN MAIL_SCHEME MAIL_URL OWNER_ANALYTICS_CACHE_TTL
        QUEUE_FAILED_DRIVER REDIS_BACKOFF_ALGORITHM REDIS_BACKOFF_BASE REDIS_BACKOFF_CAP
        REDIS_CACHE_CONNECTION REDIS_CACHE_DB REDIS_CACHE_LOCK_CONNECTION REDIS_CLIENT REDIS_CLUSTER
        REDIS_DB REDIS_MAX_RETRIES REDIS_PERSISTENT REDIS_PREFIX REDIS_QUEUE REDIS_QUEUE_CONNECTION
        REDIS_QUEUE_RETRY_AFTER REDIS_TIMEOUT REDIS_URL REDIS_USERNAME REVERB_APP_ACCEPT_CLIENT_EVENTS_FROM
        REVERB_APP_ACTIVITY_TIMEOUT REVERB_APP_MAX_CONNECTIONS REVERB_APP_MAX_MESSAGE_SIZE
        REVERB_APP_PING_INTERVAL REVERB_APP_RATE_LIMITING_ENABLED REVERB_APP_RATE_LIMIT_DECAY_SECONDS
        REVERB_APP_RATE_LIMIT_MAX_ATTEMPTS REVERB_APP_RATE_LIMIT_TERMINATE REVERB_MAX_REQUEST_SIZE
        REVERB_PULSE_INGEST_INTERVAL REVERB_SCALING_CHANNEL REVERB_SCALING_ENABLED REVERB_SERVER
        REVERB_SERVER_HOST REVERB_SERVER_PATH REVERB_SERVER_PORT REVERB_TELESCOPE_INGEST_INTERVAL
        SESSION_CONNECTION SESSION_COOKIE SESSION_DOMAIN SESSION_ENCRYPT SESSION_EXPIRE_ON_CLOSE
        SESSION_HTTP_ONLY SESSION_LIFETIME SESSION_PARTITIONED_COOKIE SESSION_PATH SESSION_SAME_SITE
        SESSION_SECURE_COOKIE SESSION_STORE SESSION_TABLE
    ';

    /** Only web requests read these. */
    private const HTTP_ONLY = [
        'APP_VERSION', 'ENTERPRISE_CONTACT_EMAIL', 'INERTIA_SSR_ENABLED',
        'LEMON_SQUEEZY_WEBHOOK_SECRET', 'LICENSE_SIGNING_KID', 'LICENSE_SIGNING_SECRET_KEY',
    ];

    /** Reverb serves sockets: no mail, Slack, queued jobs or sessions. */
    private const NOT_FOR_REVERB = [
        'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME', 'MAIL_HOST', 'MAIL_MAILER', 'MAIL_PASSWORD', 'MAIL_PORT',
        'MAIL_USERNAME', 'QUEUE_CONNECTION', 'SESSION_DRIVER', 'SLACK_CLIENT_ID', 'SLACK_CLIENT_SECRET',
        'SLACK_REDIRECT_URI', 'SLACK_SIGNING_SECRET',
    ];

    public function test_every_setting_the_code_reads_is_passed_or_listed_as_not_passed(): void
    {
        $unaccounted = array_diff($this->namesReadByCode(), $this->passedTo('app'), $this->notPassed());

        $this->assertSame([], array_values($unaccounted), 'Pass these in docker-compose.prod.yml, or list why not');
    }

    public function test_the_not_passed_lists_hold_no_stale_names(): void
    {
        $unread = array_diff($this->notPassed(), $this->namesReadByCode());
        $passed = array_intersect($this->notPassed(), $this->passedTo('app'));

        $this->assertSame([], array_values($unread), 'no code reads these any more');
        $this->assertSame([], array_values($passed), 'these are passed now');
    }

    public function test_the_workers_get_what_app_gets_except_web_only_settings(): void
    {
        foreach (['queue', 'scheduler'] as $service) {
            $this->assertSameNames(array_diff($this->passedTo('app'), self::HTTP_ONLY), $this->passedTo($service), $service);
        }
    }

    public function test_reverb_gets_what_app_gets_except_what_it_never_uses(): void
    {
        $expected = array_diff($this->passedTo('app'), self::HTTP_ONLY, self::NOT_FOR_REVERB);

        $this->assertSameNames($expected, $this->passedTo('reverb'), 'reverb');
    }

    public function test_every_interpolated_value_reads_the_variable_of_the_same_name(): void
    {
        foreach (['app', 'queue', 'scheduler', 'reverb'] as $service) {
            foreach ($this->environmentOf($service) as $name => $value) {
                if (preg_match('/^\$\{([A-Z0-9_]+)/', (string) $value, $m)) {
                    $this->assertSame($name, $m[1], "$service.$name reads another variable");
                }
            }
        }
    }

    private function assertSameNames(array $expected, array $actual, string $service): void
    {
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual, "$service environment drifted from app");
    }

    private function environmentOf(string $service): array
    {
        $compose = Yaml::parseFile(dirname(__DIR__, 2) . '/docker-compose.prod.yml');

        return $compose['services'][$service]['environment'];
    }

    private function passedTo(string $service): array
    {
        return array_keys($this->environmentOf($service));
    }

    private function notPassed(): array
    {
        $all = self::SEED_ONLY . self::NEVER . self::UNUSED . self::OPTIONAL;

        return preg_split('/\s+/', $all, -1, PREG_SPLIT_NO_EMPTY);
    }

    /** Names in env() calls; comments are ignored, and a name built at run time fails the test. */
    private function namesReadByCode(): array
    {
        $names = [];
        foreach (['app', 'bootstrap', 'config', 'database', 'resources/views', 'routes'] as $directory) {
            $path  = dirname(__DIR__, 2) . '/' . $directory;
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), 'bootstrap/cache')) {
                    array_push($names, ...$this->envNamesIn($file->getPathname()));
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function envNamesIn(string $file): array
    {
        $source = file_get_contents($file);

        // Blade calls sit in inline HTML, which the tokenizer does not read as PHP.
        if (str_ends_with($file, '.blade.php')) {
            preg_match_all('/\benv\(\s*[\'"]([A-Z0-9_]+)/', $source, $calls);

            return $calls[1];
        }

        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            fn (\PhpToken $token) => ! $token->isIgnorable(),
        ));

        $names = [];
        foreach ($tokens as $i => $token) {
            $isCall = ltrim($token->text, '\\') === 'env' && ($tokens[$i + 1]->text ?? '') === '('
                && ! in_array($tokens[$i - 1]->text ?? '', ['->', '::', 'function'], true);
            if (! $isCall) {
                continue;
            }
            $this->assertTrue($tokens[$i + 2]->is(T_CONSTANT_ENCAPSED_STRING), "$file:{$token->line} env() needs a literal name");
            $names[] = trim($tokens[$i + 2]->text, "'\"");
        }

        return $names;
    }
}
