<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Support;

use Integrations\Console\Support\FieldIntrospector;
use Integrations\Tests\TestCase;
use Spatie\LaravelData\Data;

class FieldIntrospectorTest extends TestCase
{
    public function test_it_describes_the_type_and_default_of_each_constructor_parameter(): void
    {
        $data = new class(8080) extends Data
        {
            public function __construct(
                public int|string $port,
                public int $retries = 3,
                public ?string $region = null,
            ) {}
        };

        $this->assertSame([
            'port' => ['type' => 'string', 'nullable' => false, 'hasDefault' => false, 'default' => null, 'required' => true],
            'retries' => ['type' => 'int', 'nullable' => false, 'hasDefault' => true, 'default' => 3, 'required' => false],
            'region' => ['type' => 'string', 'nullable' => true, 'hasDefault' => true, 'default' => null, 'required' => false],
        ], FieldIntrospector::discover($data::class, []));
    }
}
