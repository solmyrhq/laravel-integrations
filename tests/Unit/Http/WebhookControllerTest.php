<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Integrations\Http\WebhookController;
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

    public function test_a_form_at_the_input_limit_is_queued_and_reaches_its_handler_whole(): void
    {
        Queue::fake();
        Integration::create(['provider' => 'test', 'name' => 'Test']);
        $limit = $this->inputVarsLimit();

        $this->postForm($this->encodedFields($limit))->assertExactJson(['status' => 'queued']);

        (new ProcessWebhook(IntegrationWebhook::query()->sole()->id))->handle();

        $this->assertCount($limit, $this->provider->handledWebhookRequest?->request->all() ?? []);
    }

    public function test_a_form_over_the_input_limit_is_refused_and_not_stored(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->postForm($this->encodedFields($this->inputVarsLimit() + 1))->assertStatus(413);

        $this->assertSame(0, IntegrationWebhook::query()->count());
    }

    public function test_a_form_nested_deeper_than_php_allows_is_refused_and_not_stored_with_display_errors_off(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->withDisplayErrorsOff(fn () => $this->postForm($this->nestedTooDeep()))->assertStatus(413);

        $this->assertSame(0, IntegrationWebhook::query()->count());
    }

    public function test_a_form_encoded_get_body_over_the_input_limit_is_stored(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->call('GET', '/integrations/test/webhook', server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], content: $this->encodedFields($this->inputVarsLimit() + 1))->assertExactJson(['status' => 'queued']);

        $this->assertSame(1, IntegrationWebhook::query()->count());
    }

    public function test_a_query_at_the_input_limit_is_queued(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->getWithRawQuery($this->encodedFields($this->inputVarsLimit()))->assertExactJson(['status' => 'queued']);

        $this->assertSame(1, IntegrationWebhook::query()->count());
    }

    public function test_a_query_over_the_input_limit_is_refused_and_not_stored(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);

        $this->getWithRawQuery($this->encodedFields($this->inputVarsLimit() + 1))->assertStatus(413);

        $this->assertSame(0, IntegrationWebhook::query()->count());
    }

    public function test_a_query_and_body_over_the_payload_limit_together_are_refused_and_not_stored(): void
    {
        Integration::create(['provider' => 'test', 'name' => 'Test']);
        config(['integrations.webhook.max_payload_bytes' => 10]);

        $request = Request::create('/integrations/test/webhook', 'POST', content: '12345');
        $request->server->set('QUERY_STRING', 'id=123456');

        $response = TestResponse::fromBaseResponse(app(WebhookController::class)->handle($request, 'test'));

        $response->assertStatus(413);
        $this->assertSame(0, IntegrationWebhook::query()->count());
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

    private function postForm(string $body): TestResponse
    {
        return $this->call('POST', '/integrations/test/webhook', server: [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], content: $body);
    }

    /**
     * Calls the controller with an unparsed QUERY_STRING. It skips the HTTP kernel because HandleCors builds the full
     * URL, and Symfony's query normalisation would raise the max_input_vars warning before the route runs.
     */
    private function getWithRawQuery(string $query): TestResponse
    {
        $request = Request::create('/integrations/test/webhook');
        $request->server->set('QUERY_STRING', $query);

        return TestResponse::fromBaseResponse(app(WebhookController::class)->handle($request, 'test'));
    }
}
