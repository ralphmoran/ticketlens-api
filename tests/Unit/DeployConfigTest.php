<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Text assertions over the production deploy files; a real deploy is the behaviour test. */
class DeployConfigTest extends TestCase
{
    private function read(string $path): string
    {
        return file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    private function service(string $name): string
    {
        preg_match('/^  ' . $name . ':\n(.*?)(?=^ {0,2}\w|\z)/ms', $this->read('docker-compose.prod.yml'), $m);

        return $m[1] ?? '';
    }

    public function test_image_drops_to_www_data(): void
    {
        $this->assertMatchesRegularExpression('/^USER www-data$/m', $this->read('Dockerfile.prod'));
    }

    public function test_only_nginx_publishes_ports(): void
    {
        $this->assertSame(1, preg_match_all('/^    ports:/m', $this->read('docker-compose.prod.yml')));
        $this->assertStringContainsString('ports:', $this->service('nginx'));
    }

    public function test_nginx_denies_dotfiles(): void
    {
        $this->assertMatchesRegularExpression('/location ~ \/\\\\\.\(\?!well-known\)\.\* \{\s*deny all;/', $this->read('nginx/nginx.conf'));
    }

    public function test_deploy_waits_for_services_to_be_up_not_stopped(): void
    {
        $script = $this->read('scripts/deploy.sh');

        $this->assertStringContainsString('up -d --wait --wait-timeout', $script);
        $this->assertDoesNotMatchRegularExpression('/"\$COMPOSE_FILE" wait\b/', $script, '`compose wait` blocks until containers stop');
    }

    public function test_deploy_aborts_without_a_frontend_build(): void
    {
        $this->assertStringContainsString('[ ! -f public/build/manifest.json ]', $this->read('scripts/deploy.sh'));
    }

    public function test_deploy_restarts_nginx_so_a_pulled_config_applies(): void
    {
        $this->assertStringContainsString('restart nginx', $this->read('scripts/deploy.sh'));
    }

    public function test_deploy_checks_health_on_the_public_app_url(): void
    {
        $script = $this->read('scripts/deploy.sh');

        $this->assertStringContainsString('printenv APP_URL', $script);
        $this->assertStringContainsString('${APP_URL:?', $script);
        $this->assertMatchesRegularExpression('/healthcheck\.sh "\$\{APP_URL%\/\}\/v1\/health"/', $script);
    }

    public function test_deploy_stops_before_replacing_containers_when_signing_is_off(): void
    {
        $script = $this->read('scripts/deploy.sh');
        $check  = strpos($script, 'run --rm --no-deps app php artisan license:check-signing');

        $this->assertNotFalse($check);
        $this->assertGreaterThan(strpos($script, 'build --no-cache app'), $check, 'check the new image');
        $this->assertLessThan(strpos($script, 'up -d --wait'), $check, 'old containers keep serving on failure');
        $this->assertStringContainsString('set -euo pipefail', $script);
    }

    public function test_mysql_lets_the_app_user_create_triggers(): void
    {
        $this->assertStringContainsString('--log-bin-trust-function-creators=1', $this->service('mysql'));
    }

    public function test_mysql_healthcheck_runs_an_authenticated_query_over_tcp(): void
    {
        $mysql = $this->service('mysql');

        // The first-boot temporary server has no TCP listener, and `mysqladmin ping` exits 0 on denied logins.
        $this->assertStringContainsString("mysql -h 127.0.0.1", $mysql);
        $this->assertStringContainsString('SELECT 1', $mysql);
        $this->assertStringContainsString('$$MYSQL_PASSWORD', $mysql);
        $this->assertStringNotContainsString('mysqladmin', $mysql);
        $this->assertStringContainsString('start_period:', $mysql);
    }

    public function test_redis_healthcheck_requires_a_pong(): void
    {
        $redis = $this->service('redis');

        $this->assertStringContainsString('REDISCLI_AUTH', $redis);
        $this->assertStringContainsString('grep -q PONG', $redis);
        $this->assertMatchesRegularExpression('/^      REDIS_PASSWORD: \$\{REDIS_PASSWORD:\?/m', $redis, 'the check reads the container env');
    }

    public function test_redis_refuses_an_empty_password(): void
    {
        $this->assertStringContainsString('--requirepass ${REDIS_PASSWORD:?', $this->service('redis'));
    }

    public function test_nginx_serves_the_public_directory_read_only(): void
    {
        $this->assertStringContainsString('./public:/var/www/html/public:ro', $this->service('nginx'));
    }

    public function test_nginx_resolves_upstreams_at_request_time(): void
    {
        $conf = $this->read('nginx/nginx.conf');

        $this->assertStringContainsString('resolver 127.0.0.11', $conf);
        $this->assertMatchesRegularExpression('/fastcgi_pass\s+\$php_upstream;/', $conf);
        $this->assertMatchesRegularExpression('/proxy_pass\s+http:\/\/\$reverb_upstream;/', $conf);
    }

    public function test_app_renders_the_landing_page_on_every_start(): void
    {
        // The rendered copy lives in the container layer: any recreate restores the committed one.
        $this->assertStringContainsString('php artisan landing:build; exec php-fpm', $this->service('app'));
    }

    public function test_nginx_never_serves_the_unrendered_landing_copy(): void
    {
        $this->assertMatchesRegularExpression('/location = \/landing\.html \{\s*return 301 \/;/', $this->read('nginx/nginx.conf'));
    }

    public function test_runtime_user_can_rewrite_the_landing_page(): void
    {
        $this->assertStringContainsString('chown www-data:www-data public/landing.html', $this->read('Dockerfile.prod'));
    }
}
