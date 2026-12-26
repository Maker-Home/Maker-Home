<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

use App\Enums\Scheduling\ScheduleFrequency;
use App\Support\Contract\Example;

/**
 * When a built-in job runs, as it is declared in code (OPS-12).
 */
#[Example(['frequency' => 'daily', 'time' => '03:00', 'dayOfWeek' => null, 'timeZone' => 'America/New_York'])]
final readonly class ScheduledJobTiming
{
    /**
     * @param  ScheduleFrequency  $frequency  How often it runs.
     * @param  ?string  $time  The time of day it runs at, `HH:MM` in its time zone, for a daily or weekly job; the minute past the hour, `:MM`, for an hourly job not on the hour; null otherwise.
     * @param  ?int  $dayOfWeek  The day of the week it runs on, 0 for Sunday to 6 for Saturday, for a weekly job; null otherwise.
     * @param  string  $timeZone  The time zone its time is declared in, by its name; `UTC` where none is given.
     */
    public function __construct(
        public ScheduleFrequency $frequency,
        public ?string $time,
        public ?int $dayOfWeek,
        public string $timeZone,
    ) {}
}
