<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Http\Controllers\Api\Announcements\ReadAnnouncement;
use App\Http\Resources\Announcements\Announcement as AnnouncementResource;
use App\Jobs\Announcements\KeepPins;
use App\Models\Announcements\Announcement;
use App\Models\Announcements\AnnouncementPin;
use App\Models\Announcements\PinnedDestination;
use App\Services\Announcements\AnnouncementList;
use App\Services\Announcements\AnnouncementPathResolver;
use App\Services\Announcements\AnnouncementReferenceHolder;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Announcements\AnnouncementResources;
use App\Services\Announcements\PinStates;
use App\Services\Announcements\PinSync;
use App\Services\Audit\AuditRecordNames;
use App\Support\Api\Caller;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The announcements part (docs/design.md MSG-12): a title and a body shown on the homes from its start to its
 * end, sent once beyond them at its start by one broadcast where that is ticked.
 *
 * It resolves the path parameter `announcementId`, and answers an announcement as its read gives it for the
 * check of a write's `If-Match`, by the read's one rule of who reads which, to a caller signed in, which
 * every writer is; registers its references to people for a merge; and schedules each minute the job that
 * keeps the announcements in their pinned destinations. Its operations are in `routes/api/announcements.php`.
 */
final class AnnouncementsServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AnnouncementResources::class);
        $this->app->singleton(AnnouncementRepository::class);
        $this->app->singleton(AnnouncementList::class);
        $this->app->singleton(AnnouncementPathResolver::class);
        $this->app->singleton(AnnouncementReferenceHolder::class);
        $this->app->singleton(PinSync::class);
        $this->app->singleton(PinStates::class);
    }

    /**
     * Declare the path parameter, its record's answer, the references and the job.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(AnnouncementPin::class, PinnedDestination::class);
        $this->app->make(AuditRecordNames::class)->add(Announcement::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('announcementId', fn (): PathRecordResolver => $this->app->make(AnnouncementPathResolver::class));
        $paths->registerResource('announcementId', fn (): PathRecordResource => new LockedRowResource(
            $this->app->make(ReadPermission::class),
            'announcementId',
            Announcement::class,
            ReadAnnouncement::class,
            function (Announcement $announcement, Caller $caller): ?AnnouncementResource {
                $resources = $this->app->make(AnnouncementResources::class);
                $readsAll = $resources->readsAll($caller);

                return $resources->reads($announcement, ! $caller->isNobody(), $readsAll) ? $resources->of([$announcement], $caller, $readsAll)[0] : null;
            },
        ));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AnnouncementReferenceHolder::class));

        $this->app->make(SchedulableJobs::class)->register(KeepPins::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(KeepPins::class)->name(KeepPins::key())->everyMinute();
        });
    }
}
