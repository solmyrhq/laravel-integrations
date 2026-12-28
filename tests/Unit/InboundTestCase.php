<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Integrations\Inbound\CredentialManager;
use Integrations\IntegrationsServiceProvider;
use Integrations\Tests\Fixtures\InboundAccount;
use Integrations\Tests\Fixtures\InboundUser;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\TestCase;

abstract class InboundTestCase extends TestCase
{
    protected InboundAccount $account;

    protected CredentialManager $credentials;

    protected function getPackageProviders($app): array
    {
        return [SanctumServiceProvider::class, IntegrationsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'database.default' => 'testing',
            'auth.providers.users.model' => InboundUser::class,
            'auth.guards.sanctum' => ['driver' => 'sanctum', 'provider' => 'users'],
            'integrations.inbound.model' => InboundAccount::class,
            'integrations.oauth.routes' => false,
            'integrations.webhook.routes' => false,
            'sanctum.routes' => false,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/laravel/sanctum/database/migrations');
        Schema::create('inbound_accounts', static function (Blueprint $table): void {
            $table->id();
            $table->timestamp('disabled_at')->nullable();
        });
        Schema::create('inbound_users', static function (Blueprint $table): void {
            $table->id();
        });
        $this->account = InboundAccount::create();
        $this->credentials = app(CredentialManager::class);
    }
}
