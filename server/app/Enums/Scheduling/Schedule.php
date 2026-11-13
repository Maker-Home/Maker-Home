<?php

declare(strict_types=1);

namespace App\Enums\Scheduling;

/**
 * The eight schedules a person may put a job on (docs/design.md OPS-12; the contract's `schedule`). A
 * built-in job may use any frequency Laravel offers; it is shown under one of these names when its
 * frequency is one of them.
 */
enum Schedule: string
{
    /** Every minute. */
    case Minutely = 'minutely';

    /** When the minute divides by ten. */
    case TenMinutely = '10minutely';

    /** Once, at its time or at the first tick after it; then the row is removed. */
    case Once = 'once';

    /** At minute 00. */
    case Hourly = 'hourly';

    /** At midnight in the organization's time zone. */
    case Daily = 'daily';

    /** At 00:00 UTC. */
    case Midnight = 'midnight';

    /** At 08:00 UTC. */
    case Morning = 'morning';

    /** On Sunday at 00:00 UTC. */
    case Weekly = 'weekly';

    /**
     * The cron expression it fires on; `once` fires at every tick from its time on, until it has run.
     */
    public function expression(): string
    {
        return match ($this) {
            self::Minutely, self::Once => '* * * * *',
            self::TenMinutely => '*/10 * * * *',
            self::Hourly => '0 * * * *',
            self::Daily, self::Midnight => '0 0 * * *',
            self::Morning => '0 8 * * *',
            self::Weekly => '0 0 * * 0',
        };
    }

    /**
     * The minutes between two of its times: how long the scheduler keeps a run from starting again
     * while the one before is still going. A run that lasts longer is still kept apart by the lock its
     * runner holds, which ends with its process.
     */
    public function periodMinutes(): int
    {
        return match ($this) {
            self::Minutely, self::Once => 1,
            self::TenMinutely => 10,
            self::Hourly => 60,
            self::Daily, self::Midnight, self::Morning => 1440,
            self::Weekly => 10080,
        };
    }

    /**
     * Whether its time is the organization's time zone rather than UTC.
     */
    public function inOrganizationTime(): bool
    {
        return $this === self::Daily;
    }
}
