<?php

declare(strict_types=1);

namespace Integrations;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Integrations\Concerns\ResolvesRetries;
use Integrations\Contracts\LimitsRequestLogging;
use Integrations\Contracts\RedactsRequestData;
use Integrations\Enums\FailureClass;
use Integrations\Events\RequestCompleted;
use Integrations\Events\RequestFailed;
use Integrations\Exceptions\SchemaDriftException;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationRequest;
use Integrations\Support\BinaryGuard;
use Integrations\Support\CallbackInspector;
use Integrations\Support\Config;
use Integrations\Support\EndpointPattern;
use Integrations\Support\FailureClassifier;
use Integrations\Support\JsonBody;
use Integrations\Support\ModelKey;
use Integrations\Support\Redactor;
use Integrations\Support\ResponseHelper;
use Integrations\Support\UrlRequest;
use RuntimeException;
use Spatie\LaravelData\Data;
use Throwable;

/**
 * Requests on one instance can nest, so per-request state belongs in
 * RequestContext, not in a property.
 */
final readonly class RequestExecutor
{
    use ResolvesRetries;

    private RequestCache $cache;

    private RateLimiter $rateLimiter;

    private CircuitBreaker $circuitBreaker;

    private IdempotencyKeyManager $idempotencyKeys;

    public function __construct(
        private Integration $integration,
    ) {
        $this->cache = new RequestCache($integration);
        $this->rateLimiter = new RateLimiter($integration);
        $this->circuitBreaker = new CircuitBreaker($integration);
        $this->idempotencyKeys = new IdempotencyKeyManager($integration);
    }

    /**
     * Execute a request against the integration, with caching, retries, and logging.
     *
     * @template TResponse of Data
     *
     * @param  class-string<TResponse>|null  $responseClass
     * @param  (Closure(): mixed)|(Closure(RequestContext): mixed)  $callback
     */
    public function execute(
        string $endpoint,
        string $method,
        ?string $responseClass,
        Closure $callback,
        ?Model $relatedTo,
        ?string $encodedRequestData,
        ?CarbonInterface $cacheFor,
        bool $serveStale,
        ?int $retryOfId,
        int $maxAttempts,
        ?string $idempotencyKey = null,
    ): mixed {
        $redactedRequestData = $this->redactRequestData($encodedRequestData);

        // Keying a redacted request on its unredacted body would put a
        // brute-forceable xxh128 hash of the secret in request_data_hash.
        if ($redactedRequestData !== $encodedRequestData) {
            $cacheFor = null;
            $serveStale = false;
        }

        $encodedRequestData = $redactedRequestData;
        $requestHash = RequestCache::requestDataHash($encodedRequestData);
        $url = UrlRequest::urlOf($callback);

        if ($url !== null && ($cacheFor !== null || $serveStale)) {
            $urlHash = RequestCache::urlRequestHash($url, $encodedRequestData, $this->sensitiveRequestFields());

            if ($urlHash === null) {
                $cacheFor = null;
                $serveStale = false;
            }

            $requestHash = $urlHash ?? $requestHash;
        }

        if ($cacheFor !== null) {
            $cached = $this->cache->serve($endpoint, $method, $encodedRequestData, $responseClass, $requestHash);
            if ($cached !== null) {
                return $cached;
            }
        }

        $context = new RequestContext($idempotencyKey);
        $context->linkRetriesTo($retryOfId);
        $context->identifyBy($requestHash);
        $context->nestIn(Integration::currentContext());

        return $this->idempotencyKeys->around(
            $idempotencyKey,
            fn () => $this->requestWithRetries(
                $context, $endpoint, $method, $responseClass, $callback, $relatedTo,
                $encodedRequestData, $cacheFor, $serveStale, $maxAttempts,
            ),
            $context,
        );
    }

    /**
     * @template TResponse of Data
     *
     * @param  class-string<TResponse>|null  $responseClass
     * @param  (Closure(): mixed)|(Closure(RequestContext): mixed)  $callback
     */
    private function requestWithRetries(
        RequestContext $context,
        string $endpoint,
        string $method,
        ?string $responseClass,
        Closure $callback,
        ?Model $relatedTo,
        ?string $encodedRequestData,
        ?CarbonInterface $cacheFor,
        bool $serveStale,
        int $maxAttempts,
    ): mixed {
        $callbackAcceptsContext = $this->callbackAcceptsContext($callback);

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $isLastAttempt = $attempt >= $maxAttempts;
            $allowStale = $serveStale && $isLastAttempt;

            try {
                // Re-enforce both gates on every attempt so the breaker
                // tripping or the rate limit exhausting mid-loop short-circuits
                // the next retry instead of slipping through.
                $this->circuitBreaker->enforce($context);
                $this->rateLimiter->enforce();

                return $this->executeRequest(
                    $context, $endpoint, $method, $responseClass, $callback, $callbackAcceptsContext,
                    $relatedTo, $encodedRequestData, $cacheFor, $allowStale,
                );
            } catch (Throwable $e) {
                $context->recordAttemptError($e);

                if (! $this->shouldRepeatCall($context, $e, $attempt, $maxAttempts)) {
                    return $this->serveStaleOrRethrow($context, $e, $serveStale && ! $allowStale, $endpoint, $method, $encodedRequestData, $responseClass);
                }

                usleep($this->delayBeforeRepeatMs($context, $e, $attempt) * 1000);
                $context->resetResponseMetadata();
            }
        }

        throw new RuntimeException('Retry logic exhausted without result.');
    }

    /**
     * @template TResponse of Data
     *
     * @param  class-string<TResponse>|null  $responseClass
     * @param  (Closure(): mixed)|(Closure(RequestContext): mixed)  $callback
     */
    private function executeRequest(
        RequestContext $context,
        string $endpoint,
        string $method,
        ?string $responseClass,
        Closure $callback,
        bool $callbackAcceptsContext,
        ?Model $relatedTo,
        ?string $encodedRequestData,
        ?CarbonInterface $cacheFor,
        bool $serveStale,
    ): mixed {
        $startTime = microtime(true);
        $responseSuccess = false;
        $responseData = null;
        $error = null;
        $failureClass = null;

        try {
            $raw = $this->invokeCallback($context, $callback, $callbackAcceptsContext);

            try {
                [$responseCode, $responseData, $parsed] = ResponseHelper::normalize($raw);
            } finally {
                $this->rateLimiter->recordUsage($context);
            }

            $result = $this->convertResponse($parsed, $responseClass, $endpoint, $cacheFor);
            $responseSuccess = true;
        } catch (Throwable $e) {
            $failureClass = FailureClassifier::classify($e, $this->integration->provider());
            $this->circuitBreaker->recordFailure($failureClass, $context);

            [$responseCode, $error, $result] = $this->handleRequestError(
                $context, $e, $failureClass, $startTime, $endpoint, $method, $responseClass, $encodedRequestData,
                $relatedTo, $responseData, $cacheFor, $serveStale,
            );
        }

        $durationMs = (int) ((microtime(true) - $startTime) * 1_000);

        $request = $this->persistRequest(
            $context, $endpoint, $method, $encodedRequestData,
            $relatedTo, $responseCode, $responseData, $responseSuccess,
            $error, $failureClass, $durationMs, $cacheFor,
        );

        if ($responseSuccess) {
            $this->circuitBreaker->recordSuccess($context);
            RequestCompleted::dispatch($this->integration, $request);
            $this->integration->recordSuccess();
        } else {
            RequestFailed::dispatch($this->integration, $request);
            // $failureClass is always set on the failure path: the catch above
            // assigns it before handleRequestError(), which only returns (vs.
            // rethrows) once it has.
            $this->integration->recordFailure($failureClass);
        }

        return $result;
    }

    /**
     * @param  (Closure(): mixed)|(Closure(RequestContext): mixed)  $callback
     */
    private function callbackAcceptsContext(Closure $callback): bool
    {
        return CallbackInspector::acceptsContext($callback);
    }

    /**
     * Invoke the user closure, passing the active RequestContext if the
     * closure declared a parameter. The thread-local hook is also set so
     * closures wrapped behind layers (and zero-arg ones) can reach
     * Integration::currentContext() if they need to.
     *
     * @param  (Closure(): mixed)|(Closure(RequestContext): mixed)  $callback
     */
    private function invokeCallback(RequestContext $context, Closure $callback, bool $callbackAcceptsContext): mixed
    {
        $arguments = self::callbackArguments($context, $callbackAcceptsContext);

        // Save and restore so a closure that nests another integration call
        // doesn't clobber the outer context when the inner call unwinds.
        $previousContext = Integration::currentContext();
        Integration::setCurrentContext($context);

        try {
            $response = $callback(...$arguments);
        } catch (Throwable $e) {
            $context->recordCallbackError($e);
            $this->rateLimiter->recordUsageOfFailedCall($context);

            throw $e;
        } finally {
            Integration::setCurrentContext($previousContext);
        }

        $context->markCallbackReturned();

        return $response;
    }

    /**
     * @return list<RequestContext>
     */
    private static function callbackArguments(RequestContext $context, bool $callbackAcceptsContext): array
    {
        if (! $callbackAcceptsContext) {
            return [];
        }

        return [$context];
    }

    /**
     * @template TResponse of Data
     *
     * @param  class-string<TResponse>|null  $responseClass
     * @return array{?int, array<string, mixed>, mixed}
     *
     * @throws Throwable
     */
    private function handleRequestError(
        RequestContext $context,
        Throwable $e,
        FailureClass $failureClass,
        float $startTime,
        string $endpoint,
        string $method,
        ?string $responseClass,
        ?string $encodedRequestData,
        ?Model $relatedTo,
        ?string $responseData,
        ?CarbonInterface $cacheFor,
        bool $serveStale,
    ): array {
        $sensitiveFields = $this->sensitiveRequestFields();

        $error = [
            'class' => $e::class,
            'message' => Redactor::redactUrls($e->getMessage(), $sensitiveFields),
            'code' => $e->getCode(),
            'trace' => mb_strcut(Redactor::redactUrls($e->getTraceAsString(), $sensitiveFields), 0, 2000),
            IntegrationRequest::ERROR_AFTER_RESPONSE => $context->callbackReturned(),
        ];

        $responseCode = ResponseHelper::extractStatusCode($e);

        $result = null;

        if ($serveStale) {
            $result = $this->cache->serveStale($endpoint, $method, $encodedRequestData, $responseClass, $context->requestHash());
        }

        if ($result === null) {
            $this->integration->recordFailure($failureClass);
            $durationMs = (int) ((microtime(true) - $startTime) * 1_000);

            $request = $this->persistRequest(
                $context, $endpoint, $method, $encodedRequestData,
                $relatedTo, $responseCode, $responseData, false,
                $error, $failureClass, $durationMs, $cacheFor,
            );

            RequestFailed::dispatch($this->integration, $request);

            throw $e;
        }

        return [$responseCode, $error, $result];
    }

    /**
     * @param  array<string, mixed>|null  $error
     */
    private function persistRequest(
        RequestContext $context,
        string $endpoint,
        string $method,
        ?string $requestData,
        ?Model $relatedTo,
        ?int $responseCode,
        ?string $responseData,
        bool $responseSuccess,
        ?array $error,
        ?FailureClass $failureClass,
        int $durationMs,
        ?CarbonInterface $cacheFor,
    ): IntegrationRequest {
        $provider = $this->integration->provider();

        if ($provider instanceof RedactsRequestData && $responseData !== null) {
            $redactedResponseData = Redactor::redact($responseData, $provider->sensitiveResponseFields());

            if ($redactedResponseData !== $responseData) {
                $cacheFor = null;
            }

            $responseData = $redactedResponseData;
        }

        [$responseData, $cacheFor] = BinaryGuard::sanitizeResponseBody($responseData, $cacheFor);

        if (JsonBody::isUnencodable($responseData)) {
            $cacheFor = null;
        }

        $responseData = $this->limitStoredResponseBody(
            $context,
            $responseData,
            $endpoint,
            $method,
            $cacheFor,
        );

        $relatedId = null;

        if ($relatedTo !== null) {
            $relatedId = ModelKey::toString($relatedTo->getKey());
        }

        $request = $this->integration->requests()->create([
            'endpoint' => $endpoint,
            'method' => $method,
            'request_data' => RequestCache::storedRequestData($requestData),
            'request_data_hash' => $context->requestHash(),
            'idempotency_key' => $context->idempotencyKey,
            'provider_request_id' => $context->providerRequestId(),
            'retry_of' => $context->retryOfId(),
            'related_type' => $relatedTo?->getMorphClass(),
            'related_id' => $relatedId,
            'response_code' => $responseCode,
            'response_data' => $responseData,
            'response_success' => $responseSuccess,
            'error' => $error,
            'failure_class' => $failureClass?->value,
            'duration_ms' => $durationMs,
            'expires_at' => $cacheFor,
        ]);

        $context->linkRetriesTo($request->id);
        $this->integration->trackSyncRequestId($request->id);

        return $request;
    }

    /**
     * Drop or truncate a stored response body per the provider's opt-out and
     * the configured size cap. Both only govern what is kept for debugging:
     * a body the package reads back is returned untouched, because a cached
     * response is the cache's payload and an idempotent write's response
     * backs `IdempotencyConflict` recovery. Storing a stub in either place
     * would turn a logging setting into a correctness bug.
     */
    private function limitStoredResponseBody(
        RequestContext $context,
        ?string $responseData,
        string $endpoint,
        string $method,
        ?CarbonInterface $cacheFor,
    ): ?string {
        if ($responseData === null || $responseData === '') {
            return $responseData;
        }

        if ($cacheFor !== null || $context->idempotencyKey !== null) {
            return $responseData;
        }

        $provider = $this->integration->provider();

        if ($provider instanceof LimitsRequestLogging
            && EndpointPattern::matchesAny($provider->unloggedResponseEndpoints(), $endpoint, $method)) {
            return sprintf('[response body not stored: %s bytes; provider opted out]', number_format(mb_strlen($responseData, '8bit')));
        }

        $maxBytes = Config::loggingMaxResponseBytes();

        if ($maxBytes !== null && mb_strlen($responseData, '8bit') > $maxBytes) {
            // Reserve the marker's own length so the stored value stays within
            // the cap rather than the cap plus a marker. The 1KB config floor
            // leaves ample room for it.
            $marker = sprintf(
                '... [truncated from %s bytes; over logging.max_response_bytes]',
                number_format(mb_strlen($responseData, '8bit')),
            );

            return mb_strcut($responseData, 0, $maxBytes - mb_strlen($marker, '8bit')).$marker;
        }

        return $responseData;
    }

    /**
     * Attempt to serve a stale cached response; rethrow the original exception if unavailable.
     *
     * @template TResponse of Data
     *
     * @param  class-string<TResponse>|null  $responseClass
     *
     * @throws Throwable
     */
    private function serveStaleOrRethrow(
        RequestContext $context,
        Throwable $e,
        bool $tryStale,
        string $endpoint,
        string $method,
        ?string $encodedRequestData,
        ?string $responseClass,
    ): mixed {
        $stale = null;

        if ($tryStale) {
            $stale = $this->cache->serveStale($endpoint, $method, $encodedRequestData, $responseClass, $context->requestHash());
        }

        if ($stale !== null) {
            return $stale;
        }

        throw $e;
    }

    /**
     * @param  class-string<Data>|null  $responseClass
     */
    private function convertResponse(mixed $parsed, ?string $responseClass, string $endpoint, ?CarbonInterface $cacheFor): mixed
    {
        if ($responseClass !== null && (is_array($parsed) || is_object($parsed))) {
            try {
                return $responseClass::from($parsed);
            } catch (Throwable $e) {
                throw new SchemaDriftException(
                    integration: $this->integration,
                    responseClass: $responseClass,
                    parsedData: $parsed,
                    source: 'live',
                    previous: $e,
                );
            }
        }

        if ($cacheFor !== null && $responseClass === null && is_object($parsed)) {
            Log::warning("Caching response for '{$endpoint}' without a responseClass: cached responses will be returned as arrays, not ".get_class($parsed).'. Use ->as(...) on the fluent builder for type-consistent caching.');
        }

        return $parsed;
    }

    private function redactRequestData(?string $requestData): ?string
    {
        if ($requestData === null) {
            return null;
        }

        return Redactor::redact($requestData, $this->sensitiveRequestFields());
    }

    /**
     * @return list<string>
     */
    private function sensitiveRequestFields(): array
    {
        $provider = $this->integration->provider();

        if ($provider instanceof RedactsRequestData) {
            return $provider->sensitiveRequestFields();
        }

        return [];
    }
}
