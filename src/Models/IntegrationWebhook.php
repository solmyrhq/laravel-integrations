<?php

declare(strict_types=1);

namespace Integrations\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Integrations\Support\Config;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * @property int $id
 * @property int $integration_id
 * @property string $delivery_id
 * @property string|null $event_type
 * @property string $method
 * @property string|null $query
 * @property string $payload
 * @property array<string, mixed> $headers
 * @property string $status
 * @property int $attempts
 * @property string|null $error
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook newModelQuery()
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook newQuery()
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook query()
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook pending()
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook failed()
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook forEventType(string $eventType)
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook recent(int $hours = 24)
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook staleProcessing(int $timeoutSeconds)
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook stalePending(int $timeoutSeconds)
 * @method static Builders\IntegrationWebhookBuilder<static>|IntegrationWebhook retryable(int $maxAttempts)
 *
 * @property-read Integration|null $integration
 *
 * @mixin \Eloquent
 */
class IntegrationWebhook extends Model
{
    /** @var array<string> */
    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'method' => 'POST',
        'query' => null,
    ];

    #[\Override]
    public function getTable(): string
    {
        return Config::tablePrefix().'_webhooks';
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'headers' => 'json',
            'attempts' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Integration, $this> */
    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    /**
     * Rebuilds the delivery as a request to `/` with its stored method, query string, payload and headers.
     */
    public function toRequest(): Request
    {
        [$request, $fits] = $this->rebuild();

        if (! $fits) {
            Log::warning("Webhook #{$this->id} exceeds PHP's input limits, so its handler gets only the fields that PHP kept.", [
                'webhook_id' => $this->id,
            ]);
        }

        return $request;
    }

    /**
     * Reports whether PHP parses every query and form field within max_input_vars and max_input_nesting_level.
     */
    public function fitsPhpInputLimits(): bool
    {
        return $this->rebuild()[1];
    }

    /**
     * @return array{Request, bool}
     */
    private function rebuild(): array
    {
        $headers = new HeaderBag;

        foreach ($this->headers as $name => $values) {
            if (is_array($values)) {
                $headers->set($name, array_values(array_filter($values, is_string(...))));
            }
        }

        [$fields, $formFits] = self::parseWithinInputLimits(fn (): array => $this->formFields($headers));

        [$request, $queryFits] = self::parseWithinInputLimits(fn (): Request => Request::create(
            uri: $this->query === null ? '/' : '/?'.$this->query,
            method: $this->method,
            parameters: $fields,
            content: $this->payload,
        ));

        if (! $queryFits) {
            $request->server->set('QUERY_STRING', http_build_query($request->query->all(), '', '&', PHP_QUERY_RFC3986));
        }

        $request->headers->replace($headers->all());

        return [$request, $formFits && $queryFits];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $parse
     *
     * @param-immediately-invoked-callable $parse
     *
     * @return array{T, bool}
     */
    private static function parseWithinInputLimits(callable $parse): array
    {
        $fits = true;
        $previous = null;

        $previous = set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$fits, &$previous): bool {
            if ($level === E_WARNING && str_contains($message, 'Input variable')) {
                $fits = false;

                return true;
            }

            return is_callable($previous) && $previous($level, $message, $file, $line) !== false;
        });

        try {
            $result = $parse();
        } finally {
            restore_error_handler();
        }

        return [$result, $fits];
    }

    /**
     * Returns the fields of a form-encoded payload, or [] for a method whose live request would not parse its body.
     *
     * @return array<array-key, mixed>
     */
    private function formFields(HeaderBag $headers): array
    {
        if (! in_array($this->method, ['POST', 'PUT', 'DELETE', 'PATCH', 'QUERY'], true)) {
            return [];
        }

        $mimeType = mb_strtolower(trim(explode(';', $headers->get('content-type') ?? '', 2)[0]));

        if ($mimeType !== 'application/x-www-form-urlencoded') {
            return [];
        }

        parse_str($this->payload, $fields);

        return $fields;
    }

    private ?int $claimedAttempt = null;

    public function markProcessing(): bool
    {
        $loaded = $this->getAttribute('attempts');
        $attempts = (is_int($loaded) ? $loaded : 0) + 1;

        $claimed = $this->transition(
            [['status', '=', 'pending'], ['attempts', '=', $attempts - 1]],
            ['status' => 'processing', 'attempts' => $attempts, 'error' => null, 'processed_at' => null],
        );

        if ($claimed) {
            $this->claimedAttempt = $attempts;
        }

        return $claimed;
    }

    public function resetToPending(): bool
    {
        return $this->transition(
            [['status', '=', 'processing']],
            ['status' => 'pending', 'error' => null, 'processed_at' => null],
        );
    }

    public function retry(): bool
    {
        return $this->transition(
            [['status', '=', 'failed'], ['attempts', '=', $this->attempts]],
            ['status' => 'pending', 'error' => null, 'processed_at' => null],
        );
    }

    public function reclaimPending(CarbonInterface $staleBefore): bool
    {
        return $this->transition([['status', '=', 'pending'], ['updated_at', '<', $staleBefore]], []);
    }

    public function markProcessed(): void
    {
        $this->finish(['status' => 'processed', 'error' => null, 'processed_at' => now()]);
    }

    public function markFailed(string $error): void
    {
        $this->finish(['status' => 'failed', 'error' => $error, 'processed_at' => now()]);
    }

    /**
     * @param  array<model-property<static>, mixed>  $attributes
     */
    private function finish(array $attributes): void
    {
        if ($this->claimedAttempt === null) {
            $this->fill($attributes)->save();

            return;
        }

        $this->transition([['status', '=', 'processing'], ['attempts', '=', $this->claimedAttempt]], $attributes);
    }

    /**
     * @param  list<array{model-property<static>, string, mixed}>  $conditions
     * @param  array<model-property<static>, mixed>  $attributes
     */
    private function transition(array $conditions, array $attributes): bool
    {
        $attributes['updated_at'] = now();

        $query = $this->newQuery()->where('id', $this->id);

        foreach ($conditions as [$column, $operator, $value]) {
            $query->where($column, $operator, $value);
        }

        if ($query->update($attributes) === 0) {
            return false;
        }

        $this->fill($attributes)->syncOriginalAttributes(array_keys($attributes));

        return true;
    }

    /**
     * @param  Builder  $query
     * @return Builders\IntegrationWebhookBuilder<IntegrationWebhook>
     */
    #[\Override]
    public function newEloquentBuilder($query): Builders\IntegrationWebhookBuilder
    {
        return new Builders\IntegrationWebhookBuilder($query);
    }
}
