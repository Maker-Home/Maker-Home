<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Jobs;

use App\Models\Scheduling\ScheduledJob;
use App\Services\Scheduling\ScheduledJobs;

/**
 * Remove a job a person scheduled (docs/design.md OPS-12): it is taken off the schedule at the next tick.
 * A built-in job has no id and cannot be removed here.
 */
final readonly class RemoveScheduledJob
{
    /**
     * @param  ScheduledJobs  $jobs  The rows.
     */
    public function __construct(private ScheduledJobs $jobs) {}

    /**
     * Remove it.
     *
     * @param  ScheduledJob  $scheduledJobId  The row the path named.
     */
    public function __invoke(ScheduledJob $scheduledJobId): null
    {
        $this->jobs->remove($scheduledJobId);

        return null;
    }
}
