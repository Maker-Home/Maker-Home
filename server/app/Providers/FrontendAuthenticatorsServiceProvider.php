<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Services\FrontendAuthenticators\AuthenticatorPathResolver;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * A person's own authenticator apps and recovery codes on a first-party frontend (docs/design.md API-13,
 * SEC-2): the operations of the tag `frontendAuthenticators`, listed in `routes/api/frontendAuthenticators.php`.
 * This service provider registers the one path parameter they bring, `authenticatorId` ({@see AuthenticatorPathResolver}).
 */
final class FrontendAuthenticatorsServiceProvider extends ServiceProvider
{
    /**
     * Register the resolver of `authenticatorId`.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('authenticatorId', fn (): PathRecordResolver => $this->app->make(AuthenticatorPathResolver::class));
    }
}
