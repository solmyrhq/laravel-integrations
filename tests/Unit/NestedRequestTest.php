<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Support\Facades\Event;
use Integrations\Enums\IdempotencyPriorState;
use Integrations\Events\RequestFailed;
use Integrations\Exceptions\RateLimitExceededException;
use Integrations\Exceptions\RetryableException;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationRequest;
use Integrations\RequestContext;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;

class NestedRequestTest extends TestCase
{
    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
        $this->integration = Integration::create(['provider' => 'test', 'name' => 'Test']);
        $this->integration->refresh();
    }

    public function test_the_outer_row_keeps_its_idempotency_key_and_provider_request_id(): void
    {
        $this->integration->at('/api/outer')
            ->withIdempotencyKey('outer-key')
            ->post(function (RequestContext $ctx): array {
                $this->integration->at('/api/inner')
                    ->withIdempotencyKey('inner-key')
                    ->post(function (RequestContext $inner): array {
                        $inner->reportResponseMetadata(providerRequestId: 'req_inner');

                        return ['id' => 'inner'];
                    });

                $ctx->reportResponseMetadata(providerRequestId: 'req_outer');

                return ['id' => 'outer'];
            });

        $outer = $this->rowsFor('/api/outer')[0];
        $this->assertSame('outer-key', $outer->idempotency_key);
        $this->assertSame('req_outer', $outer->provider_request_id);

        $inner = $this->rowsFor('/api/inner')[0];
        $this->assertSame('inner-key', $inner->idempotency_key);
        $this->assertSame('req_inner', $inner->provider_request_id);

        $recovery = $this->integration->getIdempotencyRecovery('outer-key');
        $this->assertSame(IdempotencyPriorState::Recovered, $recovery->priorState);
        $this->assertSame(['id' => 'outer'], $recovery->priorResponse);
    }

    public function test_the_response_of_an_outer_keyed_request_is_stored_whole(): void
    {
        config(['integrations.logging.max_response_bytes' => 1024]);
        $body = str_repeat('x', 5000);

        $this->integration->at('/api/outer')
            ->withIdempotencyKey('outer-key')
            ->post(function () use ($body): array {
                $this->integration->at('/api/inner')->get(fn (): array => ['ok' => true]);

                return ['body' => $body];
            });

        $this->assertSame(json_encode(['body' => $body]), $this->rowsFor('/api/outer')[0]->response_data);
    }

    public function test_a_retry_of_the_outer_request_still_gets_its_context(): void
    {
        /** @var list<?string> $observedKeys */
        $observedKeys = [];

        $this->integration->at('/api/outer')
            ->withAttempts(2)
            ->withIdempotencyKey('outer-key')
            ->post(function (RequestContext $ctx) use (&$observedKeys): array {
                $observedKeys[] = $ctx->idempotencyKey;
                $this->integration->at('/api/inner')->get(fn (): array => ['ok' => true]);

                if (count($observedKeys) === 1) {
                    throw new RetryableException('boom', retryAfterSeconds: 0);
                }

                return ['ok' => true];
            });

        $this->assertSame(['outer-key', 'outer-key'], $observedKeys);

        $outer = $this->rowsFor('/api/outer');
        $this->assertCount(2, $outer);
        $this->assertSame(['outer-key', 'outer-key'], [$outer[0]->idempotency_key, $outer[1]->idempotency_key]);
        $this->assertSame([null, $outer[0]->id], [$outer[0]->retry_of, $outer[1]->retry_of]);
    }

    public function test_the_rate_limit_that_the_outer_request_reports_is_applied(): void
    {
        config(['integrations.rate_limiting.max_wait_seconds' => 0]);

        $this->integration->at('/api/outer')->post(function (RequestContext $ctx): array {
            $this->integration->at('/api/inner')->get(fn (): array => ['ok' => true]);
            $ctx->reportResponseMetadata(retryAfterSeconds: 30);

            return ['ok' => true];
        });

        $this->expectException(RateLimitExceededException::class);

        $this->integration->at('/api/next')->post(fn (): array => ['ok' => true]);
    }

    public function test_a_request_made_by_a_failure_listener_does_not_become_the_original_of_the_retry(): void
    {
        Event::listen(function (RequestFailed $event): void {
            if ($event->request->endpoint === '/api/outer') {
                $event->integration->at('/api/alert')->post(fn (): array => ['ok' => true]);
            }
        });

        $attempt = 0;

        $this->integration->at('/api/outer')
            ->withAttempts(2)
            ->post(function () use (&$attempt): array {
                $attempt++;

                if ($attempt === 1) {
                    throw new RetryableException('boom', retryAfterSeconds: 0);
                }

                return ['ok' => true];
            });

        $outer = $this->rowsFor('/api/outer');
        $this->assertCount(2, $outer);
        $this->assertCount(1, $this->rowsFor('/api/alert'));
        $this->assertSame($outer[0]->id, $outer[1]->retry_of);
    }

    /**
     * @return list<IntegrationRequest>
     */
    private function rowsFor(string $endpoint): array
    {
        return array_values(IntegrationRequest::query()->where('endpoint', $endpoint)->orderBy('id')->get()->all());
    }
}
