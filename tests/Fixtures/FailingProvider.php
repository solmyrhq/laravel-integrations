<?php

declare(strict_types=1);

namespace Integrations\Tests\Fixtures;

use Illuminate\Http\Request;
use Integrations\Contracts\IdentifiesAuthenticatedUser;
use Integrations\Contracts\RedactsRequestData;
use Integrations\Data\AuthenticatedUser;
use Integrations\Models\Integration;
use Integrations\Sync\SyncSession;
use RuntimeException;

class FailingProvider extends TestProvider implements IdentifiesAuthenticatedUser, RedactsRequestData
{
    public string $message = 'failed';

    public function sensitiveRequestFields(): array
    {
        return ['password'];
    }

    public function sensitiveResponseFields(): array
    {
        return [];
    }

    public function sync(Integration $integration, SyncSession $session): void
    {
        throw new RuntimeException($this->message);
    }

    public function handleWebhook(Integration $integration, Request $request): mixed
    {
        throw new RuntimeException($this->message);
    }

    public function healthCheck(Integration $integration): bool
    {
        throw new RuntimeException($this->message);
    }

    public function authenticatedUser(Integration $integration): AuthenticatedUser
    {
        throw new RuntimeException($this->message);
    }
}
