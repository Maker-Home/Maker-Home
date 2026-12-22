<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Items\ItemInclude;
use App\Enums\SettingGroup;
use App\Jobs\Items\OfferItemUnits;
use App\Services\Includes\RecordIncludes;
use App\Services\Items\ItemWaitlistEntriesInclude;
use App\Services\Items\ItemWaitlistEntryRecordResource;
use App\Services\Items\ItemWaitlistNotices;
use App\Services\Items\ItemWaitlistPathResolver;
use App\Services\Items\ItemWaitlistReferenceHolder;
use App\Support\Api\PathRecords;
use App\Support\Items\ItemWaitlistSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The waitlists of extra items (docs/design.md SVC-10, MSG-2): an entry for a person at an item, the
 * offer of a unit that frees, and the take that ends it.
 *
 * It resolves the path parameter `itemWaitlistEntryId` and registers its record's answer, registers its holder of references to people for
 * a merge, declares its setting, the length of an offer, and its two notices, and runs `OfferItemUnits`
 * every minute.
 */
final class ItemWaitlistsServiceProvider extends ServiceProvider
{
    /**
     * Declare the part's path parameter with its record's answer, holder, setting, notices and job.
     */
    public function boot(): void
    {
        $this->app->make(RecordIncludes::class)->add(ItemInclude::WaitlistEntries, fn (): RecordInclude => $this->app->make(ItemWaitlistEntriesInclude::class));
        $this->app->make(PathRecords::class)->register('itemWaitlistEntryId', fn (): PathRecordResolver => $this->app->make(ItemWaitlistPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(ItemWaitlistEntryRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(ItemWaitlistEntryRecordResource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ItemWaitlistReferenceHolder::class));

        foreach (ItemWaitlistSettings::declarations() as $declaration) {
            $this->app->make(SettingDeclarations::class)->declare($declaration, SettingGroup::OpsSettings);
        }
        $this->app->make(SettingChecks::class)->add(ItemWaitlistSettings::OFFER_SECONDS, SettingChecks::atLeast(ItemWaitlistSettings::LEAST_OFFER_SECONDS));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ItemWaitlistNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(SchedulableJobs::class)->register(OfferItemUnits::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(OfferItemUnits::class)->name(OfferItemUnits::key())->everyMinute();
        });
    }
}
