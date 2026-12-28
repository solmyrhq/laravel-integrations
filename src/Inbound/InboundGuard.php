<?php

declare(strict_types=1);

namespace Integrations\Inbound;

use Illuminate\Http\Request;
use Integrations\Contracts\ServiceAccount;
use Laravel\Sanctum\Guard;
use Laravel\Sanctum\PersonalAccessToken;

final class InboundGuard extends Guard
{
    #[\Override]
    public function __invoke(Request $request): ?ServiceAccount
    {
        $account = parent::__invoke($request);
        if (! $account instanceof ServiceAccount || ! $account->currentAccessToken() instanceof PersonalAccessToken) {
            return null;
        }

        return $account;
    }

    #[\Override]
    protected function isValidAccessToken(mixed $accessToken): bool
    {
        if (! $accessToken instanceof PersonalAccessToken || ! parent::isValidAccessToken($accessToken)) {
            return false;
        }
        $account = $accessToken->getRelationValue('tokenable');

        return $account instanceof ServiceAccount && $account::class === InboundAuthentication::model() && $account->isEnabled();
    }

    #[\Override]
    protected function getTokenFromRequest(Request $request): ?string
    {
        $token = parent::getTokenFromRequest($request);
        $header = $request->headers->get('Authorization');
        if ($token === null || $header === null || strncasecmp($header, 'Bearer ', 7) !== 0
            || mb_substr($header, 7) !== $token || ! $this->isValidBearerToken($token)) {
            return null;
        }

        return $token;
    }
}
