<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Catalogue\QueueKey;
use App\Jobs\Queues\PostQueueItems;
use App\Jobs\Queues\PostQueueSummaries;
use App\Listeners\Queues\MakeStartingQueues;
use App\Services\Queues\QueueItemPathResolver;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueuePathResolver;
use App\Services\Queues\QueueSettings;
use App\Services\Queues\QueuesReferenceHolder;
use App\Services\Queues\QueueSummaries;
use App\Support\Api\PathRecords;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueSettingNames;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\NoPendingMigrations;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The queues part (docs/design.md QUE-1 to QUE-4, LOG-5, SLK-6, D155): work that needs a person, each
 * item there because of a fact and gone when the fact changes, never stored.
 *
 * Each queue is declared by the part that owns its fact, from that part's own service provider, through
 * {@see QueueDeclarations}, which this part binds before any part boots. This part keeps what people set
 * on a queue (its roles and where it posts) and what they leave on an item (notes and takes); resolves
 * `queueKey` and `queueItemId`; declares its settings and the summary it posts; moves its takes and notes
 * in a merge; and schedules the daily summaries.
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
    }

    /**
     * Declare the settings, the summary and the post of a new item, resolve the path parameters, hold the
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

        $this->app->make(PathParameterSchemas::class)->declare('queueKey', 'The queue\'s key.', enum: QueueKey::class);
        $paths = $this->app->make(PathRecords::class);
        $paths->register('queueKey', fn (): PathRecordResolver => $this->app->make(QueuePathResolver::class));
        $paths->register('queueItemId', fn (): PathRecordResolver => $this->app->make(QueueItemPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(QueuesReferenceHolder::class));
        // After the starting roles, which the permissions part's provider, read first, makes on the same events.
        Event::listen([MigrationsEnded::class, NoPendingMigrations::class], MakeStartingQueues::class);

        $catalogue = $this->app->make(NotificationCatalogue::class);
        $catalogue->declare(QueueSummaries::notification());
        $catalogue->declare(QueueSummaries::newItemNotification());

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(PostQueueSummaries::class);
        $jobs->register(PostQueueItems::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(PostQueueSummaries::class)->name(PostQueueSummaries::key())->daily();
            $schedule->job(PostQueueItems::class)->name(PostQueueItems::key())->everyMinute();
        });
    }
}
