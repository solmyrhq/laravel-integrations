<?php

declare(strict_types=1);

namespace Integrations\Tests\Fixtures;

use Integrations\Exceptions\RetryableException;
use Spatie\LaravelData\Data;

class UnhydratableResponse extends Data
{
    public static function from(mixed ...$payloads): static
    {
        throw new RetryableException('a lookup made while hydrating failed', retryAfterSeconds: 0);
    }
}
