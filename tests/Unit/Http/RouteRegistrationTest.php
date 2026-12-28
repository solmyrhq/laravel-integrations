<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit\Http;

use Illuminate\Support\Facades\Route;
use Integrations\Tests\TestCase;
use Orchestra\Testbench\Attributes\WithConfig;

final class RouteRegistrationTest extends TestCase
{
    public function test_all_routes_are_enabled_by_default(): void
    {
        $this->assertRoutes(true, true);
    }

    #[WithConfig('integrations.webhook', ['prefix' => 'hooks'], defer: false)]
    #[WithConfig('integrations.oauth', ['route_prefix' => 'connect'], defer: false)]
    public function test_previously_published_settings_keep_all_routes_and_prefixes(): void
    {
        $this->assertRoutes(true, true);
        $this->assertSame('/hooks/test/webhook', route('integrations.webhook', ['provider' => 'test'], false));
        $this->assertSame('/connect/oauth/callback', route('integrations.oauth.callback', [], false));
    }

    #[WithConfig('integrations.webhook.routes', 'false', defer: false)]
    #[WithConfig('integrations.oauth.routes', 0, defer: false)]
    public function test_only_a_boolean_false_disables_routes(): void
    {
        $this->assertRoutes(true, true);
    }

    #[WithConfig('integrations.webhook.routes', false, defer: false)]
    public function test_webhook_routes_can_be_disabled_independently(): void
    {
        $this->assertRoutes(false, true);
        $this->postJson('/integrations/test/webhook')->assertNotFound();
        $this->getJson('/integrations/test/1/webhook')->assertNotFound();
    }

    #[WithConfig('integrations.oauth.routes', false, defer: false)]
    public function test_oauth_routes_can_be_disabled_independently(): void
    {
        $this->assertRoutes(true, false);
        $this->getJson('/integrations/1/oauth/authorize')->assertNotFound();
        $this->postJson('/integrations/1/oauth/revoke')->assertNotFound();
        $this->getJson('/integrations/oauth/callback')->assertNotFound();
    }

    #[WithConfig('integrations.webhook.routes', false, defer: false)]
    #[WithConfig('integrations.oauth.routes', false, defer: false)]
    public function test_an_app_can_keep_both_sets_of_routes_off(): void
    {
        $this->assertRoutes(false, false);
    }

    private function assertRoutes(bool $webhooks, bool $oauth): void
    {
        $this->assertSame($webhooks, Route::has('integrations.webhook'));
        $this->assertSame($webhooks, Route::has('integrations.webhook.specific'));
        $this->assertSame($oauth, Route::has('integrations.oauth.authorize'));
        $this->assertSame($oauth, Route::has('integrations.oauth.revoke'));
        $this->assertSame($oauth, Route::has('integrations.oauth.callback'));
    }
}
