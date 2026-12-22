<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\NoShows\NoShows;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Tasks\TaskListReader;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\NoShows\AnnounceRegistrationBlocksEnded;
use App\Models\NoShows\NoShowAppeal;
use App\Models\NoShows\RegistrationBlock;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\NoShows\BlockedRegistrationNotices;
use App\Services\NoShows\DecidingAdmin;
use App\Services\NoShows\NoShowAcknowledgments;
use App\Services\NoShows\NoShowAnnouncementsTable;
use App\Services\NoShows\NoShowAppealLinks;
use App\Services\NoShows\NoShowAppealNotices;
use App\Services\NoShows\NoShowAppealPathResolver;
use App\Services\NoShows\NoShowAppealRecordResource;
use App\Services\NoShows\NoShowAppealResources;
use App\Services\NoShows\NoShowAppeals;
use App\Services\NoShows\NoShowAppealsTable;
use App\Services\NoShows\NoShowAppealStatusService;
use App\Services\NoShows\NoShowExcuses;
use App\Services\NoShows\NoShowLadder;
use App\Services\NoShows\NoShowNotices;
use App\Services\NoShows\NoShowReferenceHolder;
use App\Services\NoShows\NoShowSettling;
use App\Services\NoShows\NoShowsTable;
use App\Services\NoShows\NoShowsTaskList;
use App\Services\NoShows\PersonNoShowHistory;
use App\Services\NoShows\PersonNoShowsInclude;
use App\Services\NoShows\PersonRegistrationBlocksInclude;
use App\Services\NoShows\RegistrationBlockDecisions;
use App\Services\NoShows\RegistrationBlockEndAnnouncements;
use App\Services\NoShows\RegistrationBlockNotices;
use App\Services\NoShows\RegistrationBlockPathResolver;
use App\Services\NoShows\RegistrationBlockReader;
use App\Services\NoShows\RegistrationBlockRecordResource;
use App\Services\NoShows\RegistrationBlockRecords;
use App\Services\NoShows\RegistrationBlockResources;
use App\Services\NoShows\RegistrationBlockTerms;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\NoShows\NoShowSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The no-show policy (docs/design.md EVT-21): the ladder of each person's no-shows, the block from
 * registering it calls for, which waits for an admin, the admin's decisions on it and on a no-show's
 * excuse, the appeals of no-shows (EVT-22) with the link that appeals one, the notices of a no-show that
 * counts, of a block approved and of one ended, of an appeal granted and of one declined, and the email to
 * an address refused for a block.
 *
 * It fulfils the contracts of the no-shows and of the blocks that hold, declares and checks the policy's
 * settings, resolves the path parameters `registrationBlockId` and `noShowAppealId`, answers for the link
 * of a no-show, registers its holder of references to people for a merge and the person fields of a block's trail, declares the board's task list of no-shows to
 * confirm and its notices, and schedules the daily job that tells of each block that ran out
 * ({@see AnnounceRegistrationBlocksEnded}).
 */
final class NoShowsServiceProvider extends ServiceProvider
{
    /**
     * Fulfil the part's contracts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(PersonRegistrationBlocksInclude::class);
        $this->app->singleton(NoShowsTable::class);
        $this->app->singleton(NoShowAppealsTable::class);
        $this->app->singleton(NoShows::class, NoShowLadder::class);
        $this->app->singleton(RegistrationBlocks::class, RegistrationBlockReader::class);
        $this->app->singleton(BlockedRegistrationNotices::class);
        $this->app->singleton(DecidingAdmin::class);
        $this->app->singleton(NoShowAcknowledgments::class);
        $this->app->singleton(NoShowAppealResources::class);
        $this->app->singleton(NoShowAppealLinks::class);
        $this->app->singleton(NoShowAppealNotices::class);
        $this->app->singleton(NoShowAppealPathResolver::class);
        $this->app->singleton(NoShowAppealStatusService::class);
        $this->app->singleton(NoShowAppeals::class);
        $this->app->singleton(NoShowExcuses::class);
        $this->app->singleton(NoShowLadder::class);
        $this->app->singleton(NoShowNotices::class);
        $this->app->singleton(NoShowReferenceHolder::class);
        $this->app->singleton(NoShowsTaskList::class);
        $this->app->singleton(PersonNoShowHistory::class);
        $this->app->singleton(PersonNoShowsInclude::class);
        $this->app->singleton(RegistrationBlockResources::class);
        $this->app->singleton(RegistrationBlockDecisions::class);
        $this->app->singleton(RegistrationBlockEndAnnouncements::class);
        $this->app->singleton(RegistrationBlockNotices::class);
        $this->app->singleton(RegistrationBlockPathResolver::class);
        $this->app->singleton(RegistrationBlockReader::class);
        $this->app->singleton(RegistrationBlockRecords::class);
        $this->app->singleton(RegistrationBlockTerms::class);
        $this->app->singleton(NoShowAnnouncementsTable::class);
        $this->app->singleton(NoShowAppealRecordResource::class);
        $this->app->singleton(NoShowSettling::class);
        $this->app->singleton(RegistrationBlockRecordResource::class);
    }

    /**
     * Declare the part's settings, path parameter, holder, task list, notices and job.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(NoShowAppeal::class, RegistrationBlock::class);
        $this->app->make(RecordIncludes::class)->add(PersonInclude::NoShows, fn (): RecordInclude => $this->app->make(PersonNoShowsInclude::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (NoShowSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Programs);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(NoShowSettings::WINDOW_DAYS, SettingChecks::atLeast(1));
        $checks->add(NoShowSettings::BLOCK_DAYS, NoShowSettings::blockDaysProblem(...));
        $checks->add(NoShowSettings::APPEAL_DAYS, SettingChecks::between(NoShowSettings::FEWEST_APPEAL_DAYS, NoShowSettings::MOST_APPEAL_DAYS));

        $this->app->make(PathRecords::class)->register('registrationBlockId', fn (): PathRecordResolver => $this->app->make(RegistrationBlockPathResolver::class));
        $this->app->make(PathRecords::class)->register('noShowAppealId', fn (): PathRecordResolver => $this->app->make(NoShowAppealPathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(RegistrationBlockRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(RegistrationBlockRecordResource::class));
        $this->app->make(PathRecords::class)->registerResource(NoShowAppealRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(NoShowAppealRecordResource::class));
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::NoShow, fn (string $id): ?LinkSubject => $this->app->make(NoShowAppealLinks::class)->subject($id));
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::NoShowAppeal, fn (string $id): bool => $this->app->make(NoShowAppealLinks::class)->stands($id));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(NoShowReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(RegistrationBlock::class);
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::NoShows, 'No-shows to confirm', [TaskListKey::NoShows->startingRole()], fn (): TaskListReader => $this->app->make(NoShowsTaskList::class)));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...NoShowNotices::entries(), ...RegistrationBlockNotices::entries(), ...BlockedRegistrationNotices::entries(), ...NoShowAppealNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(SchedulableJobs::class)->register(AnnounceRegistrationBlocksEnded::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceRegistrationBlocksEnded::class)->name(AnnounceRegistrationBlocksEnded::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
        $this->app->make(RecordIncludes::class)->add(PersonInclude::RegistrationBlocks, fn (): RecordInclude => $this->app->make(PersonRegistrationBlocksInclude::class));
    }
}
