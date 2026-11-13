<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\AccessTokens;
use App\Contracts\AuthorizationServer;
use App\Contracts\SignInStore;
use App\Services\SignIn\OAuthAuthorizationServer;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignedInSession;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\ServiceProvider;

/**
 * Signing in: the session store as the sign-in's store, the server's two OAuth addresses, and the
 * signed-in person's token as the API transport takes it. A test binds its own store and server.
 */
final class SignInServiceProvider extends ServiceProvider
{
    /**
     * Bind the sign-in's contracts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->bind(SignInStore::class, static fn (Application $app): SignInStore => new SessionSignInStore($app->make('session.store'), $app->make(Repository::class)));
        $this->app->bind(AuthorizationServer::class, OAuthAuthorizationServer::class);
        $this->app->bind(AccessTokens::class, SignedInSession::class);
    }
}
