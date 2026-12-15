<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\AccessTokens;
use App\Contracts\AuthorizationServer;
use App\Contracts\SignInStore;
use App\Services\Api\ApiCallLog;
use App\Services\Api\CallerAddress;
use App\Services\Api\RequestDeadline;
use App\Services\SignIn\OAuthAuthorizationServer;
use App\Services\SignIn\SessionSignInStore;
use App\Services\SignIn\SignedInSession;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Support\ServiceProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Signing in: the session store as the sign-in's store, the server's two OAuth addresses, and the
 * signed-in person's token as the API transport takes it. The token address's wait is config/frontend.php's.
 * A test binds its own store and server.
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
        $this->app->bind(AuthorizationServer::class, static fn (Application $app): AuthorizationServer => new OAuthAuthorizationServer(
            $app->make(Factory::class),
            $app->make(FrontendWiring::class),
            $app->make(ClockInterface::class),
            $app->make(Repository::class),
            $app->make(LoggerInterface::class),
            $app->make(CallerAddress::class),
            $app->make(Request::class),
            $app->make(RequestDeadline::class),
            ApiServiceProvider::seconds('frontend.token_address_wait_seconds'),
            $app->make(ApiCallLog::class),
        ));
        $this->app->bind(AccessTokens::class, SignedInSession::class);
    }
}
