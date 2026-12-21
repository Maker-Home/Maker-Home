<?php

declare(strict_types=1);

namespace App\Console\Commands\Scheduling;

use App\Listeners\Scheduling\RecordSchedulerRuns;
use App\Services\Scheduling\BuiltInJobProcesses;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Hidden;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Runs one built-in job now, by hand, with the row every run gets (docs/design.md OPS-12, D163): what
 * `mh cron run-job` runs. Laravel's own `schedule:test` runs an event without the scheduled-task events
 * the run rows are written from ({@see RecordSchedulerRuns}); this fires them around the run, as a tick
 * does. The tick runs every built-in job through it, each in a process of its own
 * ({@see BuiltInJobProcesses}), so a job that dies takes only its own run with it. A job a person scheduled is not run here: it runs at its time, or is scheduled once through the
 * API.
 */
#[Signature('mh:scheduling:run-job
    {job : The key of a built-in job, as mh cron list shows it}')]
#[Description('Run one built-in scheduled job now, recording its run')]
#[Hidden]
final class RunBuiltInJobCommand extends Command
{
    /** The command's name, as the tick's events name it. */
    public const string NAME = 'mh:scheduling:run-job';

    /**
     * Run the job.
     *
     * @param  Schedule  $schedule  Laravel's schedule.
     * @param  ScheduledJobEvents  $rows  Tells a row's event from a built-in one.
     * @param  Dispatcher  $events  Fires the scheduled-task events.
     */
    public function handle(Schedule $schedule, ScheduledJobEvents $rows, Dispatcher $events): int
    {
        $key = (string) $this->argument('job');
        $event = $this->builtIn($schedule, $rows, $key);
        if ($event === null) {
            $this->error("No built-in job is named {$key}; mh cron list shows them.");

            return self::FAILURE;
        }
        $events->dispatch(new ScheduledTaskStarting($event));
        $started = microtime(true);
        try {
            $event->run($this->laravel);
        } catch (\Throwable $failure) {
            $events->dispatch(new ScheduledTaskFailed($event, $failure));
            $this->error("The job {$key} failed; its run row has the error.");

            return self::FAILURE;
        }
        $events->dispatch(new ScheduledTaskFinished($event, round(microtime(true) - $started, 2)));
        $this->info("The job {$key} ran.");

        return self::SUCCESS;
    }

    /**
     * The built-in event of a key.
     *
     * @param  Schedule  $schedule  Laravel's schedule.
     * @param  ScheduledJobEvents  $rows  Tells a row's event from a built-in one.
     * @param  string  $key  The job's key.
     */
    private function builtIn(Schedule $schedule, ScheduledJobEvents $rows, string $key): ?Event
    {
        foreach ($schedule->events() as $event) {
            if ($rows->rowOf($event) === null && BuiltInSchedule::keyOf($event) === $key) {
                return $event;
            }
        }

        return null;
    }
}
