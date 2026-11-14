<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Console\Commands\Scheduling\RunScheduledJobCommand;
use App\Contracts\SettingsReader;
use App\Enums\Scheduling\Schedule as ScheduleName;
use App\Models\Scheduling\ScheduledJob;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds the rows of `scheduled_jobs` to Laravel's schedule, each time the schedule is built: at every
 * tick, and wherever the schedule is listed (docs/design.md OPS-12, D163).
 *
 * Each row is an event that runs {@see RunScheduledJobCommand} for the row, in a process of its own in the
 * background, on the row's schedule, so that no row's run holds up the tick or the built-in jobs after
 * it. Laravel keeps a run from starting while the one before is still going for one period of the row's
 * schedule, and the runner's own lock beyond that ({@see ScheduledJobRunner}). A one-off row is added only
 * once its time has come; the runner removes it as its run starts. What the command runs
 * is decided there, from the row as it is then, so nothing a row says is trusted here: the one thing taken
 * from a row onto the command line is its public id, and a row whose id is not a public id is left off
 * the schedule with an error in the log, since the command line would pass it to a shell.
 *
 * A run in the background has no terminal, and Laravel throws its output away. Where the log is the
 * container's output, the run's output is appended to the container's own standard error instead
 * ({@see CONTAINER_ERROR_STREAM}), so its log reaches the container's log with every other process's
 * (docs/design.md LOG-7, R209); the service provider decides that, from the log setting. Where the log
 * goes to a file or the system log, the run writes its lines there itself.
 *
 * The events made are remembered for this process, so the listeners and the list of built-in jobs can
 * tell a row's event from a built-in one.
 */
final class ScheduledJobEvents
{
    /** The time zone when no setting names one. */
    private const string DEFAULT_TIME_ZONE = 'UTC';

    /** The container's own standard error: that of its first process, the scheduler. */
    public const string CONTAINER_ERROR_STREAM = '/proc/1/fd/2';

    /** @var \WeakMap<Event, ScheduledJob> Each row's event, made in this process. */
    private \WeakMap $rows;

    /**
     * @param  ScheduledJobs  $jobs  The rows.
     * @param  SettingsReader  $settings  The organization's time zone.
     * @param  ClockInterface  $clock  The time now, which a one-off row's time is compared with.
     * @param  LoggerInterface  $log  The log.
     * @param  ?string  $backgroundOutput  Where a row's run in the background appends its output: the
     *                                     container's standard error where the log is the container's
     *                                     output; null to leave it to Laravel, which discards it.
     */
    public function __construct(
        private readonly ScheduledJobs $jobs,
        private readonly SettingsReader $settings,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $log,
        private readonly ?string $backgroundOutput = null,
    ) {
        $this->rows = new \WeakMap;
    }

    /**
     * Add every row to the schedule.
     *
     * @param  Schedule  $schedule  Laravel's schedule, being built.
     */
    public function addTo(Schedule $schedule): void
    {
        $now = CarbonImmutable::instance($this->clock->now());
        foreach ($this->jobs->all() as $row) {
            if (PublicId::fromText($row->public_id) instanceof Refusal) {
                $this->log->error('A scheduled job is not run: its row\'s id is not a public id', ['rowId' => $row->id]);

                continue;
            }
            if ($row->schedule === ScheduleName::Once && ($row->run_at === null || $row->run_at->greaterThan($now))) {
                continue;
            }
            $event = $schedule->command(RunScheduledJobCommand::NAME, [$row->public_id])
                ->description(self::descriptionOf($row->public_id))
                ->cron($row->schedule->expression())
                ->timezone($row->schedule->inOrganizationTime() ? $this->organizationTimeZone() : self::DEFAULT_TIME_ZONE)
                ->withoutOverlapping($row->schedule->periodMinutes())
                ->runInBackground();
            if ($this->backgroundOutput !== null) {
                $event->appendOutputTo($this->backgroundOutput);
            }
            $this->rows[$event] = $row;
        }
    }

    /**
     * The row an event runs, when it is one this process made.
     *
     * @param  Event  $event  An event of the schedule.
     */
    public function rowOf(Event $event): ?ScheduledJob
    {
        return $this->rows[$event] ?? null;
    }

    /**
     * The organization's time zone, which `daily` is midnight in: the system part's setting, or UTC
     * while no zone is declared or the one stored is not a zone.
     */
    public function organizationTimeZone(): string
    {
        if (! $this->settings->has(SystemSettings::ORGANIZATION_TIME_ZONE)) {
            return self::DEFAULT_TIME_ZONE;
        }
        $zone = $this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE);

        return in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? $zone : self::DEFAULT_TIME_ZONE;
    }

    /**
     * The description a row's event carries, which `mh cron list` shows.
     *
     * @param  string  $publicId  The row's public id.
     */
    public static function descriptionOf(string $publicId): string
    {
        return 'scheduledJob:'.$publicId;
    }
}
