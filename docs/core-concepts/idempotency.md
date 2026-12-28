---
description: "Supply a stable key with withIdempotencyKey() to detect duplicate writes. Reusing a reserved key throws IdempotencyConflict."
---

# Idempotency

Give each write a stable key so the package can detect duplicates.

## What it protects against

If two workers try to reserve the same key for one integration, only one can send the write. The other gets `IdempotencyConflict`. The first worker might still be running. If it finished the call and then failed to save the result locally, the next worker can [look up the response](#recovering-on-conflict).

## Setting a key

Reuse the key each time you retry the write. For example, if each order has one receipt, use the order ID in the key.

```php
$message = $integration->at('messages')
    ->withIdempotencyKey("send-receipt:{$order->id}")
    ->post(fn () => $client->send($receipt));
```

`withIdempotencyKey(null)` leaves the builder unchanged. The builder throws `InvalidArgumentException` for an empty key or one longer than 191 characters.

## What happens when

| Situation | What the package does |
|-----------|-----------------------|
| The key is available. | The package inserts a row in `integration_idempotency_keys` before it runs the closure. |
| The closure returns, even if it returns `null`. | The package keeps the key. A [later failure](/core-concepts/retries#after-the-closure-returns) leaves the key in place even if the package cannot save the request row. |
| The request ends with an exception before the closure returns. | The package tries to release the key and rethrows the exception. The key stays reserved if a transaction is still open or the deletion fails. |
| Another call tries to reserve the same key for this integration. | The package throws [`IdempotencyConflict`](#recovering-on-conflict) before it runs the closure. |

Each nested request has its own reservation. Suppose an inner closure returns and the response does not fit its Data class. The package keeps the inner key. If the exception escapes the outer closure, the package retries neither request and tries to release the outer key.

## Retries within a request and across jobs {#inner-retries-vs-cross-invocation-retries}

The package reserves the key once per request. If you allow [retries](/core-concepts/retries), each attempt uses that reservation and can run the closure again. The SDK can also retry a call on its own. Keep writes at one attempt unless you can safely repeat them.

When a queue worker retries the job, it starts a new request. The package checks the key again. If the previous request kept the key, the new request throws `IdempotencyConflict`.

## Unknown outcomes

If the provider confirms that it rejected the write, correct the problem and retry with the same key. A timeout or a dropped connection leaves the outcome unknown. The provider may have accepted the write before the closure threw. Once the package releases the local key, a retry with that key can create a duplicate.

Check with the provider before you retry. If you find the item, use its ID to finish the local work.

## Don't run the keyed request inside a transaction

Run the keyed request before `DB::transaction()`. The package throws `RuntimeException` if you try to reserve a key inside a transaction. A rollback would remove the reservation even if the provider had accepted the write.

## Keep non-idempotent provider calls last in the closure

Return the provider's response directly. If you save a local record **inside** the closure and that save throws, the closure never returns. The package can release the key even though the provider accepted the write.

Save the record after `post()` returns. If that save fails, the key stays reserved. On the next attempt, use the [stored response](#recovering-on-conflict) to finish the save. This example expects the client to return an array with a message ID.

```php
use Integrations\Exceptions\IdempotencyConflict;

try {
    $message = $integration->at('messages')
        ->withIdempotencyKey("send-receipt:{$order->id}")
        ->post(fn () => $client->send($receipt));
} catch (IdempotencyConflict $e) {
    if (! isset($e->priorResponse['id'])) {
        throw $e;
    }

    $message = $e->priorResponse;
}

$order->receipts()->firstOrCreate(['message_id' => $message['id']]);
```

## Don't swallow exceptions inside the closure

Let the exception escape. If you catch a rejection and return `null`, the package keeps the key even though the provider rejected the write.

## Recovering on conflict

Call `$integration->getIdempotencyRecovery($key)` to look up a write without sending it again. The method selects the latest [`withResponse()`](/reference/models#integrationrequest) row by ID for that integration and key. It includes successful requests and requests that failed after the closure returned. It skips attempts where the closure threw.

The method returns an `IdempotencyRecovery` object. If you catch `IdempotencyConflict`, the exception already has the same three properties. `priorState` is an `IdempotencyPriorState` case. `priorRowId` identifies the request row or is `null` for `NoRow`. Only `Recovered` supplies `priorResponse`.

| `priorState` | What the package found |
|--------------|------------------------|
| `Recovered` | `priorResponse` holds the stored JSON decoded as an array. |
| `EmptyBody` | The row has null or empty `response_data`. The provider may have sent no body, or the package could not read it. |
| `Unparseable` | The stored body does not decode to an array. |
| `NoRow` | No row matches. The request may still be running, or the package may have failed to save its row. Check with the provider before you repeat the write. |

If a response contains an ID but does not fit its Data class, the request still counts as a failure. The cache skips it. You can recover the ID from the stored array.

```php
use Integrations\Enums\IdempotencyPriorState;

$recovery = $integration->getIdempotencyRecovery("send-receipt:{$order->id}");

if ($recovery->priorState === IdempotencyPriorState::Recovered) {
    $messageId = $recovery->priorResponse['id'] ?? null;
}
```

`getIdempotencyResponse($key)` returns just the array or `null`. Both methods read the [redacted copy](/features/redaction). If you need a field the package removed, fetch the record from the provider.

## Provider support {#provider-support-header-on-the-wire-backstop}

The closure can read the key from [`RequestContext`](/core-concepts/making-requests#requestcontext-in-closures) on every attempt. If the provider checks for duplicate keys, pass the key to its SDK. The [`SupportsIdempotency`](/reference/contracts#supportsidempotency) marker suppresses the package's warning. The adapter still has to send the key.

See [Retrying writes](/adapters/overview#retrying-writes) for adapters that check keys only locally.

## Pruning

`integrations:prune` sweeps `integration_idempotency_keys` rows older than `pruning.idempotency_keys_days` (default 90, matching `requests_days`). Once a row is pruned, the same key can run again, so set this comfortably longer than your longest queue retry window or a delayed retry can slip through after the row is gone:

```php
// config/integrations.php
'pruning' => [
    'requests_days' => 90,
    'logs_days' => 365,
    'idempotency_keys_days' => 90,
    'chunk_size' => 1000,
],
```

If you'd rather treat keys as a permanent ledger, leave `idempotency_keys_days` set to a multi-year value; the table is small (one row per key, no payload) and grows slowly compared to `integration_requests`.

## Inspecting keys

The model is exposed for ad-hoc queries:

```php
use Integrations\Models\IntegrationIdempotencyKey;

IntegrationIdempotencyKey::query()
    ->where('integration_id', $integration->id)
    ->where('key', 'like', 'send-receipt:%')
    ->orderByDesc('created_at')
    ->get();
```

Check with the provider before you remove a reservation. Delete the row only if you know the write can safely run again.

```php
IntegrationIdempotencyKey::query()
    ->where('integration_id', $integration->id)
    ->where('key', 'send-receipt:42')
    ->delete();
```

To inspect previous attempts, query the request log for the same integration and key. Deleting the reservation leaves these rows in place.

```php
$integration->requests()->where('idempotency_key', 'send-receipt:42')->get();
```

## Testing your code

`RefreshDatabase` wraps every test in a transaction, so it'll trip the transaction guard. Use `DatabaseMigrations` instead: it re-runs migrations per test, which is slower, but each test starts at `transactionLevel() === 0`.

Or stub the surrounding action. Move the keyed call into the action under test and unit-test the action by calling it; integration-test the side effect separately.

This package's own test suite uses `defineDatabaseMigrations()` from Testbench, which doesn't wrap in a transaction.
