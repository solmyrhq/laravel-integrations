<?php

declare(strict_types=1);

namespace Integrations\Console;

use Illuminate\Console\Command;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationLog;
use Integrations\Reporting\FailureSummary;
use Symfony\Component\Console\Formatter\OutputFormatter;

class StatsCommand extends Command
{
    protected $signature = 'integrations:stats';

    protected $description = 'Show request and sync metrics for all integrations.';

    public function handle(): int
    {
        $integrations = Integration::all();

        if ($integrations->isEmpty()) {
            $this->info('No integrations registered.');

            return self::SUCCESS;
        }

        $rows = [];

        foreach ($integrations as $integration) {
            // The 24h failure-shape (error rate, latency) comes from one summary
            // so the CLI and consumers agree on those numbers; the wider request
            // counts and the 7d sync breakdown stay as their own cheap queries.
            $summary = $integration->failureSummary(now()->subHours(24));

            $requests24h = $summary->totalRequests;
            $requests7d = $integration->requests()->recent(168)->count();
            $requests30d = $integration->requests()->recent(720)->count();

            $cacheHits = (int) $integration->requests()->recent(24)->sum('cache_hits');

            $syncLogs = $integration->logs()->forOperation('sync')->recent(168);
            $syncSuccess = (clone $syncLogs)->where('status', IntegrationLog::STATUS_SUCCESS)->count();
            $syncPartial = (clone $syncLogs)->where('status', IntegrationLog::STATUS_PARTIAL)->count();
            $syncFailed = (clone $syncLogs)->where('status', IntegrationLog::STATUS_FAILED)->count();
            $syncStr = "{$syncSuccess}/{$syncPartial}/{$syncFailed}";

            $rows[] = [
                // Escape the operator-set name so a `<...>` in it isn't parsed
                // as console table formatting.
                OutputFormatter::escape($integration->name),
                (string) $requests24h,
                (string) $requests7d,
                (string) $requests30d,
                $this->errorRateLabel($summary),
                $this->latencyLabel($summary),
                $this->cacheRatioLabel($requests24h, $cacheHits),
                $syncStr,
            ];
        }

        $this->table(
            ['Name', '24h', '7d', '30d', 'Err %', 'Avg Latency', 'Cache Hit %', 'Syncs (ok/partial/fail)'],
            $rows,
        );

        return self::SUCCESS;
    }

    private function errorRateLabel(FailureSummary $summary): string
    {
        if ($summary->totalRequests > 0) {
            return round($summary->failureRate(), 1).'%';
        }

        return 'N/A';
    }

    private function latencyLabel(FailureSummary $summary): string
    {
        if ($summary->avgSuccessfulDurationMs === null) {
            return 'N/A';
        }

        return round($summary->avgSuccessfulDurationMs).'ms';
    }

    private function cacheRatioLabel(int $requests, int $cacheHits): string
    {
        $lookups = $requests + $cacheHits;

        if ($lookups > 0) {
            return round(($cacheHits / $lookups) * 100, 1).'%';
        }

        return 'N/A';
    }
}
