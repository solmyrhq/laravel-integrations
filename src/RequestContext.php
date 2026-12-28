<?php

declare(strict_types=1);

namespace Integrations;

use Carbon\CarbonInterface;
use InvalidArgumentException;
use Throwable;

/**
 * Per-request mutable context shared between core's RequestExecutor and the
 * adapter closure. Adapters read the resolved idempotency key (if any) and
 * report response metadata back via reportResponseMetadata(). Core uses
 * what the closure reports to feed adaptive rate limiting and to persist the
 * provider's request ID alongside the IntegrationRequest row.
 *
 * One context is created per Integration::request() call. The idempotency
 * key is preserved across inner retry attempts (that's the whole point);
 * the response metadata is reset between retries so a previous attempt's
 * metadata doesn't leak into the persistence of the current one.
 *
 * Closures opt in by typing the first parameter as RequestContext:
 *
 *   ->post(function (RequestContext $ctx) use ($params): Charge {
 *       $charge = $sdk->charges->create($params, ['idempotency_key' => $ctx->idempotencyKey]);
 *       $ctx->reportResponseMetadata(providerRequestId: $sdk->getLastResponse()?->headers['Request-Id'] ?? null);
 *       return $charge;
 *   });
 *
 * Zero-arg closures (`fn () => ...`) continue to work; the context is just
 * not passed in. Closures that can't accept an arg can still reach for
 * `Integration::currentContext()` as an escape hatch.
 */
final class RequestContext
{
    /**
     * Maximum length, in characters, of the idempotency key carried in
     * the request context. Aligned with `IntegrationIdempotencyKey::MAX_KEY_LENGTH`
     * (191, the MySQL utf8mb4 InnoDB index prefix limit) so a key that
     * fits in the context also fits in the at-most-once table.
     *
     * The key is caller-controlled, so we throw when it's too long; the
     * provider request ID is upstream-controlled and gets truncated
     * silently rather than failing a request just because the upstream
     * shipped a longer-than-expected value.
     */
    public const MAX_IDEMPOTENCY_KEY_LENGTH = 191;

    public const MAX_PROVIDER_REQUEST_ID_LENGTH = 128;

    private ?string $providerRequestId = null;

    private ?int $rateLimitRemaining = null;

    private ?CarbonInterface $rateLimitResetAt = null;

    private ?int $retryAfterSeconds = null;

    private ?int $retryOfId = null;

    private ?self $outer = null;

    private ?string $requestHash = null;

    private ?string $probeToken = null;

    private bool $callbackReturned = false;

    private ?Throwable $callbackError = null;

    private ?Throwable $errorAfterResponse = null;

    /** @var array<int, int> */
    private array $rateLimitedUntil = [];

