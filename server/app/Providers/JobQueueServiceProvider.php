<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ActorContext;
use App\Contracts\PathRecordResolver;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Listeners\JobQueue\ActAsQueuedJob;
use App\Services\JobQueue\CountedFailedJobs;
use App\Services\JobQueue\JobQueueItemPathResolver;
use App\Services\JobQueue\JobQueueItems;
use App\Services\JobQueue\QueuePayloads;
use App\Services\JobQueue\StuckJobWatch;
use App\Services\Scheduling\StuckSchedulerRuns;
use App\Services\Settings\StoredSettings;
use App\Support\Api\PathRecords;
use App\Support\Hooks\HookQueue;
use App\Support\Payments\PaymentsQueue;
use App\Support\PublicIdGenerator;
use App\Support\SettingDeclaration;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Context\Repository as ContextRepository;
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
 * Every payload gets the queue's facts and bounds as it is made ({@see QueuePayloads}); a worker reads
 * the settings afresh as each job begins, so no job runs on a value older than itself and none sees one
 * change part way ({@see StoredSettings::refresh()}); a worker acts as each job while it runs
 * ({@see ActAsQueuedJob}); a job that fails for good keeps its attempts, and its
 * failure as a person may read it, in its failed row ({@see CountedFailedJobs}). The watch on stuck jobs runs every minute in the scheduler, not
 * on the queue it watches, and only reports; it also ends a scheduled run left running ({@see StuckSchedulerRuns}). `jobQueueItemId` is resolved here.
 */
final class JobQueueServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, and wrap Laravel's store of failed jobs.
     */
    #[\Override]
    public function register(): void
    {
        // Kept for the life of a process, while a worker gets a new Context for each job.
        $this->app->singleton(QueuePayloads::class, static fn (Application $app): QueuePayloads => new QueuePayloads(
            $app->make(PublicIdGenerator::class),
            $app->make(ActorContext::class),
            static fn (): ContextRepository => $app->make(ContextRepository::class),
        ));
        $this->app->singleton(JobQueueItems::class);
        // When each connection hands a claimed job to another worker, which judges a claim a killed worker left.
        $connections = config('queue.connections');
        $default = config('queue.default');
        $handOn = static fn (mixed $connection): int => is_array($connection) && is_int($connection['retry_after'] ?? null) ? $connection['retry_after'] : 0;
        $byQueue = [];
        foreach (is_array($connections) ? $connections : [] as $name => $connection) {
            if ($name !== $default && is_array($connection) && is_string($connection['queue'] ?? null)) {
                $byQueue[$connection['queue']] = $handOn($connection);
            }
        }
        $defaultHandOn = is_array($connections) && is_string($default) ? $handOn($connections[$default] ?? null) : 0;
        $this->app->when(JobQueueItems::class)->needs('$handOnSeconds')->give(static fn (): int => $defaultHandOn);
        $this->app->when(JobQueueItems::class)->needs('$handOnByQueue')->give(static fn (): array => $byQueue);
        // The queues the workers take from, as compose.yml tells them: the default connection's own, the
        // queues of webhook deliveries and of calls to a payment company, and each other connection's own.
        $defaultQueue = is_array($connections) && is_string($default) && is_string($connections[$default]['queue'] ?? null) ? $connections[$default]['queue'] : 'default';
        $served = array_values(array_unique([$defaultQueue, HookQueue::DELIVERIES, PaymentsQueue::PLUGIN_CALLS, ...array_map(strval(...), array_keys($byQueue))]));
        $this->app->when(JobQueueItems::class)->needs('$servedQueues')->give(static fn (): array => $served);
        $this->app->singleton(StuckJobWatch::class);
        $this->app->singleton(ActAsQueuedJob::class);
        $this->app->extend('queue.failer', static function (FailedJobProviderInterface $store): FailedJobProviderInterface {
            return $store instanceof DatabaseUuidFailedJobProvider ? new CountedFailedJobs($store) : $store;
        });
        $this->app->bindIf(FailedJobProviderInterface::class, fn (): FailedJobProviderInterface => $this->app->make('queue.failer'));
        $this->app->singleton(JobQueueItemPathResolver::class);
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
        ), SettingGroup::SysSettings);
        $this->app->make(SettingChecks::class)->add(StuckJobWatch::STUCK_AFTER_SETTING, SettingChecks::atLeast(1));

        Queue::createPayloadUsing(function (?string $connection, ?string $queue, array $payload): array {
            /** @var array<string, mixed> $payload */
            return $this->app->make(QueuePayloads::class)->additions($payload);
        });
        // Before any other listener of the job's start: a worker lives up to an hour, and a setting changed
        // in that time (the transport email goes by, named again before the old one is switched off) is what
        // the next job must run on.
        Event::listen(JobProcessing::class, function (): void {
            $this->app->make(StoredSettings::class)->refresh();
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
            // The same watch ends a scheduled run whose process ended before it did.
            $schedule->call(function (): void {
                $this->app->make(StuckJobWatch::class)->check();
                $this->app->make(StuckSchedulerRuns::class)->check();
            })->name('jobQueue.stuckJobWatch')->everyMinute()->withoutOverlapping();
        });
    }
}
