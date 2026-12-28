<?php

declare(strict_types=1);

namespace Integrations\Concerns;

use Integrations\Contracts\CustomizesRetry;
use Integrations\Exceptions\RetryableException;
use Integrations\RequestContext;
use Integrations\RequestExecutor;
use Integrations\RetryHandler;
use Integrations\Support\Config;
use Integrations\Support\FailureClassifier;
use Integrations\Support\ResponseHelper;
use Throwable;

/**
 * Retry-decision logic for the RequestExecutor: whether to retry, how long to
 * wait, and how to find a RetryableException in the chain. Kept separate from
 * the executor's request/response plumbing.
 *
 * @mixin RequestExecutor
 */
trait ResolvesRetries
{
    /**
     * Whether to make the upstream call again. `$e` alone can't decide: a
     * listener or a query can throw it after the call has finished or has failed
     * permanently.
     */
    private function shouldRepeatCall(RequestContext $context, Throwable $e, int $attempt, int $maxAttempts): bool
    {
        if ($context->forbidsRetryAfter($e)) {
            return false;
        }

        $callbackError = $context->callbackError();

        if ($callbackError !== null && $callbackError !== $e && ! $this->shouldRetry($callbackError, $attempt, $maxAttempts)) {
            return false;
        }

        if ($this->reportedLimitDelayMs($context) > Config::retryAfterMaxMs()) {
            return false;
        }

        return $this->shouldRetry($e, $attempt, $maxAttempts);
    }

    /**
     * The delay before the retry, which lasts at least until the limit that the
     * call reported ends.
     */
    private function delayBeforeRepeatMs(RequestContext $context, Throwable $e, int $attempt): int
    {
        return max($this->resolveRetryDelay($e, $attempt), $this->reportedLimitDelayMs($context));
    }

    private function reportedLimitDelayMs(RequestContext $context): int
    {
        $until = $context->rateLimitedUntil($this->integration->id);

        if ($until === null) {
            return 0;
        }

        return max(0, $until - (int) now()->timestamp) * 1000;
    }

    private function shouldRetry(Throwable $e, int $attempt, int $maxAttempts): bool
    {
        $retryableException = self::findRetryableException($e);

        if ($retryableException === null && ! $this->isRetryableViaProvider($e)) {
            return false;
        }

        $cap = $retryableException?->maxAttempts;

        return $attempt < min($maxAttempts, $cap ?? $maxAttempts);
    }

    private function isRetryableViaProvider(Throwable $e): bool
    {
        $provider = $this->integration->provider();
        $providerRetryable = null;

        if ($provider instanceof CustomizesRetry) {
            $providerRetryable = $provider->isRetryable($e);
        }

        if ($providerRetryable !== null) {
            return $providerRetryable;
        }

        if (RetryHandler::isRetryable($e)) {
            return true;
        }

        // Last resort: let classification decide, so a provider that implements
        // only ClassifiesFailures (no CustomizesRetry) still retries upstream
        // faults and throttles.
        return FailureClassifier::classify($e, $provider)->isRetryable();
    }

    private function resolveRetryDelay(Throwable $e, int $attempt): int
    {
        // RetryableException::retryAfterSeconds takes priority over CustomizesRetry.
        // RetryHandler::calculateDelayMs already honors it, so route there directly.
        $retryableException = self::findRetryableException($e);
        if ($retryableException !== null && $retryableException->retryAfterSeconds !== null) {
            return RetryHandler::calculateDelayMs($e, $attempt);
        }

        $provider = $this->integration->provider();
        $statusCode = ResponseHelper::extractStatusCode($e);
        $providerDelay = null;

        if ($provider instanceof CustomizesRetry) {
            $providerDelay = $provider->retryDelayMs($e, $attempt, $statusCode);
        }

        return $providerDelay ?? RetryHandler::calculateDelayMs($e, $attempt);
    }

    private static function findRetryableException(Throwable $e): ?RetryableException
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RetryableException) {
                return $current;
            }
        }

        return null;
    }
}
