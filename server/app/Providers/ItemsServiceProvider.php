<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\Items\UnitOccupancy;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Enums\Items\ItemInclude;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Items\Item;
use App\Models\Items\ItemIncludedUnit;
use App\Models\Items\ItemPicture;
use App\Models\Items\ItemPrice;
use App\Models\Items\ItemPurchase;
use App\Models\Items\ItemUnit;
use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\ListedItem;
use App\Models\Items\RecurringItem;
use App\Models\Items\RecurringItemPeriod;
use App\Models\Items\UnitRelease;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Items\DonationReceipts;
use App\Services\Items\ExpiredItemsTaskList;
use App\Services\Items\HeldUnits;
use App\Services\Items\IncludedTerms;
use App\Services\Items\IncludedUnits;
use App\Services\Items\ItemAssignments;
use App\Services\Items\ItemDonationOffers;
use App\Services\Items\ItemPathResolver;
use App\Services\Items\ItemPicturePathResolver;
use App\Services\Items\ItemPictures;
use App\Services\Items\ItemPurchases;
use App\Services\Items\ItemPurchaseType;
use App\Services\Items\ItemQuotes;
use App\Services\Items\ItemRecordResource;
use App\Services\Items\ItemResources;
use App\Services\Items\Items;
use App\Services\Items\ItemUnitPathResolver;
use App\Services\Items\ItemUnitRecordResource;
use App\Services\Items\ItemUnits;
use App\Services\Items\ItemUnitsInclude;
use App\Services\Items\ItemWaitlistEntriesInclude;
use App\Services\Items\ItemWaitlistEntryRecordResource;
use App\Services\Items\ItemWaitlistNotices;
use App\Services\Items\ItemWaitlistPathResolver;
use App\Services\Items\ItemWaitlistReader;
use App\Services\Items\ItemWaitlistReferenceHolder;
use App\Services\Items\ItemWaitlistResources;
use App\Services\Items\ItemWaitlists;
use App\Services\Items\ListedItems;
use App\Services\Items\PersonRecurringItemsInclude;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemList;
use App\Services\Items\RecurringItemMessages;
use App\Services\Items\RecurringItemMoments;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Items\RecurringItemPathResolver;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItemReceiptSentence;
use App\Services\Items\RecurringItemRecordResource;
use App\Services\Items\RecurringItemResources;
use App\Services\Items\RecurringItems;
use App\Services\Items\RecurringItemsReferenceHolder;
use App\Services\Items\RecurringItemStopSentences;
use App\Services\Items\RenewalCharges;
use App\Services\Items\Reports\ExpiredItemUnitsReport;
use App\Services\Items\Reports\IncludedUnitsReport;
use App\Services\Items\Reports\IncomeByItemReport;
use App\Services\Items\Reports\ItemsExpiringSoonReport;
use App\Services\Items\Reports\ItemUnitsByItemReport;
use App\Services\Items\Reports\RecurringItemsAt;
use App\Services\Items\Reports\RecurringItemsByStateReport;
use App\Services\Items\UnitStates;
use App\Services\Items\UnitStillToClear;
use App\Services\Items\UnitToClearReceivers;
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
 * It declares the contract {@see UnitOccupancy}, which units are held, and binds its stub with
 * `singletonIf()`, so the holdings part's own, bound with `singleton()` in its own service provider,
 * stands whichever runs first. It registers a term of an item in {@see QuotableThings}, under the type
 * of line `itemTerm`, declares the purpose an item's pictures are kept under, and resolves the path
 * parameters `itemId`, `itemPictureId` and `itemUnitId`. No column of its tables refers to a person, so
 * it holds nothing a merge moves.
 */
