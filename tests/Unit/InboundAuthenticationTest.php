<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Integrations\Http\AuthorizeIntegration;
use Integrations\Inbound\InboundAuthentication;
use Integrations\Tests\Fixtures\InboundAccount;
use Integrations\Tests\Fixtures\InboundUser;
use Laravel\Sanctum\Sanctum;
use LogicException;

final class InboundAuthenticationTest extends InboundTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('publish', static fn (InboundAccount $account, string $feed): bool => $feed === 'daily');
        Route::get('/feeds/{feed}', static fn (Request $request): array => ['account' => $request->user()->getKey()])
            ->middleware(['auth:integrations', AuthorizeIntegration::class.':publish,feed']);
        Route::get('/user', static fn (): string => 'ok')->middleware('auth:sanctum');
    }

    public function test_inbound_needs_no_package_tables_or_public_routes(): void
    {
        $this->assertFalse(Schema::hasTable('integrations'));
        $this->assertFalse(Route::has('integrations.webhook'));
        $this->assertFalse(Route::has('integrations.oauth.authorize'));
        $this->assertSame('web', Auth::getDefaultDriver());
    }

    public function test_guard_and_gate_accept_only_the_granted_resource(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        $this->withToken($key->plainTextToken)->getJson('/feeds/daily')->assertExactJson(['account' => $this->account->id]);
        $this->assertNotNull($key->accessToken->refresh()->last_used_at);
        Auth::forgetGuards();
        $this->withToken($key->plainTextToken)->getJson('/feeds/private')->assertForbidden();
    }

    public function test_gate_can_authorize_the_whole_request_and_missing_route_parameters_fail_closed(): void
    {
        Gate::define('submit', static fn (InboundAccount $account, Request $request): bool => $request->input('channel') === 'daily');
        Route::post('/send', static fn (): string => 'ok')->middleware(AuthorizeIntegration::class.':submit');
        Route::post('/missing', static fn (): string => 'ok')->middleware(AuthorizeIntegration::class.':submit,missing');
        $key = $this->credentials->issue($this->account, 'feed', ['submit']);
        $this->withToken($key->plainTextToken)->postJson('/send', ['channel' => 'daily'])->assertOk();
        Auth::forgetGuards();
        $this->postJson('/send', ['channel' => 'private'])->assertForbidden();
        Auth::forgetGuards();
        $this->postJson('/missing', ['channel' => 'daily'])->assertForbidden();
    }

    public function test_a_wildcard_or_an_unrelated_ability_cannot_authorize_the_action(): void
    {
        foreach ([['*'], ['*', 'publish'], ['read']] as $abilities) {
            Auth::forgetGuards();
            $key = $this->account->createToken('feed', $abilities);
            $this->withToken($key->plainTextToken)->getJson('/feeds/daily')->assertForbidden();
        }
    }

    public function test_a_service_account_token_cannot_sign_in_as_a_human_or_vice_versa(): void
    {
        $user = InboundUser::create();
        $this->withToken($user->createToken('user', ['publish'])->plainTextToken)->getJson('/feeds/daily')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($this->account->createToken('machine', ['publish'])->plainTextToken)->getJson('/user')->assertUnauthorized();
    }

    public function test_a_session_is_never_a_service_credential(): void
    {
        $this->actingAs(InboundUser::create(), 'web')->getJson('/feeds/daily')->assertUnauthorized();
    }

    public function test_a_custom_sanctum_token_source_cannot_replace_the_bearer_header(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        Sanctum::getAccessTokenFromRequestUsing(static fn (): string => $key->plainTextToken);
        try {
            $this->getJson('/feeds/daily')->assertUnauthorized();
        } finally {
            Sanctum::$accessTokenRetrievalCallback = null;
        }
    }

    public function test_disabled_deleted_expired_and_revoked_credentials_are_rejected(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish'], now()->addMinute());
        $this->withToken($key->plainTextToken);
        $this->account->forceFill(['disabled_at' => now()])->save();
        $this->getJson('/feeds/daily')->assertUnauthorized();
        $this->assertNull($key->accessToken->refresh()->last_used_at);
        $this->account->forceFill(['disabled_at' => null])->save();
        $this->travel(2)->minutes();
        $this->getJson('/feeds/daily')->assertUnauthorized();
        $this->travelBack();
        $this->credentials->revoke($this->account, $key->accessToken);
        $this->getJson('/feeds/daily')->assertUnauthorized();
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        $this->account->delete();
        $this->withToken($key->plainTextToken)->getJson('/feeds/daily')->assertUnauthorized();
    }

    public function test_an_unrestricted_sanctum_guard_is_rejected(): void
    {
        config(['auth.guards.sanctum.provider' => null]);
        $this->expectException(LogicException::class);
        InboundAuthentication::register();
    }

    public function test_an_unrelated_model_cannot_be_configured_as_the_account(): void
    {
        config(['integrations.inbound.model' => InboundUser::class]);
        $this->expectException(LogicException::class);
        InboundAuthentication::register();
    }
}
