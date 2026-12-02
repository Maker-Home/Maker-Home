<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\Items\UnitOccupancy;
use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Enums\Items\ItemInclude;
use App\Enums\Ledger\InvoiceLineType;
use App\Services\Includes\RecordIncludes;
use App\Services\Items\ItemPathResolver;
use App\Services\Items\ItemPicturePathResolver;
use App\Services\Items\ItemPictures;
use App\Services\Items\ItemQuotes;
use App\Services\Items\ItemRecordAnswer;
use App\Services\Items\ItemUnitPathResolver;
use App\Services\Items\ItemUnitRecordAnswer;
use App\Services\Items\ItemUnitsInclude;
use App\Support\Api\PathRecords;
use App\Support\Files\FilePurposes;
use App\Support\Items\NoUnitsHeld;
use App\Support\Ledger\DueItem;
use App\Support\Pricing\QuotableThings;
use App\Support\Pricing\QuoteAsk;
use Illuminate\Support\ServiceProvider;

/**
 * The items part (docs/design.md SVC-1 to SVC-3): extra items, the terms each is offered on, and
 * their numbered units.
 *
 * It declares the seam {@see UnitOccupancy}, which units are held, and binds its default with
 * `singletonIf()`, so the holdings part's own, bound with `singleton()` in its own service provider,
 * stands whichever runs first. It registers a term of an item in {@see QuotableThings}, under the type
 * of line `itemTerm`, declares the purpose an item's pictures are kept under, and resolves the path
 * parameters `itemId`, `itemPictureId` and `itemUnitId`. No column of its tables refers to a person, so
 * it holds nothing a merge moves.
 */
final class ItemsServiceProvider extends ServiceProvider
{
    /**
     * Bind the default of the part's seam. Its items hold nothing between calls, so each is made where
     * it is asked for.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singletonIf(UnitOccupancy::class, NoUnitsHeld::class);
    }

    /**
     * Register an item's recurring price and its price paid once as things to quote, the pictures'
     * purpose, and the part's path parameters.
     */
    public function boot(): void
    {
        $this->app->make(RecordIncludes::class)->add(ItemInclude::Units, fn (): RecordInclude => $this->app->make(ItemUnitsInclude::class));
        $things = $this->app->make(QuotableThings::class);
        $things->add(InvoiceLineType::ItemTerm, fn (QuoteAsk $ask): ?DueItem => $this->app->make(ItemQuotes::class)->dueItem($ask));
        $things->add(InvoiceLineType::Fee, fn (QuoteAsk $ask): ?DueItem => $this->app->make(ItemQuotes::class)->onceDueItem($ask));

        $this->app->make(FilePurposes::class)->declare(ItemPictures::purpose());

        $paths = $this->app->make(PathRecords::class);
        $paths->register('itemId', fn (): PathRecordResolver => $this->app->make(ItemPathResolver::class));
        $paths->registerAnswer(ItemRecordAnswer::PARAMETER, fn (): PathRecordAnswer => $this->app->make(ItemRecordAnswer::class));
        $paths->register('itemPictureId', fn (): PathRecordResolver => $this->app->make(ItemPicturePathResolver::class));
        $paths->register('itemUnitId', fn (): PathRecordResolver => $this->app->make(ItemUnitPathResolver::class));
        $paths->registerAnswer(ItemUnitRecordAnswer::PARAMETER, fn (): PathRecordAnswer => $this->app->make(ItemUnitRecordAnswer::class));
    }
}
