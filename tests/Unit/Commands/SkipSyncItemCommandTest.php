<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Commands;

use Integrations\Models\Integration;
use Integrations\Models\IntegrationSyncItem;
use Integrations\Tests\Fixtures\TestSyncItemEvent;
use Integrations\Tests\TestCase;

class SkipSyncItemCommandTest extends TestCase
{
    public function test_it_skips_a_failed_item(): void
    {
        $item = $this->syncItem(IntegrationSyncItem::STATUS_FAILED);

        $this->artisan('integrations:skip-sync-item', ['id' => (string) $item->id])
            ->assertSuccessful()
            ->expectsOutputToContain("Sync item #{$item->id} marked as skipped.");

        $this->assertSame(IntegrationSyncItem::STATUS_SKIPPED, $item->refresh()->status);
    }

    public function test_it_names_the_status_of_an_item_that_is_not_failed(): void
    {
        $item = $this->syncItem(IntegrationSyncItem::STATUS_PENDING);

        $this->artisan('integrations:skip-sync-item', ['id' => (string) $item->id])
            ->assertFailed()
            ->expectsOutputToContain("Sync item #{$item->id} is 'pending', not 'failed'.");

        $this->assertSame(IntegrationSyncItem::STATUS_PENDING, $item->refresh()->status);
    }

    public function test_it_reports_an_unknown_status_when_the_item_vanishes_mid_command(): void
    {
        $item = $this->syncItem(IntegrationSyncItem::STATUS_FAILED);

        IntegrationSyncItem::retrieved(static function (IntegrationSyncItem $retrieved): void {
            $retrieved->newQuery()->whereKey($retrieved->getKey())->toBase()->delete();
        });

        $this->artisan('integrations:skip-sync-item', ['id' => (string) $item->id])
            ->assertFailed()
            ->expectsOutputToContain("Sync item #{$item->id} is 'unknown', not 'failed'.");
    }

    private function syncItem(string $status): IntegrationSyncItem
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        return IntegrationSyncItem::create([
            'integration_id' => $integration->id,
            'event_class' => TestSyncItemEvent::class,
            'status' => $status,
            'attempts' => 1,
        ]);
    }
}
