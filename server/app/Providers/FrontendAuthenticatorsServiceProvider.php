<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Services\FrontendAuthenticators\AuthenticatorPathResolver;
use App\Services\FrontendAuthenticators\OwnFactorWords;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * A person's own authenticator apps and recovery codes on a first-party frontend (API-13, SEC-2): the
 * operations of the tag `frontendAuthenticators`.
 *
 * A reauthentication's dialog names an app by its name, for its owner ({@see OwnFactorWords}).
 */
final class FrontendAuthenticatorsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AuthenticatorPathResolver::class);
        $this->app->singleton(OwnFactorWords::class);
    }

    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('authenticatorId', fn (): PathRecordResolver => $this->app->make(AuthenticatorPathResolver::class));
        $this->app->afterResolving(ReauthenticationWords::class, function (ReauthenticationWords $words): void {
            $words->describe('authenticatorId', fn (string $id, Caller $caller): ?string => $this->app->make(OwnFactorWords::class)->authenticator($id, $caller));
        });
    }
}
