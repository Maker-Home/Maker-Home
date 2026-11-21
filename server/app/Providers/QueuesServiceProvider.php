<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordAnswer;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\QueueKey;
use App\Jobs\Queues\PostQueueItems;
use App\Jobs\Queues\PostQueueSummaries;
use App\Listeners\Queues\MakeStartingQueues;
use App\Listeners\Queues\MarkFailedJobTries;
use App\Services\Integrations\PluginDependents;
use App\Services\Queues\QueueItemPathResolver;
use App\Services\Queues\QueueItemRecordAnswer;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueuePathResolver;
use App\Services\Queues\QueueRecordAnswer;
use App\Services\Queues\QueueSettings;
use App\Services\Queues\QueuesReferenceHolder;
use App\Services\Queues\QueueSummaries;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueSettingNames;
use App\Support\Queues\ReportedFaults;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The queues part (docs/design.md QUE-1 to QUE-4, LOG-5, SLK-6, D155): work that needs a person, each
 * item there because of a fact and gone when the fact changes, never stored.
 *
 * Each queue is declared by the part that owns its fact, from that part's own service provider, through
 * {@see QueueDeclarations}, which this part binds before any part boots. This part keeps what people set
 * on a queue (its roles and where it posts) and what they leave on an item (notes and takes); resolves
 * `queueKey` and `queueItemId`; declares its settings and the summary it posts; marks the report of a
 * queued job's failed try so that the job shows once ({@see ReportedFaults}); moves its takes and notes
 * in a merge; says which transports its posts go by, so none is switched off under them (INT-15); and
 * schedules the summaries, tried each hour and posted once a day, and the posts of new
 * items.
 */
final class QueuesServiceProvider extends ServiceProvider
{
    /**
     * Bind the declarations every part adds to, and the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(QueueDeclarations::class);
        $this->app->singleton(QueueSettings::class);
        $this->app->singleton(QueueItems::class);
        $this->app->singleton(QueueSummaries::class);
        $this->app->singleton(ReportedFaults::class);
    }

    /**
     * Declare the settings, the summary and the post of a new item, resolve the path parameters and answer
     * their records for the check of a write's `If-Match`, hold the
     * part's references to people for a merge, and register and schedule the two posting jobs.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (QueueSettingNames::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $this->app->make(SettingChecks::class)->add(QueueSettingNames::FAULT_HOURS, SettingChecks::atLeast(1));
        $this->app->make(SettingChecks::class)->add(QueueSettingNames::TAKE_SECONDS, SettingChecks::atLeast(1));
        $this->app->make(SettingChecks::class)->add(QueueSettingNames::POSTS_PER_RUN, SettingChecks::atLeast(1));

        $this->app->make(PathParameterSchemas::class)->declare('queueKey', 'The queue\'s key.', enum: QueueKey::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('queueKey', fn (): PathRecordResolver => $this->app->make(QueuePathResolver::class));
        $paths->register('queueItemId', fn (): PathRecordResolver => $this->app->make(QueueItemPathResolver::class));
        $paths->registerAnswer(QueueRecordAnswer::PARAMETER, fn (): PathRecordAnswer => $this->app->make(QueueRecordAnswer::class));
        $paths->registerAnswer(QueueItemRecordAnswer::PARAMETER, fn (): PathRecordAnswer => $this->app->make(QueueItemRecordAnswer::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(QueuesReferenceHolder::class));
        // After the starting roles, which the permissions part's service provider, read first, makes on the same events.
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], MakeStartingQueues::class);
        Event::listen(JobExceptionOccurred::class, MarkFailedJobTries::class);
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if ($handler instanceof Handler) {
                $handler->buildContextUsing(fn (\Throwable $failure): array => $this->app->make(ReportedFaults::class)->contextOf($failure));
            }
        });

        // Each post goes to the places people set on a queue, new work their transport takes on (INT-15, R213).
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            $queues = $plugin->recordId === null ? [] : $this->app->make(QueueSettings::class)->postingAt($plugin->recordId);

            return $queues === [] ? null : 'The queues '.implode(', ', $queues).' post to places at it; change where they post first.';
        });

        $catalogue = $this->app->make(NotificationCatalogue::class);
        $catalogue->declare(QueueSummaries::notification());
        $catalogue->declare(QueueSummaries::newItemNotification());
        $catalogue->declare(QueueSummaries::moreItemsNotification());

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(PostQueueSummaries::class);
        $jobs->register(PostQueueItems::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PostQueueSummaries::class)->name(PostQueueSummaries::key())->hourly();
            $schedule->job(PostQueueItems::class)->name(PostQueueItems::key())->everyMinute();
        });
    }
}
