<?php

declare(strict_types=1);

namespace Integrations\Console;

use Illuminate\Console\Command;
use Integrations\Models\Integration;

class ListCommand extends Command
{
    protected $signature = 'integrations:list';

    protected $description = 'List all integrations with their health and sync status.';

    public function handle(): int
    {
        $integrations = Integration::all();

        if ($integrations->isEmpty()) {
            $this->info('No integrations registered.');

            return self::SUCCESS;
        }

        $rows = $integrations->map(function (Integration $integration): array {
            $totalRequests = $integration->requests()->recent(24)->count();
            $failedRequests = $integration->requests()->recent(24)->failed()->count();
            $errorRate = 'N/A';
            $active = 'No';

            if ($totalRequests > 0) {
                $errorRate = round(($failedRequests / $totalRequests) * 100, 1).'%';
            }

            if ($integration->is_active) {
                $active = 'Yes';
            }

            return [
                $integration->name,
                $integration->provider,
                $integration->health_status->value,
                $active,
                $integration->last_synced_at?->format('Y-m-d H:i:s') ?? 'Never',
                $this->syncLabel($integration),
                (string) $totalRequests,
                $errorRate,
            ];
        })->all();

        $this->table(
            ['Name', 'Provider', 'Health', 'Active', 'Last Synced', 'Sync', 'Requests (24h)', 'Error Rate'],
            $rows,
        );

        return self::SUCCESS;
    }

    private function syncLabel(Integration $integration): string
    {
        if ($integration->sync_interval_minutes === null) {
            return '-';
        }

        if ($integration->isSyncStale()) {
            return 'stale';
        }

        return 'ok';
    }
}
