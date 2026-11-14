<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Services\SecondFactor\PasskeyPathResolver;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The operations of the tag `frontendPasskeys` (docs/design.md SEC-2, API-13, R274): a person's own
 * passkeys and security keys, begun, registered and removed through a first-party frontend, each of the
 * address it was made at. Their routes are `routes/api/frontendPasskeys.php`, loaded behind the
 * first-party step. This service provider resolves `passkeyId` in a path ({@see PasskeyPathResolver}).
 */
final class FrontendPasskeysServiceProvider extends ServiceProvider
{
    /**
     * Resolve the path parameter.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('passkeyId', fn (): PathRecordResolver => $this->app->make(PasskeyPathResolver::class));
    }
}
