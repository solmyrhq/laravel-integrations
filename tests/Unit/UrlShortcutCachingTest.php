<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\Models\IntegrationRequest;
use Integrations\RequestCache;
use Integrations\Testing\IntegrationRequestFake;
use Integrations\Tests\Fixtures\RedactingProvider;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class UrlShortcutCachingTest extends TestCase
{
    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
        $this->integration = Integration::create(['provider' => 'test', 'name' => 'Test'])->refresh();

        Http::fake(fn (Request $request) => Http::response(['url' => $request->url()]));
    }

    #[DataProvider('pairsOfUrls')]
    public function test_different_urls_do_not_share_a_cached_response(string $first, string $second): void
    {
        $this->assertSame(['url' => $first], $this->integration->at('/tickets')->withCache(60)->get($first));
        $this->assertSame(['url' => $second], $this->integration->at('/tickets')->withCache(60)->get($second));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pairsOfUrls(): iterable
    {
        yield 'different queries' => ['https://api.example.com/tickets?page=2', 'https://api.example.com/tickets?page=3'];
        yield 'different paths' => ['https://api.example.com/tickets/1', 'https://api.example.com/tickets/2'];
        yield 'different hosts' => ['https://eu.example.com/tickets', 'https://us.example.com/tickets'];
    }

    public function test_the_same_url_is_served_from_the_cache_and_counted(): void
    {
        $url = 'https://api.example.com/tickets?page=2';

        $this->integration->at('/tickets')->withCache(60)->get($url);
        $cached = $this->integration->at('/tickets')->withCache(60)->get($url);

        $this->assertSame(['url' => $url], $cached);
        Http::assertSentCount(1);
        $this->assertSame([1], IntegrationRequest::query()->pluck('cache_hits')->all());
    }

    public function test_the_same_url_with_different_request_data_does_not_share_a_cached_response(): void
    {
        $url = 'https://api.example.com/search';

        $this->integration->at('/search')->withCache(60)->withData(['q' => 'a'])->post($url);
        $this->integration->at('/search')->withCache(60)->withData(['q' => 'b'])->post($url);
        $this->integration->at('/search')->withCache(60)->withData('')->post($url);
        $this->integration->at('/search')->withCache(60)->post($url);

        Http::assertSentCount(4);
    }

    public function test_the_stale_fallback_returns_the_response_to_the_same_url(): void
    {
        $this->integration->at('/tickets')->withCache(now()->subSecond())->get('https://api.example.com/tickets?page=2');
        $this->integration->at('/tickets')->withCache(now()->subSecond())->get('https://api.example.com/tickets?page=3');

        Http::swap(new Factory);
        Http::fake(['*' => Http::response('down', 400)]);

        foreach ([1, 3] as $attempts) {
            $stale = $this->integration->at('/tickets')
                ->withAttempts($attempts)
                ->withCache(60, serveStale: true)
                ->get('https://api.example.com/tickets?page=2');

            $this->assertSame(['url' => 'https://api.example.com/tickets?page=2'], $stale);
        }

        $this->assertSame([2, 0], IntegrationRequest::query()->where('response_success', true)->orderBy('id')->pluck('stale_hits')->all());
    }

    public function test_a_closure_is_not_served_the_response_to_a_url(): void
    {
        $this->integration->at('/tickets')->withCache(60)->get('https://api.example.com/tickets?page=2');

        $result = $this->integration->at('/tickets')->withCache(60)->get(fn (): array => ['from' => 'closure']);

        $this->assertSame(['from' => 'closure'], $result);
    }

    public function test_a_closure_keeps_the_entries_that_an_earlier_release_cached(): void
    {
        foreach ([null, '{"q":"a"}'] as $requestData) {
            $hash = null;

            if ($requestData !== null) {
                $hash = hash('xxh128', 'v2:'.$requestData);
            }

            $this->integration->requests()->create([
                'endpoint' => '/tickets',
                'method' => 'GET',
                'request_data' => $requestData,
                'request_data_hash' => $hash,
                'response_data' => json_encode(['cached for' => $requestData]),
                'response_success' => true,
                'expires_at' => now()->addHour(),
            ]);

            $result = $this->integration->request(
                endpoint: '/tickets',
                method: 'GET',
                callback: fn (): array => ['from' => 'closure'],
                requestData: $requestData,
                cacheFor: now()->addHour(),
            );

            $this->assertSame(['cached for' => $requestData], $result);
        }
    }

    public function test_a_request_that_is_not_cached_stores_nothing_derived_from_its_url(): void
    {
        $this->integration->at('/tickets')->get('https://api.example.com/tickets?token=abc');
        $this->integration->at('/tickets')->withData(['q' => 'a'])->post('https://api.example.com/tickets?token=abc');

        $this->assertSame(
            [null, RequestCache::requestDataHash('{"q":"a"}')],
            IntegrationRequest::query()->orderBy('id')->pluck('request_data_hash')->all(),
        );
    }

    public function test_the_stored_hash_of_a_url_cannot_be_reproduced_without_the_app_key(): void
    {
        $url = 'https://api.example.com/tickets?token=abc';

        $this->integration->at('/tickets')->withCache(60)->get($url);
        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $this->integration->at('/tickets')->withCache(60)->get($url);

        $hashes = IntegrationRequest::query()->pluck('request_data_hash')->all();

        $this->assertCount(2, array_unique($hashes));
        $this->assertSame([32, 32], array_map(static fn (mixed $hash): int => strlen((string) $hash), $hashes));
    }

    public function test_a_url_is_not_cached_without_an_app_key(): void
    {
        config(['app.key' => null]);

        $this->integration->at('/tickets')->withCache(60)->get('https://api.example.com/tickets');
        $this->integration->at('/tickets')->withCache(60)->get('https://api.example.com/tickets');

        Http::assertSentCount(2);
        $this->assertSame([null, null], IntegrationRequest::query()->pluck('request_data_hash')->all());
    }

    #[DataProvider('urlsWithASecret')]
    public function test_a_url_with_a_known_secret_is_never_cached(string $url): void
    {
        Log::spy();
        $integration = $this->redactingIntegration();

        $integration->at('/login')->withCache(60, serveStale: true)->get($url);
        $integration->at('/login')->withCache(60, serveStale: true)->get($url);

        Http::assertSentCount(2);
        $this->assertSame(
            [[null, null, null], [null, null, null]],
            $integration->requests()->get()
                ->map(fn (IntegrationRequest $row): array => [$row->request_data, $row->request_data_hash, $row->expires_at])
                ->all(),
        );
        Log::shouldNotHaveReceived('warning');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function urlsWithASecret(): iterable
    {
        yield 'a sensitive parameter' => ['https://api.example.com/login?user=alice&password=alice-secret'];
        yield 'an encoded sensitive parameter' => ['https://api.example.com/login?pass%77ord=alice-secret'];
        yield 'a parameter inside a sensitive one' => ['https://api.example.com/login?password[current]=alice-secret'];
        yield 'a nested sensitive parameter' => ['https://api.example.com/login?users[0][pin]=1234'];
        yield 'a username and a password' => ['https://alice:alice-secret@api.example.com/login'];
        yield 'a key in place of the username' => ['https://alice-secret@api.example.com/login'];
    }

    public function test_a_url_without_a_known_secret_is_cached_for_a_provider_that_redacts(): void
    {
        $integration = $this->redactingIntegration();
        $url = 'https://api.example.com/users?user=alice&users[0][name]=alice&q=password#password=1';

        $integration->at('/users')->withCache(60)->get($url);
        $integration->at('/users')->withCache(60)->get($url);

        Http::assertSentCount(1);
    }

    public function test_the_fake_records_a_url_request_by_its_endpoint(): void
    {
        IntegrationRequestFake::activate(['/tickets' => ['faked' => true]]);

        $result = $this->integration->at('/tickets')->withCache(60)->withData(['q' => 'a'])->get('https://api.example.com/tickets');

        $this->assertSame(['faked' => true], $result);
        IntegrationRequestFake::assertRequestedWith('/tickets', fn (?string $data): bool => $data === '{"q":"a"}', method: 'GET');
        Http::assertNothingSent();
    }

    private function redactingIntegration(): Integration
    {
        app()->bind(RedactingProvider::class, fn (): RedactingProvider => new class extends RedactingProvider
        {
            public function sensitiveRequestFields(): array
            {
                return ['password', 'users.*.pin'];
            }
        });
        app(IntegrationManager::class)->register('redacting', RedactingProvider::class);

        return Integration::create(['provider' => 'redacting', 'name' => 'Redacting'])->refresh();
    }
}
