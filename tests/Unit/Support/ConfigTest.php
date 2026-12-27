<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Support;

use Integrations\Support\Config;
use Integrations\Tests\TestCase;

class ConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        config(['integrations.table_prefix' => 'integration']);
        parent::tearDown();
    }

    public function test_a_configured_string_is_used(): void
    {
        config([
            'integrations.table_prefix' => 'acme',
            'integrations.cache_prefix' => 'acme-cache',
            'integrations.webhook.prefix' => 'hooks',
            'integrations.webhook.queue' => 'webhooks',
            'integrations.oauth.route_prefix' => 'connect',
            'integrations.sync.queue' => 'syncs',
        ]);

        $this->assertSame('acme', Config::tablePrefix());
        $this->assertSame('acme-cache', Config::cachePrefix());
        $this->assertSame('hooks', Config::webhookPrefix());
        $this->assertSame('webhooks', Config::webhookQueue());
        $this->assertSame('connect', Config::oauthRoutePrefix());
        $this->assertSame('syncs', Config::syncQueue());
    }

    public function test_an_empty_or_non_string_value_falls_back_to_the_default(): void
    {
        foreach (['', null, 12, ['acme']] as $value) {
            config([
                'integrations.table_prefix' => $value,
                'integrations.cache_prefix' => $value,
                'integrations.webhook.prefix' => $value,
                'integrations.webhook.queue' => $value,
                'integrations.oauth.route_prefix' => $value,
                'integrations.sync.queue' => $value,
            ]);

            $this->assertSame('integration', Config::tablePrefix());
            $this->assertSame('integrations', Config::cachePrefix());
            $this->assertSame('integrations', Config::webhookPrefix());
            $this->assertSame('default', Config::webhookQueue());
            $this->assertSame('integrations', Config::oauthRoutePrefix());
            $this->assertSame('default', Config::syncQueue());
        }
    }

    public function test_the_success_redirect_may_be_empty_but_must_be_a_string(): void
    {
        config(['integrations.oauth.success_redirect' => '']);
        $this->assertSame('', Config::oauthSuccessRedirect());

        config(['integrations.oauth.success_redirect' => null]);
        $this->assertSame('/integrations', Config::oauthSuccessRedirect());
    }

    public function test_middleware_keeps_only_the_strings_of_a_configured_list(): void
    {
        config([
            'integrations.webhook.middleware' => ['a' => 'api', 'b' => 12, 'c' => 'throttle'],
            'integrations.oauth.middleware' => ['web', null, 'auth'],
            'integrations.oauth.callback_middleware' => [],
        ]);

        $this->assertSame(['api', 'throttle'], Config::webhookMiddleware());
        $this->assertSame(['web', 'auth'], Config::oauthMiddleware());
        $this->assertSame([], Config::oauthCallbackMiddleware());
    }

    public function test_middleware_that_is_not_a_list_falls_back_to_the_default(): void
    {
        config([
            'integrations.webhook.middleware' => 'api',
            'integrations.oauth.middleware' => 'auth',
            'integrations.oauth.callback_middleware' => null,
        ]);

        $this->assertSame([], Config::webhookMiddleware());
        $this->assertSame(['web'], Config::oauthMiddleware());
        $this->assertSame(['web'], Config::oauthCallbackMiddleware());
    }

    public function test_a_switch_is_on_unless_it_is_false(): void
    {
        foreach ([[false, false], [true, true], [0, true], ['false', true], [null, true]] as [$value, $expected]) {
            config([
                'integrations.rate_limiting.overrides_enabled' => $value,
                'integrations.circuit_breaker.enabled' => $value,
                'integrations.circuit_breaker.overrides_enabled' => $value,
                'integrations.observability.anomaly_enabled' => $value,
                'integrations.observability.incidents_enabled' => $value,
            ]);

            $this->assertSame($expected, Config::rateLimitOverridesEnabled());
            $this->assertSame($expected, Config::circuitBreakerEnabled());
            $this->assertSame($expected, Config::circuitOverridesEnabled());
            $this->assertSame($expected, Config::anomalyEnabled());
            $this->assertSame($expected, Config::incidentsEnabled());
        }
    }

    public function test_the_disabled_threshold_is_off_when_null_and_at_least_one_otherwise(): void
    {
        foreach ([[null, null], [1, 1], [0, 50], ['3', 50]] as [$value, $expected]) {
            config(['integrations.health.disabled_after' => $value]);

            $this->assertSame($expected, Config::disabledAfter());
        }
    }

    public function test_the_response_byte_cap_ignores_a_value_below_one_kilobyte(): void
    {
        foreach ([[1024, 1024], [1023, null], ['2048', null], [null, null]] as [$value, $expected]) {
            config(['integrations.logging.max_response_bytes' => $value]);

            $this->assertSame($expected, Config::loggingMaxResponseBytes());
        }
    }

    public function test_the_mapping_collation_is_null_unless_a_name_is_configured(): void
    {
        foreach ([['utf8mb4_bin', 'utf8mb4_bin'], ['', null], [5, null], [null, null]] as [$value, $expected]) {
            config(['integrations.mappings.collation' => $value]);

            $this->assertSame($expected, Config::mappingCollation());
        }
    }

    public function test_an_unrecognised_circuit_breaker_strategy_falls_back_to_rate(): void
    {
        foreach ([['count', 'count'], ['rate', 'rate'], ['COUNT', 'rate'], [null, 'rate']] as [$value, $expected]) {
            config(['integrations.circuit_breaker.strategy' => $value]);

            $this->assertSame($expected, Config::circuitBreakerStrategy());
        }
    }

    public function test_a_backoff_schedule_keeps_only_the_non_negative_integers(): void
    {
        $schedule = ['a' => 5, 'b' => -1, 'c' => '10', 'd' => 0];
        config(['integrations.sync.item_backoff' => $schedule, 'integrations.webhook.retry_backoff' => $schedule]);

        $this->assertSame([5, 0], Config::syncItemBackoff());
        $this->assertSame([5, 0], Config::webhookRetryBackoff());
    }

    public function test_a_backoff_schedule_with_nothing_usable_falls_back_to_the_default(): void
    {
        foreach ([[], [-1, 'x'], 60, null] as $value) {
            config(['integrations.sync.item_backoff' => $value, 'integrations.webhook.retry_backoff' => $value]);

            $this->assertSame([10, 30, 120, 300, 900], Config::syncItemBackoff());
            $this->assertSame([60, 300, 1800, 7200, 21600], Config::webhookRetryBackoff());
        }
    }
}
