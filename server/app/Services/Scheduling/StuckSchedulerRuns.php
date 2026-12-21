<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Support\System\AlertHandler;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The watch on stuck scheduled runs (docs/design.md OPS-12): a run row still `running` past its limit
 * belongs to a process that ended before the run did, since a run that ends, well or not, ends its row. It
 * is ended as `failed` with the words {@see ERROR}, so the scheduled jobs page and the count of failed
 * runs say so, and reported once at error, so the fault reaches the system faults list. The watch on
 * stuck jobs runs it every minute.
 *
 * A run's limit is the time its job's event keeps its guard against overlapping, where the schedule
 * declares one (a row's event keeps it for one period of its schedule), else {@see DEFAULT_MINUTES}.
 * Only one check ends a row, since the row is ended only while it is still running, so the report is
 * made once.
 */
final readonly class StuckSchedulerRuns
{
    /** The limit of a run whose event declares none, in minutes: an hour. */
    public const int DEFAULT_MINUTES = 60;

    /** What the row of a run ended so says. */
    public const string ERROR = 'Its process ended before the run did.';

    /**
     * @param  Schedule  $schedule  Laravel's schedule, which says each job's limit.
     * @param  ScheduledJobEvents  $rows  Tells a row's event from a built-in one.
     * @param  BuiltInJobProcesses  $processes  Tells the tick's event that only starts a built-in job's process.
     * @param  SchedulerRuns  $runs  The run rows.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  Where the report goes.
     */
    public function __construct(
        private Schedule $schedule,
        private ScheduledJobEvents $rows,
        private BuiltInJobProcesses $processes,
        private SchedulerRuns $runs,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * End and report each run past its limit.
     *
     * @return int How many were ended now.
     */
    public function check(): int
    {
        $running = $this->runs->running();
        if ($running === []) {
            return 0;
        }
        [$byJob, $byRow] = $this->limits();
        $now = CarbonImmutable::instance($this->clock->now());
        $ended = 0;
        foreach ($running as $run) {
            $minutes = $run['scheduledJobId'] === null ? $byJob[$run['job']] ?? self::DEFAULT_MINUTES : $byRow[$run['scheduledJobId']] ?? self::DEFAULT_MINUTES;
            if ($run['startedAt']->addMinutes($minutes)->greaterThan($now) || ! $this->runs->finish($run['id'], self::ERROR)) {
                continue;
            }
            $this->log->error('A scheduled run was left running by a process that ended', [
                'job' => $run['job'],
                'scheduledJobId' => $run['scheduledJobId'],
                'startedAt' => $run['startedAt']->utc()->format(DATE_ATOM),
                'allowedMinutes' => $minutes,
                AlertHandler::ABOUT => 'job '.$run['job'],
            ]);
            $ended++;
        }

        return $ended;
    }

    /**
     * Each job's limit in minutes, by a built-in job's key and by a row's public id, where its event
     * declares one.
     *
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private function limits(): array
    {
        $byJob = [];
        $byRow = [];
        foreach ($this->schedule->events() as $event) {
            if (! $event->withoutOverlapping || $this->processes->isPaired($event)) {
                continue;
            }
            $minutes = max(1, (int) $event->expiresAt);
            $row = $this->rows->rowOf($event);
            if ($row === null) {
                $byJob[BuiltInSchedule::keyOf($event)] = $minutes;
            } else {
                $byRow[$row->public_id] = $minutes;
            }
        }

        return [$byJob, $byRow];
    }
}
