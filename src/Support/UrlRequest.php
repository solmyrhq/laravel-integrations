<?php

declare(strict_types=1);

namespace Integrations\Support;

use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Integrations\RequestContext;
use ReflectionFunction;
use SensitiveParameter;

/**
 * The HTTP call behind the URL shortcut of `PendingRequest`. RequestExecutor
 * gets the URL from the callback with `urlOf()`, because a new parameter for it
 * would break every subclass that overrides the methods in between.
 */
final readonly class UrlRequest
{
    /**
     * @param  string|array<string, mixed>|null  $requestData
     */
    public function __construct(
        private string $method,
        #[SensitiveParameter]
        private string $url,
        private string|array|null $requestData,
    ) {}

    /**
     * The URL that the callback requests, or null if the callback is not the
     * `send()` of a UrlRequest.
     *
     * @param  (Closure(): mixed)|(Closure(RequestContext): mixed)  $callback
     */
    public static function urlOf(Closure $callback): ?string
    {
        $request = (new ReflectionFunction($callback))->getClosureThis();

        if (! $request instanceof self) {
            return null;
        }

        return $request->url;
    }

    /**
     * @throws RequestException
     */
    public function send(): Response
    {
        $response = match (true) {
            mb_strtoupper($this->method) === 'GET' => $this->sendGet(),
            is_array($this->requestData) => Http::send($this->method, $this->url, ['json' => $this->requestData]),
            is_string($this->requestData) => Http::send($this->method, $this->url, ['body' => $this->requestData]),
            default => Http::send($this->method, $this->url),
        };

        $response->throw();

        return $response;
    }

    private function sendGet(): Response
    {
        if (! is_array($this->requestData) || $this->requestData === []) {
            return Http::get($this->url);
        }

        return Http::get($this->url, $this->requestData);
    }
}
