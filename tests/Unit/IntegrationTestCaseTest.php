<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Validation\ValidationException;
use Integrations\Tests\Fixtures\PlainProvider;
use Integrations\Tests\Fixtures\TestDataResponse;
use Integrations\Tests\TestCase;

class IntegrationTestCaseTest extends TestCase
{
    public function test_data_from_validates_outside_requests(): void
    {
        $this->expectException(ValidationException::class);

        TestDataResponse::from(['data' => '']);
    }

    public function test_create_integration_stores_the_given_credentials_and_metadata(): void
    {
        $integration = $this->createIntegration('plain', PlainProvider::class, ['api_key' => 'k'], ['region' => 'eu']);

        $this->assertSame(['api_key' => 'k'], $integration->credentials);
        $this->assertSame(['region' => 'eu'], $integration->metadata);
    }

    public function test_create_integration_stores_null_for_empty_credentials_and_metadata(): void
    {
        $integration = $this->createIntegration('plain', PlainProvider::class);

        $this->assertNull($integration->getRawOriginal('credentials'));
        $this->assertNull($integration->getRawOriginal('metadata'));
    }
}
