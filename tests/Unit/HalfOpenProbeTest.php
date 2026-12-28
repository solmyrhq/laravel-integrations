<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Integrations\CircuitBreaker;
use Integrations\Enums\FailureClass;
use Integrations\Events\CircuitClosed;
use Integrations\Events\CircuitOpened;
use Integrations\Exceptions\CircuitOpenException;
use Integrations\Exceptions\RetryableException;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HalfOpenProbeTest extends TestCase
{
    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
        $this->integration = Integration::create(['provider' => 'test', 'name' => 'Test'])->refresh();

        config([
            'integrations.circuit_breaker.strategy' => 'count',
            'integrations.circuit_breaker.threshold' => 1,
            'integrations.circuit_breaker.cooldown_seconds' => 10,
        ]);

        $this->openUntilTheNextProbe($this->integration);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }

    public function test_a_request_inside_the_probe_is_part_of_the_probe(): void
    {
        $result = $this->integration->at('/api/outer')->get(fn (): array => [
            'inner' => $this->integration->at('/api/inner')->get(fn (): string => 'ok'),
        ]);

        $this->assertSame(['inner' => 'ok'], $result);
        $this->assertSame('closed', $this->state());
    }

    public function test_a_request_inside_the_probe_can_use_another_instance_of_the_integration(): void
    {
        $result = $this->integration->at('/api/outer')->get(
            fn (): mixed => Integration::query()->findOrFail($this->integration->id)->at('/api/inner')->get(fn (): string => 'ok'),
        );

        $this->assertSame('ok', $result);
    }

    public function test_the_probe_reaches_requests_nested_through_another_integration(): void
    {
        $other = Integration::create(['provider' => 'test', 'name' => 'Other'])->refresh();

        $result = $this->integration->at('/api/outer')->get(
            fn (): mixed => $other->at('/api/middle')->get(
                fn (): mixed => $this->integration->at('/api/inner')->get(fn (): string => 'ok'),
            ),
        );

        $this->assertSame('ok', $result);
    }

    public function test_an_unrelated_request_is_refused_until_the_whole_probe_ends(): void
    {
        $this->integration->at('/api/outer')->get(function (): array {
            $this->assertRefused();
            $this->integration->at('/api/inner')->get(fn (): string => 'ok');
            $this->assertRefused();

            return ['ok' => true];
        });

        (new CircuitBreaker($this->integration))->enforce();
        $this->assertSame('closed', $this->state());
    }

    public function test_the_outer_request_decides_the_outcome_of_the_probe(): void
    {
        Event::fake([CircuitClosed::class, CircuitOpened::class]);

        try {
            $this->integration->at('/api/outer')->withAttempts(1)->get(function (): array {
                $this->integration->at('/api/inner')->get(fn (): string => 'ok');

                throw new HttpException(503, 'unavailable');
            });
            $this->fail('Expected the outer request to fail.');
        } catch (HttpException) {
            // expected
        }

        $this->assertSame('open', $this->state());
        Event::assertNotDispatched(CircuitClosed::class);
        Event::assertDispatchedTimes(CircuitOpened::class, 1);
    }

    public function test_a_request_inside_the_probe_is_part_of_it_under_the_rate_strategy(): void
    {
        config([
            'integrations.circuit_breaker.strategy' => 'rate',
            'integrations.circuit_breaker.minimum_requests' => 1,
        ]);

        $this->integration->at('/api/outer')->get(function (): array {
            $this->integration->at('/api/inner')->get(fn (): string => 'ok');
            $this->assertSame('half_open', $this->state());

            return ['ok' => true];
        });

        $this->assertSame('closed', $this->state());
    }

    public function test_the_probe_can_recover_from_the_failure_of_a_request_inside_it(): void
    {
        Event::fake([CircuitClosed::class, CircuitOpened::class]);

        $this->integration->at('/api/outer')->get(function (): array {
            try {
                $this->integration->at('/api/inner')->withAttempts(1)->get(fn () => throw new HttpException(503, 'unavailable'));
            } catch (HttpException) {
                // expected
            }

            return ['ok' => true];
        });

        $this->assertSame('closed', $this->state());
        Event::assertDispatchedTimes(CircuitClosed::class, 1);
        Event::assertNotDispatched(CircuitOpened::class);
    }

    public function test_the_probe_can_retry_a_failure_that_is_no_evidence_against_the_upstream(): void
    {
        $attempts = 0;

        $result = $this->integration->at('/api/outer')->withAttempts(2)->get(function () use (&$attempts): array {
            $attempts++;

            if ($attempts === 1) {
                throw new RetryableException('throttled', retryAfterSeconds: 0);
            }

            return ['ok' => true];
        });

        $this->assertSame(['ok' => true], $result);
        $this->assertSame('closed', $this->state());
    }

    public function test_the_probe_is_not_retried_after_an_upstream_failure(): void
    {
        $attempts = 0;

        try {
            $this->integration->at('/api/outer')->withAttempts(2)->get(function () use (&$attempts): array {
                $attempts++;

                throw new RetryableException('down', retryAfterSeconds: 0, previous: new HttpException(503, 'unavailable'));
            });
            $this->fail('Expected the reopened circuit to refuse the retry.');
        } catch (CircuitOpenException) {
            // expected
        }

        $this->assertSame(1, $attempts);
        $this->assertSame('open', $this->state());
    }

    public function test_a_request_inside_an_expired_probe_does_not_join_the_probe_of_another_worker(): void
    {
        $refused = false;

        $this->integration->at('/api/outer')->get(function () use (&$refused): array {
            Cache::forget("integrations:breaker:{$this->integration->id}:probe");
            (new CircuitBreaker($this->integration))->enforce();

            try {
                $this->integration->at('/api/inner')->get(fn (): string => 'ok');
            } catch (CircuitOpenException) {
                $refused = true;
            }

            return ['ok' => true];
        });

        $this->assertTrue($refused);
    }

    private function openUntilTheNextProbe(Integration $integration): void
    {
        (new CircuitBreaker($integration))->recordFailure(FailureClass::Upstream);
        Carbon::setTestNow(Carbon::now()->addSeconds(11));
    }

    /**
     * Without a context, the request is like one from another worker.
     */
    private function assertRefused(): void
    {
        try {
            (new CircuitBreaker($this->integration))->enforce();
            $this->fail('Expected the breaker to refuse an unrelated request.');
        } catch (CircuitOpenException) {
            // expected
        }
    }

    private function state(): string
    {
        return (new CircuitBreaker($this->integration))->inspect()['state'];
    }
}
