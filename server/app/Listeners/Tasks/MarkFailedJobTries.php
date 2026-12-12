<?php

declare(strict_types=1);

namespace App\Listeners\Tasks;

use App\Services\Tasks\Details\SystemFaults;
use App\Support\Tasks\ReportedFaults;
use Illuminate\Queue\Events\JobExceptionOccurred;

/**
 * Marks the failure of a queued job's try as shown by the job (docs/design.md LOG-5, R107): the worker
 * announces the failure just before Laravel's handler reports it, and the report then carries the mark,
 * so the system faults task list shows the job once it fails for good, and not each of its tries.
 */
final readonly class MarkFailedJobTries
{
    /**
     * @param  ReportedFaults  $faults  Where the mark is kept.
     */
    public function __construct(private ReportedFaults $faults) {}

    /**
     * Mark the try's failure.
     *
     * @param  JobExceptionOccurred  $event  Laravel's event.
     */
    public function handle(JobExceptionOccurred $event): void
    {
        $this->faults->mark($event->exception, SystemFaults::SHOWN_AS_FAILED_JOB_TRY);
    }
}
