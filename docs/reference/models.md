---
description: "Look up the methods and query scopes on Integration and its related models, such as upsertByExternalId() and the failed() log scope."
---

# Models

All models live in the `Integrations\Models` namespace.

## Integration

The central model. Represents a configured connection to an external service.

### Relationships

| Relationship | Type | Target |
|-------------|------|--------|
| `requests()` | hasMany | `IntegrationRequest` |
| `logs()` | hasMany | `IntegrationLog` |
| `mappings()` | hasMany | `IntegrationMapping` |
| `webhooks()` | hasMany | `IntegrationWebhook` |
| `syncItems()` | hasMany | `IntegrationSyncItem` |
| `incidents()` | hasMany | `IntegrationIncident` |
| `owner()` | morphTo | Polymorphic (Team, User, etc.) |

### Methods

| Method | Description |
|--------|-------------|
| `at($endpoint)` | Open the fluent request builder. Chain `->as(SomeData::class)` to type the response. |
| `request()` | Lower-level direct API request entry point (the builder funnels into this). |
| `currentContext()` | Static. Read the active [`RequestContext`](/core-concepts/making-requests#requestcontext-in-closures) inside a closure. |
| `getIdempotencyRecovery($key)` | Return the [recovery state, row ID and stored response](/core-concepts/idempotency#recovering-on-conflict) for this integration and key. |
| `getIdempotencyResponse($key)` | Return the recovered array or `null`. |
| `currentSyncAttempt()` | Static. Read the active `SyncAttemptContext` from inside a sync-item listener. `null` outside a sync item. See [terminal-vs-transient failures](/core-concepts/logging#terminal-vs-transient-failures). |
| `logOperation()` | Create an operation log entry |
| `failureSummary($since)` | Failure report (per-operation counts, rate, last error, per-status / per-`FailureClass` breakdowns) over a window. See [Failure summary](/core-concepts/health-monitoring#failure-summary). |
| `incidents()` | The integration's [incident history](/core-concepts/health-monitoring#incident-history) relation. The `current_incident` (`?IntegrationIncident`) and `has_open_incident` (`bool`) accessors read the loaded collection. |
| `mapExternalId()` | Claim an external ID for an internal model. Throws `MappingAlreadyClaimed` when another model of the same type already holds it on this integration. See [Claiming and re-pointing](/features/id-mapping#claiming-and-re-pointing). |
| `remapExternalId()` | Move a mapping to a different internal model deliberately. Same `(integration, model type, external ID)` scope as `mapExternalId()`. |
| `resolveMapping()` | Resolve external ID to internal model (returns typed `?TModel`, null when nothing is mapped) |
| `resolveMappings()` | Batch-resolve multiple external IDs in chunks of 500 |
| `upsertByExternalId()` | Resolve, create-or-update, and map in one call. Serialised per external ID; see [Concurrency](/features/id-mapping#concurrency). |
| `findExternalId()` | Find external ID for an internal model |
| `getAccessToken()` | Get OAuth access token (auto-refreshes) |
| `tokenExpiresSoon()` | Check if token needs refresh |
| `refreshTokenIfNeeded()` | Explicitly refresh token |
| `markSynced()` | Record a clean run: moves `last_synced_at` and `next_sync_at`, and clears the failure streak |
| `markSyncFailed()` | Record a run that finalised with failures: moves `next_sync_at` with backoff, and does not move `last_synced_at` |
| `isSyncStale()` | Whether the last clean sync is older than the staleness threshold (`sync.stale_after_intervals`) |
| `syncStaleness()` | Seconds since the last clean sync, or `null` when the integration is not on a sync schedule |
| `recordSuccess()` | Record a successful request |
| `recordFailure()` | Record a failed request |
| `credentialsArray()` | Get raw credentials array |
| `pendingSyncItemCount()` | Count of sync items still in flight (`pending` or `processing`) |

### Query scopes

| Scope | Description |
|-------|-------------|
| `ownedBy($model)` | Filter by polymorphic owner |

## IntegrationRequest

Represents a single API request/response.

### Relationships

| Relationship | Type | Target |
|-------------|------|--------|
| `integration()` | belongsTo | `Integration` |
| `related()` | morphTo | Polymorphic (linked model) |
| `originalRequest()` | belongsTo | `IntegrationRequest` (original attempt) |

### Notable properties

| Property | Type | Description |
|----------|------|-------------|
| `idempotency_key` | `?string` | Idempotency key, if one was set via `withIdempotencyKey()`. See [Idempotency](/core-concepts/idempotency). |
| `provider_request_id` | `?string` | Upstream's request ID (e.g. Stripe `Request-Id`, GitHub `X-GitHub-Request-Id`). Populated by adapter closures via `RequestContext::reportResponseMetadata()`. Useful when filing support tickets against the provider. |
| `failure_class` | `?FailureClass` | The classified failure on the failure path; `null` on success. See [What counts as a failure](/advanced/circuit-breaker#what-counts-as-a-failure). |
| `error` | `?array` | [Failure details](/reference/database-schema#integration-requests), including `after_response` on new failures. |

### Query scopes

| Scope | Description |
|-------|-------------|
| `successful()` / `failed()` | Filter by `response_success` |
| `withResponse()` | Select rows where `response_success` or `error.after_response` is `true`. The stored body can be empty. |
| `forEndpoint($endpoint)` | Filter by endpoint |
| `withFailureClass($class)` | Filter by persisted `FailureClass` |
| `recent($hours)` / `since($since)` | Created within the last N hours / at or after a `CarbonInterface` |

### Testing methods

| Method | Description |
|--------|-------------|
| `fake()` | Activate the testing fake |
| `stopFaking()` | Deactivate the testing fake |
| `assertRequested()` | Assert an endpoint was called |
| `assertNotRequested()` | Assert an endpoint was not called |
| `assertRequestedWith()` | Assert with custom assertion |
| `assertRequestCount()` | Assert total request count |
| `assertNothingRequested()` | Assert no requests were made |

## IntegrationLog

Represents an operation-level log entry (sync, import, webhook processing).

### Relationships

| Relationship | Type | Target |
|-------------|------|--------|
| `integration()` | belongsTo | `Integration` |
| `parent()` | belongsTo | `IntegrationLog` |
| `children()` | hasMany | `IntegrationLog` |

### Query scopes

| Scope | Description |
|-------|-------------|
| `successful()` | Where status is success |
| `failed()` | Where status is failed |
| `forOperation($op)` | Filter by operation type |
| `topLevel()` | Where parent_id is null |
| `recent($hours)` | Created within the last N hours |
| `since($since)` | Created at or after a `CarbonInterface` |

### Status constants

`STATUS_SUCCESS`, `STATUS_FAILED`, `STATUS_PROCESSING`, `STATUS_PARTIAL`, `STATUS_DEFERRED`. The documented `status` vocabulary; the column stays a free string. Only `success` / `failed` / `processing` dispatch events; `partial` (a sync run with some failed items) and `deferred` are recorded silently.

## IntegrationMapping

Maps external provider IDs to internal Eloquent models.

### Relationships

| Relationship | Type | Target |
|-------------|------|--------|
| `integration()` | belongsTo | `Integration` |
| `internal()` | morphTo | Polymorphic (mapped model) |

## IntegrationWebhook

Stores each received webhook's HTTP method, raw query string, body and headers for audit and replay. `method` holds the real HTTP method before any method override and defaults to `POST`. `query` is null when the query string is empty. Rebuilding a request does not change the raw string on the model's `query` attribute. See the [webhooks table](/reference/database-schema#integration-webhooks).

### Relationships

| Relationship | Type | Target |
|-------------|------|--------|
| `integration()` | belongsTo | `Integration` |

### Methods

| Method | Description |
|--------|-------------|
| `toRequest()` | Returns an `Illuminate\Http\Request` to `/` with the stored method, query string, body and headers. Parses form-encoded bodies into input for POST, PUT, DELETE, PATCH and QUERY. If PHP reports an input limit, logs a warning with the webhook ID and returns the fields PHP keeps. A query parsing warning also triggers the `QUERY_STRING` rewrite described below. The full raw body remains available through `$request->getContent()`. Used by queued processing and replay. See [replaying webhooks](/features/webhooks#replaying-webhooks). |
| `fitsPhpInputLimits()` | Returns `false` if PHP warns that the query string or parsed form body exceeds `max_input_vars` or `max_input_nesting_level`; otherwise returns `true`. Used by the controller before storage. Does not save the model or log a warning. See [webhook input limits](/features/webhooks#queue-processing) for the form methods and the `display_errors` exception for nesting. |

When PHP reports an input-limit warning during query parsing, `toRequest()` replaces the rebuilt request's server `QUERY_STRING` with `http_build_query($request->query->all(), '', '&', PHP_QUERY_RFC3986)`. `getQueryString()` and `fullUrl()` then use the query fields PHP kept without raising an input-limit `ErrorException`. A warning from only the form body does not trigger the rewrite. Without a query parsing warning, the server `QUERY_STRING` keeps the stored raw string.

Symfony's `getQueryString()` always normalises the server query string: it parses it, sorts the keys and re-encodes with RFC 3986. It returns null for an empty result. `fullUrl()` uses that normalised query. The original raw string remains on the model's `query` attribute.

## IntegrationSyncItem

One row per item dispatched during a sync run. The framework uses these to track per-item completion and decide when the cursor can advance. See [Scheduled syncs](/features/scheduled-syncs).

### Relationships

| Relationship | Type | Target |
|-------------|------|--------|
| `integration()` | belongsTo | `Integration` |
| `syncLog()` | belongsTo | `IntegrationLog` |

### Methods

| Method | Description |
|--------|-------------|
| `isTerminal()` | Whether the item reached a terminal state (`success`, `failed`, or `skipped`) |

### Query scopes

| Scope | Description |
|-------|-------------|
| `pending()` / `processing()` / `successful()` / `failed()` / `skipped()` | Filter by status |
| `inFlight()` | Items not yet terminal (`pending` or `processing`) |
| `forBatch($batchId)` | Items in a Bus batch |
| `forSyncLog($syncLogId)` | Items belonging to one sync run |
| `forIntegration($integrationId)` | Items for one integration |

### Status constants

`STATUS_PENDING`, `STATUS_PROCESSING`, `STATUS_SUCCESS`, `STATUS_FAILED`, `STATUS_SKIPPED`.

## IntegrationIncident

A durable record of one period an integration was in trouble, written from health, circuit, and sync-staleness state-change events. See [Incident history](/core-concepts/health-monitoring#incident-history).

### Relationships

| Relationship | Type | Target |
|-------------|------|--------|
| `integration()` | belongsTo | `Integration` |

### Methods

| Method | Description |
|--------|-------------|
| `isOpen()` | Whether the incident is still open |

### Query scopes

| Scope | Description |
|-------|-------------|
| `open()` / `closed()` | Filter by status |
| `forIntegration($id)` | Incidents for one integration |
| `since($since)` | Opened at or after a `CarbonInterface` |

### Constants

`STATUS_OPEN`, `STATUS_CLOSED`, `SOURCE_HEALTH`, `SOURCE_CIRCUIT`, `SOURCE_SYNC`.
