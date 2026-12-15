<?php

declare(strict_types=1);

namespace App\Jobs\Memberships;

use App\Jobs\JobQueue\QueuedJob;
use App\Services\Memberships\FirstTermStarts;

/**
 * Starts the first terms that waited on a plan whose program was cleared, on the day it was cleared (docs/design.md
 * MEM-24): a plan that names no program counts as completed. Pushed in the transaction that clears the program, so
 * a change rolled back leaves no job, and run in the worker. Safe to run twice: a term started already writes
 * nothing. The daily job starts any it missed.
 */
final class StartFirstTermsOfPlan extends QueuedJob
{
    /**
     * @param  string  $planId  The public id of the plan.
     * @param  string  $day  The day its program was cleared, `Y-m-d`.
     */
    public function __construct(
        public readonly string $planId,
        public readonly string $day,
    ) {}

    /**
     * Start them.
     *
     * @param  FirstTermStarts  $starts  Starts them.
     */
    public function handle(FirstTermStarts $starts): void
    {
        $starts->startCourseless($this->planId, $this->day);
    }
}
