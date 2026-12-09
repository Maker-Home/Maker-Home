<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Services\FrontendReauthentication\ReauthenticationPathResolver;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The reauthentication of a first-party frontend's dialog (docs/design.md SEC-59, API-13): the resolver of
 * `reauthenticationId`, the one path parameter its operations name. The operations are listed in its route
 * file, and every rule they run is the sign-in part's.
 */
final class FrontendReauthenticationServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ReauthenticationPathResolver::class);
    }

    /**
     * Resolve `reauthenticationId`.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('reauthenticationId', fn (): PathRecordResolver => $this->app->make(ReauthenticationPathResolver::class));
    }
}
