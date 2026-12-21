<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\DeferredStepScheduler;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Jobs\ListScheduledJobs;
use App\Http\Resources\Jobs\ScheduledJob;
use App\Jobs\Scheduling\PurgeSchedulerRuns;
use App\Jobs\Scheduling\RunDeferredSteps;
use App\Listeners\Scheduling\RecordSchedulerRuns;
use App\Models\Scheduling\ScheduledJob as ScheduledJobRecord;
use App\Services\Audit\AuditRecordNames;
use App\Services\Scheduling\BuiltInJobProcesses;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledDeferredSteps;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Scheduling\ScheduledJobPathResolver;
use App\Services\Scheduling\ScheduledJobResources;
use App\Services\Scheduling\ScheduledJobRunner;
use App\Services\Scheduling\ScheduledJobs;
use App\Services\Scheduling\SchedulerRuns;
use App\Services\Scheduling\StuckSchedulerRuns;
use App\Support\Api\LockedRowResource;
use App\Support\Api\PathRecords;
use App\Support\Api\ReadPermission;
use App\Support\Scheduling\JobParameterValue;
use App\Support\Scheduling\ProcessDetails;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The scheduling part (docs/design.md OPS-12, D163, D134, AUD-4): Laravel's scheduler with a row for every
 * run, and jobs a person schedules.
 *
 * It listens to Laravel's scheduled-task events for the run rows; registers the schedulable jobs of its
 * own; schedules the daily purge of run rows, which runs in the tick itself, so its run row is the
 * purge's own; adds every row of `scheduled_jobs` to the schedule each time it is built, in this
 * plugin's callback, so among the built-in jobs, each row in the background so that no row's run holds
 * up the jobs after it; in the tick, runs each built-in job in a process of its own ({@see BuiltInJobProcesses}); resolves `scheduledJobId`; and binds the scheduler of a migration's deferred
 * steps, so that they run as a one-off scheduled job at the next tick.
 */
final class SchedulingServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services, and the scheduler of deferred steps.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(SchedulableJobs::class);
        $this->app->singleton(ScheduledJobs::class);
        $this->app->singleton(SchedulerRuns::class);
        $this->app->singleton(ScheduledJobEvents::class);
        // Where the log is the container's output, a row's run in the background writes to the
        // container's own standard error, where that stream can be opened (it cannot on a host).
        $this->app->when(ScheduledJobEvents::class)->needs('$backgroundOutput')->give(static fn (): ?string => config('logging.default') === 'stdout' && is_writable(ScheduledJobEvents::CONTAINER_ERROR_STREAM) ? ScheduledJobEvents::CONTAINER_ERROR_STREAM : null);
        $this->app->singleton(BuiltInJobProcesses::class);
        $this->app->when(BuiltInJobProcesses::class)->needs('$processOutput')->give(static fn (): ?string => config('logging.default') === 'stdout' && is_writable(ScheduledJobEvents::CONTAINER_ERROR_STREAM) ? ScheduledJobEvents::CONTAINER_ERROR_STREAM : null);
        $this->app->singleton(StuckSchedulerRuns::class);
        $this->app->singleton(ScheduledJobRunner::class);
        $this->app->singleton(RecordSchedulerRuns::class);
        $this->app->singleton(ProcessDetails::class, static function (): ProcessDetails {
            $host = gethostname();
            $processId = getmypid();

            return new ProcessDetails(is_string($host) && $host !== '' ? $host : 'unknown', is_int($processId) ? $processId : 0);
        });
        $this->app->when(ScheduledDeferredSteps::class)->needs('$everyProcessFolder')->give(static fn (): string => database_path('migrations'));
        $this->app->singleton(DeferredStepScheduler::class, ScheduledDeferredSteps::class);
        $this->app->singleton(BuiltInSchedule::class);
        $this->app->singleton(JobParameterValue::class);
        $this->app->singleton(ScheduledJobResources::class);
        $this->app->singleton(ScheduledJobPathResolver::class);
    }

    /**
     * Register the part's schedulable jobs, its listeners, its path parameter with its record's answer,
     * and its schedule.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A scheduled job is named by its job.
        $recordNames->addNamedBy(ScheduledJobRecord::class, AuditRecordNames::each(static fn (ScheduledJobRecord $job): string => $job->job));
        $schedulable = $this->app->make(SchedulableJobs::class);
        $schedulable->register(PurgeSchedulerRuns::class);
        $schedulable->register(RunDeferredSteps::class);

        $paths = $this->app->make(PathRecords::class);
        $paths->register('scheduledJobId', fn (): PathRecordResolver => $this->app->make(ScheduledJobPathResolver::class));
        $paths->registerResource('scheduledJobId', fn (): PathRecordResource => new LockedRowResource($this->app->make(ReadPermission::class), 'scheduledJobId', ScheduledJobRecord::class, ListScheduledJobs::class, fn (ScheduledJobRecord $job): ScheduledJob => $this->app->make(ScheduledJobResources::class)->one($job)));

        Event::listen(ScheduledTaskStarting::class, [RecordSchedulerRuns::class, 'starting']);
        Event::listen(ScheduledTaskFinished::class, [RecordSchedulerRuns::class, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [RecordSchedulerRuns::class, 'failed']);
        Event::listen(ScheduledTaskSkipped::class, [RecordSchedulerRuns::class, 'skipped']);
        Event::listen(ScheduledBackgroundTaskFinished::class, [RecordSchedulerRuns::class, 'backgroundFinished']);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(PurgeSchedulerRuns::class)->name(PurgeSchedulerRuns::key())->daily();
            $this->app->make(ScheduledJobEvents::class)->addTo($schedule);
        });
        // In the tick alone, once every part has added its jobs, each built-in job runs in a process of its own.
        $this->app->booted(function (): void {
            if ($this->app->runningConsoleCommand('schedule:run')) {
                $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                    $this->app->make(BuiltInJobProcesses::class)->addTo($schedule);
                });
            }
        });
    }
}
