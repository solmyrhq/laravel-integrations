<?php

declare(strict_types=1);

namespace Integrations\Inbound;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Integrations\Contracts\ServiceAccount;
use InvalidArgumentException;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;
use RuntimeException;

final class CredentialManager
{
    /**
     * @param  list<string>  $abilities
     */
    public function issue(Model&ServiceAccount $account, string $name, array $abilities, ?DateTimeInterface $expiresAt = null): NewAccessToken
    {
        return $account->getConnection()->transaction(function () use ($account, $name, $abilities, $expiresAt): NewAccessToken {
            return $this->create($this->lockAccount($account), $name, $abilities, $expiresAt);
        });
    }

    public function rotate(
        Model&ServiceAccount $account,
        PersonalAccessToken $credential,
        DateTimeInterface $overlapUntil,
        ?DateTimeInterface $expiresAt = null,
    ): NewAccessToken {
        return $account->getConnection()->transaction(fn (): NewAccessToken => $this->replace(
            $this->lockAccount($account), $credential, $overlapUntil, $expiresAt,
        ));
    }

    public function revoke(Model&ServiceAccount $account, PersonalAccessToken $credential): void
    {
        $account->getConnection()->transaction(function () use ($account, $credential): void {
            $this->delete($this->lockCredential($this->lockAccount($account), $credential));
        });
    }

    private function delete(PersonalAccessToken $token): void
    {
        if ($token->delete() !== true) {
            throw new RuntimeException('The credential could not be revoked.');
        }
    }

    private function replace(Model&ServiceAccount $owner, PersonalAccessToken $credential, DateTimeInterface $overlapUntil, ?DateTimeInterface $expiresAt): NewAccessToken
    {
        $old = $this->lockCredential($owner, $credential);
        $expiry = $this->expiry($old);
        if ($overlapUntil <= now()) {
            throw new InvalidArgumentException('Set the overlap period to end in the future.');
        }
        $name = $old->getAttribute('name');
        if (! is_string($name)) {
            throw new InvalidArgumentException('name');
        }
        $replacement = $this->create($owner, $name, $old->getAttribute('abilities'), $expiresAt ?? $expiry);
        if ($expiry === null || $expiry > $overlapUntil) {
            $old->setAttribute('expires_at', $overlapUntil);
            if (! $old->save()) {
                throw new RuntimeException('The credential could not be saved.');
            }
        }

        return $replacement;
    }

    private function expiry(PersonalAccessToken $old): ?DateTimeInterface
    {
        $expiry = $old->getAttribute('expires_at');
        $created = $old->getAttribute('created_at');
        $minutes = InboundAuthentication::expiration() ?? 0;
        if ($minutes > 0 && (! $created instanceof DateTimeInterface || $created <= now()->subMinutes($minutes))) {
            throw new InvalidArgumentException('The credential has expired.');
        }
        if ($expiry !== null && (! $expiry instanceof DateTimeInterface || $expiry <= now())) {
            throw new InvalidArgumentException('The credential has expired.');
        }

        return $expiry;
    }

    private function lockAccount(Model&ServiceAccount $account): Model&ServiceAccount
    {
        if ($account::class !== InboundAuthentication::model() || ! $account->exists) {
            throw new InvalidArgumentException('Configure a service account model before you issue credentials.');
        }
        $owner = $account->newQuery()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
        if ($owner->tokens()->getRelated()->getConnection() !== $owner->getConnection()) {
            throw new LogicException('Use the same database connection for the service account and its tokens.');
        }

        return $owner;
    }

    private function lockCredential(Model&ServiceAccount $account, PersonalAccessToken $credential): PersonalAccessToken
    {
        $token = $account->tokens()->whereKey($credential->getKey())->lockForUpdate()->first();
        if (! $token instanceof PersonalAccessToken || ! $token->is($credential)) {
            throw new InvalidArgumentException('The credential does not belong to this service account.');
        }

        return $token;
    }

    private function create(Model&ServiceAccount $account, string $name, mixed $abilities, ?DateTimeInterface $expiresAt): NewAccessToken
    {
        if (! $account->isEnabled()) {
            throw new LogicException('Activate the service account before you issue a credential.');
        }
        if ($expiresAt !== null && $expiresAt <= now()) {
            throw new InvalidArgumentException('Set the expiration time to a future date and time.');
        }
        if (! is_array($abilities) || ! array_is_list($abilities) || $abilities === []) {
            throw new InvalidArgumentException('Specify at least one ability explicitly.');
        }
        foreach ($abilities as $ability) {
            if (! is_string($ability) || trim($ability) === '' || $ability === '*') {
                throw new InvalidArgumentException('Specify at least one ability explicitly.');
            }
        }

        $token = $account->createToken($name, $abilities, $expiresAt);
        if (! $token->accessToken->exists) {
            throw new RuntimeException('The credential could not be saved.');
        }

        return $token;
    }
}
