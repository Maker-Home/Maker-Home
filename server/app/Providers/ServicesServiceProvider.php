<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\Services\UnitOccupancy;
use App\Enums\Ledger\InvoiceLineKind;
use App\Services\Services\ServicePathResolver;
use App\Services\Services\ServiceQuotes;
use App\Services\Services\ServiceUnitPathResolver;
use App\Support\Api\PathRecords;
use App\Support\Ledger\DueItem;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use App\Support\Services\NoUnitsHeld;
use Illuminate\Support\ServiceProvider;

/**
 * The services part (docs/design.md SVC-1 to SVC-3): extra services, the terms each is offered on, and
 * their numbered units.
 *
 * It declares the seam {@see UnitOccupancy}, which units are held, and binds its default with
 * `singletonIf()`, so the holdings part's own, bound with `singleton()` in its own service provider,
 * stands whichever runs first. It registers a term of a service in {@see QuotableThings}, under the kind
 * of line `serviceTerm`, and resolves the path parameters `serviceId` and `serviceUnitId`. No column of
 * its tables refers to a person, so it holds nothing a merge moves.
 */
final class ServicesServiceProvider extends ServiceProvider
{
    /**
     * Bind the default of the part's seam. Its services hold nothing between calls, so each is made where
     * it is asked for.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singletonIf(UnitOccupancy::class, NoUnitsHeld::class);
    }

    /**
     * Register a service's term as a thing to quote, and the part's path parameters.
     */
    public function boot(): void
    {
        $this->app->make(QuotableThings::class)->add(InvoiceLineKind::ServiceTerm, fn (QuoteAsk $ask): ?DueItem => $this->app->make(ServiceQuotes::class)->dueItem($ask));

        $paths = $this->app->make(PathRecords::class);
        $paths->register('serviceId', fn (): PathRecordResolver => $this->app->make(ServicePathResolver::class));
        $paths->register('serviceUnitId', fn (): PathRecordResolver => $this->app->make(ServiceUnitPathResolver::class));
    }
}
