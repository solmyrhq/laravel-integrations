<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Jobs;

use Integrations\IntegrationManager;
use Integrations\Jobs\ProcessWebhook;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationWebhook;
use Integrations\Tests\Fixtures\PlainProvider;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;

class ProcessWebhookTest extends TestCase
{
    private TestProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new TestProvider;
        $this->app->instance(TestProvider::class, $this->provider);

        app(IntegrationManager::class)->register('test', TestProvider::class);
        app(IntegrationManager::class)->register('plain', PlainProvider::class);
    }

    public function test_processes_a_pending_webhook_and_counts_the_attempt(): void
    {
        $webhook = $this->webhook('test', 'pending');

        (new ProcessWebhook($webhook->id))->handle();

        $webhook->refresh();
        $this->assertSame('processed', $webhook->status);
        $this->assertSame(1, $webhook->attempts);
        $this->assertSame('application/json', $this->provider->handledWebhookRequest?->headers->get('content-type'));
    }

    public function test_counts_an_attempt_when_the_provider_does_not_handle_webhooks(): void
    {
        $webhook = $this->webhook('plain', 'pending');

        (new ProcessWebhook($webhook->id))->handle();

        $webhook->refresh();
        $this->assertSame('failed', $webhook->status);
        $this->assertSame(1, $webhook->attempts);
    }

    public function test_a_late_duplicate_job_leaves_a_processed_webhook_alone(): void
    {
        $webhook = $this->webhook('plain', 'processed');

        (new ProcessWebhook($webhook->id))->handle();

        $webhook->refresh();
        $this->assertSame('processed', $webhook->status);
        $this->assertSame(0, $webhook->attempts);
    }

    public function test_processes_a_form_at_the_input_limit_with_every_field(): void
    {
        $limit = $this->inputVarsLimit();
        $webhook = $this->formWebhook($this->encodedFields($limit));

        (new ProcessWebhook($webhook->id))->handle();

        $this->assertSame('processed', $webhook->refresh()->status);
        $this->assertCount($limit, $this->provider->handledWebhookRequest?->request->all() ?? []);
    }

    public function test_processes_a_stored_form_over_the_input_limit_with_the_fields_php_keeps(): void
    {
        $limit = $this->inputVarsLimit();
        $webhook = $this->formWebhook($this->encodedFields($limit + 1));

        (new ProcessWebhook($webhook->id))->handle();

        $this->assertSame('processed', $webhook->refresh()->status);
        $this->assertCount($limit, $this->provider->handledWebhookRequest?->request->all() ?? []);
    }

    private function formWebhook(string $payload): IntegrationWebhook
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        return IntegrationWebhook::create([
            'integration_id' => $integration->id,
            'delivery_id' => 'form',
            'payload' => $payload,
            'headers' => ['content-type' => ['application/x-www-form-urlencoded']],
            'status' => 'pending',
        ]);
    }

    private function webhook(string $provider, string $status): IntegrationWebhook
    {
        $integration = Integration::create(['provider' => $provider, 'name' => ucfirst($provider)]);

        return IntegrationWebhook::create([
            'integration_id' => $integration->id,
            'delivery_id' => "{$provider}-{$status}",
            'payload' => '{}',
            'headers' => ['content-type' => ['application/json']],
            'status' => $status,
        ]);
    }
}
