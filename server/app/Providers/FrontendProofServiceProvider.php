<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Services\FrontendProof\FreshProofPathResolver;
use App\Support\Api\PathRecords;
use Illuminate\Support\ServiceProvider;

/**
 * The fresh proof of a first-party frontend's dialog (docs/design.md SEC-59, API-13): the resolver of
 * `freshProofId`, the one path parameter its operations name. The operations are listed in its route
 * file, and every rule they run is the sign-in part's.
 */
final class FrontendProofServiceProvider extends ServiceProvider
{
    /**
     * Resolve `freshProofId`.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('freshProofId', fn (): PathRecordResolver => $this->app->make(FreshProofPathResolver::class));
    }
}
