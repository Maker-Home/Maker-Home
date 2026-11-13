<?php

declare(strict_types=1);

namespace App\Enums\Scheduling;

/**
 * How a run of a scheduled job stands, as `scheduler_runs.status` keeps it (docs/design.md OPS-12).
 */
enum SchedulerRunStatus: string
{
    /** Started and not yet ended, or ended by a process that died before it could say. */
    case Running = 'running';

    /** Ended without an error. */
    case Succeeded = 'succeeded';

    /** Ended with an error, or refused before it started. */
    case Failed = 'failed';

    /** Not run, because its run before was still going when its time came again. */
    case Skipped = 'skipped';

    /**
     * The status the contract gives it: a skipped run did not do its work, so it reads as failed, and the
     * row's error says it was skipped.
     */
    public function answered(): ScheduledJobRunStatus
    {
        return match ($this) {
            self::Running => ScheduledJobRunStatus::Running,
            self::Succeeded => ScheduledJobRunStatus::Succeeded,
            self::Failed, self::Skipped => ScheduledJobRunStatus::Failed,
        };
    }
}
