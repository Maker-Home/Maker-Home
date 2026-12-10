<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\JobQueueItemState;
use App\ApiClient\Schedule;
use App\ApiClient\ScheduledJobRunState;
use App\ApiClient\ScheduledJobTiming;

/**
 * The words of the jobs screens (docs/design.md OPS-4, OPS-12): where a background job and a run of a
 * scheduled job stand, which the lists' bars offer as their choices and their built-in views, and each
 * row's badge reads; and when a scheduled job runs. A job a person scheduled runs on one of the API's
 * schedules, whose fixed times the scheduler keeps in UTC and the page shows as the organization's own
 * time, with no zone; a built-in job runs at the time it is declared at, in its own zone, which is named
 * where it is not the organization's. A state or a schedule a newer server sends that this frontend does
 * not know is read as its key in words ({@see Words::of()}).
 */
final class JobWords
{
    /** How a time of day reads: `8:00 am`. */
    private const string TIME = 'g:i a';

    /**
     * When a job a person scheduled runs: "Every day at 8:00 am".
     *
     * @param  Schedule|string  $schedule  The schedule, or the text of one this client does not know.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function schedule(Schedule|string $schedule, \DateTimeZone $zone): string
    {
        $local = static fn (string $utc, string $format): string => (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($zone)->format($format);
        $value = is_string($schedule) ? $schedule : $schedule->value;

        return match ($value) {
            'minutely' => 'Every minute',
            '10minutely' => 'Every ten minutes',
            'hourly' => 'Every hour',
            'daily' => 'Every day at midnight',
            'midnight' => 'Every day at '.$local('today 00:00', self::TIME),
            'morning' => 'Every day at '.$local('today 08:00', self::TIME),
            'weekly' => 'Every week, on '.$local('sunday 00:00', 'l').' at '.$local('sunday 00:00', self::TIME),
            'once' => 'Once',
            default => Words::of($value),
        };
    }

    /**
     * When a built-in job runs: "Every Sunday at 3:00 am (UTC)", "Every hour at 30 minutes past"; "On its own schedule" where the API
     * gives no timing or one this client does not know.
     *
     * @param  ?ScheduledJobTiming  $timing  The job's timing, or null where the API gives none.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function timing(?ScheduledJobTiming $timing, \DateTimeZone $zone): string
    {
        if ($timing === null) {
            return 'On its own schedule';
        }
        $frequency = is_string($timing->frequency) ? $timing->frequency : $timing->frequency->value;
        $declared = $timing->time === null ? false : \DateTimeImmutable::createFromFormat('!H:i', $timing->time);
        $at = $declared === false ? (string) ($timing->time ?? '') : $declared->format(self::TIME);
        $day = $timing->dayOfWeek === null ? '' : (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][$timing->dayOfWeek] ?? '');
        $pastTheHour = preg_match('/^:([0-5][0-9])$/', (string) ($timing->time ?? ''), $minute) === 1 ? (int) $minute[1] : 0;
        $words = match ($frequency) {
            'everyMinute' => 'Every minute',
            'everyFiveMinutes' => 'Every five minutes',
            'everyTenMinutes' => 'Every ten minutes',
            'hourly' => $pastTheHour === 0 ? 'Every hour' : 'Every hour at '.$pastTheHour.' minutes past',
            'daily' => 'Every day at '.$at,
            'weekly' => 'Every '.$day.' at '.$at,
            default => 'On its own schedule',
        };
        if ($at !== '' && in_array($frequency, ['daily', 'weekly'], true) && $timing->timeZone !== $zone->getName()) {
            $words .= ' ('.$timing->timeZone.')';
        }

        return $words;
    }

    /**
     * Where a background job stands.
     *
     * @param  JobQueueItemState|string  $state  The state, as the API answers it.
     */
    public static function queueState(JobQueueItemState|string $state): string
    {
        return match (is_string($state) ? (JobQueueItemState::tryFrom($state) ?? $state) : $state) {
            JobQueueItemState::Waiting => 'Waiting',
            JobQueueItemState::Running => 'Running',
            JobQueueItemState::Done => 'Done',
            JobQueueItemState::Failed => 'Failed',
            default => Words::of($state),
        };
    }

    /**
     * Where a run of a scheduled job stands.
     *
     * @param  ScheduledJobRunState|string  $state  The state, as the API answers it.
     */
    public static function runState(ScheduledJobRunState|string $state): string
    {
        return match (is_string($state) ? (ScheduledJobRunState::tryFrom($state) ?? $state) : $state) {
            ScheduledJobRunState::Running => 'Running',
            ScheduledJobRunState::Succeeded => 'Succeeded',
            ScheduledJobRunState::Failed => 'Failed',
            default => Words::of($state),
        };
    }
}
