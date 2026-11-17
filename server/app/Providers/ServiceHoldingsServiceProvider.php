<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Billing\DueItemSource;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\LeavingSource;
use App\Contracts\Queues\QueueReader;
use App\Contracts\Services\UnitOccupancy;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Queues\HeldType;
use App\Jobs\Services\AnnounceServiceMoments;
use App\Models\Payments\Charge;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Queues\Facts\LeavingSources;
use App\Services\Services\ExpiredServicesQueue;
use App\Services\Services\HeldUnits;
use App\Services\Services\LeavingUnits;
use App\Services\Services\ServiceHoldingDues;
use App\Services\Services\ServiceHoldingNotices;
use App\Services\Services\ServiceHoldingPaidLines;
use App\Services\Services\ServiceHoldingPathResolver;
use App\Services\Services\ServiceHoldingReader;
use App\Services\Services\ServiceHoldings;
use App\Services\Services\ServiceHoldingsReferenceHolder;
use App\Support\Api\PathRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\Payments\BilledElsewhere;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Seams\DueItemSources;
use App\Support\Services\ServiceHoldingSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The holdings of extra services (docs/design.md SVC-2 to SVC-6, SVC-8, SVC-12, MSG-2, MIG-28): who holds a
 * service and who pays for it, its unit, its paid spans, and a unit found empty.
 *
 * It fulfils the services part's seam {@see UnitOccupancy} with {@see HeldUnits}, bound with `singleton()`,
 * so it stands over the default whichever service provider runs first. It registers the holdings as the
 * source of the type of line `serviceTerm` for the billing schedule, the handler that records a paid span,
 * who bills a holding for the charger, and what follows a charge of the origin `serviceTaken`: a take whose
 * charge failed or was dropped is undone, and no recovery case is opened. It resolves the path parameter
 * `serviceHoldingId`, registers its holder of references to people for a merge, declares its setting, its
 * five notices and how a notice to a role names a holding, declares the queue of expired services with its
 * reader (QUE-3, SVC-6), and runs `AnnounceServiceMoments` daily.
 */
final class ServiceHoldingsServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the seam of which units are held.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(UnitOccupancy::class, HeldUnits::class);
    }

    /**
     * Register with the billing schedule, the ledger and the charger, and declare the part's path
     * parameter, holder, setting, notices, queue and daily job.
     */
    public function boot(): void
    {
        $this->app->make(DueItemSources::class)->add('serviceHoldings', [InvoiceLineType::ServiceTerm], fn (): DueItemSource => $this->app->make(ServiceHoldingDues::class));
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::ServiceTerm, fn (): PaidLineHandler => $this->app->make(ServiceHoldingPaidLines::class));
        $this->app->make(BilledElsewhere::class)->add(InvoiceLineType::ServiceTerm, fn (string $holdingId): bool => $this->app->make(ServiceHoldingReader::class)->find($holdingId)?->billed_by === MembershipBiller::ImportSource);
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::ServiceTaken, function (Charge $charge): void {
            $this->app->make(ServiceHoldings::class)->undoFailedTakes($charge);
        });

        $this->app->make(PathRecords::class)->register('serviceHoldingId', fn (): PathRecordResolver => $this->app->make(ServiceHoldingPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ServiceHoldingsReferenceHolder::class));
        $this->app->make(LeavingSources::class)->add(HeldType::Unit, fn (): LeavingSource => $this->app->make(LeavingUnits::class));

        foreach (ServiceHoldingSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration);
            $this->app->make(SettingChecks::class)->add($declaration->name, SettingChecks::atLeast(1));
        }
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ServiceHoldingNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(RecordNames::class)->add('serviceHoldingId', function (string $id): ?string {
            $reader = $this->app->make(ServiceHoldingReader::class);
            $holding = $reader->find($id);

            return $holding === null ? null : $reader->view($holding)->words();
        });
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::ExpiredServices, 'Expired services', [QueueKey::ExpiredServices->startingRole()], fn (): QueueReader => $this->app->make(ExpiredServicesQueue::class)));

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceServiceMoments::class)->daily();
        });
    }
}
