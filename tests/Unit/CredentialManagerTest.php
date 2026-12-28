<?php

declare(strict_types=1);

namespace Integrations\Tests\Unit;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Integrations\Tests\Fixtures\InboundAccount;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class CredentialManagerTest extends InboundTestCase
{
    public function test_issue_uses_sanctums_hashed_credential(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish', 'read']);
        $token = PersonalAccessToken::findToken($key->plainTextToken);
        $this->assertTrue($this->account->is($token->tokenable));
        $this->assertSame(['publish', 'read'], $token->abilities);
        $this->assertSame('feed', $token->name);
        $this->assertNotSame(explode('|', $key->plainTextToken)[1], $token->token);
    }

    public function test_rotation_allows_both_keys_only_during_overlap(): void
    {
        Route::get('/check', static fn (): string => 'ok')->middleware('auth:integrations');
        $old = $this->credentials->issue($this->account, 'feed', ['publish']);
        $old->accessToken->abilities = ['*'];
        $new = $this->credentials->rotate($this->account, $old->accessToken, now()->addMinutes(5));
        $this->assertSame(['publish'], $new->accessToken->abilities);
        $this->assertNotSame($old->plainTextToken, $new->plainTextToken);
        foreach ([$old, $new] as $key) {
            Auth::forgetGuards();
            $this->withToken($key->plainTextToken)->getJson('/check')->assertOk();
        }
        $this->travel(6)->minutes();
        Auth::forgetGuards();
        $this->withToken($old->plainTextToken)->getJson('/check')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken($new->plainTextToken)->getJson('/check')->assertOk();
    }

    public function test_rotation_never_extends_the_old_key_and_preserves_expiry_by_default(): void
    {
        $end = now()->addMinutes(5)->startOfSecond();
        $old = $this->credentials->issue($this->account, 'feed', ['publish'], $end);
        $new = $this->credentials->rotate($this->account, $old->accessToken, now()->addHour());
        $this->assertTrue($end->equalTo($old->accessToken->refresh()->expires_at));
        $this->assertTrue($end->equalTo($new->accessToken->refresh()->expires_at));
        $extended = $this->credentials->rotate($this->account, $new->accessToken, now()->addMinute(), now()->addDay());
        $this->assertTrue($extended->accessToken->refresh()->expires_at->gt($end));
    }

    public function test_failed_rotation_rolls_back_the_replacement(): void
    {
        $old = $this->credentials->issue($this->account, 'feed', ['publish']);
        PersonalAccessToken::updating(static fn (): bool => false);
        try {
            $this->credentials->rotate($this->account, $old->accessToken, now()->addMinute());
            $this->fail();
        } catch (RuntimeException) {
            $this->assertSame(1, $this->account->tokens()->count());
            $this->assertNull($old->accessToken->refresh()->expires_at);
        }
    }

    public function test_only_the_owner_can_rotate_or_revoke_a_key(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        $other = InboundAccount::create();
        try {
            $this->credentials->rotate($other, $key->accessToken, now()->addHour());
            $this->fail();
        } catch (InvalidArgumentException) {
            $this->assertSame(0, $other->tokens()->count());
        }
        try {
            $this->credentials->revoke($other, $key->accessToken);
            $this->fail();
        } catch (InvalidArgumentException) {
            $this->assertSame(1, $this->account->tokens()->count());
        }
    }

    public function test_a_stale_account_cannot_issue_or_rotate_when_disabled_but_can_revoke(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        InboundAccount::query()->update(['disabled_at' => now()]);
        try {
            $this->credentials->issue($this->account, 'feed', ['read']);
            $this->fail();
        } catch (LogicException) {
            $this->assertSame(1, $this->account->tokens()->count());
        }
        try {
            $this->credentials->rotate($this->account, $key->accessToken, now()->addMinute());
            $this->fail();
        } catch (LogicException) {
            $this->assertNull($key->accessToken->refresh()->expires_at);
        }
        $this->credentials->revoke($this->account, $key->accessToken);
        $this->assertSame(0, $this->account->tokens()->count());
    }

    public function test_rotation_rejects_a_revoked_key(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        $this->credentials->revoke($this->account, $key->accessToken);
        $this->expectException(InvalidArgumentException::class);
        $this->credentials->rotate($this->account, $key->accessToken, now()->addHour());
    }

    public function test_rotation_rejects_an_expired_key(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish'], now()->addMinute());
        $this->travel(2)->minutes();
        $this->expectException(InvalidArgumentException::class);
        $this->credentials->rotate($this->account, $key->accessToken, now()->addHour());
    }

    public function test_rotation_honors_the_global_expiration_in_minutes(): void
    {
        config(['sanctum.expiration' => '5']);
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        $this->travel(6)->minutes();
        $this->expectException(InvalidArgumentException::class);
        $this->credentials->rotate($this->account, $key->accessToken, now()->addHour());
    }

    public function test_issue_rejects_past_expiration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->credentials->issue($this->account, 'feed', ['publish'], now()->subMinute());
    }

    public function test_rotation_rejects_an_overlap_in_the_past(): void
    {
        $key = $this->credentials->issue($this->account, 'feed', ['publish']);
        $this->expectException(InvalidArgumentException::class);
        $this->credentials->rotate($this->account, $key->accessToken, now()->subMinute());
    }

    public static function invalidAbilities(): iterable
    {
        yield [[]];
        yield [['*']];
        yield [['publish', '*']];
        yield [[' ']];
        yield [[42]];
        yield [['key' => 'publish']];
    }

    #[DataProvider('invalidAbilities')]
    public function test_issue_requires_explicit_abilities(array $abilities): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->credentials->issue($this->account, 'feed', $abilities);
    }
}
