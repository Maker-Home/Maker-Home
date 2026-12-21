<?php

declare(strict_types=1);

namespace App\Listeners\Scheduling;

use App\Enums\Scheduling\Schedule;
use App\Services\Scheduling\BuiltInJobProcesses;
use App\Services\Scheduling\BuiltInSchedule;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Scheduling\ScheduledJobRunner;
use App\Services\Scheduling\SchedulerRuns;
use App\Support\Database\DatabaseFailure;
use App\Support\System\AlertHandler;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
use Psr\Log\LoggerInterface;

/**
 * Writes the scheduler's row for every run from Laravel's scheduled-task events (docs/design.md OPS-12,
 * D163): one instance per process, bound as a singleton, since a run's start and end are two events.
 *
 * In the tick each built-in job runs in a process of its own, which writes its row; the tick's event that
 * starts that process writes none ({@see BuiltInJobProcesses}). A built-in job's run starts as its event starts and ends as it finishes or fails; one that runs in the
 * background is ended by the process that finishes it. A run that Laravel does not start because the run
 * before still holds its lock is one skipped row. A built-in run that ends with an error code is also
 * reported at error, so the fault reaches the system faults list. A job a person scheduled writes its own run row, in the
 * process that runs it ({@see ScheduledJobRunner}), so here only its skip is
 * written, and not for a one-off row, whose time comes once: a one-off still running is not due again.
 */
final class RecordSchedulerRuns
{
    /** @var \WeakMap<Event, int> The row of each built-in run started in this process. */
    private \WeakMap $started;

    /**
     * @param  SchedulerRuns  $runs  The run rows.
     * @param  ScheduledJobEvents  $rows  Tells a row's event from a built-in one.
     * @param  LoggerInterface  $log  Reports a run that ended with an error code.
     * @param  BuiltInJobProcesses  $processes  Tells the tick's event that runs a built-in job in a process of its own, whose run that process records.
     */
    public function __construct(
        private readonly SchedulerRuns $runs,
        private readonly ScheduledJobEvents $rows,
        private readonly LoggerInterface $log,
        private readonly BuiltInJobProcesses $processes,
    ) {
        $this->started = new \WeakMap;
    }

    /**
     * A run starts.
     *
     * @param  ScheduledTaskStarting  $event  Laravel's event.
     */
    public function starting(ScheduledTaskStarting $event): void
    {
        if ($this->rows->rowOf($event->task) !== null || $this->processes->isPaired($event->task)) {
            return;
        }
        $this->started[$event->task] = $this->runs->start(BuiltInSchedule::keyOf($event->task));
    }

    /**
     * A run has finished, or was found overlapping as it began, or went to the background.
     *
     * @param  ScheduledTaskFinished  $event  Laravel's event.
     */
    public function finished(ScheduledTaskFinished $event): void
    {
        $task = $event->task;
        if ($this->rows->rowOf($task) !== null) {
            if ($task->skippedBecauseOverlapping) {
                $this->skippedRow($task);
            }

            return;
        }
        $runId = $this->started[$task] ?? null;
        if ($runId === null) {
            return;
        }
        if ($task->skippedBecauseOverlapping) {
            $this->runs->markSkipped($runId);
        } elseif (! $task->runInBackground) {
            $this->runs->finish($runId, $this->reported($task));
        }
    }

    /**
     * A run threw.
     *
     * @param  ScheduledTaskFailed  $event  Laravel's event.
     */
    public function failed(ScheduledTaskFailed $event): void
    {
        $runId = $this->started[$event->task] ?? null;
        if ($runId !== null) {
            $this->runs->finish($runId, DatabaseFailure::describe($event->exception));
        }
    }

    /**
     * Laravel did not start a run.
     *
     * @param  ScheduledTaskSkipped  $event  Laravel's event.
     */
    public function skipped(ScheduledTaskSkipped $event): void
    {
        $task = $event->task;
        if ($event->reason !== ScheduledTaskSkipReason::ConditionNotMet || ! $task->withoutOverlapping || $this->processes->isReplaced($task) || ! $task->mutex->exists($task)) {
            return;
        }
        if ($this->rows->rowOf($task) !== null) {
            $this->skippedRow($task);

            return;
        }
        $this->runs->skipped(BuiltInSchedule::keyOf($task));
    }

    /**
     * A built-in run in the background has finished, in the process that finishes it.
     *
     * @param  ScheduledBackgroundTaskFinished  $event  Laravel's event.
     */
    public function backgroundFinished(ScheduledBackgroundTaskFinished $event): void
    {
        $task = $event->task;
        if ($this->rows->rowOf($task) !== null) {
            return;
        }
        $this->runs->finishInBackground(BuiltInSchedule::keyOf($task), $this->reported($task));
    }

    /**
     * The error of a built-in run that ended with a code other than 0, reported at error so the system
     * faults list holds it as that line (a run that threw is reported by Laravel's handler); null for
     * a run that succeeded.
     *
     * @param  Event  $task  The event.
     */
    private function reported(Event $task): ?string
    {
        $error = self::exitError($task);
        if ($error !== null) {
            $this->log->error('A scheduled job failed', ['job' => BuiltInSchedule::keyOf($task), AlertHandler::ABOUT => 'job '.BuiltInSchedule::keyOf($task), 'error' => $error]);
        }

        return $error;
    }

    /**
     * The skipped row of a job a person scheduled, unless it is a one-off.
     *
     * @param  Event  $task  The row's event.
     */
    private function skippedRow(Event $task): void
    {
        $row = $this->rows->rowOf($task);
        if ($row !== null && $row->schedule !== Schedule::Once) {
            $this->runs->skipped($row->job, $row->public_id);
        }
    }

    /**
     * The error of a command that exited with a code other than 0; null for success, and for a closure or
     * a queued job, which has no exit code.
     *
     * @param  Event  $task  The event.
     */
    private static function exitError(Event $task): ?string
    {
        $code = $task->exitCode;

        return $code === null || (int) $code === 0 ? null : 'It exited with code '.(int) $code.'.';
    }
}
