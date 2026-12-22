<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Billing\DueItemSource;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Items\UnitOccupancy;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Ledger\ReceiptSentence;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Jobs\Items\AnnounceItemMoments;
use App\Jobs\Items\CoverIncludedItems;
use App\Models\Payments\Charge;
use App\Services\Includes\RecordIncludes;
use App\Services\Items\ExpiredItemsTaskList;
use App\Services\Items\HeldUnits;
use App\Services\Items\IncludedUnitsTable;
use App\Services\Items\PersonRecurringItemsInclude;
use App\Services\Items\RecurringItemDues;
use App\Services\Items\RecurringItemNotices;
use App\Services\Items\RecurringItemPaidLines;
use App\Services\Items\RecurringItemPathResolver;
use App\Services\Items\RecurringItemReader;
use App\Services\Items\RecurringItemReceiptSentence;
use App\Services\Items\RecurringItemRecordResource;
use App\Services\Items\RecurringItems;
use App\Services\Items\RecurringItemsReferenceHolder;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Ledger\ReceiptSentences;
use App\Support\Api\PathRecords;
use App\Support\Items\RecurringItemSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSequences;
use App\Support\Notifications\RecordNames;
use App\Support\Payments\BilledElsewhere;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Stubs\DueItemSources;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The holdings of extra items (docs/design.md SVC-2 to SVC-6, SVC-8, SVC-12, MSG-2, MIG-28): who holds a
 * item and who pays for it, its unit, its paid spans, and a unit found empty.
 *
 * It fulfils the items part's contract {@see UnitOccupancy} with {@see HeldUnits}, bound with `singleton()`,
 * so it stands over the default whichever service provider runs first. It registers the holdings as the
 * source of the types of line `itemTerm` and `donation` for the billing schedule, the handler of both that
 * records a paid span, what a payment's receipt says about a line `itemTerm` (how it is stopped),
 * who bills a holding for the charger, and what follows a charge of the origin `itemTaken`: a take whose
 * charge failed or was dropped is undone, and no recovery case is opened. It resolves the path parameter
 * `recurringItemId`, registers its holder of references to people for a merge, declares its setting, its
 * seven notices with the sequence that tells a holder to clear a unit (SVC-15), how a notice to a role names a holding, declares the task list of expired items with its
 * reader (QUE-3, SVC-6), runs `AnnounceItemMoments` daily, and runs `CoverIncludedItems` hourly, which
 * covers again the included holdings that fall due (SVC-11).
 */
final class RecurringItemsServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the contract of which units are held, and keep one answer to whether the included units are
     * there yet.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(UnitOccupancy::class, HeldUnits::class);
        $this->app->singleton(IncludedUnitsTable::class);
    }

    /**
     * Register with the billing schedule, the ledger and the charger, and declare the part's path
     * parameter with its record's answer, holder, setting, notices, task list and daily job.
     */
    public function boot(): void
    {
        $this->app->make(RecordIncludes::class)->add(PersonInclude::RecurringItems, fn (): RecordInclude => $this->app->make(PersonRecurringItemsInclude::class));
        $this->app->make(DueItemSources::class)->add('recurringItems', [InvoiceLineType::ItemTerm, InvoiceLineType::Donation], fn (): DueItemSource => $this->app->make(RecurringItemDues::class));
        foreach ([InvoiceLineType::ItemTerm, InvoiceLineType::Donation] as $type) {
            $this->app->make(PaidLineHandlers::class)->register($type, fn (): PaidLineHandler => $this->app->make(RecurringItemPaidLines::class));
        }
        $this->app->make(ReceiptSentences::class)->register(InvoiceLineType::ItemTerm, fn (): ReceiptSentence => $this->app->make(RecurringItemReceiptSentence::class));
        $this->app->make(BilledElsewhere::class)->add(InvoiceLineType::ItemTerm, fn (string $holdingId): bool => $this->app->make(RecurringItemReader::class)->find($holdingId)?->billed_by === MembershipBiller::ImportSource);
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::ItemTaken, function (Charge $charge): void {
            $this->app->make(RecurringItems::class)->undoFailedTakes($charge);
        });

        $this->app->make(PathRecords::class)->register('recurringItemId', fn (): PathRecordResolver => $this->app->make(RecurringItemPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(RecurringItemRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(RecurringItemRecordResource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(RecurringItemsReferenceHolder::class));

        foreach (RecurringItemSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::Financials);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (RecurringItemNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        foreach (RecurringItemNotices::sequences() as $sequence) {
            $this->app->make(NotificationSequences::class)->declare($sequence, SettingGroup::Financials);
        }
        $this->app->make(RecordNames::class)->add('recurringItemId', function (string $id): ?string {
            $reader = $this->app->make(RecurringItemReader::class);
            $holding = $reader->find($id);

            return $holding === null ? null : $reader->view($holding)->words();
        });
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::ExpiredItems, 'Expired services', [TaskListKey::ExpiredItems->startingRole()], fn (): TaskListReader => $this->app->make(ExpiredItemsTaskList::class)));

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceItemMoments::class)->daily();
            $schedule->job(CoverIncludedItems::class)->hourly();
        });
    }
}
