<?php

declare(strict_types=1);

namespace Integrations\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Integrations\Contracts\HandlesWebhooks;
use Integrations\Http\WebhookController;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationWebhook;
use Integrations\Support\ErrorRedactor;
use Integrations\Support\IntegrationContext;

class ProcessWebhook implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly int $webhookId,
    ) {}

    public function handle(): void
    {
        $webhook = IntegrationWebhook::with('integration')->find($this->webhookId);

        if ($webhook === null) {
            return;
        }

        if (! $webhook->markProcessing()) {
            return;
        }

        $integration = $webhook->integration;

        if ($integration === null) {
            $webhook->markFailed('Integration not found.');

            return;
        }

        IntegrationContext::push($integration, 'webhook');

        try {
            $provider = $integration->provider();

            if (! $provider instanceof HandlesWebhooks) {
                $webhook->markFailed('Provider does not support webhooks.');

                return;
            }

            WebhookController::invokeHandler($integration, $provider, $webhook->toRequest());

            $webhook->markProcessed();

            $this->logWebhookOperation($integration, 'success', "Queued webhook from {$integration->provider} processed successfully.");
        } catch (\Throwable $e) {
            $message = ErrorRedactor::redact($e->getMessage(), $integration);
            $webhook->markFailed($message);

            $this->logWebhookOperation($integration, 'failed', "Queued webhook from {$integration->provider} failed.", $message);

            Log::error("Webhook processing failed for '{$integration->name}': {$message}", [
                'integration_id' => $integration->id,
                'webhook_id' => $webhook->id,
            ]);

            throw $e;
        } finally {
            IntegrationContext::clear();
        }
    }

    private function logWebhookOperation(Integration $integration, string $status, string $summary, ?string $error = null): void
    {
        try {
            $integration->logOperation(
                operation: 'webhook',
                direction: 'inbound',
                status: $status,
                summary: $summary,
                error: $error,
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
