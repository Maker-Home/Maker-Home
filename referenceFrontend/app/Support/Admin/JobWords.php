<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\JobQueueItemState;
use App\ApiClient\ScheduledJobRunState;

/**
 * The words of the jobs screens (docs/design.md OPS-4, OPS-12): where a background task and a run of a
 * scheduled task stand, which the lists' bars offer as their choices and their built-in views, and each
 * row's badge reads. A state a newer server sends that this frontend does not know is read as its key in
 * words ({@see Words::of()}).
 */
final class JobWords
{
    /**
     * Where a background task stands.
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
     * Where a run of a scheduled task stands.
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
