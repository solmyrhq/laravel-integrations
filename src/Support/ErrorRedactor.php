<?php

declare(strict_types=1);

namespace Integrations\Support;

use Integrations\Contracts\RedactsRequestData;
use Integrations\Models\Integration;
use Throwable;

/**
 * Removes the known secrets in URLs from the message of an exception before it
 * is stored, logged or printed.
 */
final class ErrorRedactor
{
    public static function redact(string $message, ?Integration $integration): string
    {
        return Redactor::redactUrls($message, self::sensitiveRequestFields($integration));
    }

    /**
     * @return list<string>
     */
    private static function sensitiveRequestFields(?Integration $integration): array
    {
        try {
            $provider = $integration?->provider();

            if ($provider instanceof RedactsRequestData) {
                return $provider->sensitiveRequestFields();
            }
        } catch (Throwable) {
            // An unregistered provider must not hide the failure that is being
            // recorded.
        }

        return [];
    }
}
