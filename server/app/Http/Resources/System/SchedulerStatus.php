<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * How the scheduler is doing, as the API gives it (OPS-4, OPS-12).
 */
#[Example(['lastRunStartedAt' => '2030-05-04T18:30:00Z', 'stopped' => false, 'failedRunCount' => 0])]
final readonly class SchedulerStatus
{
    /**
     * @param  ?\DateTimeInterface  $lastRunStartedAt  When the scheduler last started a run; null where it never has.
     * @param  bool  $stopped  Whether the scheduler has started no run for longer than its setting allows, as the health address decides it.
     * @param  int  $failedRunCount  The runs that failed in the last 24 hours.
     */
    public function __construct(
        public ?\DateTimeInterface $lastRunStartedAt,
        public bool $stopped,
        public int $failedRunCount,
    ) {}
}
