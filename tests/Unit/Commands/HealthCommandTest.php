<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Commands;

use Integrations\Data\AuthenticatedUser;
use Integrations\Enums\HealthStatus;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Tests\Fixtures\IdentifyingProvider;
use Integrations\Tests\TestCase;

class HealthCommandTest extends TestCase
{
    public function test_shows_health_report(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Healthy One',
            'health_status' => HealthStatus::Healthy,
        ]);

        Integration::create([
            'provider' => 'test',
            'name' => 'Degraded One',
            'health_status' => HealthStatus::Degraded,
            'consecutive_failures' => 7,
        ]);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutputToContain('Healthy One')
            ->expectsOutputToContain('Degraded One')
            ->expectsOutputToContain('healthy')
            ->expectsOutputToContain('degraded');
    }

    public function test_shows_authenticated_identity_when_supported(): void
    {
        app(IntegrationManager::class)->register('identifying', IdentifyingProvider::class);

        Integration::create([
            'provider' => 'identifying',
            'name' => 'Identified One',
            'health_status' => HealthStatus::Healthy,
        ]);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutputToContain('Authenticated as: octocat (id: u-1)');
    }

    public function test_escapes_console_formatting_in_provider_supplied_output(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Acme <fg=red>Corp</>',
            'health_status' => HealthStatus::Healthy,
        ]);

        // The markup must survive verbatim rather than being parsed as a style
        // tag and stripped (which would leave "Acme Corp").
        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutputToContain('Acme <fg=red>Corp</>');
    }

    public function test_flags_a_stale_integration_while_health_stays_green(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Wedged',
            'health_status' => HealthStatus::Healthy,
            'sync_interval_minutes' => 15,
            'last_synced_at' => now()->subDays(12),
        ]);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutputToContain('STALE');
    }

    public function test_shows_a_scheduled_integration_as_on_schedule(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Fine',
            'health_status' => HealthStatus::Healthy,
            'sync_interval_minutes' => 15,
            'last_synced_at' => now()->subMinutes(5),
        ]);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutputToContain('on schedule');
    }

    public function test_shows_an_unscheduled_integration_as_not_scheduled(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Manual',
            'health_status' => HealthStatus::Healthy,
        ]);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutputToContain('not scheduled');
    }

    public function test_identifies_an_account_without_a_name_by_its_id(): void
    {
        app(IntegrationManager::class)->register('identifying', IdentifyingProvider::class);
        $this->app->instance(IdentifyingProvider::class, new class extends IdentifyingProvider
        {
            public function authenticatedUser(Integration $integration): AuthenticatedUser
            {
                return new AuthenticatedUser(id: 'u-2');
            }
        });

        Integration::create(['provider' => 'identifying', 'name' => 'Nameless']);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutput('  Authenticated as: id: u-2');
    }

    public function test_counts_the_failed_sync_runs_in_a_row(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Struggling',
            'sync_interval_minutes' => 15,
            'last_synced_at' => now()->subMinutes(5),
            'consecutive_sync_failures' => 3,
        ]);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutput('  Sync: on schedule (3 failed run(s) in a row)');
    }

    public function test_shows_the_average_response_time_once_there_is_one(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Busy']);

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutput('  Avg response time: N/A');

        foreach ([100, 201] as $duration) {
            $integration->requests()->create(['endpoint' => '/a', 'method' => 'GET', 'response_success' => true, 'duration_ms' => $duration]);
        }

        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutput('  Avg response time: 151ms');
    }

    public function test_empty_state(): void
    {
        $this->artisan('integrations:health')
            ->assertSuccessful()
            ->expectsOutputToContain('No integrations registered');
    }
}
