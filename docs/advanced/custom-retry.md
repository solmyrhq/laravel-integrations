---
description: "Implement CustomizesRetry to choose which of an SDK's exceptions the package retries and how long it waits, such as until GitHub's rate-limit reset."
---

# Custom retry logic

For SDKs that throw custom exceptions not wrapping Guzzle (e.g. GitHub's `ApiLimitExceedException`, Twilio's rate limit exceptions), the `CustomizesRetry` interface lets the provider define retry semantics for its own exceptions.

## The interface

```php
use Integrations\Contracts\CustomizesRetry;

interface CustomizesRetry
{
    public function isRetryable(\Throwable $e): ?bool;
    public function retryDelayMs(\Throwable $e, int $attempt, ?int $statusCode): ?int;
}
```

Both methods return `null` to fall back to the default retry logic. This means providers only need to handle exceptions they know about.

## Example: GitHub

```php
use Github\Exception\ApiLimitExceedException;
use Github\Exception\RuntimeException as GithubRuntimeException;

class GithubProvider implements IntegrationProvider, CustomizesRetry
{
    public function isRetryable(\Throwable $e): ?bool
    {
        if ($e instanceof ApiLimitExceedException) {
            return true;
        }

        if ($e instanceof GithubRuntimeException) {
            return false; // GitHub SDK errors are not transient
        }

        return null; // fall back to core logic
    }

    public function retryDelayMs(\Throwable $e, int $attempt, ?int $statusCode): ?int
    {
        if ($e instanceof ApiLimitExceedException) {
            $resetTime = $e->getResetTime(); // Unix timestamp from GitHub
            $delaySeconds = max(0, $resetTime - time());

            return $delaySeconds * 1000;
        }

        return null; // fall back to core logic
    }
}
```

## How it composes with other retry logic

The package never retries a [call whose closure returned](/core-concepts/retries#after-the-closure-returns). When the closure throws, the package can retry only if it has attempts left.

1. If the exception chain contains a [`RetryableException`](/core-concepts/retries#retryableexception), the package treats the error as retryable and skips `isRetryable()`.
2. Otherwise, the package uses `CustomizesRetry::isRetryable()` if it returns `true` or `false`.
3. If it returns `null`, the package checks the exception chain for transient errors. It also accepts a [failure classification](/advanced/circuit-breaker#provider-classification) of `Upstream` or `Throttle`.

The package takes the first available delay from `RetryableException::$retryAfterSeconds`, `CustomizesRetry::retryDelayMs()` or the [default backoff](/core-concepts/retries#backoff-strategy). A [reported rate limit](/core-concepts/rate-limiting#interaction-with-retries) can extend that delay or prevent the retry.

::: tip When to use which
Use `RetryableException` when you control the throwing code (your own adapters, wrappers around third-party calls). Use `CustomizesRetry` when you need to inspect exceptions thrown by code you don't control (third-party SDKs).
:::
