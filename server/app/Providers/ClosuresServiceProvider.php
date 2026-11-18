<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Services\Closures\ClosureNotices;
use App\Services\Closures\ClosurePathResolver;
use App\Services\Closures\ClosureReferenceHolder;
use App\Support\Api\PathRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * Closures (docs/design.md EVT-27): the board declaring the organization closed for a period, and lifting
 * it.
 *
 * It resolves the path parameter `closureId`, registers its holder of references to people for a merge,
 * and declares its notices. Its operations are in `routes/api/closures.php`.
 */
final class ClosuresServiceProvider extends ServiceProvider
{
    /**
     * Declare the part's path parameter, holder and notices.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('closureId', fn (): PathRecordResolver => $this->app->make(ClosurePathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ClosureReferenceHolder::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ClosureNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
