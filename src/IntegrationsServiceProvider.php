<?php

declare(strict_types=1);

namespace Integrations;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Integrations\Console\AdvanceCursorCommand;
use Integrations\Console\CircuitCommand;
use Integrations\Console\EvaluateFailuresCommand;
use Integrations\Console\FindOrphansCommand;
use Integrations\Console\HealthCommand;
use Integrations\Console\InstallCommand;
use Integrations\Console\ListCommand;
use Integrations\Console\ListFailedItemsCommand;
use Integrations\Console\MakeProviderCommand;
use Integrations\Console\PruneCommand;
use Integrations\Console\RateLimitCommand;
use Integrations\Console\RecoverWebhooksCommand;
use Integrations\Console\ReplayWebhookCommand;
use Integrations\Console\SkipSyncItemCommand;
use Integrations\Console\StatsCommand;
use Integrations\Console\SyncCommand;
use Integrations\Console\TestCommand;
use Integrations\Contracts\IntegrationProvider;
use Integrations\Http\OAuthController;
use Integrations\Http\WebhookController;
use Integrations\Inbound\InboundAuthentication;
use Integrations\Listeners\RecordIntegrationIncidents;
use Integrations\Support\Config;
use InvalidArgumentException;

class IntegrationsServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/integrations.php', 'integrations');

        $this->app->scoped(IntegrationManager::class, function (): IntegrationManager {
            $manager = new IntegrationManager(app());

            foreach (Config::providers() as $key => $class) {
                if (! class_exists($class)) {
                    throw new InvalidArgumentException("Integration provider class '{$class}' for key '{$key}' does not exist.");
                }

                if (! is_subclass_of($class, IntegrationProvider::class)) {
                    throw new InvalidArgumentException("Integration provider class '{$class}' for key '{$key}' must implement ".IntegrationProvider::class.'.');
                }

                $manager->register($key, $class);
            }

            return $manager;
        });
    }

    public function boot(): void
    {
        if (config('integrations.inbound.model') !== null) {
            InboundAuthentication::register();
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/integrations.php' => config_path('integrations.php'),
            ], 'integrations-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'integrations-migrations');

            $this->publishes([
                __DIR__.'/../stubs/Listeners/SendHealthNotification.php' => app_path('Listeners/SendHealthNotification.php'),
                __DIR__.'/../stubs/Listeners/SendCircuitNotification.php' => app_path('Listeners/SendCircuitNotification.php'),
                __DIR__.'/../stubs/Notifications/IntegrationHealthStatusNotification.php' => app_path('Notifications/IntegrationHealthStatusNotification.php'),
            ], 'integrations-notifications');

            $this->commands([
                SyncCommand::class,
                ListCommand::class,
                HealthCommand::class,
                TestCommand::class,
                PruneCommand::class,
                RecoverWebhooksCommand::class,
                ReplayWebhookCommand::class,
                StatsCommand::class,
                MakeProviderCommand::class,
                InstallCommand::class,
                SkipSyncItemCommand::class,
                AdvanceCursorCommand::class,
                ListFailedItemsCommand::class,
                FindOrphansCommand::class,
                CircuitCommand::class,
                RateLimitCommand::class,
                EvaluateFailuresCommand::class,
            ]);
        }

        // Record the durable incident audit from the package's own state-change
        // events. Registered outside the console block so it's active for web
        // and queue workers too. Runs synchronously (see the listener).
        Event::subscribe(RecordIntegrationIncidents::class);

        if ($this->app->routesAreCached()) {
            return;
        }

        if (Config::webhookRoutes()) {
            $this->registerWebhookRoutes();
        }
        if (Config::oauthRoutes()) {
            $this->registerOAuthRoutes();
        }
    }

    private function registerWebhookRoutes(): void
    {
        Route::middleware(Config::webhookMiddleware())
            ->prefix(Config::webhookPrefix())
            ->group(function (): void {
                Route::match(['get', 'post'], '{provider}/webhook', [WebhookController::class, 'handle'])
                    ->name('integrations.webhook');
                Route::match(['get', 'post'], '{provider}/{id}/webhook', [WebhookController::class, 'handleForIntegration'])
                    ->where('id', '[0-9]+')
                    ->name('integrations.webhook.specific');
            });
    }

    private function registerOAuthRoutes(): void
    {
        Route::middleware(Config::oauthMiddleware())
            ->prefix(Config::oauthRoutePrefix())
            ->group(function (): void {
                Route::get('{integration}/oauth/authorize', [OAuthController::class, 'authorize'])
                    ->where('integration', '[0-9]+')
                    ->name('integrations.oauth.authorize');
                Route::post('{integration}/oauth/revoke', [OAuthController::class, 'revoke'])
                    ->where('integration', '[0-9]+')
                    ->name('integrations.oauth.revoke');
            });

        Route::middleware(Config::oauthCallbackMiddleware())
            ->prefix(Config::oauthRoutePrefix())
            ->group(function (): void {
                Route::get('oauth/callback', [OAuthController::class, 'callback'])
                    ->name('integrations.oauth.callback');
            });
    }
}
