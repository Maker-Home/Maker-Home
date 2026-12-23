<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Services\FrontendAuthenticators\OwnFactorWords;
use App\Services\SecondFactor\PasskeyPathResolver;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The operations of the tag `frontendPasskeys` (SEC-2, API-13): a person's own passkeys and security
 * keys, begun, registered and removed through a first-party frontend, each of the address it was made at.
 *
 * The routes load behind the first-party step. A reauthentication's dialog names a passkey by its name,
 * for its owner ({@see OwnFactorWords}).
 */
final class FrontendPasskeysServiceProvider extends ServiceProvider
{
    /**
     * Join the registries the part takes part in.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('passkeyId', fn (): PathRecordResolver => $this->app->make(PasskeyPathResolver::class));
        $this->app->afterResolving(ReauthenticationWords::class, function (ReauthenticationWords $words): void {
            $words->describe('passkeyId', fn (string $id, Caller $caller): ?string => $this->app->make(OwnFactorWords::class)->passkey($id, $caller));
        });
    }
}
