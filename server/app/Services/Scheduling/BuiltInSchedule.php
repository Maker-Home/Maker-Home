<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Scheduling\Schedule as ScheduleName;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Psr\Log\LoggerInterface;

/**
 * The built-in jobs: the events the parts add to Laravel's schedule in their service providers, apart from
 * the rows of `scheduled_jobs` (docs/design.md OPS-12).
 *
 * A job's key is what names it in its runs' rows: a schedulable job's own key, so a job a person
 * schedules and the same job built in have one name and one history; else the name it was given (a
 * queued job's class, or the name of a closure); else the artisan command with its arguments. A built-in
 * job may use any frequency; it is shown under one of the eight schedule names when its cron expression
 * and time zone are exactly one of theirs, and is left out of the list when they are not, since the
 * contract's schedule names have no other value; that is said in the log at debug, not on every list.
 */
final readonly class BuiltInSchedule
{
    /**
     * @param  Schedule  $schedule  Laravel's schedule.
     * @param  ScheduledJobEvents  $rows  Tells a row's event from a built-in one.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private Schedule $schedule,
        private ScheduledJobEvents $rows,
        private LoggerInterface $log,
    ) {}

    /**
     * The built-in jobs that have a schedule name, by key, ordered by key.
     *
     * @return array<string, ScheduleName>
     */
    public function jobs(): array
    {
        $jobs = [];
        foreach ($this->schedule->events() as $event) {
            if ($this->rows->rowOf($event) !== null) {
                continue;
            }
            $key = self::keyOf($event);
            $name = $this->scheduleNameOf($event);
            if ($name === null) {
                $this->log->debug('A built-in job is not shown: its frequency is not one of the schedule names', ['job' => $key, 'expression' => $event->expression]);

                continue;
            }
            $jobs[$key] = $name;
        }
        ksort($jobs, SORT_STRING);

        return $jobs;
    }

    /**
     * The key that names an event's runs.
     *
     * @param  Event  $event  An event of the schedule.
     */
    public static function keyOf(Event $event): string
    {
        $description = $event->description;
        if (is_string($description) && $description !== '') {
            if (class_exists($description) && is_subclass_of($description, SchedulableJob::class)) {
                return $description::key();
            }

            return mb_substr($description, 0, 200);
        }
        $command = is_string($event->command) ? $event->command : '';
        $command = str_replace([Application::phpBinary(), Application::artisanBinary()], '', $command);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', str_replace("'", '', $command))), 0, 200);
    }

    /**
     * The schedule name an event's frequency is, if it is one.
     *
     * @param  Event  $event  An event of the schedule.
     */
    private function scheduleNameOf(Event $event): ?ScheduleName
    {
        $zone = $event->timezone;
        $zoneName = match (true) {
            $zone instanceof \DateTimeZone => $zone->getName(),
            is_string($zone) => $zone,
            default => 'UTC',
        };
        // Midnight before daily: where the organization's zone is UTC, the two are one time, and the
        // name that says UTC is the plainer.
        $names = [ScheduleName::Minutely, ScheduleName::TenMinutely, ScheduleName::Hourly, ScheduleName::Midnight, ScheduleName::Morning, ScheduleName::Weekly, ScheduleName::Daily];
        foreach ($names as $name) {
            if ($name->expression() !== $event->expression) {
                continue;
            }
            $wanted = $name->inOrganizationTime() ? $this->rows->organizationTimeZone() : 'UTC';
            $timed = in_array($name, [ScheduleName::Daily, ScheduleName::Midnight, ScheduleName::Morning, ScheduleName::Weekly], true);
            if (! $timed || $zoneName === $wanted) {
                return $name;
            }
        }

        return null;
    }
}
