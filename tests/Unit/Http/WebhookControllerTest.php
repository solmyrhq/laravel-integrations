<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Http;

use Illuminate\Support\Facades\Queue;
use Integrations\IntegrationManager;
use Integrations\Jobs\ProcessWebhook;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationWebhook;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;

class WebhookControllerTest extends TestCase
{
    private TestProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new TestProvider;
        $manager = app(IntegrationManager::class);
        $manager->register('test', TestProvider::class);
        $this->app->instance(TestProvider::class, $this->provider);
    }

    public function test_successful_webhook(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $response = $this->postJson('/integrations/test/webhook', ['event' => 'created']);

        $response->assertOk();
        $response->assertExactJson(['status' => 'queued']);
    }

    public function test_webhook_drops_headers_whose_names_are_integer_keys(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $response = $this->call('POST', '/integrations/test/webhook', server: [
            'HTTP_123' => 'numeric',
            'HTTP_X_DELIVERY' => 'abc',
            'CONTENT_TYPE' => 'application/json',
        ], content: '{"event":"created"}');

        $response->assertOk();
        $response->assertExactJson(['status' => 'queued']);

        $headers = IntegrationWebhook::query()->sole()->headers;
        $this->assertSame([], array_filter(array_keys($headers), is_int(...)));
        $this->assertSame(['abc'], $headers['x-delivery']);
    }

    public function test_a_form_encoded_delivery_reaches_its_handler_with_the_form_fields(): void
    {
        Queue::fake();
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->call('POST', '/integrations/test/webhook', server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], content: 'type=invoice.paid&id=42')->assertOk();

        (new ProcessWebhook(IntegrationWebhook::query()->sole()->id))->handle();

        $request = $this->provider->handledWebhookRequest;
        $this->assertNotNull($request);
        $this->assertSame('invoice.paid', $request->input('type'));
        $this->assertSame('42', $request->input('id'));
    }

    public function test_a_get_delivery_reaches_its_handler_with_its_method_and_query(): void
    {
        Queue::fake();
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->get('/integrations/test/webhook?type=invoice.paid&ids[]=1&ids[]=2')->assertOk();

        $webhook = IntegrationWebhook::query()->sole();
        $this->assertSame('GET', $webhook->method);
        $this->assertSame('type=invoice.paid&ids[]=1&ids[]=2', $webhook->query);

        (new ProcessWebhook($webhook->id))->handle();

        $request = $this->provider->handledWebhookRequest;
        $this->assertNotNull($request);
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame(['type' => 'invoice.paid', 'ids' => ['1', '2']], $request->query());
    }

    public function test_a_post_delivery_without_a_query_stores_no_query(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->postJson('/integrations/test/webhook', ['event' => 'created'])->assertOk();

        $webhook = IntegrationWebhook::query()->sole();
        $this->assertSame('POST', $webhook->method);
        $this->assertNull($webhook->query);
    }

    public function test_get_deliveries_with_different_queries_are_not_duplicates(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->get('/integrations/test/webhook?id=1')->assertExactJson(['status' => 'queued']);
        $this->get('/integrations/test/webhook?id=2')->assertExactJson(['status' => 'queued']);

        $this->assertSame(2, IntegrationWebhook::query()->count());
    }

    public function test_post_deliveries_with_different_queries_are_not_duplicates(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->call('POST', '/integrations/test/webhook?id=1', content: '{}')->assertExactJson(['status' => 'queued']);
        $this->call('POST', '/integrations/test/webhook?id=2', content: '{}')->assertExactJson(['status' => 'queued']);

        $this->assertSame(2, IntegrationWebhook::query()->count());
    }

    public function test_a_get_and_a_post_with_the_same_body_are_not_duplicates(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->call('POST', '/integrations/test/webhook')->assertExactJson(['status' => 'queued']);
        $this->call('GET', '/integrations/test/webhook')->assertExactJson(['status' => 'queued']);

        $this->assertSame(2, IntegrationWebhook::query()->count());
    }

    public function test_a_repeated_get_delivery_is_a_duplicate(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->get('/integrations/test/webhook?id=1')->assertExactJson(['status' => 'queued']);
        $this->get('/integrations/test/webhook?id=1')->assertExactJson(['status' => 'duplicate']);

        $this->assertSame(1, IntegrationWebhook::query()->count());
    }

    public function test_a_post_without_a_query_keeps_the_body_hash_as_its_delivery_id(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->call('POST', '/integrations/test/webhook', content: '{"event":"created"}')->assertOk();

        $this->assertSame(hash('xxh128', '{"event":"created"}'), IntegrationWebhook::query()->sole()->delivery_id);
    }

    public function test_404_on_unknown_provider(): void
    {
        $response = $this->postJson('/integrations/unknown/webhook');

        $response->assertNotFound();
    }

    public function test_403_on_invalid_signature(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);
        $this->provider->webhookVerified = false;

        $response = $this->postJson('/integrations/test/webhook');

        $response->assertForbidden();
    }

    public function test_404_when_no_active_integration(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Inactive', 'is_active' => false]);

        $response = $this->postJson('/integrations/test/webhook');

        $response->assertNotFound();
    }

    public function test_webhook_with_specific_integration_id(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Specific']);

        $response = $this->postJson("/integrations/test/{$integration->id}/webhook");

        $response->assertOk();
        $response->assertExactJson(['status' => 'queued']);
    }

    public function test_webhook_with_wrong_provider_for_integration(): void
    {
        $integration = Integration::create(['provider' => 'other', 'name' => 'Wrong']);

        $manager = app(IntegrationManager::class);
        $manager->register('other', TestProvider::class);

        $response = $this->postJson("/integrations/test/{$integration->id}/webhook");

        $response->assertNotFound();
    }
}
