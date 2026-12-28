<?php

declare(strict_types=1);

namespace Integrations\Inbound;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Integrations\Contracts\ServiceAccount;
use Laravel\Sanctum\HasApiTokens;
use LogicException;

final class InboundAuthentication
{
    public static function register(): void
    {
        $model = self::model();
        self::checkGuards($model);
        $guard = ['driver' => 'integrations', 'provider' => 'integrations'];
        $provider = ['driver' => 'eloquent', 'model' => $model];

        if (config('auth.guards.integrations', $guard) !== $guard
            || config('auth.providers.integrations', $provider) !== $provider) {
            throw new LogicException('The guard and provider names "integrations" are reserved for service accounts.');
        }

        config(['auth.guards.integrations' => $guard, 'auth.providers.integrations' => $provider]);
        Auth::viaRequest('integrations', new InboundGuard(
            auth(), self::expiration(), 'integrations', config('sanctum.last_used_at', true) !== false,
        ));
    }

    /**
     * @return class-string<Model&ServiceAccount>
     */
    public static function model(): string
    {
        $model = config('integrations.inbound.model');
        if ($model === null) {
            throw new LogicException('Configure a service account model before you issue credentials.');
        }
        if (! trait_exists(HasApiTokens::class)) {
            throw new LogicException('Install laravel/sanctum to authenticate service accounts.');
        }
        if (! is_string($model) || ! is_a($model, Model::class, true)
            || ! is_a($model, ServiceAccount::class, true) || ! in_array(HasApiTokens::class, class_uses_recursive($model), true)) {
            throw new LogicException('Configure a service account model that implements Integrations\Contracts\ServiceAccount and uses Laravel\Sanctum\HasApiTokens.');
        }

        return $model;
    }

    public static function expiration(): ?int
    {
        $value = config('sanctum.expiration');
        if ($value === null) {
            return null;
        }
        $minutes = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (! is_int($minutes)) {
            throw new LogicException('sanctum.expiration');
        }

        return $minutes;
    }

    private static function checkGuards(string $model): void
    {
        foreach (config()->array('auth.guards') as $guard) {
            if (! is_array($guard) || ($guard['driver'] ?? null) !== 'sanctum') {
                continue;
            }
            $provider = $guard['provider'] ?? null;
            $other = null;
            if (is_string($provider)) {
                $other = config("auth.providers.{$provider}.model");
            }
            if (! is_string($other) || is_a($model, $other, true)) {
                throw new LogicException('Before you enable service accounts, configure each existing Sanctum guard to use a user provider that excludes service accounts.');
            }
        }
    }
}
