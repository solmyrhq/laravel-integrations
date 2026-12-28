<?php

declare(strict_types=1);

namespace Integrations\Console;

use Illuminate\Console\Command;
use Integrations\Contracts\HandlesWebhooks;
use Integrations\Http\WebhookController;
use Integrations\Models\IntegrationWebhook;
use Integrations\Support\ErrorRedactor;

class ReplayWebhookCommand extends Command
{
    protected $signature = 'integrations:replay-webhook {webhookId : The ID of the IntegrationWebhook to replay}';

    protected $description = 'Re-dispatch a stored webhook payload through its handler.';

    public function handle(): int
    {
        $webhookId = $this->argument('webhookId');

        if (! is_string($webhookId) || $webhookId === '') {
            $this->error('A valid webhook ID is required.');

            return self::FAILURE;
        }

        $webhook = IntegrationWebhook::find($webhookId);

        if ($webhook === null) {
            $this->error("IntegrationWebhook #{$webhookId} not found.");

            return self::FAILURE;
        }

        $integration = $webhook->integration;

        if ($integration === null) {
            $this->error('Integration not found for this webhook.');

            return self::FAILURE;
        }

        $provider = $integration->provider();

        if (! $provider instanceof HandlesWebhooks) {
            $this->error("Provider '{$integration->provider}' does not handle webhooks.");

            return self::FAILURE;
        }

        $request = $webhook->toRequest();

        $this->info("Replaying webhook for '{$integration->name}'...");

        try {
            WebhookController::invokeHandler($integration, $provider, $request);

            $integration->logOperation(
                operation: 'webhook_replay',
                direction: 'inbound',
                status: 'success',
                summary: "Replayed IntegrationWebhook #{$webhookId}",
            );

            $this->info('Webhook replayed successfully.');

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $message = ErrorRedactor::redact($e->getMessage(), $integration);

            $integration->logOperation(
                operation: 'webhook_replay',
                direction: 'inbound',
                status: 'failed',
                summary: "Failed to replay IntegrationWebhook #{$webhookId}",
                error: $message,
            );

            $this->error("Replay failed: {$message}");

            return self::FAILURE;
        }
    }
}
