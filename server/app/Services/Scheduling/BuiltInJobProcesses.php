<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Console\Commands\Scheduling\RunBuiltInJobCommand;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;

/**
 * Runs each built-in job of the tick in a process of its own, one after another (docs/design.md OPS-12,
 * D163).
 *
 * Why a process of its own: the tick runs every job that is due in turn, and Laravel runs a job's event
 * in the tick's own process. A job that dies there, of memory or of anything else, ends the tick, and
 * every job after it in the batch is lost that day, with its run never ended. In a process of its own a
 * job that dies takes only its own run with it, and the tick goes on to the next.
 *
 * Why in turn and not in the background: at midnight some forty jobs are due at once, and a process each
 * started together would load the host with forty copies of the application beside the workers. So each
 * process is waited for before the next starts, in the order the parts added their jobs, which is the
 * order the batch always had.
 *
 * Laravel runs only an event that runs a command in a process of its own. So in the tick, and only there,
 * each built-in event is paired with an event that runs {@see RunBuiltInJobCommand} for its key, in the
 * foreground, at the same moments, in the same time zone, under its own conditions, and the built-in event
 * itself is skipped there. The command finds the built-in event in its own process and runs it with the
 * run row a tick writes, and the built-in event's own guard against overlapping holds there. Elsewhere
 * (the list, the admin page, `mh cron run-job`) the schedule is the built-in events alone. A process's
 * output reaches the container's log as a row's run does ({@see ScheduledJobEvents}).
 *
 * The events paired are remembered for this process, so the run rows are written by the process that
 * runs the job and by no other.
 */
final class BuiltInJobProcesses
{
    /** What the description of a paired event begins with, before the job's key. */
    public const string DESCRIPTION_PREFIX = 'builtInJob:';

    /** @var \WeakMap<Event, true> Each event made here, that runs a built-in job in a process of its own and waits for it. */
    private \WeakMap $made;

    /** @var \WeakMap<Event, true> Each built-in event skipped here, since its own process runs it. */
    private \WeakMap $replaced;

    /** Whether a built-in event's skip is set aside while its paired event asks its own conditions. */
    private bool $askingOwnConditions = false;

    /**
     * @param  ScheduledJobEvents  $rows  Tells a row's event from a built-in one, and where a run's output goes.
     * @param  Application  $container  What an event's conditions are asked with.
     * @param  ?string  $processOutput  Where a job's process appends its output, as a row's run does; null to leave it to Laravel.
     */
    public function __construct(
        private readonly ScheduledJobEvents $rows,
        private readonly Application $container,
        private readonly ?string $processOutput = null,
    ) {
        $this->made = new \WeakMap;
        $this->replaced = new \WeakMap;
    }

    /**
     * Pair every built-in event of the schedule with one that runs it in a process of its own, and skip it.
     *
     * @param  Schedule  $schedule  Laravel's schedule, with every part's jobs added.
     */
    public function addTo(Schedule $schedule): void
    {
        foreach ($schedule->events() as $event) {
            if ($this->rows->rowOf($event) !== null || isset($this->made[$event]) || isset($this->replaced[$event])) {
                continue;
            }
            $key = BuiltInSchedule::keyOf($event);
            $paired = $schedule->command(RunBuiltInJobCommand::NAME, [$key])
                ->description(self::DESCRIPTION_PREFIX.$key)
                ->cron($event->expression)
                ->environments($event->environments)
                ->when(fn (): bool => $this->ownConditionsPass($event));
            if ($event->timezone !== null) {
                $paired->timezone($event->timezone);
            }
            if ($event->evenInMaintenanceMode) {
                $paired->evenInMaintenanceMode();
            }
            if ($event->evenWhenPaused) {
                $paired->evenWhenPaused();
            }
            if ($this->processOutput !== null) {
                $paired->appendOutputTo($this->processOutput);
            }
            $event->skip(fn (): bool => ! $this->askingOwnConditions);
            $this->made[$paired] = true;
            $this->replaced[$event] = true;
        }
    }

    /**
     * Whether an event was made here to run a built-in job in a process of its own.
     *
     * @param  Event  $event  An event of the schedule.
     */
    public function isPaired(Event $event): bool
    {
        return isset($this->made[$event]);
    }

    /**
     * Whether a built-in event is skipped here, since a process of its own runs it.
     *
     * @param  Event  $event  An event of the schedule.
     */
    public function isReplaced(Event $event): bool
    {
        return isset($this->replaced[$event]);
    }

    /**
     * Whether a built-in event's own conditions pass now, its skip here set aside.
     *
     * @param  Event  $event  The built-in event.
     */
    private function ownConditionsPass(Event $event): bool
    {
        $this->askingOwnConditions = true;
        try {
            return $event->filtersPass($this->container);
        } finally {
            $this->askingOwnConditions = false;
        }
    }
}
