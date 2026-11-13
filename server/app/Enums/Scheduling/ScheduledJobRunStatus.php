<?php

declare(strict_types=1);

namespace App\Enums\Scheduling;

/**
 * A run's status as the API gives it and filters by (the contract's `scheduledJobRun.status`).
 */
enum ScheduledJobRunStatus: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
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
