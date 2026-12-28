<?php

declare(strict_types=1);

namespace Integrations\Support;

use Safe\Exceptions\PcreException;
use Safe\Exceptions\UrlException;
use SensitiveParameter;

use function Safe\json_decode;
use function Safe\parse_url;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;

class Redactor
{
    /** A URL argument that PHP shortened in a trace, such as `'https://alice:s...'`. */
    private const CUT_OFF_AUTHORITY = '~(:\\\\?/\\\\?/)[^\s"<>`/?#\\\\@]*\.\.\.(?=\')~';

    /**
     * The second alternative matches a username or password that holds a raw `/`,
     * `?` or `#`, if the text before that character is not a valid host.
     */
    private const USER_INFO = '~(:\\\\?/\\\\?/)(?:'
        .'[^\s"<>`/?#\\\\]*@'
        .'|(?!(?:\[[^\]\s]*\]|[^\s"<>`/?#\\\\:]*)(?::\d*)?(?:[\s"<>`/?#\\\\]|$))[^\s"<>`]*@'
        .')~';

    private const QUERY_PARAMETER = '~(?<=[?&]|&amp;)(?!amp;)[^=&\s"<>`#]+=[^&\s"<>`#]*~';

    /**
     * Redact sensitive fields from a JSON string using dot-notation paths. A
     * `*` segment matches every key at its level. If the JSON contains none of
     * the paths, the input string is returned unchanged.
     *
     * @param  list<string>  $paths
     */
    public static function redact(string $json, array $paths): string
    {
        if ($paths === []) {
            return $json;
        }

        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $json;
        }

        if (! is_array($data)) {
            return $json;
        }

        $redacted = false;

        foreach ($paths as $path) {
            [$data, $matched] = self::redactPath($data, explode('.', $path));
            $redacted = $redacted || $matched;
        }

        if (! $redacted) {
            return $json;
        }

        return JsonBody::encode($data);
    }

    /**
     * Whether a URL holds a secret that can be recognised: a username, a
     * password, or a query parameter whose path is in `$paths`. The path of the
     * parameter `card[number]` is `card.number`.
     *
     * @param  list<string>  $paths
     */
    public static function urlHoldsSecret(#[SensitiveParameter] string $url, array $paths): bool
    {
        try {
            $parts = parse_url($url);
        } catch (UrlException) {
            return true;
        }

        if (array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            return true;
        }

        foreach (explode('&', $parts['query'] ?? '') as $parameter) {
            if (self::parameterIsSensitive(explode('=', $parameter, 2)[0], $paths)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redact the secrets that `urlHoldsSecret()` checks for in every URL of a
     * text. If the text can't be searched, all of it is replaced with
     * `[REDACTED]`.
     *
     * @param  list<string>  $paths
     */
    public static function redactUrls(#[SensitiveParameter] string $text, array $paths): string
    {
        try {
            $text = preg_replace(self::CUT_OFF_AUTHORITY, '$1...', $text);
            $text = preg_replace(self::USER_INFO, '$1[REDACTED]@', $text);

            return preg_replace_callback(
                self::QUERY_PARAMETER,
                static function (array $match) use ($paths): string {
                    $parameter = $match[0] ?? null;

                    if (! is_string($parameter)) {
                        return '[REDACTED]';
                    }

                    $name = explode('=', $parameter, 2)[0];

                    if (! self::parameterIsSensitive($name, $paths)) {
                        return $parameter;
                    }

                    return "{$name}=[REDACTED]";
                },
                $text,
            );
        } catch (PcreException) {
            return '[REDACTED]';
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private static function parameterIsSensitive(string $encodedName, array $paths): bool
    {
        $segments = explode('.', str_replace(['][', '[', ']'], ['.', '.', ''], urldecode($encodedName)));

        foreach ($paths as $path) {
            if (self::pathCovers(explode('.', $path), $segments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $path
     * @param  list<string>  $segments
     */
    private static function pathCovers(array $path, array $segments): bool
    {
        foreach ($path as $index => $expected) {
            $segment = $segments[$index] ?? null;

            if ($segment === null || ($expected !== '*' && $expected !== $segment)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>  $segments
     * @return array{array<array-key, mixed>, bool}
     */
    private static function redactPath(array $data, array $segments): array
    {
        $segment = array_shift($segments);
        if ($segment === null) {
            return [$data, false];
        }

        $redacted = false;
        $keys = [$segment];

        if ($segment === '*') {
            $keys = array_keys($data);
        }

        foreach ($keys as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            if ($segments === []) {
                $data[$key] = '[REDACTED]';
                $redacted = true;
            } elseif (is_array($data[$key])) {
                [$data[$key], $matched] = self::redactPath($data[$key], $segments);
                $redacted = $redacted || $matched;
            }
        }

        return [$data, $redacted];
    }
}
