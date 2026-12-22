<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SettingGroup;
use App\Http\Controllers\Api\TeachingOffers\ListPersonTeachingOffers;
use App\Http\Resources\TeachingOffers\TeachingOffer as TeachingOfferResource;
use App\Jobs\TeachingOffers\AnnounceTeacherNeeded;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Audit\AuditRecordNames;
use App\Services\TeachingOffers\InstructorOfTeachingOffer;
use App\Services\TeachingOffers\InstructorsOfTeacherNeeded;
use App\Services\TeachingOffers\NeedsTeacherTaskList;
use App\Services\TeachingOffers\TeacherNeededAnnouncements;
use App\Services\TeachingOffers\TeacherNeededDestinations;
use App\Services\TeachingOffers\TeacherNeededValues;
use App\Services\TeachingOffers\TeacherNeededWarning;
use App\Services\TeachingOffers\TeacherNeeds;
use App\Services\TeachingOffers\TeachingOfferLists;
use App\Services\TeachingOffers\TeachingOfferNotices;
use App\Services\TeachingOffers\TeachingOfferPathResolver;
use App\Services\TeachingOffers\TeachingOfferReader;
use App\Services\TeachingOffers\TeachingOfferReferenceHolder;
use App\Services\TeachingOffers\TeachingOfferResources;
use App\Services\TeachingOffers\TeachingOffers;
use App\Services\TeachingOffers\TeachingOffersTaskList;
use App\Services\TeachingOffers\TeachingOfferTables;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\RecordNames;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use App\Support\TeachingOffers\TeachingOfferSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Offers to teach (docs/design.md EVT-18, W-51): a program that people want and that has no class coming,
 * and a class that is coming with no instructor, need a teacher; the program's instructors are told, one
 * offers, and an admin who manages events accepts or declines.
 *
 * It keeps one answer of whether the offers' table is there yet, resolves the path parameter
 * `teachingOfferId`, registers its holder of references to people for a merge, names an offer in a notice
 * to a role by its program, declares the setting of the warning days with its check, the events role's
 * task lists of what needs a teacher and of offers to teach, the six notices, and the hourly job that
 * announces what needs a teacher.
 */
final class TeachingOffersServiceProvider extends ServiceProvider
{
    /**
     * Keep one answer of whether the table is there.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(TeachingOfferTables::class);
        $this->app->singleton(InstructorOfTeachingOffer::class);
        $this->app->singleton(InstructorsOfTeacherNeeded::class);
        $this->app->singleton(NeedsTeacherTaskList::class);
        $this->app->singleton(TeacherNeededAnnouncements::class);
        $this->app->singleton(TeacherNeededDestinations::class);
        $this->app->singleton(TeacherNeededValues::class);
        $this->app->singleton(TeacherNeededWarning::class);
        $this->app->singleton(TeacherNeeds::class);
        $this->app->singleton(TeachingOfferResources::class);
        $this->app->singleton(TeachingOfferLists::class);
        $this->app->singleton(TeachingOfferPathResolver::class);
        $this->app->singleton(TeachingOfferReader::class);
        $this->app->singleton(TeachingOfferReferenceHolder::class);
        $this->app->singleton(TeachingOffers::class);
        $this->app->singleton(TeachingOffersTaskList::class);
    }

    /**
     * Declare the part's path parameter with its record's answer, holder, names, setting, task lists, notices and job.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // An offer is named by its person and its program.
        $recordNames->addNamedBy(TeachingOffer::class, $recordNames->joining(TeachingOffer::class, 'person_id', ' for ', 'program_id'));
        $this->app->make(PathRecords::class)->register('teachingOfferId', fn (): PathRecordResolver => $this->app->make(TeachingOfferPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource('teachingOfferId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'teachingOfferId', TeachingOffer::class, ListPersonTeachingOffers::class, fn (TeachingOffer $offer): TeachingOfferResource => $this->app->make(TeachingOfferResources::class)->of([$offer])[0]));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(TeachingOfferReferenceHolder::class));
        $this->app->make(RecordNames::class)->add('teachingOfferId', fn (string $id): ?string => $this->app->make(TeachingOfferReader::class)->programNameOf($id));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (TeachingOfferSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $this->app->make(SettingChecks::class)->add(TeachingOfferSettings::WARNING_DAYS, SettingChecks::atLeast(1));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::NeedsTeacher, 'Needs a teacher', [TaskListKey::NeedsTeacher->startingRole()], fn (): TaskListReader => $this->app->make(NeedsTeacherTaskList::class)));
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::TeachingOffers, 'Offers to teach', [TaskListKey::TeachingOffers->startingRole()], fn (): TaskListReader => $this->app->make(TeachingOffersTaskList::class)));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...TeachingOfferNotices::entries(), TeacherNeededWarning::entry()] as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(AnnounceTeacherNeeded::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(AnnounceTeacherNeeded::class)->name(AnnounceTeacherNeeded::key())->hourly();
        });
    }
}
