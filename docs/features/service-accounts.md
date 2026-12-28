---
description: "Give a service access to one feed in your Laravel API. Check its bearer token and rotate the token without interrupting requests."
---

# Service accounts

Use a service account when another application calls your API. This example lets a client read the `daily` feed on an existing `GET /feeds/{feed}` route. Your app owns the route, the account and the rule that decides which feed the account can read.

## Install Sanctum and the package

For an app that only accepts inbound requests, skip the Laravel Integrations migrations. You need Sanctum's `personal_access_tokens` table and a table for your accounts.

```bash
composer require pocketarc/laravel-integrations "laravel/sanctum:^4.3"
php artisan vendor:publish --tag=integrations-config
php artisan vendor:publish --tag=sanctum-config
php artisan vendor:publish --tag=sanctum-migrations
php artisan make:migration create_service_accounts_table
```

Skip the Sanctum migration publish step if your app already has the token table or its migration.

## Create the account model

Use the same database connection for both tables. In the new migration's `up()` method, create the account table with a column for the feed each client can read.

```php
Schema::create('service_accounts', function (Blueprint $table): void {
    $table->id();
    $table->string('feed');
    $table->timestamp('disabled_at')->nullable();
    $table->timestamps();
});
```

Run `php artisan migrate`. Then create `app/Models/ServiceAccount.php`. Extend Laravel's base user class directly so the account stays separate from `App\Models\User`.

```php
<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Integrations\Contracts\ServiceAccount as ServiceAccountContract;
use Laravel\Sanctum\HasApiTokens;

final class ServiceAccount extends Authenticatable implements ServiceAccountContract
{
    use HasApiTokens;

    public function isEnabled(): bool
    {
        return $this->disabled_at === null;
    }
}
```

## Keep user tokens separate

Before you enable service accounts, set a provider on **every** guard with the `sanctum` driver. An unrestricted guard could accept service tokens on user routes, so the package refuses to boot with one.

In `config/auth.php`, set the `sanctum` entry under `guards`. This example assumes the `users` provider uses `App\Models\User`. Keep your existing `web` guard.

```php
'sanctum' => ['driver' => 'sanctum', 'provider' => 'users'],
```

Set these values in `config/integrations.php` for an inbound-only app. If you use OAuth or webhooks, keep the settings you need in those sections.

```php
'inbound' => ['model' => App\Models\ServiceAccount::class],
'oauth' => ['routes' => false],
'webhook' => ['routes' => false],
```

The [service account guard](/reference/configuration#service-accounts) adds no routes. If you don't need Sanctum's CSRF cookie route either, add `'routes' => false` to `config/sanctum.php`. Rebuild any configuration and route caches after making these changes.

## Protect the feed route

In `AppServiceProvider`, import `App\Models\ServiceAccount` and `Illuminate\Support\Facades\Gate`. Define a gate in `boot()` that checks the requested feed against the account's own row.

```php
Gate::define('read-feed', static function (ServiceAccount $account, string $feed): bool {
    return $account->feed === $feed;
});
```

Apply both middleware to your existing API route. This example returns the feed name so you can check access. Keep your own handler when you add the middleware.

```php
use Illuminate\Support\Facades\Route;
use Integrations\Http\AuthorizeIntegration;

Route::get('/feeds/{feed}', static fn (string $feed): array => ['feed' => $feed])
    ->middleware(['auth:integrations', AuthorizeIntegration::class.':read-feed,feed']);
```

`auth:integrations` authenticates the account. `AuthorizeIntegration` requires the explicit `read-feed` ability on the token and passes the `feed` route parameter to the gate. It denies access if the parameter is missing or the token contains `*`, even alongside `read-feed`.

To check the whole request instead, omit `,feed` and accept an `Illuminate\Http\Request` as the gate's second argument.

## Issue and check a token

Create the account once in your app's provisioning code. Pass a nonempty list of explicit abilities. If you set an expiry, choose a time in the future.

```php
use App\Models\ServiceAccount;
use Integrations\Inbound\CredentialManager;

$account = new ServiceAccount();
$account->feed = 'daily';
$account->saveOrFail();

$credentials = app(CredentialManager::class);
$issued = $credentials->issue($account, 'reader', ['read-feed'], now()->addDays(30));
$tokenId = $issued->accessToken->getKey();
```

Give the client `$issued->plainTextToken` once over a secure channel. Sanctum stores a hash. Keep the token ID for rotation.

Have the client send `Accept: application/json` and `Authorization: Bearer <token>` over HTTPS, without session cookies. Check that the `daily` feed returns `200` and the `private` feed returns `403`. A missing token, user token or session alone returns `401`.

## Rotate or revoke a token

Before the token expires, look it up through the same account. Allow five minutes to switch the client to the replacement.

```php
$old = $account->tokens()->findOrFail($tokenId);
$replacement = $credentials->rotate(
    $account,
    $old,
    overlapUntil: now()->addMinutes(5),
    expiresAt: now()->addDays(30),
);
```

Switch the client to `$replacement->plainTextToken` and keep the new token ID. The replacement keeps the old name and abilities. Omit `expiresAt` to keep the old token's original expiry. A positive `sanctum.expiration` also limits each token's lifetime in minutes from its own creation.

Set `overlapUntil` in the future. The old token stops working at that deadline or when it expires, whichever comes first. To end the overlap as soon as the client switches, revoke the old token.

```php
$credentials->revoke($account, $old);
```

To block all of the account's tokens, set `$account->disabled_at = now()` and save the account. A disabled account can't authenticate, issue tokens or rotate them. You can still revoke tokens. Revoke any compromised tokens before you enable the account again.
