<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Integrations\IntegrationManager;
use Integrations\Models\Integration;
use Integrations\PendingRequest;
use Integrations\Testing\IntegrationRequestFake;
use Integrations\Tests\Fixtures\TestOkResponse;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;
use Integrations\TypedPendingRequest;
use InvalidArgumentException;
use Spatie\LaravelData\Data;
use stdClass;

class PendingRequestTest extends TestCase
{
    private Integration $integration;

    protected function setUp(): void
    {
        parent::setUp();

        app(IntegrationManager::class)->register('test', TestProvider::class);
        $this->integration = Integration::create(['provider' => 'test', 'name' => 'Test']);
        $this->integration->refresh();
    }

    public function test_at_returns_untyped_pending_request(): void
    {
        $pending = $this->integration->at('/api/test');
        $this->assertInstanceOf(PendingRequest::class, $pending);
    }

    public function test_as_returns_typed_pending_request(): void
    {
        $typed = $this->integration->at('/api/test')->as(TestOkResponse::class);
        $this->assertInstanceOf(TypedPendingRequest::class, $typed);
    }

    public function test_as_rejects_classes_that_do_not_extend_data(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(Data::class);

        $this->integration->at('/api/test')->as(stdClass::class); // @phpstan-ignore-line argument.type
    }

    public function test_fluent_get_with_callback(): void
    {
        IntegrationRequestFake::activate(['/api/tickets' => ['ok' => true]]);

        $result = $this->integration->at('/api/tickets')->as(TestOkResponse::class)
            ->get(fn () => ['ok' => true]);

        $this->assertInstanceOf(TestOkResponse::class, $result);
        $this->assertTrue($result->ok);
        IntegrationRequestFake::assertRequested('/api/tickets');
    }

    public function test_fluent_post_with_callback(): void
    {
        IntegrationRequestFake::activate(['/api/tickets' => ['ok' => true]]);

        $result = $this->integration->at('/api/tickets')->as(TestOkResponse::class)
            ->withData(['title' => 'Test'])
            ->post(fn () => ['ok' => true]);

        $this->assertInstanceOf(TestOkResponse::class, $result);
        $this->assertTrue($result->ok);
        IntegrationRequestFake::assertRequested('/api/tickets');
    }

    public function test_with_retries(): void
    {
        IntegrationRequestFake::activate(['/api/test' => ['ok' => true]]);

        $this->integration->at('/api/test')->as(TestOkResponse::class)
            ->withAttempts(3)
            ->get(fn () => ['ok' => true]);

        IntegrationRequestFake::assertRequested('/api/test');
    }

    public function test_with_data_as_array(): void
    {
        IntegrationRequestFake::activate(['/api/search' => ['ok' => true]]);

        $this->integration->at('/api/search')->as(TestOkResponse::class)
            ->withData(['q' => 'test'])
            ->get(fn () => ['ok' => true]);

        IntegrationRequestFake::assertRequestedWith('/api/search', function (?string $data): bool {
            $decoded = json_decode($data ?? '', true);

            return is_array($decoded) && ($decoded['q'] ?? null) === 'test';
        });
    }

    public function test_a_url_is_fetched_with_the_request_data_as_its_query(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        $result = $this->integration->at('/tickets')->withData(['q' => 'test'])->get('https://api.example.com/tickets');

        $this->assertSame(['ok' => true], $result);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.example.com/tickets?q=test');
    }

    public function test_a_url_is_fetched_without_a_query_when_the_request_data_is_not_an_array(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->integration->at('/tickets')->get('https://api.example.com/tickets');
        $this->integration->at('/tickets')->withData('raw')->get('https://api.example.com/tickets');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.example.com/tickets');
        Http::assertNotSent(fn (Request $request): bool => $request->url() !== 'https://api.example.com/tickets');
    }

    public function test_a_url_keeps_its_own_query_when_the_request_data_gives_no_parameters(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->integration->at('/tickets')->get('https://api.example.com/tickets?page=2');
        $this->integration->at('/tickets')->withData('raw')->get('https://api.example.com/tickets?page=2');
        $this->integration->at('/tickets')->withData([])->get('https://api.example.com/tickets?page=2');

        $this->assertSame(array_fill(0, 3, 'https://api.example.com/tickets?page=2'), $this->sentUrls());
    }

    public function test_array_request_data_replaces_the_query_of_the_url_as_in_laravels_client(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);

        $this->integration->at('/tickets')->withData(['q' => 'test'])->get('https://api.example.com/tickets?page=2');
        Http::get('https://api.example.com/tickets?page=2', ['q' => 'test']);

        $this->assertSame(array_fill(0, 2, 'https://api.example.com/tickets?q=test'), $this->sentUrls());
    }

    public function test_a_request_records_the_model_it_relates_to(): void
    {
        $this->integration->at('/api/test')->relatedTo($this->integration)->get(fn (): array => ['ok' => true]);
        $this->integration->at('/api/other')->get(fn (): array => ['ok' => true]);

        $this->assertDatabaseHas('integration_requests', [
            'endpoint' => '/api/test',
            'related_type' => Integration::class,
            'related_id' => (string) $this->integration->id,
        ]);
        $this->assertDatabaseHas('integration_requests', ['endpoint' => '/api/other', 'related_type' => null, 'related_id' => null]);
    }

    public function test_method_chaining_returns_self(): void
    {
        $pending = $this->integration->at('/api/test')->as(TestOkResponse::class);

        $this->assertSame($pending, $pending->withAttempts(2));
        $this->assertSame($pending, $pending->withData('data'));
        $this->assertSame($pending, $pending->withCache(60));
    }

    /**
     * @return list<string>
     */
    private function sentUrls(): array
    {
        $urls = [];

        foreach (Http::recorded() as [$request]) {
            $urls[] = $request->url();
        }

        return $urls;
    }
}
