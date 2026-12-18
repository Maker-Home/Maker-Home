<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\People\PersonInclude;
use App\Http\Controllers\Api\Affiliations\ListPersonAffiliations;
use App\Http\Controllers\Api\Affiliations\ReadAffiliationType;
use App\Http\Resources\People\Affiliation as AffiliationResource;
use App\Http\Resources\People\AffiliationType as AffiliationTypeResource;
use App\Jobs\People\AnnounceExpiringAffiliations;
use App\Models\People\Affiliation;
use App\Models\People\AffiliationType;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\People\AffiliationNotices;
use App\Services\People\AffiliationPathResolver;
use App\Services\People\AffiliationReferenceHolder;
use App\Services\People\AffiliationTypePathResolver;
use App\Services\People\PersonAffiliationsInclude;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The affiliations for a lower price (docs/design.md MEM-23, PAY-17, MEM-14): the affiliation types the
 * organization names, and the record that a person holds one, until the day it expires, which a
 * discount limited to it reads.
 *
 * It resolves `affiliationTypeId` and `affiliationId` in a path, adds the include `affiliations` to a person's read,
 * registers its holder of references to people, so a merge moves the affiliations that name a person, and
 * declares and schedules the notice before an affiliation expires. Its setting is the people part's.
 */
final class AffiliationsServiceProvider extends ServiceProvider
{
    /**
     * Add the resolvers, the include, the holder, the notice and its daily job.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // An affiliation is named by its person and its type.
        $recordNames->addNamedBy(Affiliation::class, $recordNames->joining(Affiliation::class, 'person_id', ': ', 'affiliation_type_id'));
        $this->app->make(AuditRecordNames::class)->add(AffiliationType::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('affiliationTypeId', fn (): PathRecordResolver => $this->app->make(AffiliationTypePathResolver::class));
        $paths->register('affiliationId', fn (): PathRecordResolver => $this->app->make(AffiliationPathResolver::class));
        $paths->registerResource('affiliationTypeId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'affiliationTypeId', AffiliationType::class, ReadAffiliationType::class, static fn (AffiliationType $type): AffiliationTypeResource => AffiliationTypeResource::of($type)));
        $paths->registerResource('affiliationId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'affiliationId', Affiliation::class, ListPersonAffiliations::class, fn (Affiliation $affiliation): ?AffiliationResource => $this->app->make(PersonAffiliationsInclude::class)->getResource($affiliation)));
        $this->app->make(RecordIncludes::class)->add(PersonInclude::Affiliations, fn (): RecordInclude => $this->app->make(PersonAffiliationsInclude::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AffiliationReferenceHolder::class));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (AffiliationNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceExpiringAffiliations::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceExpiringAffiliations::class)->name(AnnounceExpiringAffiliations::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
