<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\NoShows\NoShows;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Controllers\Api\NoShows\ReadNoShowAppeal;
use App\Http\Controllers\Api\NoShows\ReadRegistrationBlock;
use App\Http\Resources\NoShows\NoShowAppeal as NoShowAppealAnswer;
use App\Http\Resources\NoShows\RegistrationBlock as RegistrationBlockAnswer;
use App\Jobs\NoShows\AnnounceRegistrationBlocksEnded;
use App\Models\NoShows\NoShowAppeal;
use App\Models\NoShows\RegistrationBlock;
use App\Services\NoShows\BlockedRegistrationNotices;
use App\Services\NoShows\NoShowAppealAnswers;
use App\Services\NoShows\NoShowAppealLinks;
use App\Services\NoShows\NoShowAppealNotices;
use App\Services\NoShows\NoShowAppealPathResolver;
use App\Services\NoShows\NoShowAppealsTable;
use App\Services\NoShows\NoShowLadder;
use App\Services\NoShows\NoShowNotices;
use App\Services\NoShows\NoShowReferenceHolder;
use App\Services\NoShows\NoShowsQueue;
use App\Services\NoShows\NoShowsTable;
use App\Services\NoShows\RegistrationBlockAnswers;
use App\Services\NoShows\RegistrationBlockNotices;
use App\Services\NoShows\RegistrationBlockPathResolver;
use App\Services\NoShows\RegistrationBlockReader;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\LockedRowAnswer;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Audit\PersonFieldRecords;
use App\Support\NoShows\NoShowSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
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
 * of a no-show, registers its holder of references to people for a merge and the person fields of a block's trail, declares the board's queue of no-shows to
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
        $this->app->singleton(NoShowsTable::class);
        $this->app->singleton(NoShowAppealsTable::class);
        $this->app->singleton(NoShows::class, NoShowLadder::class);
        $this->app->singleton(RegistrationBlocks::class, RegistrationBlockReader::class);
    }

    /**
     * Declare the part's settings, path parameter, holder, queue, notices and job.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (NoShowSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(NoShowSettings::WINDOW_DAYS, SettingChecks::atLeast(1));
        $checks->add(NoShowSettings::BLOCK_DAYS, NoShowSettings::blockDaysProblem(...));
        $checks->add(NoShowSettings::APPEAL_DAYS, SettingChecks::between(NoShowSettings::FEWEST_APPEAL_DAYS, NoShowSettings::MOST_APPEAL_DAYS));

        $this->app->make(PathRecords::class)->register('registrationBlockId', fn (): PathRecordResolver => $this->app->make(RegistrationBlockPathResolver::class));
        $this->app->make(PathRecords::class)->register('noShowAppealId', fn (): PathRecordResolver => $this->app->make(NoShowAppealPathResolver::class));
        $this->app->make(PathRecords::class)->registerAnswer('registrationBlockId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'registrationBlockId', RegistrationBlock::class, ReadRegistrationBlock::class, fn (RegistrationBlock $block): RegistrationBlockAnswer => $this->app->make(RegistrationBlockAnswers::class)->of([$block])[0]));
        $this->app->make(PathRecords::class)->registerAnswer('noShowAppealId', fn (): PathRecordAnswer => new LockedRowAnswer($this->app->make(ReadPermission::class), 'noShowAppealId', NoShowAppeal::class, ReadNoShowAppeal::class, fn (NoShowAppeal $appeal): NoShowAppealAnswer => $this->app->make(NoShowAppealAnswers::class)->of($appeal)));
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::NoShow, fn (string $id): ?LinkSubject => $this->app->make(NoShowAppealLinks::class)->subject($id));
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::NoShowAppeal, fn (string $id): bool => $this->app->make(NoShowAppealLinks::class)->stands($id));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(NoShowReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(RegistrationBlock::class);
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::NoShows, 'No-shows to confirm', [QueueKey::NoShows->startingRole()], fn (): QueueReader => $this->app->make(NoShowsQueue::class)));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...NoShowNotices::entries(), ...RegistrationBlockNotices::entries(), ...BlockedRegistrationNotices::entries(), ...NoShowAppealNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(SchedulableJobs::class)->register(AnnounceRegistrationBlocksEnded::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceRegistrationBlocksEnded::class)->name(AnnounceRegistrationBlocksEnded::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
