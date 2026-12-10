<?php

declare(strict_types=1);

namespace App\Services\Scheduling;

use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\Scheduling\ScheduleFrequency;
use App\Http\Resources\Jobs\ScheduledJobTiming;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * The built-in jobs: the events the parts add to Laravel's schedule in their service providers, apart from
 * the rows of `scheduled_jobs` (docs/design.md OPS-12).
 *
 * A job's key is what names it in its runs' rows: a schedulable job's own key, so a job a person
 * schedules and the same job built in have one name and one history; else the name it was given (a
 * queued job's class, or the name of a closure); else the artisan command with its arguments. A built-in
 * job may use any frequency the scheduler offers, and every one is listed with when it runs as it is
 * declared: its frequency, its time and day where it has them, and its time zone. That is worked out from
 * the event's cron expression and time zone at each read, and kept nowhere.
 */
final readonly class BuiltInSchedule
{
    /** The time zone of an event that names none. */
    private const string DEFAULT_TIME_ZONE = 'UTC';

    /**
     * @param  Schedule  $schedule  Laravel's schedule.
     * @param  ScheduledJobEvents  $rows  Tells a row's event from a built-in one.
     */
    public function __construct(
        private Schedule $schedule,
        private ScheduledJobEvents $rows,
    ) {}

    /**
     * Every built-in job, by key, ordered by key, with when it runs; null where its cron expression is
     * none of the forms a frequency has.
     *
     * @return array<string, ?ScheduledJobTiming>
     */
    public function jobs(): array
    {
        $jobs = [];
        foreach ($this->schedule->events() as $event) {
            if ($this->rows->rowOf($event) !== null) {
                continue;
            }
            $jobs[self::keyOf($event)] = self::timingOf($event);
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
     * When an event runs, from its cron expression and time zone: every minute (`* * * * *`), every five
     * minutes (a step of 5 in the minute), every ten minutes (a step of 10), hourly (`M * * * *`, with the minute past the hour as `:MM` where it
     * is not the hour itself), daily at a time (`M H * * *`) or weekly on one day at a time (`M H * * D`); null
     * for any other expression.
     *
     * @param  Event  $event  An event of the schedule.
     */
    private static function timingOf(Event $event): ?ScheduledJobTiming
    {
        $zone = $event->timezone;
        $zoneName = match (true) {
            $zone instanceof \DateTimeZone => $zone->getName(),
            is_string($zone) && $zone !== '' => $zone,
            default => self::DEFAULT_TIME_ZONE,
        };
        $expression = trim((string) preg_replace('/\s+/', ' ', $event->expression));
        $fixed = match ($expression) {
            '* * * * *' => ScheduleFrequency::EveryMinute,
            '*/5 * * * *' => ScheduleFrequency::EveryFiveMinutes,
            '*/10 * * * *' => ScheduleFrequency::EveryTenMinutes,
            '0 * * * *' => ScheduleFrequency::Hourly,
            default => null,
        };
        if ($fixed !== null) {
            return new ScheduledJobTiming($fixed, null, null, $zoneName);
        }
        if (preg_match('/^([0-9]{1,2}) \* \* \* \*$/', $expression, $parts) === 1 && (int) $parts[1] <= 59) {
            return new ScheduledJobTiming(ScheduleFrequency::Hourly, sprintf(':%02d', (int) $parts[1]), null, $zoneName);
        }
        if (preg_match('/^([0-9]{1,2}) ([0-9]{1,2}) \* \* (\*|[0-6])$/', $expression, $parts) !== 1) {
            return null;
        }
        $minute = (int) $parts[1];
        $hour = (int) $parts[2];
        if ($minute > 59 || $hour > 23) {
            return null;
        }
        $time = sprintf('%02d:%02d', $hour, $minute);
        if ($parts[3] === '*') {
            return new ScheduledJobTiming(ScheduleFrequency::Daily, $time, null, $zoneName);
        }

        return new ScheduledJobTiming(ScheduleFrequency::Weekly, $time, (int) $parts[3], $zoneName);
    }
}
