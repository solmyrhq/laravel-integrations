<?php

declare(strict_types=1);

namespace Integrations\Models;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Integrations\Casts\IntegrationCredentialCast;
use Integrations\Casts\IntegrationMetadataCast;
use Integrations\Concerns\ManagesResilienceOverrides;
use Integrations\Concerns\MapsExternalIds;
use Integrations\Concerns\ResolvesAuthenticatedUser;
use Integrations\Concerns\TracksHealth;
use Integrations\Contracts\HasOAuth2;
use Integrations\Contracts\IntegrationProvider;
use Integrations\Contracts\SupportsIdempotency;
use Integrations\Enums\CircuitOverride;
use Integrations\Enums\HealthStatus;
use Integrations\Enums\IdempotencyPriorState;
use Integrations\Events\IntegrationCreated;
use Integrations\Events\IntegrationSynced;
use Integrations\Events\OperationCompleted;
use Integrations\Events\OperationFailed;
use Integrations\Events\OperationStarted;
use Integrations\Exceptions\IdempotencyConflict;
use Integrations\IdempotencyRecovery;
use Integrations\IntegrationManager;
use Integrations\PendingRequest;
use Integrations\Reporting\FailureReporter;
use Integrations\Reporting\FailureSummary;
use Integrations\RequestContext;
use Integrations\RequestExecutor;
use Integrations\Support\Config;
use Integrations\Support\ErrorRedactor;
use Integrations\Sync\SyncAttemptContext;
use Integrations\Testing\IntegrationRequestFake;
use InvalidArgumentException;
use JsonException;
use Spatie\LaravelData\Data;

use function Safe\json_decode;
use function Safe\json_encode;

/**
 * @property int $id
 * @property string $provider
 * @property string $name
 * @property Data|array<string, mixed>|null $credentials
 * @property Data|array<string, mixed>|null $metadata
 * @property bool $is_active
 * @property HealthStatus $health_status
 * @property int $consecutive_failures
 * @property Carbon|null $last_error_at
 * @property CircuitOverride|null $circuit_override
 * @property Carbon|null $circuit_override_until
 * @property array{limit: int, windowSeconds: int, window: string}|null $rate_limit_override
 * @property Carbon|null $rate_limit_override_until
 * @property Carbon|null $last_synced_at
 * @property int|null $sync_interval_minutes
 * @property Carbon|null $next_sync_at
 * @property int $consecutive_sync_failures
 * @property Carbon|null $sync_stale_alerted_at
 * @property mixed $sync_cursor
 * @property string|null $owner_type
 * @property int|null $owner_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builders\IntegrationBuilder<static>|Integration newModelQuery()
 * @method static Builders\IntegrationBuilder<static>|Integration newQuery()
 * @method static Builders\IntegrationBuilder<static>|Integration query()
 * @method static Builders\IntegrationBuilder<static>|Integration active()
 * @method static Builders\IntegrationBuilder<static>|Integration forProvider(string $provider)
 * @method static Builders\IntegrationBuilder<static>|Integration dueForSync()
 * @method static Builders\IntegrationBuilder<static>|Integration ownedBy(\Illuminate\Database\Eloquent\Model $owner)
 *
 * @property-read Collection<int, IntegrationIncident> $incidents
 * @property-read int|null $incidents_count
 * @property-read Collection<int, IntegrationLog> $logs
 * @property-read int|null $logs_count
 * @property-read Collection<int, IntegrationMapping> $mappings
 * @property-read int|null $mappings_count
 * @property-read Model $owner
 * @property-read Collection<int, IntegrationRequest> $requests
 * @property-read int|null $requests_count
 * @property-read Collection<int, IntegrationSyncItem> $syncItems
 * @property-read int|null $sync_items_count
 * @property-read Collection<int, IntegrationWebhook> $webhooks
 * @property-read int|null $webhooks_count
 * @property-read IntegrationIncident|null $current_incident
 * @property-read bool $has_open_incident
 *
 * @mixin \Eloquent
 */
