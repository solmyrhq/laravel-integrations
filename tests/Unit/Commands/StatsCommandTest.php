<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Commands;

use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Tests\Fixtures\TestOkResponse;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;

class StatsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
    }

    public function test_stats_command_shows_metrics(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Stats Test']);
        $integration->refresh();

        $integration->request(
            endpoint: '/api/success',
            method: 'GET',
            responseClass: TestOkResponse::class,
            callback: fn () => ['ok' => true],
        );

        $this->artisan('integrations:stats')
            ->assertSuccessful()
            ->expectsOutputToContain('Stats Test');
    }

    public function test_stats_command_prints_rates_only_for_an_integration_with_traffic(): void
    {
        $busy = Integration::create(['provider' => 'test', 'name' => 'Busy']);
        $busy->requests()->create(['endpoint' => '/a', 'method' => 'GET', 'response_success' => true, 'duration_ms' => 100, 'cache_hits' => 1]);
        $busy->requests()->create(['endpoint' => '/a', 'method' => 'GET', 'response_success' => true, 'duration_ms' => 201]);
        $busy->requests()->create(['endpoint' => '/b', 'method' => 'GET', 'response_success' => false]);
        Integration::create(['provider' => 'test', 'name' => 'Quiet']);

        $this->artisan('integrations:stats')
            ->assertSuccessful()
            ->expectsTable(['Name', '24h', '7d', '30d', 'Err %', 'Avg Latency', 'Cache Hit %', 'Syncs (ok/partial/fail)'], [
                ['Busy', '3', '3', '3', '33.3%', '151ms', '25%', '0/0/0'],
                ['Quiet', '0', '0', '0', 'N/A', 'N/A', 'N/A', '0/0/0'],
            ]);
    }

    public function test_stats_command_with_no_integrations(): void
    {
        $this->artisan('integrations:stats')
            ->assertSuccessful()
            ->expectsOutputToContain('No integrations');
    }
}