final class ItemsServiceProvider extends ServiceProvider
{
    /**
     * Bind the stub of the part's contract. Its items hold nothing between calls, so each is made where
     * it is asked for.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singletonIf(UnitOccupancy::class, NoUnitsHeld::class);
        $this->app->singleton(DonationReceipts::class);
        $this->app->singleton(ExpiredItemUnitsReport::class);
        $this->app->singleton(ExpiredItemsTaskList::class);
        $this->app->singleton(HeldUnits::class);
        $this->app->singleton(IncludedTerms::class);
        $this->app->singleton(IncludedUnits::class);
        $this->app->singleton(IncludedUnitsReport::class);
        $this->app->singleton(IncomeByItemReport::class);
        $this->app->singleton(ItemResources::class);
        $this->app->singleton(ItemAssignments::class);
        $this->app->singleton(ItemDonationOffers::class);
        $this->app->singleton(ItemPathResolver::class);
        $this->app->singleton(ItemPicturePathResolver::class);
        $this->app->singleton(ItemPictures::class);
        $this->app->singleton(ItemPurchaseType::class);
        $this->app->singleton(ItemPurchases::class);
        $this->app->singleton(ItemQuotes::class);
        $this->app->singleton(ItemUnitPathResolver::class);
        $this->app->singleton(ItemUnits::class);
        $this->app->singleton(ItemUnitsByItemReport::class);
        $this->app->singleton(ItemUnitsInclude::class);
        $this->app->singleton(ItemWaitlistResources::class);
        $this->app->singleton(ItemWaitlistEntriesInclude::class);
        $this->app->singleton(ItemWaitlistNotices::class);
        $this->app->singleton(ItemWaitlistPathResolver::class);
        $this->app->singleton(ItemWaitlistReader::class);
        $this->app->singleton(ItemWaitlistReferenceHolder::class);
        $this->app->singleton(ItemWaitlists::class);
        $this->app->singleton(Items::class);
        $this->app->singleton(ItemsExpiringSoonReport::class);
        $this->app->singleton(ListedItems::class);
        $this->app->singleton(NoUnitsHeld::class);
        $this->app->singleton(PersonRecurringItemsInclude::class);
        $this->app->singleton(RecurringItemResources::class);
        $this->app->singleton(RecurringItemDues::class);
        $this->app->singleton(RecurringItemList::class);
        $this->app->singleton(RecurringItemMessages::class);
        $this->app->singleton(RecurringItemMoments::class);
        $this->app->singleton(RecurringItemNotices::class);
        $this->app->singleton(RecurringItemPaidLines::class);
        $this->app->singleton(RecurringItemPathResolver::class);
        $this->app->singleton(RecurringItemReader::class);
        $this->app->singleton(RecurringItemReceiptSentence::class);
        $this->app->singleton(RecurringItemStopSentences::class);
        $this->app->singleton(RecurringItems::class);
        $this->app->singleton(RecurringItemsAt::class);
        $this->app->singleton(RecurringItemsByStateReport::class);
        $this->app->singleton(RecurringItemsReferenceHolder::class);
        $this->app->singleton(RenewalCharges::class);
        $this->app->singleton(UnitStates::class);
        $this->app->singleton(UnitStillToClear::class);
        $this->app->singleton(UnitToClearReceivers::class);
        $this->app->singleton(ItemRecordResource::class);
        $this->app->singleton(ItemUnitRecordResource::class);
        $this->app->singleton(ItemWaitlistEntryRecordResource::class);
        $this->app->singleton(RecurringItemRecordResource::class);
    }

    /**
     * Register an item's recurring price and its price paid once as things to quote, the pictures'
     * purpose, and the part's path parameters.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A place on a waiting list is named by its person and its extra service, a service held by its holder and the service.
        $recordNames->addNamedBy(ItemWaitlistEntry::class, $recordNames->joining(ItemWaitlistEntry::class, 'person_id', ' for ', 'item_id'));
        $recordNames->addNamedBy(RecurringItem::class, $recordNames->joining(RecurringItem::class, 'holder_person_id', ': ', 'item_id'));
        $recordNames->addThroughParent(ItemIncludedUnit::class, ItemPicture::class, ItemPrice::class, ItemUnit::class, ItemPurchase::class, ListedItem::class, RecurringItemPeriod::class, UnitRelease::class);
        $this->app->make(AuditRecordNames::class)->add(Item::class);
        $this->app->make(RecordIncludes::class)->add(ItemInclude::Units, fn (): RecordInclude => $this->app->make(ItemUnitsInclude::class));
        $things = $this->app->make(QuotableThings::class);
        $things->add(InvoiceLineType::ItemTerm, fn (QuoteAsk $ask): ?DueItem => $this->app->make(ItemQuotes::class)->dueItem($ask));
        $things->add(InvoiceLineType::Fee, fn (QuoteAsk $ask): ?DueItem => $this->app->make(ItemQuotes::class)->onceDueItem($ask));

        $this->app->make(FilePurposes::class)->declare(ItemPictures::purpose());

        $paths = $this->app->make(PathRecords::class);
        $paths->register('itemId', fn (): PathRecordResolver => $this->app->make(ItemPathResolver::class));
        $paths->registerResource(ItemRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(ItemRecordResource::class));
        $paths->register('itemPictureId', fn (): PathRecordResolver => $this->app->make(ItemPicturePathResolver::class));
        $paths->register('itemUnitId', fn (): PathRecordResolver => $this->app->make(ItemUnitPathResolver::class));
        $paths->registerResource(ItemUnitRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(ItemUnitRecordResource::class));
    }
}
