<?php

declare(strict_types=1);

namespace Integrations\Support;

final class InputLimitDetector
{
    private bool $fits = true;

    private mixed $previousHandler = null;

    private function __construct() {}

    /**
     * @template T
     *
     * @param  callable(): T  $parse
     *
     * @param-immediately-invoked-callable $parse
     *
     * @return array{T, bool}
     */
    public static function parse(callable $parse): array
    {
        $detector = new self;
        $detector->previousHandler = set_error_handler($detector->handleError(...));

        try {
            $result = $parse();
        } finally {
            restore_error_handler();
        }

        return [$result, $detector->fits];
    }

    private function handleError(int $level, string $message, string $file = '', int $line = 0): bool
    {
        if ($level === E_WARNING && str_contains($message, 'Input variable')) {
            $this->fits = false;

            return true;
        }

        return is_callable($this->previousHandler) && ($this->previousHandler)($level, $message, $file, $line) !== false;
    }
}
