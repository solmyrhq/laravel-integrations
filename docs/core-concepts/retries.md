---
description: "By default, a GET request gets three attempts on transient errors and other requests get one. Throw RetryableException to mark an error as retryable."
---

# Retries

The package tries a GET request up to three times on transient errors. Other methods get one attempt by default. Set `withAttempts()` on the builder or pass `maxAttempts` to `request()` to change the total.

## Basic usage

```php
$tickets = $integration
    ->at('/api/v2/tickets.json')
    ->as(TicketListResponse::class)
    ->withAttempts(3)
    ->get(fn () => Http::get($url)->throw());
```

The package checks the circuit breaker and rate limiter before each attempt. It logs each call separately and sets `retry_of` on retries to the first attempt's ID. For writes, check whether you can [safely repeat the call](/core-concepts/idempotency#unknown-outcomes).

## After the closure returns

Once the closure returns, a later exception cannot trigger a retry. This applies if a listener throws, the response does not fit its Data class, or the package fails to save the request row or record a rate limit. The package keeps the [idempotency key](/core-concepts/idempotency#what-happens-when) for that call. The caller gets the exception unless a [stale cache fallback](/core-concepts/response-caching#stale-cache-fallback) supplies a response.

If that exception reaches an outer request, the package skips the outer retry too. This also applies if the outer closure wraps the exception and passes it as `previous`. If the outer closure handles the error and later throws an unrelated exception, the usual retry rules apply to that error.

## Backoff strategy

The package uses these defaults when the closure throws and attempts remain.

| Signal | Default behaviour |
|--------|-------------------|
| `Retry-After` on a retryable error | Wait for the header delay, up to the [configured maximum](#configuration). |
| 429 without a usable `Retry-After` | Wait 30 seconds. |
| 5xx except 501 without a usable `Retry-After` | Wait 2 seconds times the attempt number. |
| Connection error | Wait 1 second times the attempt number. |
| 501 or 4xx except 429 | Skip the retry. |

By default, a 429 does not count against the [circuit breaker](/advanced/circuit-breaker#what-counts-as-a-failure) or [health](/core-concepts/health-monitoring). A [rate limit reported by the closure](/core-concepts/rate-limiting#interaction-with-retries) can extend the delay or prevent the retry.

## RetryableException

When your code knows an error is retryable, throw `RetryableException`:

```php
use Integrations\Exceptions\RetryableException;

throw new RetryableException(
    'GitHub API secondary rate limit',
    retryAfterSeconds: 60,
);
```

The exception accepts two optional hints:

| Parameter           | Description                                                                  |
|---------------------|------------------------------------------------------------------------------|
| `retryAfterSeconds` | Delay before the next attempt (capped by `retry_after_max_seconds` config)   |
| `maxAttempts`       | Maximum attempts for this specific error (caps the executor's `maxAttempts`) |

`RetryableException` marks an error as retryable even if the provider would reject a retry. The attempt limits and [rules for completed calls](#after-the-closure-returns) still apply. You can wrap an SDK exception to supply the delay.

```php
catch (ZendeskRateLimitException $e) {
    throw new RetryableException(
        'Zendesk rate limited',
        retryAfterSeconds: $e->getRetryAfter(),
        previous: $e,
    );
}
```

Domain-specific subclasses work too: extend `RetryableException`.

## SDK exception support

The package follows `getPrevious()` to find connection errors and HTTP status codes. It recognises [common SDK accessors](/advanced/circuit-breaker#what-counts-as-a-failure). It looks for `Retry-After` on the first response it finds in the chain. It can read the response from a Laravel HTTP client `RequestException` or an exception whose `getResponse()` returns a PSR-7 response.

If the package cannot read the status, you can tell it which errors to retry.

- Wrap a transient error in [`RetryableException`](#retryableexception) inside the closure.
- Implement [`CustomizesRetry`](/advanced/custom-retry) to choose which errors to retry and how long to wait.
- Implement [`ClassifiesFailures`](/advanced/circuit-breaker#provider-classification) to classify errors for both retries and the circuit breaker. The package treats `Upstream` and `Throttle` as retryable when the other checks leave the decision to the classifier.

## Standalone retry handler

The `RetryHandler` can be used independently of `Integration::request()`:

```php
use Integrations\RetryHandler;

$result = RetryHandler::execute(
    callback: fn () => Http::get($url)->throw(),
    maxAttempts: 3,
    retryableStatusCodes: [429, 500, 502, 503, 504],
    onRetry: function (int $attempt, Throwable $e) {
        Log::warning("Retry attempt {$attempt}", ['error' => $e->getMessage()]);
    },
);
```

## Configuration

Set `retry_after_max_seconds` in `config/integrations.php` to cap delays from `Retry-After` headers and `RetryableException`. If a [reported rate limit](/core-concepts/rate-limiting#interaction-with-retries) lasts longer, the package skips the retry.

```php
'retry' => [
    'retry_after_max_seconds' => 600, // cap at 10 minutes
],
```
