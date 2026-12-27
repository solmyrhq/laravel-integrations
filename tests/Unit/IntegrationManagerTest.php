<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Integrations\IntegrationManager;
use Integrations\Tests\Fixtures\PlainProvider;
use Integrations\Tests\Fixtures\TestProvider;
use Integrations\Tests\TestCase;
use InvalidArgumentException;

class IntegrationManagerTest extends TestCase
{
    public function test_register_and_resolve(): void
    {
        $manager = app(IntegrationManager::class);
        $manager->register('test', TestProvider::class);

        $provider = $manager->provider('test');

        $this->assertInstanceOf(TestProvider::class, $provider);
        $this->assertSame('Test Provider', $provider->name());
    }

    public function test_throws_on_unknown_provider(): void
    {
        $manager = app(IntegrationManager::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Integration provider 'unknown' is not registered.");

        $manager->provider('unknown');
    }

    public function test_has(): void
    {
        $manager = app(IntegrationManager::class);
        $manager->register('test', TestProvider::class);

        $this->assertTrue($manager->has('test'));
        $this->assertFalse($manager->has('nope'));
    }

    public function test_registered(): void
    {
        $manager = app(IntegrationManager::class);
        $manager->register('alpha', TestProvider::class);
        $manager->register('beta', TestProvider::class);

        $this->assertSame(['alpha', 'beta'], $manager->registered());
    }

    public function test_register_defaults_adds_providers_to_config(): void
    {
        IntegrationManager::registerDefaults([
            'test' => TestProvider::class,
        ]);

        $providers = config('integrations.providers');
        $this->assertIsArray($providers);
        $this->assertSame(TestProvider::class, $providers['test']);
    }

    public function test_register_defaults_does_not_override_existing_config(): void
    {
        config(['integrations.providers' => ['test' => PlainProvider::class]]);

        IntegrationManager::registerDefaults([
            'test' => TestProvider::class,
        ]);

        $providers = config('integrations.providers');
        $this->assertIsArray($providers);
        $this->assertSame(PlainProvider::class, $providers['test']);
    }

    public function test_register_defaults_merges_with_existing_config(): void
    {
        config(['integrations.providers' => ['existing' => PlainProvider::class]]);

        IntegrationManager::registerDefaults([
            'existing' => TestProvider::class,
            'new' => TestProvider::class,
        ]);

        $providers = config('integrations.providers');
        $this->assertIsArray($providers);
        $this->assertSame(PlainProvider::class, $providers['existing']);
        $this->assertSame(TestProvider::class, $providers['new']);
    }

    public function test_register_defaults_providers_are_resolved_by_manager(): void
    {
        IntegrationManager::registerDefaults([
            'test' => TestProvider::class,
        ]);

        // Flush the scoped binding so it re-reads config.
        $this->app->forgetInstance(IntegrationManager::class);

        $manager = app(IntegrationManager::class);

        $this->assertTrue($manager->has('test'));
        $this->assertInstanceOf(TestProvider::class, $manager->provider('test'));
    }

    public function test_the_container_shares_one_manager_until_its_scoped_instances_are_forgotten(): void
    {
        config(['integrations.providers' => ['test' => TestProvider::class]]);
        $this->app->forgetInstance(IntegrationManager::class);

        $manager = $this->app->make(IntegrationManager::class);

        $this->assertSame(['test'], $manager->registered());
        $this->assertSame($manager, $this->app->make(IntegrationManager::class));
        $this->assertSame($manager, app(IntegrationManager::class));

        $this->app->forgetScopedInstances();

        $this->assertNotSame($manager, $this->app->make(IntegrationManager::class));
    }

    public function test_the_shared_manager_resolves_providers_through_the_application_container(): void
    {
        $provider = new TestProvider;
        $this->app->instance(TestProvider::class, $provider);

        $manager = $this->app->make(IntegrationManager::class);
        $manager->register('test', TestProvider::class);

        $this->assertSame($provider, $manager->provider('test'));
    }

    public function test_a_misconfigured_provider_class_fails_on_every_resolution(): void
    {
        config(['integrations.providers' => ['test' => 'App\\Nope']]);
        $this->app->forgetInstance(IntegrationManager::class);

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $this->app->make(IntegrationManager::class);
                $this->fail("Resolution {$attempt} accepted a provider class that does not exist.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString("'App\\Nope' for key 'test' does not exist", $e->getMessage());
            }
        }
    }
}
