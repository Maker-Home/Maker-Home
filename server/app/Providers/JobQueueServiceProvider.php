<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Enums\SettingType;
use App\Listeners\JobQueue\ActAsQueuedJob;
use App\Services\JobQueue\CountedFailedJobs;
use App\Services\JobQueue\JobQueueItemPathResolver;
use App\Services\JobQueue\JobQueueItems;
use App\Services\JobQueue\QueuePayloads;
use App\Services\JobQueue\StuckJobWatch;
use App\Support\Api\PathRecords;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

/**
 * The job queue part (docs/design.md section 5.5, AUD-4, LOG-2, OPS-23): Laravel's queue on the
 * database, with what this system adds to every job.
 *
 * Every payload gets the queue's facts and bounds as it is made ({@see QueuePayloads}); a worker acts as
 * each job while it runs ({@see ActAsQueuedJob}); a job that fails for good keeps its attempts, and its
 * failure as a person may read it, in its failed row ({@see CountedFailedJobs}). The watch on stuck jobs runs every minute in the scheduler, not
 * on the queue it watches, and only reports. `jobQueueItemId` is resolved here.
 */
final class JobQueueServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, with how long a worker's claim on a job lasts, and wrap Laravel's store
     * of failed jobs.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(QueuePayloads::class);
        $this->app->singleton(JobQueueItems::class);
        $this->app->when(JobQueueItems::class)->needs('$claimLastsSeconds')->give(static fn (): int => (int) config('queue.connections.database.retry_after'));
        $this->app->singleton(StuckJobWatch::class);
        $this->app->singleton(ActAsQueuedJob::class);
        $this->app->extend('queue.failer', static function (FailedJobProviderInterface $store): FailedJobProviderInterface {
            return $store instanceof DatabaseUuidFailedJobProvider ? new CountedFailedJobs($store) : $store;
        });
        $this->app->bindIf(FailedJobProviderInterface::class, fn (): FailedJobProviderInterface => $this->app->make('queue.failer'));
    }

    /**
     * Declare the watch's setting, add the payload hook and the worker's listeners, resolve
     * `jobQueueItemId`, and schedule the watch.
     */
    public function boot(): void
    {
        $this->app->make(SettingDeclarations::class)->declare(new SettingDeclaration(
            StuckJobWatch::STUCK_AFTER_SETTING,
            SettingType::Integer,
            StuckJobWatch::DEFAULT_STUCK_AFTER_SECONDS,
        ));
        $this->app->make(SettingChecks::class)->add(StuckJobWatch::STUCK_AFTER_SETTING, SettingChecks::atLeast(1));

        Queue::createPayloadUsing(function (?string $connection, ?string $queue, array $payload): array {
            /** @var array<string, mixed> $payload */
            return $this->app->make(QueuePayloads::class)->additions($payload);
        });
        Event::listen(JobProcessing::class, [ActAsQueuedJob::class, 'starting']);
        Event::listen([JobProcessed::class, JobReleasedAfterException::class, JobFailed::class], [ActAsQueuedJob::class, 'ended']);
        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $uuid = $event->job->uuid();
            /** @var FailedJobProviderInterface $failer Laravel's store, wrapped where it is the database's. */
            $failer = $this->app->make('queue.failer');
            if (is_string($uuid) && $failer instanceof CountedFailedJobs) {
                $failer->note($uuid, $event->job->attempts(), $event->exception);
            }
        });

        $this->app->make(PathRecords::class)->register('jobQueueItemId', fn (): PathRecordResolver => $this->app->make(JobQueueItemPathResolver::class));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->call(function (): void {
                $this->app->make(StuckJobWatch::class)->check();
            })->name('jobQueue.stuckJobWatch')->everyMinute()->withoutOverlapping();
        });
    }
}
