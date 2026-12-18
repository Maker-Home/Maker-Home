<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Http\Controllers\Api\Closures\ReadClosure;
use App\Http\Resources\Closures\Closure as ClosureResource;
use App\Models\Closures\Closure;
use App\Services\Audit\AuditRecordNames;
use App\Services\Closures\ClosureNotices;
use App\Services\Closures\ClosurePathResolver;
use App\Services\Closures\ClosureReferenceHolder;
use App\Services\Closures\ClosureRepository;
use App\Services\Closures\ClosureResources;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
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
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(ClosureResources::class);
        $this->app->singleton(ClosureRepository::class);
        $this->app->singleton(ClosureNotices::class);
        $this->app->singleton(ClosurePathResolver::class);
        $this->app->singleton(ClosureReferenceHolder::class);
    }

    /**
     * Declare the part's path parameter, holder and notices.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A closure is named by its reason.
        $recordNames->addNamedBy(Closure::class, AuditRecordNames::each(static fn (Closure $closure): string => $closure->reason));
        $this->app->make(PathRecords::class)->register('closureId', fn (): PathRecordResolver => $this->app->make(ClosurePathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('closureId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'closureId', Closure::class, ReadClosure::class, fn (Closure $closure): ClosureResource => $this->app->make(ClosureResources::class)->of([$closure])[0]));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ClosureReferenceHolder::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ClosureNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
    }
}
