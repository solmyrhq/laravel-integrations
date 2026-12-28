<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Carbon\Carbon;
use Closure;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Integrations\CircuitBreaker;
use Integrations\Enums\FailureClass;
use Integrations\Enums\HealthStatus;
use Integrations\Enums\IdempotencyPriorState;
use Integrations\Events\CircuitClosed;
use Integrations\Events\IntegrationHealthChanged;
use Integrations\Events\RequestCompleted;
use Integrations\Events\RequestFailed;
use Integrations\Exceptions\IdempotencyConflict;
use Integrations\Exceptions\RetryableException;
use Integrations\Exceptions\SchemaDriftException;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationIdempotencyKey;
use Integrations\Models\IntegrationRequest;
use Integrations\RequestContext;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\Fixtures\UnhydratableResponse;
use Integrations\Tests\TestCase;
use JsonSerializable;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class FailureAfterResponseTest extends TestCase
{
    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
        $this->integration = Integration::create(['provider' => 'test', 'name' => 'Test'])->refresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }

    /**
     * @param  Closure(self): void  $arrange
     */
    #[DataProvider('failuresAfterTheResponse')]
    public function test_a_failure_after_the_response_does_not_repeat_the_call(Closure $arrange): void
    {
        $arrange($this);
        $calls = 0;
        $caught = null;

        try {
            $this->integration->at('/api/charge')
                ->withAttempts(3)
                ->post(function () use (&$calls): array {
                    $calls++;

                    return ['ok' => true];
                });
        } catch (RetryableException $e) {
            $caught = $e;
        }

        $this->assertSame(1, $calls);
        $this->assertSame('after the response', $caught?->getMessage());
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function failuresAfterTheResponse(): iterable
    {
        yield 'a RequestCompleted listener' => [static function (): void {
            Event::listen(RequestCompleted::class, self::failAfterTheResponse(...));
        }];

        yield 'saving the row' => [static function (): void {
            IntegrationRequest::creating(self::failAfterTheResponse(...));
        }];

        yield 'a listener on the saved row' => [static function (): void {
            IntegrationRequest::created(self::failAfterTheResponse(...));
        }];

        yield 'a CircuitClosed listener' => [static function (self $test): void {
            $test->openTheCircuitUntilTheNextProbe();
            Event::listen(CircuitClosed::class, self::failAfterTheResponse(...));
        }];

        yield 'an IntegrationHealthChanged listener' => [static function (self $test): void {
            $test->integration->update(['health_status' => HealthStatus::Degraded, 'consecutive_failures' => 5]);
            Event::listen(IntegrationHealthChanged::class, self::failAfterTheResponse(...));
        }];
    }

    public function test_a_failure_to_record_the_reported_rate_limit_does_not_repeat_the_call(): void
    {
        Event::listen(function (WritingKey $event): void {
            if (str_contains($event->key, ':rate:suppress:')) {
                self::failAfterTheResponse();
            }
        });

        $calls = 0;
        $caught = null;

        try {
            $this->integration->at('/api/charge')
                ->withAttempts(3)
                ->post(function (RequestContext $ctx) use (&$calls): array {
                    $calls++;
                    $ctx->reportResponseMetadata(retryAfterSeconds: 30);

                    return ['ok' => true];
                });
        } catch (RetryableException $e) {
            $caught = $e;
        }

        $this->assertSame(1, $calls);
        $this->assertSame('after the response', $caught?->getMessage());
    }

    public function test_a_response_that_cannot_be_hydrated_does_not_repeat_the_call(): void
    {
        $calls = 0;
        $caught = null;

        try {
            $this->integration->at('/api/charge')
                ->as(UnhydratableResponse::class)
                ->withAttempts(3)
                ->post(function () use (&$calls): array {
                    $calls++;

                    return ['ok' => true];
                });
        } catch (SchemaDriftException $e) {
            $caught = $e;
        }

        $this->assertSame(1, $calls);
        $this->assertInstanceOf(RetryableException::class, $caught?->getPrevious());
    }

    public function test_the_request_is_still_logged_as_successful_when_a_listener_fails(): void
    {
        Event::listen(RequestCompleted::class, self::failAfterTheResponse(...));

        try {
            $this->integration->at('/api/charge')->withAttempts(3)->post(fn (): array => ['ok' => true]);
            $this->fail('Expected the exception of the listener.');
        } catch (RetryableException) {
            // expected
        }

        $this->assertSame([true], IntegrationRequest::query()->pluck('response_success')->all());
    }

    public function test_the_stale_fallback_hides_a_failing_listener_without_repeating_the_call(): void
    {
        Event::listen(RequestCompleted::class, self::failAfterTheResponse(...));
        $calls = 0;

        $result = $this->integration->at('/api/tickets')
            ->withCache(60, serveStale: true)
            ->get(function () use (&$calls): array {
                $calls++;

                return ['call' => $calls];
            });

        $this->assertSame(1, $calls);
        $this->assertSame(['call' => 1], $result);
    }

    public function test_a_failing_listener_of_a_nested_request_does_not_repeat_it_through_the_outer_request(): void
    {
        Event::listen(function (RequestCompleted $event): void {
            if ($event->request->endpoint === '/api/inner') {
                self::failAfterTheResponse();
            }
        });

        $innerCalls = 0;
        $caught = null;

        try {
            $this->integration->at('/api/outer')->get(function () use (&$innerCalls): mixed {
                return $this->integration->at('/api/inner')->post(function () use (&$innerCalls): array {
                    $innerCalls++;

                    return ['ok' => true];
                });
            });
        } catch (RetryableException $e) {
            $caught = $e;
        }

        $this->assertSame(1, $innerCalls);
        $this->assertSame('after the response', $caught?->getMessage());
    }

    public function test_the_outer_request_is_retried_for_its_own_failure_after_it_handled_that_of_a_nested_request(): void
    {
        Event::listen(function (RequestCompleted $event): void {
            if ($event->request->endpoint === '/api/inner') {
                self::failAfterTheResponse();
            }
        });

        $attempts = 0;

        $result = $this->integration->at('/api/outer')->get(function () use (&$attempts): array {
            $attempts++;

            try {
                $this->integration->at('/api/inner')->post(fn (): array => ['ok' => true]);
            } catch (RetryableException) {
                // expected
            }

            if ($attempts === 1) {
                throw new RetryableException('the outer call failed', retryAfterSeconds: 0);
            }

            return ['ok' => true];
        });

        $this->assertSame(2, $attempts);
        $this->assertSame(['ok' => true], $result);
    }

    public function test_a_failing_listener_does_not_make_a_permanent_failure_retryable(): void
    {
        Event::listen(RequestFailed::class, function (): void {
            throw new RetryableException('the alert was not sent', retryAfterSeconds: 0);
        });

        $calls = 0;
        $caught = null;

        try {
            $this->integration->at('/api/charge')->withAttempts(3)->post(function () use (&$calls): array {
                $calls++;

                throw new HttpException(422, 'invalid');
            });
        } catch (RetryableException $e) {
            $caught = $e;
        }

        $this->assertSame(1, $calls);
        $this->assertSame('the alert was not sent', $caught?->getMessage());
    }

    public function test_a_temporary_failure_is_still_retried_when_a_listener_fails_temporarily_too(): void
    {
        Event::listen(RequestFailed::class, function (): void {
            throw new RetryableException('the alert was not sent', retryAfterSeconds: 0);
        });

        $calls = 0;

        $result = $this->integration->at('/api/charge')->withAttempts(3)->post(function () use (&$calls): array {
            $calls++;

            if ($calls === 1) {
                throw new HttpException(503, 'unavailable');
            }

            return ['ok' => true];
        });

        $this->assertSame(2, $calls);
        $this->assertSame(['ok' => true], $result);
    }

    public function test_an_idempotency_key_is_kept_when_a_listener_fails_after_the_response(): void
    {
        Event::listen(RequestCompleted::class, function (): void {
            throw new RuntimeException('after the response');
        });

        $calls = 0;
        $charge = function () use (&$calls): mixed {
            return $this->integration->at('/api/charge')
                ->withIdempotencyKey('charge:order-1')
                ->post(function () use (&$calls): array {
                    $calls++;

                    return ['id' => 'ch_1'];
                });
        };

        try {
            $charge();
            $this->fail('Expected the exception of the listener.');
        } catch (IdempotencyConflict) {
            $this->fail('The first call has no earlier call to conflict with.');
        } catch (RuntimeException $e) {
            $this->assertSame('after the response', $e->getMessage());
        }

        try {
            $charge();
            $this->fail('Expected a conflict with the first call.');
        } catch (IdempotencyConflict $e) {
            $this->assertSame(IdempotencyPriorState::Recovered, $e->priorState);
            $this->assertSame(['id' => 'ch_1'], $e->priorResponse);
        }

        $this->assertSame(1, $calls);
    }

    public function test_an_idempotency_key_is_kept_when_the_response_cannot_be_hydrated(): void
    {
        $this->chargeWithAResponseThatCannotBeHydrated();

        $this->assertSame(1, IntegrationIdempotencyKey::query()->where('key', 'charge:order-1')->count());
    }

    public function test_a_response_that_cannot_be_hydrated_can_be_recovered(): void
    {
        $this->chargeWithAResponseThatCannotBeHydrated();

        try {
            $this->integration->at('/api/charge')->withIdempotencyKey('charge:order-1')->post(fn (): array => ['id' => 'ch_2']);
            $this->fail('Expected a conflict with the first call.');
        } catch (IdempotencyConflict $e) {
            $this->assertSame(IdempotencyPriorState::Recovered, $e->priorState);
            $this->assertSame(['id' => 'ch_1'], $e->priorResponse);
            $this->assertSame(IntegrationRequest::query()->firstOrFail()->id, $e->priorRowId);
        }
    }

    public function test_a_recoverable_response_still_counts_as_a_failure_and_is_not_cached(): void
    {
        $this->chargeWithAResponseThatCannotBeHydrated(cached: true);

        $row = IntegrationRequest::query()->firstOrFail();
        $summary = $this->integration->failureSummary(now()->subHour());

        $this->assertFalse($row->response_success);
        $this->assertSame([1, 1], [$summary->totalRequests, $summary->failedRequests]);

        $result = $this->integration->at('/api/charge')->withCache(60)->post(fn (): array => ['id' => 'ch_2']);

        $this->assertSame(['id' => 'ch_2'], $result);
    }

    public function test_a_response_can_be_recovered_after_its_rate_limit_could_not_be_recorded(): void
    {
        Event::listen(function (WritingKey $event): void {
            if (str_contains($event->key, ':rate:suppress:')) {
                self::failAfterTheResponse();
            }
        });

        try {
            $this->integration->at('/api/charge')
                ->withIdempotencyKey('charge:order-1')
                ->post(function (RequestContext $ctx): array {
                    $ctx->reportResponseMetadata(retryAfterSeconds: 30);

                    return ['id' => 'ch_1'];
                });
            $this->fail('Expected the rate limit to fail to be recorded.');
        } catch (RetryableException) {
            // expected
        }

        $this->assertSame(['id' => 'ch_1'], $this->integration->getIdempotencyResponse('charge:order-1'));
    }

    public function test_a_response_that_cannot_be_read_is_reported_as_a_call_without_a_body(): void
    {
        try {
            $this->integration->at('/api/charge')
                ->withIdempotencyKey('charge:order-1')
                ->post(fn (): JsonSerializable => new class implements JsonSerializable
                {
                    public function jsonSerialize(): never
                    {
                        throw new RuntimeException('the body was cut off');
                    }
                });
            $this->fail('Expected the response to be unreadable.');
        } catch (RuntimeException) {
            // expected
        }

        $recovery = $this->integration->getIdempotencyRecovery('charge:order-1');

        $this->assertSame(IdempotencyPriorState::EmptyBody, $recovery->priorState);
        $this->assertSame(IntegrationRequest::query()->firstOrFail()->id, $recovery->priorRowId);
    }

    public function test_a_call_that_failed_is_not_recovered(): void
    {
        try {
            $this->integration->at('/api/charge')
                ->withIdempotencyKey('charge:order-1')
                ->post(fn () => throw new HttpException(503, 'unavailable'));
        } catch (HttpException) {
            // expected
        }

        $this->assertCount(1, IntegrationRequest::query()->get());
        $this->assertSame(IdempotencyPriorState::NoRow, $this->integration->getIdempotencyRecovery('charge:order-1')->priorState);
    }

    private function chargeWithAResponseThatCannotBeHydrated(bool $cached = false): void
    {
        $request = $this->integration->at('/api/charge')
            ->as(UnhydratableResponse::class)
            ->withIdempotencyKey('charge:order-1');

        if ($cached) {
            $request->withCache(60);
        }

        try {
            $request->post(fn (): array => ['id' => 'ch_1']);
            $this->fail('Expected the response to fail to hydrate.');
        } catch (SchemaDriftException) {
            // expected
        }
    }

    private static function failAfterTheResponse(): never
    {
        throw new RetryableException('after the response', retryAfterSeconds: 0);
    }

    private function openTheCircuitUntilTheNextProbe(): void
    {
        config([
            'integrations.circuit_breaker.strategy' => 'count',
            'integrations.circuit_breaker.threshold' => 1,
            'integrations.circuit_breaker.cooldown_seconds' => 10,
        ]);

        (new CircuitBreaker($this->integration))->recordFailure(FailureClass::Upstream);
        Carbon::setTestNow(Carbon::now()->addSeconds(11));
    }
}
