<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Cache\Events\WritingKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Integrations\Exceptions\RateLimitExceededException;
use Integrations\Exceptions\RetryableException;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\RequestContext;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ReportedRateLimitTest extends TestCase
{
    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
        $this->integration = Integration::create(['provider' => 'test', 'name' => 'Test'])->refresh();

        config(['integrations.rate_limiting.max_wait_seconds' => 0]);
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    /**
     * @param  array{retryAfterSeconds?: int, rateLimitRemaining?: int, resetInSeconds?: int}  $report
     */
    #[DataProvider('reports')]
    public function test_a_limit_reported_before_an_exception_holds_back_the_next_request(array $report): void
    {
        $original = new HttpException(429, 'slow down');
        $caught = null;

        try {
            $this->integration->at('/api/charge')->post(function (RequestContext $ctx) use ($report, $original): never {
                $ctx->reportResponseMetadata(
                    rateLimitRemaining: $report['rateLimitRemaining'] ?? null,
                    rateLimitResetAt: isset($report['resetInSeconds']) ? now()->addSeconds($report['resetInSeconds']) : null,
                    retryAfterSeconds: $report['retryAfterSeconds'] ?? null,
                );

                throw $original;
            });
        } catch (HttpException $e) {
            $caught = $e;
        }

        $this->assertSame($original, $caught);
        $this->assertHeldBack($this->integration);
    }

    /**
     * @return iterable<string, array{array<string, int>}>
     */
    public static function reports(): iterable
    {
        yield 'Retry-After' => [['retryAfterSeconds' => 30]];
        yield 'nothing left until a reset' => [['rateLimitRemaining' => 0, 'resetInSeconds' => 30]];
    }

    public function test_a_failure_to_record_the_limit_is_reported_and_does_not_hide_the_exception(): void
    {
        Exceptions::fake();
        Event::listen(function (WritingKey $event): void {
            if (str_contains($event->key, ':rate:suppress:')) {
                throw new RuntimeException('the cache is down');
            }
        });

        try {
            $this->integration->at('/api/charge')->post(function (RequestContext $ctx): never {
                $ctx->reportResponseMetadata(retryAfterSeconds: 30);

                throw new HttpException(429, 'slow down');
            });
            $this->fail('Expected the exception of the callback.');
        } catch (HttpException $e) {
            $this->assertSame('slow down', $e->getMessage());
        }

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the cache is down');
    }

    #[DataProvider('delaysOfTheException')]
    public function test_a_retry_waits_once_until_the_reported_limit_has_passed(int $delay): void
    {
        $attempts = [];

        $result = $this->integration->at('/api/tickets')->get(function (RequestContext $ctx) use (&$attempts, $delay): array {
            $attempts[] = microtime(true);

            if (count($attempts) === 1) {
                $ctx->reportResponseMetadata(retryAfterSeconds: 2);

                throw new RetryableException('slow down', retryAfterSeconds: $delay);
            }

            return ['ok' => true];
        });

        $this->assertSame(['ok' => true], $result);
        $this->assertCount(2, $attempts);

        // The end of the limit is stored in whole seconds, so the wait can be up
        // to one second short.
        $waited = $attempts[1] - $attempts[0];
        $this->assertGreaterThanOrEqual(1.0, $waited);
        $this->assertLessThan(3.5, $waited);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function delaysOfTheException(): iterable
    {
        yield 'the exception asks for no delay' => [0];
        yield 'the exception asks for the same delay' => [2];
    }

    public function test_a_request_is_not_retried_when_the_limit_outlasts_the_longest_retry_delay(): void
    {
        config(['integrations.retry.retry_after_max_seconds' => 1]);
        $calls = 0;
        $startedAt = microtime(true);

        try {
            $this->integration->at('/api/tickets')->get(function (RequestContext $ctx) use (&$calls): never {
                $calls++;
                $ctx->reportResponseMetadata(retryAfterSeconds: 30);

                throw new HttpException(429, 'slow down');
            });
            $this->fail('Expected the exception of the callback.');
        } catch (HttpException $e) {
            $this->assertSame('slow down', $e->getMessage());
        }

        $this->assertSame(1, $calls);
        $this->assertLessThan(1.0, microtime(true) - $startedAt);
        $this->assertHeldBack($this->integration);
    }

    public function test_the_limit_reported_by_the_last_attempt_is_recorded_too(): void
    {
        $attempts = 0;

        try {
            $this->integration->at('/api/charge')->withAttempts(2)->post(function (RequestContext $ctx) use (&$attempts): never {
                $attempts++;

                if ($attempts === 1) {
                    throw new RetryableException('try again', retryAfterSeconds: 0);
                }

                $ctx->reportResponseMetadata(retryAfterSeconds: 30);

                throw new HttpException(429, 'slow down');
            });
        } catch (HttpException) {
            // expected
        }

        $this->assertSame(2, $attempts);
        $this->assertHeldBack($this->integration);
    }

    public function test_an_outer_request_waits_for_the_limit_that_a_nested_request_reported(): void
    {
        $innerCalls = 0;

        $result = $this->integration->at('/api/outer')->get(function () use (&$innerCalls): mixed {
            return $this->integration->at('/api/inner')->post(function (RequestContext $ctx) use (&$innerCalls): string {
                $innerCalls++;

                if ($innerCalls === 1) {
                    $ctx->reportResponseMetadata(retryAfterSeconds: 2);

                    throw new RetryableException('slow down', retryAfterSeconds: 0);
                }

                return 'ok';
            });
        });

        $this->assertSame('ok', $result);
        $this->assertSame(2, $innerCalls);
    }

    public function test_a_shorter_limit_of_the_outer_request_does_not_replace_that_of_a_nested_request(): void
    {
        config(['integrations.retry.retry_after_max_seconds' => 5]);
        $calls = 0;

        try {
            $this->integration->at('/api/outer')->get(function (RequestContext $ctx) use (&$calls): mixed {
                $calls++;
                $ctx->reportResponseMetadata(retryAfterSeconds: 1);

                return $this->integration->at('/api/inner')->post(function (RequestContext $inner): never {
                    $inner->reportResponseMetadata(retryAfterSeconds: 30);

                    throw new RetryableException('slow down', retryAfterSeconds: 0);
                });
            });
            $this->fail('Expected the exception of the nested request.');
        } catch (RetryableException $e) {
            $this->assertSame('slow down', $e->getMessage());
        }

        $this->assertSame(1, $calls);
        $this->assertHeldBack($this->integration);
    }

    public function test_the_limit_of_a_nested_request_holds_back_only_its_own_integration(): void
    {
        $other = Integration::create(['provider' => 'test', 'name' => 'Other'])->refresh();
        $attempts = [];

        $this->integration->at('/api/outer')->get(function () use (&$attempts, $other): array {
            $attempts[] = microtime(true);

            if (count($attempts) === 1) {
                $other->at('/api/inner')->post(function (RequestContext $ctx): never {
                    $ctx->reportResponseMetadata(retryAfterSeconds: 30);

                    throw new RetryableException('slow down', retryAfterSeconds: 0);
                });
            }

            return ['ok' => true];
        });

        $this->assertLessThan(1.0, $attempts[1] - $attempts[0]);
        $this->assertHeldBack($other);
        $this->assertSame('ok', $this->integration->at('/api/next')->get(fn (): string => 'ok'));
    }

    private function assertHeldBack(Integration $integration): void
    {
        $called = false;

        try {
            $integration->at('/api/next')->post(function () use (&$called): array {
                $called = true;

                return ['ok' => true];
            });
            $this->fail('Expected the limiter to hold the request back.');
        } catch (RateLimitExceededException $e) {
            $this->assertGreaterThan(25, $e->retryAfterSeconds);
        }

        $this->assertFalse($called);
    }
}
