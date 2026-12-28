<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use ArrayObject;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Support\IntegrationContext;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;
use Monolog\Handler\TestHandler;

class IntegrationContextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
    }

    protected function tearDown(): void
    {
        IntegrationContext::clear();
        Log::flushSharedContext();

        parent::tearDown();
    }

    public function test_push_adds_context_to_log(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'My Test']);

        IntegrationContext::push($integration, 'sync');

        $context = Log::sharedContext();

        $this->assertSame($integration->id, $context['integration_id']);
        $this->assertSame('test', $context['integration_provider']);
        $this->assertSame('My Test', $context['integration_name']);
        $this->assertSame('sync', $context['integration_operation']);
    }

    public function test_push_without_operation(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        IntegrationContext::push($integration);

        $context = Log::sharedContext();

        $this->assertArrayHasKey('integration_id', $context);
        $this->assertArrayHasKey('integration_operation', $context);
        $this->assertNull($context['integration_operation']);
    }

    public function test_clear_removes_integration_context(): void
    {
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        IntegrationContext::push($integration, 'webhook');
        IntegrationContext::clear();

        $context = Log::sharedContext();

        $this->assertArrayNotHasKey('integration_id', $context);
        $this->assertArrayNotHasKey('integration_provider', $context);
        $this->assertArrayNotHasKey('integration_name', $context);
        $this->assertArrayNotHasKey('integration_operation', $context);
    }

    public function test_clear_preserves_non_integration_context(): void
    {
        Log::shareContext(['tenant_id' => 42]);

        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);
        IntegrationContext::push($integration, 'sync');
        IntegrationContext::clear();

        $context = Log::sharedContext();

        $this->assertSame(42, $context['tenant_id']);
        $this->assertArrayNotHasKey('integration_id', $context);
    }

    public function test_clear_removes_the_context_from_channels_that_are_in_use(): void
    {
        $this->useChannelsThatRecordInMemory();
        $logged = $this->recordLoggedContexts();
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        Log::info('resolves the default channel');
        Log::channel('other')->info('resolves the other channel');

        IntegrationContext::push($integration, 'sync');
        Log::info('inside');
        IntegrationContext::clear();

        Log::info('after');
        Log::channel('other')->info('after on the other channel');

        $this->assertSame($integration->id, $logged['inside']['integration_id'] ?? null);
        $this->assertSame([], $logged['after']);
        $this->assertSame([], $logged['after on the other channel']);
    }

    public function test_clear_keeps_the_context_that_belongs_to_a_channel(): void
    {
        $this->useChannelsThatRecordInMemory();
        $logged = $this->recordLoggedContexts();
        $integration = Integration::create(['provider' => 'test', 'name' => 'Test']);

        Log::withContext(['request_id' => 'req-1']);
        IntegrationContext::push($integration, 'webhook');
        IntegrationContext::clear();
        Log::info('after');

        $this->assertSame(['request_id' => 'req-1'], $logged['after']);
    }

    public function test_clear_restores_the_context_of_the_outer_scope(): void
    {
        $this->useChannelsThatRecordInMemory();
        $logged = $this->recordLoggedContexts();
        $outer = Integration::create(['provider' => 'test', 'name' => 'Outer']);
        $inner = Integration::create(['provider' => 'test', 'name' => 'Inner']);

        IntegrationContext::push($outer, 'sync');
        Log::info('outer');
        IntegrationContext::push($inner, 'webhook');
        Log::info('inner');
        IntegrationContext::clear();
        Log::info('outer again');
        Log::channel('other')->info('outer again on a new channel');
        IntegrationContext::clear();
        Log::info('after');

        $this->assertSame('Inner', $logged['inner']['integration_name'] ?? null);
        $this->assertSame('Outer', $logged['outer']['integration_name'] ?? null);
        $this->assertSame($logged['outer'], $logged['outer again']);
        $this->assertSame($logged['outer'], $logged['outer again on a new channel']);
        $this->assertSame([], $logged['after']);
    }

    public function test_a_clear_without_a_push_changes_nothing(): void
    {
        Log::shareContext(['tenant_id' => 42]);

        IntegrationContext::clear();

        $this->assertSame(['tenant_id' => 42], Log::sharedContext());
    }

    public function test_a_scope_that_an_earlier_job_left_open_does_not_come_back(): void
    {
        $this->useChannelsThatRecordInMemory();
        $logged = $this->recordLoggedContexts();
        $first = Integration::create(['provider' => 'test', 'name' => 'First']);
        $second = Integration::create(['provider' => 'test', 'name' => 'Second']);

        IntegrationContext::push($first, 'custom');
        IntegrationContext::push($first, 'nested');
        $this->resetLogContextLikeTheQueueWorker();

        IntegrationContext::push($second, 'sync');
        IntegrationContext::clear();
        Log::info('after the second job');
        IntegrationContext::clear();
        Log::info('after an extra clear');

        $this->assertSame([], $logged['after the second job']);
        $this->assertSame([], $logged['after an extra clear']);
    }

    public function test_a_queue_worker_logs_each_job_with_the_context_of_its_own_integration(): void
    {
        $this->useChannelsThatRecordInMemory();
        $logged = $this->recordLoggedContexts();
        config(['queue.default' => 'database']);

        foreach (['First', 'Second'] as $name) {
            $integration = Integration::create(['provider' => 'test', 'name' => $name]);
            dispatch(static function () use ($integration, $name): void {
                Log::info("{$name} before");
                IntegrationContext::push($integration, 'sync');
                Log::info("{$name} inside");
                IntegrationContext::clear();
                Log::info("{$name} after");
            });
        }

        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();

        foreach (['First', 'Second'] as $name) {
            $this->assertSame([], $logged["{$name} before"]);
            $this->assertSame($name, $logged["{$name} inside"]['integration_name'] ?? null);
            $this->assertSame([], $logged["{$name} after"]);
        }
    }

    private function useChannelsThatRecordInMemory(): void
    {
        config([
            'logging.default' => 'first',
            'logging.channels.first' => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'logging.channels.other' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ]);
    }

    /**
     * @return ArrayObject<string, array<array-key, mixed>> the context of each message
     */
    private function recordLoggedContexts(): ArrayObject
    {
        /** @var ArrayObject<string, array<array-key, mixed>> $logged */
        $logged = new ArrayObject;

        Event::listen(function (MessageLogged $event) use ($logged): void {
            $logged[$event->message] = $event->context;
        });

        return $logged;
    }

    /**
     * What QueueServiceProvider's $resetScope does to the log before each job.
     */
    private function resetLogContextLikeTheQueueWorker(): void
    {
        Log::flushSharedContext();
        Log::withoutContext();
    }
}
