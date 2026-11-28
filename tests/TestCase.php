<?php

declare(strict_types=1);

namespace Integrations\Tests;

use Integrations\Testing\IntegrationTestCase;

abstract class TestCase extends IntegrationTestCase
{
    protected function inputVarsLimit(): int
    {
        $limit = ini_get('max_input_vars');
        $this->assertIsNumeric($limit);

        return (int) $limit;
    }

    protected function encodedFields(int $count): string
    {
        return implode('&', array_map(static fn (int $i): string => "f{$i}=v", range(1, $count)));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function withDisplayErrorsOff(callable $callback): mixed
    {
        $displayErrors = ini_set('display_errors', '0');

        try {
            return $callback();
        } finally {
            ini_set('display_errors', (string) $displayErrors);
        }
    }

    protected function nestedTooDeep(): string
    {
        $nestingLimit = ini_get('max_input_nesting_level');
        $this->assertIsNumeric($nestingLimit);

        return 'deep'.str_repeat('[x]', (int) $nestingLimit + 1).'=1';
    }
}
