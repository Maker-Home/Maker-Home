<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Jobs\Services\OfferServiceUnits;
use App\Services\Services\ServiceWaitlistNotices;
use App\Services\Services\ServiceWaitlistPathResolver;
use App\Services\Services\ServiceWaitlistReferenceHolder;
use App\Support\Api\PathRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Services\ServiceWaitlistSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The waitlists of extra services (docs/design.md SVC-10, MSG-2): an entry for a person at a service, the
 * offer of a unit that frees, and the take that ends it.
 *
 * It resolves the path parameter `serviceWaitlistEntryId`, registers its holder of references to people for
 * a merge, declares its setting, the length of an offer, and its two notices, and runs `OfferServiceUnits`
 * every minute.
 */
final class ServiceWaitlistsServiceProvider extends ServiceProvider
{
    /**
     * Declare the part's path parameter, holder, setting, notices and job.
     */
    public function boot(): void
    {
        $this->app->make(PathRecords::class)->register('serviceWaitlistEntryId', fn (): PathRecordResolver => $this->app->make(ServiceWaitlistPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ServiceWaitlistReferenceHolder::class));

        foreach (ServiceWaitlistSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(ServiceWaitlistSettings::OFFER_SECONDS, SettingChecks::atLeast(ServiceWaitlistSettings::LEAST_OFFER_SECONDS));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ServiceWaitlistNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(SchedulableJobs::class)->register(OfferServiceUnits::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(OfferServiceUnits::class)->name(OfferServiceUnits::key())->everyMinute();
        });
    }
}
