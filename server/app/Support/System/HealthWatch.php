<?php

declare(strict_types=1);

namespace App\Support\System;

use Carbon\CarbonImmutable;

/**
 * What the health address watches, at one moment (docs/design.md OPS-4): when the scheduler last started
 * a run and whether it has stopped, and how many jobs no worker has taken, since when the one due longest
 * has waited and whether the queue is stuck, all read from one set of jobs.
 */
final readonly class HealthWatch
{
    /**
     * @param  ?CarbonImmutable  $lastRunStartedAt  When the scheduler last started a run; null where it never has.
     * @param  bool  $schedulerStopped  Whether it has started none for longer than its setting allows.
     * @param  int  $untakenCount  The jobs no worker has taken: those not claimed, and the claims that have lapsed.
     * @param  ?CarbonImmutable  $oldestWaitingSince  Since when the job due longest has waited untaken; null where none waits.
     * @param  bool  $queueStuck  Whether that wait is longer than its setting allows.
     */
    public function __construct(
        public ?CarbonImmutable $lastRunStartedAt,
        public bool $schedulerStopped,
        public int $untakenCount,
        public ?CarbonImmutable $oldestWaitingSince,
        public bool $queueStuck,
    ) {}
}
