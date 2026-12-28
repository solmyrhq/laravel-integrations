---
description: "Declare a provider's API budget over a fixed or sliding window. When a sync item hits the limit, the package puts it back on the queue."
---

# Rate limiting

Each integration has a cache-based request counter. A provider declares its limit through [`DeclaresRateLimit::defaultRateLimit()`](/reference/contracts#declaresratelimit), returning a `RateLimit` value object, or `null` for no limit. The budget is a transport property of the upstream, separate from scheduled sync, so a request-only provider can declare one on its own. `HasScheduledSync` extends `DeclaresRateLimit`, so a sync provider satisfies it without a second interface.

## Declaring a limit

A `RateLimit` carries three things: how many requests, the window in seconds, and whether the upstream enforces that window as fixed or sliding. Build one with the named constructors:

```php
use Integrations\RateLimit;

RateLimit::perMinute(700);    // 700 requests per 60s
RateLimit::perHour(5000);     // 5000 requests per 3600s
RateLimit::perDay(100_000);   // 100000 requests per 86400s
RateLimit::per(30, 10);       // 30 requests per 10s
```

The window is part of the limit. An hourly budget and a per-minute budget are not interchangeable: `5000` per hour is not `83` per minute, because the hourly budget can be spent in a burst.

## Fixed vs sliding windows

The strategy should match how the upstream API enforces its limit.

With a fixed window (the default), the budget resets on a hard boundary. GitHub gives an authenticated token 5,000 requests per hour and resets the counter at the time in `X-RateLimit-Reset`. Spending the whole budget early in the window is allowed, so the limiter permits bursts up to the full limit.

```php
public function defaultRateLimit(): ?RateLimit
{
    return RateLimit::perHour(5000);
}
```

With a sliding window, the upstream caps requests in any rolling window of `windowSeconds`, with no fixed reset. A fixed local window would let a burst straddle the boundary and trip the upstream; a sliding window smooths traffic across the window instead. Opt in with `->sliding()`:

```php
public function defaultRateLimit(): ?RateLimit
{
    return RateLimit::perMinute(700)->sliding();
}
```

## How it works

Before every request, the limiter checks the integration's request count for the current window against the configured limit. If there is capacity, the request proceeds and is counted. If not:

- When `max_wait_seconds > 0` (default: 10) and capacity will return within that many seconds, the limiter sleeps until the window rolls over and re-checks.
- Otherwise it throws `RateLimitExceededException`, which carries `retryAfterSeconds` (when capacity is next expected).

Every attempt (including retries) counts toward the limit. The counter is keyed per integration, so all queue workers for one integration share the same budget.

## Rate limits and syncs

Inside a scheduled sync, hitting the rate limit is not a failure. The `ProcessSyncItem` job catches `RateLimitExceededException` and releases itself back onto the queue with the exception's `retryAfterSeconds` delay, so the item is retried once the upstream's window reopens and the run stays in flight. A throttled sync slows down instead of wedging.

`sync.item_tries` counts only genuine listener exceptions, so a rate-limit deferral never costs an item its failure budget. The absolute bound on deferrals is `sync.item_retry_window` (default 6 hours).

## Global configuration

```php
// config/integrations.php
'rate_limiting' => [
    'max_wait_seconds' => 10, // max sleep waiting for capacity (0 = throw immediately)
],
```

## Adaptive rate limits

Call `$ctx->reportResponseMetadata()` inside the request closure. The limiter uses a positive `retryAfterSeconds` first. Otherwise, it uses `rateLimitResetAt` when `rateLimitRemaining` is zero or less. The package records the limit even if the closure throws, including on the last attempt.

For example, if the provider sends `Retry-After` in seconds, report the delay before `throw()` raises an exception.

```php
use Illuminate\Support\Facades\Http;
use Integrations\RequestContext;

$tickets = $integration->at('/tickets')->get(function (RequestContext $ctx) use ($url) {
    $response = Http::get($url);

    $seconds = filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT);
    if ($seconds !== false && $seconds > 0) {
        $ctx->reportResponseMetadata(retryAfterSeconds: $seconds);
    }

    return $response->throw();
});
```

If you call `reportResponseMetadata()` several times in one attempt, the last non-null value for each field wins. When several requests report limits for the same integration, the limiter keeps the latest expiry. A shorter limit from an outer request cannot shorten a nested request's limit. Other integrations keep their own limits.

Before the next call, the limiter waits for the limit to expire, even if the local counter has room. If the remaining wait exceeds `rate_limiting.max_wait_seconds`, the limiter throws `RateLimitExceededException`.

## Interaction with retries

When a closure throws a retryable exception, the package compares the [retry delay](/core-concepts/retries#backoff-strategy) with the time left on the reported limit. It waits once for the longer of the two. This includes limits from nested calls to the same integration. The limiter checks capacity again before the next attempt.

If the reported wait exceeds [`retry.retry_after_max_seconds`](/reference/configuration#retry), the package skips the retry. The full limit still applies to later requests.
