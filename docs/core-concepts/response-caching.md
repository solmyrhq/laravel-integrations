---
description: "Cache successful API responses with withCache(). Set serveStale: true to use an expired response when the live call fails."
---

# Response caching

Use `withCache()` to cache successful responses. On a hit, the package returns the stored response without making another call.

## Basic usage

```php
$tickets = $integration
    ->at('/api/v2/tickets.json')
    ->as(TicketListResponse::class)
    ->withCache(3600, serveStale: true)
    ->get(fn () => Http::get($url)->throw());
```

The same options are available on the lower-level `request()` if you'd rather skip the builder:

```php
$tickets = $integration->request(
    endpoint: '/api/v2/tickets.json',
    method: 'GET',
    callback: fn () => Http::get($url)->throw(),
    responseClass: TicketListResponse::class,
    cacheFor: now()->addHour(),
    serveStale: true, // fall back to expired cache if the live request fails
);
```

## How it works

The cache matches the integration ID, endpoint, HTTP method and a hash of the request data. With the [URL shortcut](/core-concepts/making-requests#url-shortcut), the package also includes the full URL in that hash. It uses the application key (`app.key`) to compute the hash. A different host, path or query selects a different entry. The same rules apply to stale responses.

Changing the application key changes the URL hash. See [cache misses after an upgrade](/about/upgrade-guide#plan-for-cache-misses).

For a closure, the package cannot see a URL you use inside it. If the response depends on query parameters, include them in `withData()` so the cache can tell the requests apart.

The package stores only the first 65530 bytes of the request data in the `request_data` column. It stores a binary body as a `[BINARY ...]` marker. It calculates the hash from all of the request data, including the raw bytes of a binary body.

When `->as(...)` is set, both live and cached paths reconstruct the response via `Data::from()`, so you receive the same typed Data object whether it came from cache or from a live call.

## Requests that are never cached

The package ignores `cacheFor` and `serveStale` in these cases. It logs the call and skips both fresh and stale cache lookups.

- The package redacts a field in the request data. After redaction, requests that differ only in that field would share a cache entry.
- The shortcut URL contains a username, a password or a query parameter that matches [`sensitiveRequestFields()`](/features/redaction#urls-in-errors).
- You use the URL shortcut and the package cannot parse the URL or read a non-empty application key.

The package also does not cache a response that it cannot store unchanged:

- A response with a binary body. The package stores a `[BINARY ...]` marker in place of the body.
- A response that `json_encode` cannot encode. The package stores an `[UNENCODABLE ...]` marker in place of the body.
- A response whose body contains a field from `sensitiveResponseFields()`. The package stores `[REDACTED]` in place of each of these fields.

A caller served from the cache would get the stored copy of the response.

## Stale cache fallback

With `serveStale: true`, the package can return a matching cached response even after it expires. For example, if a [`RequestCompleted` listener](/reference/events#requestcompleted) throws, the fallback can return the response the package just saved. It does not repeat the call.

## Tracking

Cache hits and stale hits are tracked per-response via `cache_hits` and `stale_hits` counters on the `IntegrationRequest` model.
