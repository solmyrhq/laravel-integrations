<?php

declare(strict_types=1);

namespace Integrations\Support;

use Illuminate\Http\Client\RequestException as LaravelRequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

use function Safe\json_decode;

final class ResponseHelper
{
    /**
     * Extract the HTTP status code from an exception, if available.
     */
    public static function extractStatusCode(\Throwable $e): ?int
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof LaravelRequestException) {
                return $current->response->status();
            }

            if ($current instanceof HttpExceptionInterface) {
                return $current->getStatusCode();
            }

            $duckTyped = self::duckTypeStatusCode($current);
            if ($duckTyped !== null) {
                return $duckTyped;
            }
        }

        return null;
    }

    /**
     * Extract a best-effort HTTP status by duck typing the exception's
     * accessors, or return null.
     */
    private static function duckTypeStatusCode(\Throwable $e): ?int
    {
        $fromAccessor = self::statusFromAccessors($e);
        if ($fromAccessor !== null) {
            return $fromAccessor;
        }

        $response = self::responseFrom($e);
        if ($response !== null) {
            return $response->getStatusCode();
        }

        return self::httpRange($e->getCode());
    }

    /**
     * Return the exception's PSR-7 response, or null if it has none. Checking
     * for Guzzle's `RequestException` is not enough: in Guzzle 8, only its
     * `ResponseException` subclass has `getResponse()`.
     */
    public static function responseFrom(\Throwable $e): ?ResponseInterface
    {
        if ($e instanceof LaravelRequestException) {
            return $e->response->toPsrResponse();
        }

        $response = self::safeInvokeNoArg($e, 'getResponse');

        if (! $response instanceof ResponseInterface) {
            return null;
        }

        return $response;
    }

    /**
     * Try the common direct status accessors, in order of specificity, and
     * return the first that yields a value in the HTTP range.
     */
    private static function statusFromAccessors(\Throwable $e): ?int
    {
        $status = self::httpRange(self::safeInvokeNoArg($e, 'getStatusCode'));
        if ($status !== null) {
            return $status;
        }

        $status = self::httpRange(self::safeInvokeNoArg($e, 'getHttpStatus'));
        if ($status !== null) {
            return $status;
        }

        return self::httpRange(self::safeInvokeNoArg($e, 'getHttpStatusCode'));
    }

    /**
     * Invoke a no-argument accessor on an SDK exception, returning null if the
     * method isn't callable from here or throws. `method_exists()` also returns
     * true for a non-public method, and calling one would throw an Error that
     * propagates in place of the original exception.
     */
    private static function safeInvokeNoArg(\Throwable $e, string $method): mixed
    {
        $callable = [$e, $method];
        if (! is_callable($callable)) {
            return null;
        }

        try {
            return $callable();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Accept an HTTP status only if it's an int in the valid range, so a vendor
     * error code (or a 0) that happens to come back from an accessor is ignored.
     */
    private static function httpRange(mixed $value): ?int
    {
        if (is_int($value) && $value >= 100 && $value <= 599) {
            return $value;
        }

        return null;
    }

    /**
     * Normalize various response types into a consistent [statusCode, body, parsed] tuple.
     *
     * @return array{int|null, string|null, mixed}
     */
    public static function normalize(mixed $response): array
    {
        if ($response instanceof Response) {
            return [
                $response->status(),
                $response->body(),
                $response->json() ?? $response->body(),
            ];
        }

        if ($response instanceof ResponseInterface) {
            $body = (string) $response->getBody();

            try {
                $decoded = json_decode($body, true);
            } catch (JsonException) {
                $decoded = null;
            }

            return [
                $response->getStatusCode(),
                $body,
                $decoded ?? $body,
            ];
        }

        if ($response instanceof JsonResponse) {
            $content = $response->getContent();

            if ($content === false) {
                $content = null;
            }

            return [
                $response->getStatusCode(),
                $content,
                $response->getData(true),
            ];
        }

        if (is_array($response)) {
            return [
                null,
                JsonBody::encode($response),
                $response,
            ];
        }

        if (is_object($response)) {
            return self::normalizeObject($response);
        }

        if (is_string($response)) {
            return [null, $response, $response];
        }

        return [null, null, $response];
    }

    /**
     * `stdClass` trees (e.g. from `json_decode($body)` without `assoc=true`) are
     * converted to associative arrays so `Spatie\LaravelData\Data::from()` sees
     * the array shape its `Collection<int, T>` rules expect. Other typed objects
     * are passed through unchanged.
     *
     * @return array{null, string, mixed}
     */
    private static function normalizeObject(object $response): array
    {
        $encoded = JsonBody::encode($response);

        if (! $response instanceof \stdClass) {
            return [null, $encoded, $response];
        }

        if (JsonBody::isUnencodable($encoded)) {
            return [null, $encoded, self::stdClassToArray($response)];
        }

        return [null, $encoded, json_decode($encoded, true)];
    }

    /**
     * @param  \stdClass|array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function stdClassToArray(\stdClass|array $value): array
    {
        if ($value instanceof \stdClass) {
            return self::stdClassToArray(get_object_vars($value));
        }

        return array_map(static function (mixed $item): mixed {
            if ($item instanceof \stdClass || is_array($item)) {
                return self::stdClassToArray($item);
            }

            return $item;
        }, $value);
    }
}
