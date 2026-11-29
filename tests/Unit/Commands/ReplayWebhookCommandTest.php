<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Commands;

use Illuminate\Support\Facades\DB;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationWebhook;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;

class ReplayWebhookCommandTest extends TestCase
{
    private TestProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new TestProvider;
        $this->app->instance(TestProvider::class, $this->provider);

        $manager = app(IntegrationManager::class);
        $manager->register('test', TestProvider::class);
    }

    public function test_replays_webhook_with_its_stored_headers(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        $webhook = IntegrationWebhook::create([
            'integration_id' => $integration->id,
            'delivery_id' => 'test-delivery-1',
            'payload' => json_encode(['event' => 'created']),
            'headers' => ['content-type' => ['application/json'], 'x-event' => ['created']],
            'status' => 'processed',
        ]);

        $this->artisan("integrations:replay-webhook {$webhook->id}")
            ->assertSuccessful()
            ->expectsOutputToContain('replayed successfully');

        $request = $this->provider->handledWebhookRequest;
        $this->assertNotNull($request);
        $this->assertSame('application/json', $request->headers->get('content-type'));
        $this->assertSame('created', $request->headers->get('x-event'));
    }

    public function test_replays_a_get_webhook_with_its_method_and_query(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        $webhook = IntegrationWebhook::create([
            'integration_id' => $integration->id,
            'delivery_id' => 'test-delivery-get',
            'method' => 'GET',
            'query' => 'type=invoice.paid&id=42',
            'payload' => '',
            'headers' => [],
            'status' => 'processed',
        ]);

        $this->artisan("integrations:replay-webhook {$webhook->id}")->assertSuccessful();

        $request = $this->provider->handledWebhookRequest;
        $this->assertNotNull($request);
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('invoice.paid', $request->input('type'));
        $this->assertSame('42', $request->input('id'));
    }

    public function test_replays_a_form_encoded_webhook_with_its_fields(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        $webhook = IntegrationWebhook::create([
            'integration_id' => $integration->id,
            'delivery_id' => 'test-delivery-form',
            'payload' => 'type=invoice.paid&id=42',
            'headers' => ['content-type' => ['application/x-www-form-urlencoded']],
            'status' => 'processed',
        ]);

        $this->artisan("integrations:replay-webhook {$webhook->id}")->assertSuccessful();

        $request = $this->provider->handledWebhookRequest;
        $this->assertNotNull($request);
        $this->assertSame('invoice.paid', $request->input('type'));
    }

    public function test_replays_a_form_at_the_input_limit_with_every_field(): void
    {
        $limit = $this->inputVarsLimit();
        $webhook = $this->formWebhook($this->encodedFields($limit));

        $this->artisan("integrations:replay-webhook {$webhook->id}")->assertSuccessful();

        $this->assertCount($limit, $this->provider->handledWebhookRequest?->request->all() ?? []);
    }

    public function test_replays_a_stored_form_over_the_input_limit_with_the_fields_php_keeps(): void
    {
        $limit = $this->inputVarsLimit();
        $webhook = $this->formWebhook($this->encodedFields($limit + 1));

        $this->artisan("integrations:replay-webhook {$webhook->id}")->assertSuccessful();

        $this->assertCount($limit, $this->provider->handledWebhookRequest?->request->all() ?? []);
    }

    public function test_fails_on_missing_webhook(): void
    {
        $missingId = (int) DB::table('integration_webhooks')->max('id') + 1;

        $this->artisan("integrations:replay-webhook {$missingId}")
            ->assertFailed()
            ->expectsOutputToContain('not found');
    }

    private function formWebhook(string $payload): IntegrationWebhook
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        return IntegrationWebhook::create([
            'integration_id' => $integration->id,
            'delivery_id' => 'form',
            'payload' => $payload,
            'headers' => ['content-type' => ['application/x-www-form-urlencoded']],
            'status' => 'processed',
        ]);
    }
}
