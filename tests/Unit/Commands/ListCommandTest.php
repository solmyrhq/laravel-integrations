<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Commands;

use Integrations\Enums\HealthStatus;
use Integrations\Models\Integration;
use Integrations\Tests\TestCase;

class ListCommandTest extends TestCase
{
    public function test_lists_integrations(): void
    {
        Integration::create(['provider' => 'zendesk', 'name' => 'Prod ZD']);
        Integration::create(['provider' => 'github', 'name' => 'GitHub']);

        $this->artisan('integrations:list')
            ->assertSuccessful()
            ->expectsOutputToContain('Prod ZD')
            ->expectsOutputToContain('GitHub');
    }

    public function test_marks_a_stale_integration_in_the_sync_column(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Wedged',
            'health_status' => HealthStatus::Healthy,
            'sync_interval_minutes' => 15,
            'last_synced_at' => now()->subDays(12),
        ]);

        $this->artisan('integrations:list')
            ->assertSuccessful()
            ->expectsOutputToContain('stale');
    }

    public function test_marks_a_healthy_sync_as_ok(): void
    {
        Integration::create([
            'provider' => 'test',
            'name' => 'Fine',
            'health_status' => HealthStatus::Healthy,
            'sync_interval_minutes' => 15,
            'last_synced_at' => now()->subMinutes(5),
        ]);

        $this->artisan('integrations:list')
            ->assertSuccessful()
            ->expectsOutputToContain('ok');
    }

    public function test_shows_the_error_rate_and_whether_each_integration_is_active(): void
    {
        $busy = Integration::create(['provider' => 'test', 'name' => 'Busy']);
        $busy->requests()->create(['endpoint' => '/a', 'method' => 'GET', 'response_success' => true]);
        $busy->requests()->create(['endpoint' => '/a', 'method' => 'GET', 'response_success' => true]);
        $busy->requests()->create(['endpoint' => '/b', 'method' => 'GET', 'response_success' => false]);
        Integration::create(['provider' => 'test', 'name' => 'Paused', 'is_active' => false]);

        $this->artisan('integrations:list')
            ->assertSuccessful()
            ->expectsTable(['Name', 'Provider', 'Health', 'Active', 'Last Synced', 'Sync', 'Requests (24h)', 'Error Rate'], [
                ['Busy', 'test', 'healthy', 'Yes', 'Never', '-', '3', '33.3%'],
                ['Paused', 'test', 'healthy', 'No', 'Never', '-', '0', 'N/A'],
            ]);
    }

    public function test_empty_state(): void
    {
        $this->artisan('integrations:list')
            ->assertSuccessful()
            ->expectsOutputToContain('No integrations registered');
    }
}
