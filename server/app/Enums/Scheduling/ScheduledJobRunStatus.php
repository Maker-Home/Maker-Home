<?php

declare(strict_types=1);

namespace App\Enums\Scheduling;

/**
 * Where a run of a scheduled job stands, as a list of runs gives it and filters by.
 */
enum ScheduledJobRunStatus: string
{
    /** Started and not ended. */
    case Running = 'running';

    /** Ended and did its work. */
    case Succeeded = 'succeeded';

    /** Ended in a failure, or was skipped. */
    case Failed = 'failed';

    /**
     * The stored statuses this one stands for.
     *
     * @return list<SchedulerRunStatus>
     */
    public function stored(): array
    {
        return match ($this) {
            self::Running => [SchedulerRunStatus::Running],
            self::Succeeded => [SchedulerRunStatus::Succeeded],
            self::Failed => [SchedulerRunStatus::Failed, SchedulerRunStatus::Skipped],
        };
    }
}
