---
description: "List sensitive request and response fields in dot notation, and the package replaces them with [REDACTED] before it writes the body to the database."
---

# Data redaction

Providers handling sensitive data can declare fields to redact before persistence by implementing the `RedactsRequestData` interface.

## The RedactsRequestData interface

```php
use Integrations\Contracts\RedactsRequestData;

interface RedactsRequestData
{
    public function sensitiveRequestFields(): array;
    public function sensitiveResponseFields(): array;
}
```

## Example

```php
class StripeProvider implements IntegrationProvider, RedactsRequestData
{
    public function sensitiveRequestFields(): array
    {
        return ['card.number', 'card.cvc', 'password'];
    }

    public function sensitiveResponseFields(): array
    {
        return ['token', 'secret_key'];
    }
}
```

Use dot notation for nested fields in JSON bodies. A `*` matches every key at that level. For example, `users.*.password` matches the password of each user. The package replaces matching values with `[REDACTED]` before it saves the body. If no field matches, the redactor leaves the body unchanged.

If the package cannot encode the redacted body, it stores an `[UNENCODABLE <exception message>]` marker in its place. This can happen when PHP decodes a number such as `1e999` to `INF`. The encoding error does not fail the request.

## URLs in errors

The package replaces the username and password in a URL with `[REDACTED]`, even when the provider declares no sensitive fields. It also replaces the values of query parameters that match `sensitiveRequestFields()`. For example, `card.number` matches `card[number]`. The package decodes parameter names before it checks them.

This applies to request error messages and traces, operation errors, sync and webhook errors, and error messages the package prints in its commands. The package leaves earlier rows unchanged. See [which requests skip the cache](/core-concepts/response-caching#requests-that-are-never-cached).

The caller still catches the original exception. Your error tracker and Laravel's `failed_jobs` table can receive the full URL. Keep secrets out of URLs where possible and filter exceptions separately in your own reporting.
