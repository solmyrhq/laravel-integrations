<?php

declare(strict_types=1);

namespace Integrations\Support;

use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Log;
use Integrations\Models\Integration;
use ReflectionMethod;

/**
 * Adds an integration to the log context for the length of a scope. Each
 * `push()` must have its own `clear()`, which restores the integration of the
 * outer scope.
 */
class IntegrationContext
{
    private const KEYS = [
        'integration_id',
        'integration_provider',
        'integration_name',
        'integration_operation',
    ];

    /** @var list<array{integration_id: int, integration_provider: string, integration_name: string, integration_operation: string|null}> */
    private static array $scopes = [];

    public static function push(Integration $integration, ?string $operation = null): void
    {
        self::dropAbandonedScopes();

        $context = [
            'integration_id' => $integration->id,
            'integration_provider' => $integration->provider,
            'integration_name' => $integration->name,
            'integration_operation' => $operation,
        ];

        self::$scopes[] = $context;

        Log::shareContext($context);
    }

    public static function clear(): void
    {
        self::dropAbandonedScopes();

        array_pop(self::$scopes);
        self::forgetKeys();

        $outer = array_key_last(self::$scopes);

        if ($outer !== null) {
            Log::shareContext(self::$scopes[$outer]);
        }
    }

    /**
     * Drop the scopes that an earlier job or request never cleared. The queue
     * worker and Octane flush the log context between jobs and requests, but not
     * `$scopes`.
     */
    private static function dropAbandonedScopes(): void
    {
        $innermost = array_key_last(self::$scopes);

        if ($innermost === null) {
            return;
        }

        $sharedId = Log::sharedContext()['integration_id'] ?? null;

        if ($sharedId !== self::$scopes[$innermost]['integration_id']) {
            self::$scopes = [];
        }
    }

    private static function forgetKeys(): void
    {
        $shared = Log::sharedContext();

        foreach (self::KEYS as $key) {
            unset($shared[$key]);
        }

        // On Laravel 11, `withoutContext()` takes no keys and removes the whole
        // context of a channel, including the application's own.
        if (self::canRemoveKeysFromChannels()) {
            Log::withoutContext(self::KEYS);
        } else {
            Log::shareContext(array_fill_keys(self::KEYS, null));
        }

        Log::flushSharedContext();

        if ($shared !== []) {
            Log::shareContext($shared);
        }
    }

    private static function canRemoveKeysFromChannels(): bool
    {
        return (new ReflectionMethod(LogManager::class, 'withoutContext'))->getNumberOfParameters() > 0;
    }
}