    public function __construct(
        public readonly ?string $idempotencyKey = null,
    ) {
        if ($idempotencyKey !== null && mb_strlen($idempotencyKey) > self::MAX_IDEMPOTENCY_KEY_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'Idempotency key must be at most %d characters; got %d.',
                self::MAX_IDEMPOTENCY_KEY_LENGTH,
                mb_strlen($idempotencyKey),
            ));
        }
    }

    /**
     * Report response metadata extracted from the provider's response.
     * Each parameter is independent: a null arg leaves the existing value
     * alone, so adapters can call this multiple times to fill different
     * fields without clobbering earlier ones.
     */
    public function reportResponseMetadata(
        ?string $providerRequestId = null,
        ?int $rateLimitRemaining = null,
        ?CarbonInterface $rateLimitResetAt = null,
        ?int $retryAfterSeconds = null,
    ): void {
        if ($providerRequestId !== null) {
            $this->providerRequestId = mb_strcut($providerRequestId, 0, self::MAX_PROVIDER_REQUEST_ID_LENGTH);
        }
        if ($rateLimitRemaining !== null) {
            $this->rateLimitRemaining = $rateLimitRemaining;
        }
        if ($rateLimitResetAt !== null) {
            $this->rateLimitResetAt = $rateLimitResetAt;
        }
        if ($retryAfterSeconds !== null) {
            $this->retryAfterSeconds = $retryAfterSeconds;
        }
    }

    public function providerRequestId(): ?string
    {
        return $this->providerRequestId;
    }

    public function rateLimitRemaining(): ?int
    {
        return $this->rateLimitRemaining;
    }

    public function rateLimitResetAt(): ?CarbonInterface
    {
        return $this->rateLimitResetAt;
    }

    public function retryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }

    /**
     * The ID of the IntegrationRequest that the next saved attempt is a retry
     * of, or null if it is not a retry.
     *
     * @internal Called by RequestExecutor.
     */
    public function retryOfId(): ?int
    {
        return $this->retryOfId;
    }

    /**
     * Set the request that later attempts are retries of. Only the first ID is
     * kept: every retry links to the original, not to the previous attempt.
     *
     * @internal Called by RequestExecutor.
     */
    public function linkRetriesTo(?int $requestId): void
    {
        $this->retryOfId ??= $requestId;
    }

    /**
     * Set the context of the request whose callback makes this one.
     *
     * @internal Called by RequestExecutor.
     */
    public function nestIn(?self $outer): void
    {
        $this->outer = $outer;
    }

    /**
     * The hash that identifies the request among those with the same endpoint
     * and method. It is null for a request without data, unless it is a URL
     * request that uses the cache.
     *
     * @internal Called by RequestExecutor.
     */
    public function requestHash(): ?string
    {
        return $this->requestHash;
    }

    /**
     * @internal Called by RequestExecutor.
     */
    public function identifyBy(?string $requestHash): void
    {
        $this->requestHash = $requestHash;
    }

    /**
     * @internal Called by CircuitBreaker when this request claims the probe slot.
     */
    public function holdProbe(string $token): void
    {
        $this->probeToken = $token;
    }

    /**
     * Whether this request, or one whose callback it runs in, claimed the probe
     * slot with this token.
     *
     * @internal Called by CircuitBreaker.
     */
    public function belongsToProbe(string $token): bool
    {
        return $this->probeToken === $token || $this->isInsideProbe($token);
    }

    /**
     * Whether this request runs in the callback of the request that claimed the
     * probe slot with this token.
     *
     * @internal Called by CircuitBreaker.
     */
    public function isInsideProbe(string $token): bool
    {
        return $this->outer?->belongsToProbe($token) ?? false;
    }

    /**
     * @internal Called by RequestExecutor.
     */
    public function markCallbackReturned(): void
    {
        $this->callbackReturned = true;
    }

    /**
     * Whether the callback has returned, which means that the upstream call was
     * made and must not be repeated.
     *
     * @internal Called by RequestExecutor and IdempotencyKeyManager.
     */
    public function callbackReturned(): bool
    {
        return $this->callbackReturned;
    }

    /**
     * @internal Called by RequestExecutor.
     */
    public function recordCallbackError(Throwable $e): void
    {
        $this->callbackError = $e;
    }

    /**
     * The exception that the callback threw in the current attempt, if any.
     *
     * @internal Called by RequestExecutor.
     */
    public function callbackError(): ?Throwable
    {
        return $this->callbackError;
    }

    /**
     * Record the exception that ended an attempt. If the callback had already
     * returned, neither this request nor an outer one may be retried because of
     * that exception.
     *
     * @internal Called by RequestExecutor.
     */
    public function recordAttemptError(Throwable $e): void
    {
        if ($this->callbackReturned) {
            $this->forbidRetryAfter($e);
        }
    }

    private function forbidRetryAfter(Throwable $e): void
    {
        $this->errorAfterResponse = $e;
        $this->outer?->forbidRetryAfter($e);
    }

    /**
     * @internal Called by RequestExecutor.
     */
    public function forbidsRetryAfter(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current === $this->errorAfterResponse) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record, on this request and its outer ones, when the limit reported for an
     * integration ends, as a Unix timestamp.
     *
     * @internal Called by RateLimiter.
     */
    public function markRateLimited(int $integrationId, int $until): void
    {
        $this->rateLimitedUntil[$integrationId] = max($until, $this->rateLimitedUntil[$integrationId] ?? 0);
        $this->outer?->markRateLimited($integrationId, $until);
    }

    /**
     * @internal Called by RequestExecutor.
     */
    public function rateLimitedUntil(int $integrationId): ?int
    {
        return $this->rateLimitedUntil[$integrationId] ?? null;
    }

    /**
     * Reset the response metadata and the callback error between retry attempts
     * within a single Integration::request() call. The idempotency key is
     * intentionally not reset; it stays stable so the provider can dedupe the
     * retry.
     *
     * @internal Called by RequestExecutor between attempts.
     */
    public function resetResponseMetadata(): void
    {
        $this->providerRequestId = null;
        $this->rateLimitRemaining = null;
        $this->rateLimitResetAt = null;
        $this->retryAfterSeconds = null;
        $this->callbackError = null;
    }
}
