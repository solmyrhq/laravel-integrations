<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Integrations\Enums\HealthStatus;
use Integrations\Events\IntegrationCreated;
use Integrations\Events\IntegrationHealthChanged;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationIncident;
use Integrations\Models\IntegrationRequest;
use Integrations\Models\IntegrationSyncItem;
use Integrations\Models\IntegrationWebhook;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class DatabaseDefaultsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
    }

    public function test_a_request_succeeds_on_an_integration_that_was_just_created(): void
    {
        Event::fake([IntegrationHealthChanged::class]);
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        $result = $integration->at('/api/test')->get(fn (): array => ['ok' => true]);

        $this->assertSame(['ok' => true], $result);
        Event::assertNotDispatched(IntegrationHealthChanged::class);
    }

    public function test_a_created_listener_sees_the_database_defaults(): void
    {
        $seen = [];

        Event::listen(function (IntegrationCreated $event) use (&$seen): void {
            $seen = [$event->integration->is_active, $event->integration->health_status];
        });

        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->assertSame([true, HealthStatus::Healthy], $seen);
    }

    /**
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('modelsWithDefaults')]
    public function test_a_created_model_has_the_same_defaults_as_its_row(string $model, array $attributes): void
    {
        if ($model !== Integration::class) {
            $attributes['integration_id'] = Integration::create(['provider' => 'test', 'name' => 'Test'])->id;
        }

        $created = $model::query()->create($attributes);
        $stored = $model::query()->findOrFail($created->getKey());

        $columns = [];

        foreach (Schema::getColumns($created->getTable()) as $column) {
            if ($column['default'] !== null) {
                $columns[] = $column['name'];
            }
        }

        $this->assertNotEmpty($columns);

        foreach ($columns as $column) {
            $this->assertSame($stored->getAttribute($column), $created->getAttribute($column), $column);
        }
    }

    /**
     * @return array<string, array{class-string<Model>, array<string, mixed>}>
     */
    public static function modelsWithDefaults(): array
    {
        return [
            'integration' => [Integration::class, ['provider' => 'test', 'name' => 'Test']],
            'request' => [IntegrationRequest::class, ['endpoint' => '/api/test', 'method' => 'GET']],
            'webhook' => [IntegrationWebhook::class, ['delivery_id' => 'delivery-1', 'payload' => '{}', 'headers' => []]],
            'sync item' => [IntegrationSyncItem::class, ['event_class' => 'App\\Events\\TicketSynced']],
            'incident' => [IntegrationIncident::class, [
                'source' => IntegrationIncident::SOURCE_HEALTH,
                'reason' => 'health_degraded',
                'peak_severity' => HealthStatus::Degraded,
                'opened_at' => '2026-01-01 00:00:00',
            ]],
        ];
    }
}
