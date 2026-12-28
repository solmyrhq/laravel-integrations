---
description: "Listen for package events such as IntegrationHealthChanged and SyncItemFailed. See when the package dispatches each one and which properties it has."
---

# Events

All events live in the `Integrations\Events` namespace and use Laravel's `Dispatchable` trait.

## Integration lifecycle

### IntegrationCreated

Dispatched when a new integration is created. Implements `ShouldDispatchAfterCommit`, so inside a transaction Laravel holds the dispatch until the commit and discards it on a rollback.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The newly created integration |

### IntegrationHealthChanged

Dispatched when an integration's health status changes.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `previousStatus` | `HealthStatus` | Status before the change |
| `newStatus` | `HealthStatus` | Status after the change |

### IntegrationDisabled

Dispatched when an integration is automatically disabled after too many failures.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The disabled integration |

## Requests

### RequestCompleted

The package dispatches this event after it saves a successful request. If a synchronous listener throws, the row stays successful. The caller gets the exception unless a [cached response](/core-concepts/response-caching#stale-cache-fallback) is available as a fallback. The package [does not repeat the call](/core-concepts/retries#after-the-closure-returns).

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `request` | `IntegrationRequest` | The logged request record |

### RequestFailed

The package dispatches this event after it saves a failed attempt. If the closure and a synchronous listener both throw, both errors must qualify for a retry. If the package stops and has no cached fallback, the caller gets the listener's exception. If the closure had already returned, [the package skips the retry](/core-concepts/retries#after-the-closure-returns).

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `request` | `IntegrationRequest` | The logged request record |

## Circuit breaker

### CircuitOpened

Dispatched when an integration's [circuit breaker](/advanced/circuit-breaker) transitions to open — whether tripped automatically or forced open by an operator. Fires once per transition, not per request.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `reason` | `string` | `threshold_reached`, `half_open_probe_failed`, or `forced_open` |

### CircuitClosed

Dispatched when the breaker transitions to closed — whether a half-open probe succeeded or an operator forced it closed.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `reason` | `string` | `half_open_probe_succeeded` or `forced_closed` |

A publishable `SendCircuitNotification` listener can turn these into notifications — see [Notifications](/advanced/notifications#circuit-breaker-notifications).

These four events — `IntegrationHealthChanged`, `IntegrationDisabled`, `CircuitOpened`, and `CircuitClosed` — also drive the durable [incident history](/core-concepts/health-monitoring#incident-history) the package records. Operator overrides (`forced_open` / `forced_closed`) are excluded.

## Failure anomalies

These fire from [`integrations:evaluate-failures`](/reference/artisan-commands#integrations-evaluate-failures), not the request path. See the [anomaly signal](/advanced/circuit-breaker#anomaly-signal).

### ElevatedFailureRate

Dispatched when an integration's failure rate over the configured window crosses the threshold. Debounced to one event per incident, so a consumer raises a single alert rather than one per failure.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `failureRate` | `float` | Failed share of requests in the window (0–100) |
| `windowMinutes` | `int` | The measured window |
| `observedRequests` | `int` | Requests seen in the window |
| `dominantClass` | `FailureClass` | The `FailureClass` with the most failures in the window |

### FailureRateRecovered

Dispatched when an integration that previously had an elevated rate drops back below the threshold. The mirror of `ElevatedFailureRate`, so a consumer can resolve its alert and the next incident alerts immediately.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |

## Operations

### OperationStarted

Dispatched when an operation is logged with status `processing`.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `log` | `IntegrationLog` | The operation log record |

### OperationCompleted

Dispatched when an operation completes successfully.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `log` | `IntegrationLog` | The operation log record |

### OperationFailed

Dispatched when an operation fails.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `log` | `IntegrationLog` | The operation log record |
| `attempt` | `?SyncAttemptContext` | Retry-attempt context when the failure was logged inside a [sync item](/features/scheduled-syncs) run; `null` otherwise. Lets a listener down-rank mid-retry noise via `isLikelyFinalAttempt()`. See [terminal-vs-transient failures](/core-concepts/logging#terminal-vs-transient-failures). |

::: tip Alert on terminal failures only
Inside a sync, a re-throwing listener logs `failed` on every attempt, so `OperationFailed` fires per attempt by design. For one alert per dead item, route terminal alerting to [`SyncItemFailed`](#syncitemfailed) (fires once on exhaustion). The `attempt` context is a best-effort filter for operation-granularity hooks, not a replacement.
:::

## Sync

### IntegrationSynced

Dispatched after sync completes (legacy aggregate event).

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `result` | `SyncResult` | Sync outcome (created/updated/failed counts) |

### SyncCompleted

Dispatched once a sync run reconciles.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `result` | `SyncResult` | Aggregated run outcome |

### SyncItemFailed

Dispatched when a sync item exhausts its retries.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `item` | `IntegrationSyncItem` | The failed item |
| `exception` | `Throwable` | The failure cause |

### SyncItemStuck

Dispatched when one external ID has failed `sync.stuck_item_after_runs` consecutive runs with no success in between. It carries the record that blocks the cursor, while `SyncItemFailed` reports one failed attempt. See [stuck items](/features/scheduled-syncs#stuck-items).

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `item` | `IntegrationSyncItem` | This run's failed row for the stuck record |
| `consecutiveFailedRuns` | `int` | Number of consecutive runs the external ID has failed |

### SyncBecameStale

Dispatched by `integrations:sync` when an integration passes the staleness threshold. One event per episode. See [sync staleness](/core-concepts/health-monitoring#sync-staleness).

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `secondsSinceLastCleanSync` | `int` | Seconds since the last clean sync, or since the integration was created if it has never synced |

### SyncStalenessRecovered

Dispatched when a stale integration syncs cleanly again. It closes the episode that `SyncBecameStale` opened.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |

## Webhooks

### WebhookReceived

Dispatched when a webhook is received and verified.

| Property | Type | Description |
|----------|------|-------------|
| `integration` | `Integration` | The integration |
| `event` | `string` | The webhook event type |

## Listening to events

Register listeners in your `EventServiceProvider`:

```php
use Integrations\Events\IntegrationSynced;
use App\Listeners\HandleIntegrationSync;

protected $listen = [
    IntegrationSynced::class => [
        HandleIntegrationSync::class,
    ],
];
```
