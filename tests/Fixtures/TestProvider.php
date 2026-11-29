<?php

declare(strict_types=1);

namespace Integrations\Tests\Fixtures;

use Illuminate\Http\Request;
use Integrations\Concerns\ReducesCheckpointsByMax;
use Integrations\Contracts\HandlesWebhooks;
use Integrations\Contracts\HasHealthCheck;
use Integrations\Contracts\HasOAuth2;
use Integrations\Contracts\HasScheduledSync;
use Integrations\Contracts\IntegrationProvider;
use Integrations\Models\Integration;
use Integrations\RateLimit;
use Integrations\Sync\SyncSession;

class TestProvider implements HandlesWebhooks, HasHealthCheck, HasOAuth2, HasScheduledSync, IntegrationProvider
{
    use ReducesCheckpointsByMax;

    public bool $syncCalled = false;

    /**
     * Items the next sync() call dispatches. Tests can override this to
     * shape the run; defaults to a single item.
     *
     * @var list<array{id: string, checkpoint: mixed}>
     */
    public array $syncItems = [
        ['id' => 'item-1', 'checkpoint' => '2026-01-01T00:00:00+00:00'],
    ];

    /**
     * Rate limit the provider reports. Defaults (via the constructor) to a
     * fixed 100-per-minute limit; tests bind a configured instance to set a
     * different limit, or null for unlimited.
     */
    public ?RateLimit $rateLimit;

    public bool $healthCheckResult = true;

    public bool $webhookVerified = true;

    public ?Request $handledWebhookRequest = null;

    /** @var array<string, mixed> */
    public array $exchangeCodeResult = ['access_token' => 'new-token', 'token_expires_at' => '2099-01-01T00:00:00Z'];

    /** @var array<string, mixed> */
    public array $refreshTokenResult = ['access_token' => 'refreshed-token', 'token_expires_at' => '2099-01-01T00:00:00Z'];

    public function __construct()
    {
        $this->rateLimit = RateLimit::perMinute(100);
    }

    public function name(): string
    {
        return 'Test Provider';
    }

    public function credentialRules(): array
    {
        return ['api_key' => 'required|string'];
    }

    public function metadataRules(): array
    {
        return [];
    }

    public function sync(Integration $integration, SyncSession $session): void
    {
        $this->syncCalled = true;

        foreach ($this->syncItems as $item) {
            $session->dispatch(
                new TestSyncItemEvent($integration, $item['id']),
                checkpointValue: $item['checkpoint'],
            );
        }
    }

    public function defaultSyncInterval(): int
    {
        return 15;
    }

    public function defaultRateLimit(): ?RateLimit
    {
        return $this->rateLimit;
    }

    public function healthCheck(Integration $integration): bool
    {
        return $this->healthCheckResult;
    }

    public function handleWebhook(Integration $integration, Request $request): mixed
    {
        $this->handledWebhookRequest = $request;

        return ['handled' => true];
    }

    public function verifyWebhookSignature(Integration $integration, Request $request): bool
    {
        return $this->webhookVerified;
    }

    public function resolveWebhookEvent(Request $request): ?string
    {
        return null;
    }

    public function webhookHandlers(): array
    {
        return [];
    }

    public function webhookDeliveryId(Request $request): ?string
    {
        return null;
    }

    public function authorizationUrl(Integration $integration, string $redirectUri, string $state): string
    {
        $query = http_build_query(['redirect_uri' => $redirectUri, 'state' => $state]);

        return "https://provider.example.com/oauth/authorize?{$query}";
    }

    public function exchangeCode(Integration $integration, string $code, string $redirectUri): array
    {
        return $this->exchangeCodeResult;
    }

    public function refreshToken(Integration $integration): array
    {
        return $this->refreshTokenResult;
    }

    public function revokeToken(Integration $integration): void {}

    public function refreshThreshold(): int
    {
        return 300;
    }

    public function credentialDataClass(): ?string
    {
        return null;
    }

    public function metadataDataClass(): ?string
    {
        return null;
    }
}
