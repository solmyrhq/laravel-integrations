<?php

declare(strict_types=1);

namespace Integrations\Http;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Integrations\Contracts\ServiceAccount;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class AuthorizeIntegration
{
    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws AuthenticationException
     * @throws AuthorizationException
     */
    public function handle(Request $request, Closure $next, string $ability, ?string $parameter = null): Response
    {
        $account = Auth::guard('integrations')->user();
        if (! $account instanceof ServiceAccount) {
            throw new AuthenticationException(guards: ['integrations']);
        }

        $token = $account->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            throw new AuthenticationException(guards: ['integrations']);
        }
        $abilities = $token->getAttribute('abilities');
        $resource = $request;
        if ($parameter !== null) {
            $resource = Route::current()?->parameter($parameter);
        }
        if ($resource === null || ! is_array($abilities) || in_array('*', $abilities, true)
            || trim($ability) === '' || ! in_array($ability, $abilities, true)) {
            throw new AuthorizationException;
        }

        Gate::forUser($account)->authorize($ability, $resource);
        Auth::shouldUse('integrations');

        return $next($request);
    }
}
