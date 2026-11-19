<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\NoShows\NoShows;
use App\Contracts\NoShows\RegistrationBlocks;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Enums\Catalogue\QueueKey;
use App\Jobs\NoShows\AnnounceRegistrationBlocksEnded;
use App\Models\NoShows\RegistrationBlock;
use App\Services\NoShows\BlockedRegistrationNotices;
use App\Services\NoShows\NoShowLadder;
use App\Services\NoShows\NoShowNotices;
use App\Services\NoShows\NoShowReferenceHolder;
use App\Services\NoShows\NoShowsQueue;
use App\Services\NoShows\NoShowsTable;
use App\Services\NoShows\RegistrationBlockNotices;
use App\Services\NoShows\RegistrationBlockPathResolver;
use App\Services\NoShows\RegistrationBlockReader;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\NoShows\NoShowSettings;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The no-show policy (docs/design.md EVT-21): the ladder of each person's no-shows, the block from
 * registering it calls for, which waits for an admin, the admin's decisions on it and on a no-show's
 * excuse, the notices of a no-show that counts, of a block approved and of one ended, and the email to an
 * address refused for a block.
 *
 * It fulfils the contracts of the no-shows and of the blocks that hold, declares and checks the policy's
 * settings, resolves the path parameter `registrationBlockId`, registers its holder of references to
 * people for a merge and the person fields of a block's trail, declares the board's queue of no-shows to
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

        $this->app->make(PathRecords::class)->register('registrationBlockId', fn (): PathRecordResolver => $this->app->make(RegistrationBlockPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(NoShowReferenceHolder::class));
        $this->app->make(PersonFieldRecords::class)->add(RegistrationBlock::class);
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::NoShows, 'No-shows to confirm', [QueueKey::NoShows->startingRole()], fn (): QueueReader => $this->app->make(NoShowsQueue::class)));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach ([...NoShowNotices::entries(), ...RegistrationBlockNotices::entries(), ...BlockedRegistrationNotices::entries()] as $entry) {
            $catalogue->declare($entry);
        }

        $this->app->make(SchedulableJobs::class)->register(AnnounceRegistrationBlocksEnded::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(AnnounceRegistrationBlocksEnded::class)->name(AnnounceRegistrationBlocksEnded::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