class Integration extends Model
{
    use ManagesResilienceOverrides;
    use MapsExternalIds;
    use ResolvesAuthenticatedUser;
    use TracksHealth;

    /** @var array<string> */
    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'is_active' => true,
        'health_status' => HealthStatus::Healthy->value,
        'consecutive_failures' => 0,
        'consecutive_sync_failures' => 0,
    ];

    private ?RequestExecutor $executor = null;

    /**
     * Thread-local-ish slot for the active RequestContext during a closure
     * call. Set by RequestExecutor before invoking the user closure and
     * cleared in a `finally`. Closures that can't take an argument (because
     * they're wrapped behind another layer, for example) can read this via
     * Integration::currentContext() instead.
     *
     * Single static slot, like Laravel's Auth: accurate under sync PHP,
     * shared across coroutines under Swoole/RoadRunner.
     */
    private static ?RequestContext $currentContext = null;

    /**
     * Ambient slot for the active sync-item attempt, set by ProcessSyncItem
     * around the per-item event dispatch and cleared in a `finally`. Lets a
     * listener (and logOperation) read attempt/maxAttempts without a signature
     * change. Same single-static-slot caveat as $currentContext above.
     */
    private static ?SyncAttemptContext $currentSyncAttempt = null;

    #[\Override]
    protected static function booted(): void
    {
        static::created(function (Integration $integration): void {
            IntegrationCreated::dispatch($integration);
        });
    }

    #[\Override]
    public function getTable(): string
    {
        return Config::tablePrefix().'s';
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'credentials' => IntegrationCredentialCast::class,
            'metadata' => IntegrationMetadataCast::class,
            'is_active' => 'boolean',
            'health_status' => HealthStatus::class,
            'consecutive_failures' => 'integer',
            'last_error_at' => 'datetime',
            'anomaly_alerted_at' => 'datetime',
            'circuit_override' => CircuitOverride::class,
            'circuit_override_until' => 'datetime',
            'rate_limit_override' => 'array',
            'rate_limit_override_until' => 'datetime',
            'last_synced_at' => 'datetime',
            'sync_interval_minutes' => 'integer',
            'next_sync_at' => 'datetime',
            'sync_stale_alerted_at' => 'datetime',
            'consecutive_sync_failures' => 'integer',
            'sync_cursor' => 'json',
        ];
    }

    /** @return HasMany<IntegrationRequest, $this> */
    public function requests(): HasMany
    {
        return $this->hasMany(IntegrationRequest::class);
    }

    /**
     * Full prior-attempt lookup for the supplied idempotency key. Returns an
     * {@see IdempotencyRecovery} carrying the state of the prior request
     * (no row, empty body, unparseable, or recovered), its row id when one
     * exists, and the decoded response array on the recovered branch. A request
     * that failed after the upstream call returned a response is included.
     *
     * Intended for the {@see IdempotencyConflict} recovery path documented
     * in `docs/core-concepts/idempotency.md` § "Recovering on conflict":
     * the package eagerly calls this from
     * {@see IdempotencyKeyManager::reserve()} when the conflict fires and
     * attaches the result to the exception, so most callers read
     * `$e->priorState` / `$e->priorRowId` / `$e->priorResponse` directly
     * rather than calling this method themselves. Use this method when
     * recovering outside the catch flow, or to probe ahead of a write.
     */
    public function getIdempotencyRecovery(string $key): IdempotencyRecovery
    {
        $prior = $this->requests()
            ->where('idempotency_key', $key)
            ->withResponse()
            ->latest('id')
            ->first();

        if ($prior === null) {
            return new IdempotencyRecovery(IdempotencyPriorState::NoRow);
        }

        if ($prior->response_data === null || $prior->response_data === '') {
            return new IdempotencyRecovery(IdempotencyPriorState::EmptyBody, $prior->id);
        }

        try {
            $decoded = json_decode($prior->response_data, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new IdempotencyRecovery(IdempotencyPriorState::Unparseable, $prior->id);
        }

        if (! is_array($decoded)) {
            return new IdempotencyRecovery(IdempotencyPriorState::Unparseable, $prior->id);
        }

        return new IdempotencyRecovery(IdempotencyPriorState::Recovered, $prior->id, $decoded);
    }

    /**
     * Replay the response body of the prior keyed call for the supplied
     * idempotency key. Returns `null` when nothing recoverable is on file: no
     * row, the row is from a call that failed, the body was empty, or the
     * persisted JSON is unparseable.
     *
     * Convenience wrapper around {@see getIdempotencyRecovery()} for callers
     * that only need the recovered array and don't want to dispatch on the
     * state enum. The same array is also attached to the thrown
     * {@see IdempotencyConflict} via `$e->priorResponse`.
     *
     * @return array<array-key, mixed>|null
     */
    public function getIdempotencyResponse(string $key): ?array
    {
        return $this->getIdempotencyRecovery($key)->priorResponse;
    }

    /** @return HasMany<IntegrationLog, $this> */
    public function logs(): HasMany
    {
        return $this->hasMany(IntegrationLog::class);
    }

    /** @return HasMany<IntegrationMapping, $this> */
    public function mappings(): HasMany
    {
        return $this->hasMany(IntegrationMapping::class);
    }

    /** @return HasMany<IntegrationWebhook, $this> */
    public function webhooks(): HasMany
    {
        return $this->hasMany(IntegrationWebhook::class);
    }

    /** @return HasMany<IntegrationSyncItem, $this> */
    public function syncItems(): HasMany
    {
        return $this->hasMany(IntegrationSyncItem::class);
    }

    /** @return HasMany<IntegrationIncident, $this> */
    public function incidents(): HasMany
    {
        return $this->hasMany(IntegrationIncident::class);
    }

    /**
     * The currently-open incident for this integration, if any (there's only
     * ever one open). Uses the loaded `incidents` relation when present, so an
     * eager-loaded caller pays no query; otherwise it runs a narrow query
     * rather than pulling the whole incident history.
     *
     * @return Attribute<IntegrationIncident|null, never>
     */
    protected function currentIncident(): Attribute
    {
        return Attribute::get(function (): ?IntegrationIncident {
            if ($this->relationLoaded('incidents')) {
                return $this->incidents->firstWhere('status', IntegrationIncident::STATUS_OPEN);
            }

            return $this->incidents()->open()->latest('opened_at')->first();
        });
    }

    /**
     * Whether an incident is currently open. Uses the loaded `incidents`
     * relation when present, else a narrow existence query, like
     * {@see currentIncident()}.
     *
     * @return Attribute<bool, never>
     */
    protected function hasOpenIncident(): Attribute
    {
        return Attribute::get(function (): bool {
            if ($this->relationLoaded('incidents')) {
                return $this->incidents->contains('status', IntegrationIncident::STATUS_OPEN);
            }

            return $this->incidents()->open()->exists();
        });
    }

    /**
     * Count of sync items still in flight (pending or processing). A non-zero
     * count means a sync run's batch hasn't finished; `SyncIntegration` uses
     * this to avoid piling a second batch on top of an in-progress one.
     */
    public function pendingSyncItemCount(): int
    {
        return $this->syncItems()->inFlight()->count();
    }

    /** @return MorphTo<Model, $this> */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function provider(): IntegrationProvider
    {
        return app(IntegrationManager::class)->provider($this->provider);
    }

    /**
     * Read the active request context from inside a callback. Returns null
     * when called outside of an in-flight request, so wrapped closures can
     * defensively check before reading. Most callers should accept the
     * context as a typed first parameter on the closure instead. This is
     * the escape hatch for layered/wrapped invocations.
     */
    public static function currentContext(): ?RequestContext
    {
        return self::$currentContext;
    }

    /**
     * @internal Called by RequestExecutor around the closure invocation.
     */
    public static function setCurrentContext(?RequestContext $context): void
    {
        self::$currentContext = $context;
    }

    /**
     * Read the active sync-item attempt context from inside a listener.
     * Returns null outside an in-flight sync item (e.g. an operation logged
     * from a webhook or a manual call), so always null-check before reading.
     */
    public static function currentSyncAttempt(): ?SyncAttemptContext
    {
        return self::$currentSyncAttempt;
    }

    /**
     * @internal Called by ProcessSyncItem around the per-item event dispatch.
     */
    public static function setCurrentSyncAttempt(?SyncAttemptContext $context): void
    {
        self::$currentSyncAttempt = $context;
    }

    private ?int $activeSyncLogId = null;

    /** @var list<int> */
    private array $syncRequestIds = [];

    public function setSyncContext(int $logId): void
    {
        $this->activeSyncLogId = $logId;
        $this->syncRequestIds = [];
    }

    /**
     * @return list<int>
     */
    public function clearSyncContext(): array
    {
        $ids = $this->syncRequestIds;
        $this->activeSyncLogId = null;
        $this->syncRequestIds = [];

        return $ids;
    }

    /** @internal */
    public function activeSyncLogId(): ?int
    {
        return $this->activeSyncLogId;
    }

    /** @internal */
    public function trackSyncRequestId(int $id): void
    {
        if ($this->activeSyncLogId !== null) {
            $this->syncRequestIds[] = $id;
        }
    }

    /**
     * Start a fluent request against this integration's endpoint. Chain
     * `->as(SomeData::class)` to type the response, then call `->get()` /
     * `->post()` / etc. with the closure that performs the SDK call.
     */
    public function at(string $endpoint): PendingRequest
    {
        return new PendingRequest($this, $endpoint);
    }

    /**
     * Execute a callback against this integration, logging the request and
     * (when `$responseClass` is set) hydrating the result through Spatie
     * Data. Both live and cached paths run the result through `Data::from()`,
     * so typed responses are type-consistent regardless of cache-hit state.
     *
     * Most callers should use the fluent `at()->...->get()` builder; this
     * method is the underlying executor exposed for direct use when you
     * already have a method/callback in hand.
     *
     * @param  (Closure(): mixed)|(Closure(RequestContext): mixed)  $callback
     * @param  class-string<Data>|null  $responseClass
     * @param  string|array<string, mixed>|null  $requestData
     */
    public function request(
        string $endpoint,
        string $method,
        Closure $callback,
        ?string $responseClass = null,
        ?Model $relatedTo = null,
        string|array|null $requestData = null,
        ?CarbonInterface $cacheFor = null,
        bool $serveStale = false,
        ?int $retryOfId = null,
        ?int $maxAttempts = null,
        ?string $idempotencyKey = null,
    ): mixed {
        $maxAttempts ??= self::defaultMaxAttempts($method);

        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('$maxAttempts must be at least 1.');
        }

        if ($responseClass !== null && ! is_subclass_of($responseClass, Data::class, true)) {
            throw new InvalidArgumentException(sprintf(
                '$responseClass must be a class-string of %s or null, got %s.',
                Data::class,
                $responseClass,
            ));
        }

        if (is_array($requestData)) {
            $encodedRequestData = json_encode($requestData, JSON_THROW_ON_ERROR);
        } else {
            $encodedRequestData = $requestData;
        }

        if ($idempotencyKey !== null && ! ($this->provider() instanceof SupportsIdempotency)) {
            Log::warning(
                "Idempotency key set on {$this->provider} request to '{$endpoint}', but the provider does not implement SupportsIdempotency. The key is persisted on integration_requests for searchability, but the provider will not deduplicate the call on its end."
            );
        }

        $fake = IntegrationRequestFake::active();
        if ($fake !== null && ! $fake->shouldPassthrough($this->provider)) {
            return $fake->record($this, $endpoint, $method, $encodedRequestData, $responseClass);
        }

        $fake?->notePassthrough($this, $endpoint, $method, $encodedRequestData);

        return $this->executor()->execute(
            $endpoint, $method, $responseClass, $callback, $relatedTo,
            $encodedRequestData, $cacheFor, $serveStale, $retryOfId, $maxAttempts,
            $idempotencyKey,
        );
    }

    private static function defaultMaxAttempts(string $method): int
    {
        if (mb_strtoupper($method) === 'GET') {
            return 3;
        }

        return 1;
    }

    private function executor(): RequestExecutor
    {
        return $this->executor ??= new RequestExecutor($this);
    }

    public function getAccessToken(): ?string
    {
        $this->refreshTokenIfNeeded();

        $token = $this->credentialsArray()['access_token'] ?? null;

        if (! is_string($token)) {
            return null;
        }

        return $token;
    }

    public function tokenExpiresSoon(): bool
    {
        $expiresAt = $this->credentialsArray()['token_expires_at'] ?? null;
        if (! is_string($expiresAt)) {
            return false;
        }

        $provider = $this->provider();
        $threshold = 300;

        if ($provider instanceof HasOAuth2) {
            $threshold = $provider->refreshThreshold();
        }

        return Carbon::parse($expiresAt)->subSeconds($threshold)->isPast();
    }

    public function refreshTokenIfNeeded(): void
    {
        if (! $this->tokenExpiresSoon()) {
            return;
        }

        $provider = $this->provider();
        if (! $provider instanceof HasOAuth2) {
            return;
        }

        $lock = Cache::lock(
            Config::cachePrefix().":oauth:refresh:{$this->id}",
            Config::oauthRefreshLockTtl(),
        );

        try {
            $lock->block(Config::oauthRefreshLockWait());

            // Another process may have refreshed while we waited for the lock
            $freshCopy = $this->fresh();
            if ($freshCopy === null || ! $freshCopy->tokenExpiresSoon()) {
                if ($freshCopy !== null) {
                    $this->fill(['credentials' => $freshCopy->credentialsArray()]);
                }

                return;
            }

            $newCredentials = $provider->refreshToken($this);
            $mergedCredentials = array_merge($freshCopy->credentialsArray(), $newCredentials);

            $freshCopy->update(['credentials' => $mergedCredentials]);

            $this->fill(['credentials' => $mergedCredentials]);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function credentialsArray(): array
    {
        $credentials = $this->credentials;

        if ($credentials instanceof Data) {
            /** @var array<string, mixed> */
            return $credentials->toArray();
        }

        if (is_array($credentials)) {
            return $credentials;
        }

        return [];
    }

    /**
     * Record a clean sync: one where every enumerated item reached a terminal
     * success.
     *
     * This is the only place `last_synced_at` moves, and the staleness check
     * measures from it, so it must never mean anything looser than a clean run;
     * a run that finalised with failures goes through `markSyncFailed()`, which
     * leaves it alone.
     */
    public function markSynced(?Carbon $syncedAt = null): void
    {
        $syncedAt ??= now();

        $this->update([
            'last_synced_at' => $syncedAt,
            'consecutive_sync_failures' => 0,
            'next_sync_at' => $this->nextSyncAt($syncedAt, 0),
        ]);

        IntegrationSynced::dispatch($this);
    }

    /**
     * Record a sync run that finalised with failures. `last_synced_at`
     * deliberately does not move; see `markSynced()`.
     */
    public function markSyncFailed(?Carbon $failedAt = null): void
    {
        $failedAt ??= now();
        $failures = $this->consecutive_sync_failures + 1;

        $this->update([
            'consecutive_sync_failures' => $failures,
            'next_sync_at' => $this->nextSyncAt($failedAt, $failures),
        ]);
    }

    private function nextSyncAt(Carbon $from, int $consecutiveFailures): ?Carbon
    {
        $interval = $this->sync_interval_minutes;

        if ($interval === null) {
            return null;
        }

        if ($consecutiveFailures < 1) {
            return $from->copy()->addMinutes($interval);
        }

        $doublings = min($consecutiveFailures - 1, 16);
        $multiplier = min(2 ** $doublings, Config::syncFailureBackoffMaxMultiplier());

        return $from->copy()->addMinutes($interval * $multiplier);
    }

    public function syncedSince(): ?Carbon
    {
        return $this->last_synced_at;
    }

    /**
     * Seconds since this integration last completed a clean sync, or null when
     * it isn't on a schedule at all.
     */
    public function syncStaleness(): ?int
    {
        if ($this->sync_interval_minutes === null) {
            return null;
        }

        $origin = $this->last_synced_at ?? $this->created_at;

        if ($origin === null) {
            return null;
        }

        return max(0, now()->getTimestamp() - $origin->getTimestamp());
    }

    /**
     * Whether this integration has gone too long without a clean sync.
     */
    public function isSyncStale(): bool
    {
        if ($this->is_active === false) {
            return false;
        }

        $interval = $this->sync_interval_minutes;
        $staleness = $this->syncStaleness();

        if ($interval === null || $staleness === null) {
            return false;
        }

        return $staleness > $interval * Config::syncStaleAfterIntervals() * 60;
    }

    public function updateSyncCursor(mixed $cursor): void
    {
        $this->update(['sync_cursor' => $cursor]);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @param  array<string, mixed>|null  $resultData
     */
    public function logOperation(
        string $operation,
        string $direction,
        string $status,
        ?string $externalId = null,
        ?string $summary = null,
        ?array $metadata = null,
        ?string $error = null,
        ?int $durationMs = null,
        ?int $parentId = null,
        ?array $resultData = null,
    ): IntegrationLog {
        // A failure logged inside a ProcessSyncItem run carries the attempt
        // context, so the row and the OperationFailed event record which retry
        // this was. Only the failed path reads it; success/processing rows keep
        // the columns null. Scope it to this integration: a listener may log
        // against a different one than the run is syncing, and that log mustn't
        // inherit the synced integration's attempt metadata.
        $ambient = self::currentSyncAttempt();
        $attemptContext = null;

        if ($status === IntegrationLog::STATUS_FAILED && $ambient?->integrationId === $this->id) {
            $attemptContext = $ambient;
        }

        if ($error !== null) {
            $error = ErrorRedactor::redact($error, $this);
        }

        $log = $this->logs()->create([
            'parent_id' => $parentId,
            'operation' => $operation,
            'direction' => $direction,
            'status' => $status,
            'external_id' => $externalId,
            'summary' => $summary,
            'metadata' => $metadata,
            'result_data' => $resultData,
            'error' => $error,
            'attempt' => $attemptContext?->attempt,
            'max_attempts' => $attemptContext?->maxAttempts,
            'duration_ms' => $durationMs,
        ]);

        if ($status === IntegrationLog::STATUS_SUCCESS) {
            OperationCompleted::dispatch($this, $log);
        } elseif ($status === IntegrationLog::STATUS_FAILED) {
            OperationFailed::dispatch($this, $log, $attemptContext);
        } elseif ($status === IntegrationLog::STATUS_PROCESSING) {
            OperationStarted::dispatch($this, $log);
        }

        return $log;
    }

    /**
     * Failure report for this integration over the given window: per-operation
     * counts, failure rate, last error, and per-status / per-FailureClass
     * breakdowns. Drives the CLI reports and is the surface consumers render
     * on a status page. See {@see FailureReporter}.
     */
    public function failureSummary(CarbonInterface $since): FailureSummary
    {
        return (new FailureReporter($this))->summary($since);
    }

    /**
     * @param  Builder  $query
     * @return Builders\IntegrationBuilder<Integration>
     */
    #[\Override]
    public function newEloquentBuilder($query): Builders\IntegrationBuilder
    {
        return new Builders\IntegrationBuilder($query);
    }
}
