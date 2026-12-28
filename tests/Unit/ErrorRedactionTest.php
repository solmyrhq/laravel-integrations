<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Integrations\IntegrationManager;
use Integrations\Jobs\ProcessSyncItem;
use Integrations\Jobs\ProcessWebhook;
use Integrations\Jobs\SyncIntegration;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationLog;
use Integrations\Models\IntegrationRequest;
use Integrations\Models\IntegrationSyncItem;
use Integrations\Models\IntegrationWebhook;
use Integrations\Support\Redactor;
use Integrations\Tests\Fixtures\FailingProvider;
use Integrations\Tests\Fixtures\TestSyncItemEvent;
use Integrations\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class ErrorRedactionTest extends TestCase
{
    private const MESSAGE = 'cURL error 7: no route (see https://curl.se/errors.html) for https://alice:alice-secret@api.example.com/login?user=alice&password=alice-secret after 3 tries';

    private const REDACTED = 'cURL error 7: no route (see https://curl.se/errors.html) for https://[REDACTED]@api.example.com/login?user=alice&password=[REDACTED] after 3 tries';

    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        $provider = new FailingProvider;
        $provider->message = self::MESSAGE;
        app()->instance(FailingProvider::class, $provider);
        app(IntegrationManager::class)->register('failing', FailingProvider::class);

        $this->integration = Integration::create(['provider' => 'failing', 'name' => 'Failing'])->refresh();
    }

    #[DataProvider('texts')]
    public function test_the_secrets_of_every_url_in_a_text_are_redacted(string $text, string $expected): void
    {
        $this->assertSame($expected, Redactor::redactUrls($text, ['password', 'users.*.pin', 'card']));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a text without a URL' => ['password=1 is not a URL, a@b.example is not either', 'password=1 is not a URL, a@b.example is not either'];
        yield 'a URL without a secret' => ['GET https://api.example.com:8080/a@b?q=password&email=a@b.example#x', 'GET https://api.example.com:8080/a@b?q=password&email=a@b.example#x'];
        yield 'an IPv6 host' => ['http://[::1]:80/a@b', 'http://[::1]:80/a@b'];
        yield 'several URLs' => ['https://a.example/?password=x and https://b.example/?password=y', 'https://a.example/?password=[REDACTED] and https://b.example/?password=[REDACTED]'];
        yield 'a masked password' => ['for http://alice:***@api.example.com/', 'for http://[REDACTED]@api.example.com/'];
        yield 'a key as the username' => ['for http://alice-key@api.example.com/', 'for http://[REDACTED]@api.example.com/'];
        yield 'a password that breaks the URL' => ['Unable to parse URI: http://alice:se/cr#et@api.example.com/x', 'Unable to parse URI: http://[REDACTED]@api.example.com/x'];
        yield 'backticks' => ['`GET https://api.example.com/?password=x` resulted in a `500`', '`GET https://api.example.com/?password=[REDACTED]` resulted in a `500`'];
        yield 'an encoded name' => ['https://api.example.com/?pass%77ord=x&a=b', 'https://api.example.com/?pass%77ord=[REDACTED]&a=b'];
        yield 'nested names' => ['https://api.example.com/?users[0][pin]=1&users[0][name]=a&card%5Bcvc%5D=2', 'https://api.example.com/?users[0][pin]=[REDACTED]&users[0][name]=a&card%5Bcvc%5D=[REDACTED]'];
        yield 'a URL without a host' => ['no route for /login?a=b&password=x', 'no route for /login?a=b&password=[REDACTED]'];
        yield 'HTML' => ['<a href="https://api.example.com/?a=b&amp;password=x">retry</a>', '<a href="https://api.example.com/?a=b&amp;password=[REDACTED]">retry</a>'];
        yield 'escaped slashes' => ['{"url":"https:\/\/alice:x@api.example.com\/a?b=c"}', '{"url":"https:\/\/[REDACTED]@api.example.com\/a?b=c"}'];
        yield 'an argument in a trace' => ["get('https://alice:a...', Array)", "get('https://...', Array)"];
    }

    public function test_a_text_that_cannot_be_searched_is_withheld(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '1');
        ini_set('pcre.jit', '0');

        try {
            $this->assertSame('[REDACTED]', Redactor::redactUrls(self::MESSAGE, ['password']));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    public function test_a_failed_request_is_stored_without_the_secrets_and_thrown_unchanged(): void
    {
        $original = new ConnectionException(self::MESSAGE);
        $caught = null;

        try {
            $this->integration->at('/login')->withAttempts(1)->get(fn () => throw $original);
        } catch (ConnectionException $e) {
            $caught = $e;
        }

        $this->assertSame($original, $caught);
        $this->assertSame(self::MESSAGE, $caught->getMessage());
        $this->assertSame(self::REDACTED, IntegrationRequest::query()->firstOrFail()->error['message'] ?? null);

        $summary = $this->integration->failureSummary(now()->subHour());
        $this->assertSame(self::REDACTED, $summary->lastErrorMessage);
        $this->assertSame([self::REDACTED], array_map(static fn ($error): string => $error->message, $summary->topErrors));
    }

    #[DataProvider('traceArgumentLengths')]
    public function test_the_stored_trace_does_not_hold_the_secrets_of_a_url(string $length): void
    {
        $ignore = ini_set('zend.exception_ignore_args', '0');
        $previousLength = ini_set('zend.exception_string_param_max_len', $length);

        try {
            $this->integration->at('/login')->withAttempts(1)->get(
                fn () => self::fetch('https://alice-secret@api.example.com/login?password=alice-secret'),
            );
            $this->fail('Expected the connection to fail.');
        } catch (ConnectionException) {
            // expected
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignore);
            ini_set('zend.exception_string_param_max_len', (string) $previousLength);
        }

        $trace = IntegrationRequest::query()->firstOrFail()->error['trace'] ?? null;

        $this->assertIsString($trace);
        $this->assertStringContainsString("fetch('https://", $trace);
        $this->assertStringNotContainsString('alice-s', $trace);
    }

    private static function fetch(string $url): never
    {
        throw new ConnectionException('down');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function traceArgumentLengths(): iterable
    {
        yield 'the default length' => ['15'];
        yield 'whole arguments' => ['1000'];
    }

    public function test_an_operation_is_logged_without_the_secrets(): void
    {
        $log = $this->integration->logOperation('import', 'inbound', 'failed', error: self::MESSAGE);

        $this->assertSame(self::REDACTED, $log->refresh()->error);
    }

    public function test_an_operation_of_an_unknown_provider_is_still_logged(): void
    {
        $integration = Integration::create(['provider' => 'gone', 'name' => 'Gone'])->refresh();

        $log = $integration->logOperation('import', 'inbound', 'failed', error: 'for https://alice:alice-secret@api.example.com');

        $this->assertSame('for https://[REDACTED]@api.example.com', $log->error);
        $this->assertNull($integration->logOperation('import', 'inbound', 'success')->error);
    }

    public function test_a_failed_webhook_is_stored_and_logged_without_the_secrets(): void
    {
        $logged = $this->recordLoggedMessages();
        $webhook = $this->webhook();
        $caught = null;

        try {
            (new ProcessWebhook($webhook->id))->handle();
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame(self::MESSAGE, $caught?->getMessage());
        $this->assertSame(self::REDACTED, $webhook->refresh()->error);
        $this->assertSame(self::REDACTED, IntegrationLog::query()->firstOrFail()->error);
        $this->assertSame(["Webhook processing failed for 'Failing': ".self::REDACTED], $logged->getArrayCopy());
    }

    public function test_a_failed_sync_is_logged_without_the_secrets(): void
    {
        $logged = $this->recordLoggedMessages();
        $caught = null;

        try {
            (new SyncIntegration($this->integration->id))->handle();
        } catch (RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame(self::MESSAGE, $caught?->getMessage());
        $this->assertSame(["Integration sync failed for 'Failing': ".self::REDACTED], $logged->getArrayCopy());
    }

    public function test_a_failed_sync_item_is_stored_without_the_secrets(): void
    {
        $log = $this->integration->logOperation('sync', 'inbound', 'processing');
        $item = IntegrationSyncItem::query()->create([
            'integration_id' => $this->integration->id,
            'sync_log_id' => $log->id,
            'event_class' => TestSyncItemEvent::class,
            'external_id' => 'item-1',
            'checkpoint_value' => '1',
            'status' => IntegrationSyncItem::STATUS_PROCESSING,
            'attempts' => 1,
        ]);

        (new ProcessSyncItem($item->id, new TestSyncItemEvent($this->integration, 'item-1'), $log->id))
            ->failed(new RuntimeException(self::MESSAGE.str_repeat('.', 2000)));

        $this->assertStringStartsWith(self::REDACTED, (string) $item->refresh()->error);
    }

    public function test_the_commands_print_errors_without_the_secrets(): void
    {
        $webhook = $this->webhook();

        $this->artisan('integrations:test')->expectsOutputToContain(self::REDACTED)->assertFailed();
        $this->artisan('integrations:health')->expectsOutputToContain('for https://[REDACTED]');
        $this->artisan('integrations:install', ['provider' => 'failing', '--name' => 'Second', '--credential' => ['api_key=key'], '--force' => true])
            ->expectsOutputToContain('Health check threw an exception: '.self::REDACTED);
        $this->artisan('integrations:replay-webhook', ['webhookId' => (string) $webhook->id])
            ->expectsOutputToContain('Replay failed: '.self::REDACTED)
            ->assertFailed();

        $this->assertSame([self::REDACTED], IntegrationLog::query()->pluck('error')->all());
    }

    private function webhook(): IntegrationWebhook
    {
        return IntegrationWebhook::query()->create([
            'integration_id' => $this->integration->id,
            'delivery_id' => 'delivery-1',
            'method' => 'POST',
            'payload' => '{}',
            'headers' => [],
            'status' => 'pending',
        ])->refresh();
    }

    /**
     * @return \ArrayObject<int, string>
     */
    private function recordLoggedMessages(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $messages */
        $messages = new \ArrayObject;

        Event::listen(function (MessageLogged $event) use ($messages): void {
            $messages->append($event->message);
        });

        return $messages;
    }
}
